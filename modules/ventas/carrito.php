<?php
// ============================================
// VENTAS - Carrito personal del vendedor
//  - Quitar animales (el peso NO se cambia: se vende con el ultimo pesaje registrado)
//  - El precio de cada bovino ya esta establecido: no se negocia
//  - Mandar la venta POR AUTORIZAR con los datos del cliente, destino y transporte
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/ventas_lib.php';
require_once __DIR__ . '/../../includes/ui.php';

Permisos::protegerPagina('ventas', 'crear');
$db = Database::getInstance()->getConnection();
$uid = (int)$_SESSION['user_id'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        exigirCSRF();
        $acc = $_POST['accion'] ?? '';
        if ($acc === 'quitar') {
            quitarDelCarrito($db, $uid, [(int)($_POST['bovino_id'] ?? 0)]);
            $msg = 'Se quito del carrito';
        } elseif ($acc === 'vaciar') {
            quitarDelCarrito($db, $uid, array_column(renglonesCarrito($db, $uid), 'bovino_id'));
            $msg = 'Carrito vacio';
        } elseif ($acc === 'cancelar') {
            $c = cancelarCarrito($db, $uid, $_POST['motivo_cancelacion'] ?? '', $_POST['detalle_cancelacion'] ?? '', $_POST['cliente_cancelo'] ?? '');
            $msg = ($c['folio'] ? "Venta {$c['folio']} cancelada" : 'Carrito cancelado') . ": {$c['cabezas']} bovino(s) quedaron libres para otros vendedores. No cuenta como venta.";
        } elseif ($acc === 'enviar') {
            $vid = enviarVenta($db, $uid, $_POST);
            $msg = 'Venta enviada al administrador para su autorizacion.';
            header('Location: ' . BASE_URL . '/ventas/detalle?id=' . $vid . '&msg=' . urlencode($msg));
            exit;
        } else {
            throw new Exception('Accion no valida');
        }
        header('Location: ' . BASE_URL . '/ventas/carrito?msg=' . urlencode($msg));
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$enviada = carritoEnviado($db, $uid);
$filas = renglonesCarrito($db, $uid);
$kilos = array_sum(array_column($filas, 'peso'));
$subtotal = array_sum(array_column($filas, 'subtotal'));
$ivaPct = (float)configValor('iva', 0);
$problemas = array_filter($filas, fn($f) => $f['problema']);
// Lo mas bajo que se puede pedir (precio minimo establecido de estos animales)
$pisoCarrito = $filas ? pisoGrupo($db, array_column($filas, 'bovino_id')) : 0;

// Solicitud de precio mas reciente del vendedor (pendiente, autorizada o rechazada)
$q = $db->prepare("SELECT s.*, a.nombre AS admin FROM solicitudes_descuento s LEFT JOIN usuarios a ON a.id = s.admin_id
                   WHERE s.usuario_id = ? AND s.estado IN ('pendiente','aprobada','rechazada') ORDER BY s.id DESC LIMIT 1");
$q->execute([$uid]);
$sol = $q->fetch(PDO::FETCH_ASSOC);
// Ultima venta rechazada (para mostrar la nota del admin)
$q = $db->prepare("SELECT folio, nota_admin, fecha_autorizacion FROM ventas WHERE usuario_id = ? AND estado = 'rechazada' AND fecha_autorizacion >= NOW() - INTERVAL 3 DAY ORDER BY id DESC LIMIT 1");
$q->execute([$uid]);
$rechazo = $q->fetch(PDO::FETCH_ASSOC);
// Clientes guardados con sus datos y los de su rancho: se autollenan si vuelven a comprar
// (no se pide motivo ni transporte: el cliente se lleva los animales en sus propios trailers)
$compradores = $db->query("
    SELECT c.*, v.destino_upp, v.destino_predio, v.destino_domicilio
    FROM compradores c
    LEFT JOIN ventas v ON v.id = (SELECT MAX(v2.id) FROM ventas v2 WHERE v2.comprador_id = c.id AND v2.estado IN ('activa','por_autorizar'))
    WHERE c.activo = 1 ORDER BY c.nombre
")->fetchAll(PDO::FETCH_ASSOC);
$jsClientes = [];
foreach ($compradores as $c) {
    $jsClientes[$c['id']] = [
        'cliente_rfc' => $c['rfc'], 'cliente_curp' => $c['curp'], 'cliente_telefono' => $c['telefono'], 'cliente_email' => $c['email'],
        'cliente_upp' => $c['upp'], 'cliente_direccion' => $c['direccion'], 'cliente_cp' => $c['cp'],
        'destino_predio' => $c['predio'] ?: $c['destino_predio'], 'destino_upp' => $c['destino_upp'] ?: $c['upp'],
        'destino_domicilio' => $c['destino_domicilio'] ?: $c['direccion'], 'destino_localidad' => $c['localidad'],
        'destino_municipio' => $c['municipio'], 'destino_estado' => $c['estado'],
    ];
}
$bloqueado = (bool)$enviada;

$titulo = 'Mi carrito';
$modulo = 'ventas';
$accion = 'crear';
require_once __DIR__ . '/../../includes/header.php';
$campo = fn($name, $label, $attrs = '', $span = 1) => '<div' . ($span > 1 ? ' style="grid-column:span ' . $span . ';min-width:0;"' : '') . '><label style="' . ESTILO_LABEL . '">' . $label . '</label>'
    . '<input type="text" name="' . $name . '" value="' . h($_POST[$name] ?? '') . '" ' . $attrs . ' style="' . ESTILO_INPUT . '"></div>';
?>

<style>
.car-barra { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:18px; }
.car-tabla { overflow-x:auto; }
.car-tabla tr.mal td { background:var(--f-rojo); }
.car-tot { display:flex; gap:22px; flex-wrap:wrap; padding:14px 20px; border-top:1px solid var(--linea); align-items:baseline; }
.car-tot strong { font-size:1.15rem; }
.car-tot .grande { font-size:1.5rem; color:#0b4f86; }
.car-form { display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:14px; padding:20px; }
.car-sec { grid-column:1 / -1; margin:6px 0 -4px; font-size:.82rem; font-weight:700; color:var(--texto-2); text-transform:uppercase; letter-spacing:.03em; }
.sol-box { padding:12px 16px; border-radius:8px; margin:0 20px 16px; }
.car-cancelar summary { padding:14px 20px; cursor:pointer; list-style-position:inside; }
.car-cancelar[open] summary { border-bottom:1px solid var(--linea); }
</style>

<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

<div class="car-barra">
    <a href="<?= BASE_URL ?>/ventas/catalogo" class="btn btn-secondary">Seguir agregando</a>
    <a href="<?= BASE_URL ?>/ventas" class="btn btn-secondary">Mis ventas</a>
</div>

<?php if ($enviada): ?>
<div class="alert alert-info" style="margin-bottom:18px;">
    Tu venta <strong><?= h($enviada['folio']) ?></strong> se envio el <?= fechaHora($enviada['enviada_at']) ?> y esta <strong>esperando autorizacion</strong> del administrador.
    <a href="<?= BASE_URL ?>/ventas/detalle?id=<?= $enviada['id'] ?>">Ver venta</a>
</div>
<?php elseif ($rechazo): ?>
<div class="alert alert-error" style="margin-bottom:18px;">
    El administrador <strong>no autorizo</strong> la venta <?= h($rechazo['folio']) ?>: "<?= h($rechazo['nota_admin']) ?>". Los animales siguen en tu carrito; ajusta y vuelve a enviarla.
</div>
<?php endif; ?>

<div class="table-container" style="margin-bottom:22px;">
    <div class="table-header">
        <h2><?= $enviada ? 'Animales de la venta ' . h($enviada['folio']) : 'Mi carrito' ?> (<?= count($filas) ?>)</h2>
        <?php if ($filas && !$bloqueado): ?>
        <form method="POST" onsubmit="return confirm('¿Quitar todos los bovinos de tu carrito?');"><?= csrfField() ?><button name="accion" value="vaciar" class="btn btn-secondary btn-sm">Vaciar carrito</button></form>
        <?php endif; ?>
    </div>
    <?php if ($filas): ?>
    <div class="car-tabla">
    <table>
        <thead><tr><th>Arete</th><th>Corral</th><th>Categoria</th><th>Peso</th><th>Precio/kg</th><th>Importe</th><?php if (!$bloqueado): ?><th></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($filas as $f): ?>
            <tr class="<?= $f['problema'] ? 'mal' : '' ?>">
                <td><strong style="font-family:monospace;"><?= h($f['id_siniiga']) ?></strong><?php if ($f['problema']): ?><br><small style="color:var(--t-rojo);font-weight:600;"><?= h($f['problema']) ?></small><?php endif; ?></td>
                <td><?= h($f['corral'] ?? '-') ?></td>
                <td><?= h($f['categoria']) ?></td>
                <td><?= number_format($f['peso'], 1) ?> kg</td>
                <td><?= dinero($f['precio']) ?></td>
                <td><?= dinero($f['subtotal']) ?></td>
                <?php if (!$bloqueado): ?>
                <td><form method="POST" style="margin:0;"><?= csrfField() ?><input type="hidden" name="bovino_id" value="<?= $f['bovino_id'] ?>">
                    <button name="accion" value="quitar" class="btn btn-secondary btn-sm">Quitar</button></form></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <div class="car-tot">
        <span><?= count($filas) ?> cabeza(s)</span>
        <span><strong><?= number_format($kilos, 1) ?></strong> kg</span>
        <span>Promedio <strong><?= dinero($kilos ? $subtotal / $kilos : 0) ?></strong>/kg</span>
        <span>Subtotal <strong><?= dinero($subtotal) ?></strong></span>
        <?php if ($ivaPct > 0): ?><span>IVA <?= h($ivaPct) ?>% <strong><?= dinero($subtotal * $ivaPct / 100) ?></strong></span><?php endif; ?>
        <span>Total <strong class="grande"><?= dinero($subtotal * (1 + $ivaPct / 100)) ?></strong></span>
    </div>
    <?php else: ?>
        <div style="padding:40px;text-align:center;color:var(--tenue);">Tu carrito esta vacio. <a href="<?= BASE_URL ?>/ventas/catalogo">Ve a los corrales en venta</a> y aparta los bovinos.</div>
    <?php endif; ?>
</div>

<?php if ($filas): ?>
<!-- El cliente cancela -->
<details class="table-container car-cancelar" id="cancelar" style="margin-bottom:22px;" <?= ($_POST['accion'] ?? '') === 'cancelar' || isset($_GET['cancelar']) ? 'open' : '' ?>>
    <summary><span class="btn btn-sm" style="background:#dc3545;color:#fff;pointer-events:none;">El cliente canceló</span> <span class="muted">Se liberan todos los bovinos de tu carrito para que otros los puedan apartar<?= $bloqueado ? ' (también se cancela la venta que mandaste a autorizar)' : '' ?>. No cuenta como venta.</span></summary>
    <form method="POST" class="car-form" onsubmit="return confirm('¿Cancelar <?= count($filas) ?> bovino(s)? Quedarán libres para otros vendedores.');">
        <?= csrfField() ?><input type="hidden" name="accion" value="cancelar">
        <div><label style="<?= ESTILO_LABEL ?>">Motivo *</label>
            <select name="motivo_cancelacion" required style="<?= ESTILO_INPUT ?>"><option value="">-- Elegir --</option>
                <?php foreach (MOTIVOS_CANCELACION as $m): ?><option <?= ($_POST['motivo_cancelacion'] ?? '') === $m ? 'selected' : '' ?>><?= h($m) ?></option><?php endforeach; ?></select></div>
        <div><label style="<?= ESTILO_LABEL ?>">Cliente</label><input type="text" name="cliente_cancelo" maxlength="150" value="<?= h($_POST['cliente_cancelo'] ?? '') ?>" placeholder="Nombre (opcional)" style="<?= ESTILO_INPUT ?>"></div>
        <div style="grid-column:span 2;min-width:0;"><label style="<?= ESTILO_LABEL ?>">Detalle</label><input type="text" name="detalle_cancelacion" maxlength="200" value="<?= h($_POST['detalle_cancelacion'] ?? '') ?>" placeholder="Ej: se le hizo caro" style="<?= ESTILO_INPUT ?>"></div>
        <div style="align-self:end;"><button type="submit" class="btn" style="width:100%;background:#dc3545;color:#fff;">Cancelar y liberar bovinos</button></div>
    </form>
</details>
<?php endif; ?>

<?php if ($filas && !$bloqueado): ?>
<!-- Finalizar -->
<div class="table-container">
    <div class="table-header"><div><h2>Datos del cliente</h2><small class="muted">Pídeselos al cliente: van en la hoja de venta y en la guía de tránsito. Si ya compró antes, elígelo y se llenan solos.</small></div></div>
    <?php if ($problemas): ?><div class="alert alert-error" style="margin:16px 20px 0;">Quita del carrito los bovinos marcados en rojo antes de enviar.</div><?php endif; ?>
    <form method="POST" class="car-form" id="formEnviar">
        <?= csrfField() ?><input type="hidden" name="accion" value="enviar">
        <div class="car-sec">Cliente</div>
        <div style="grid-column:span 2;min-width:0;"><label style="<?= ESTILO_LABEL ?>">¿Ya nos ha comprado?</label>
            <select name="comprador_id" id="selCliente" style="<?= ESTILO_INPUT ?>">
                <option value="0">+ Cliente nuevo</option>
                <?php foreach ($compradores as $c): ?><option value="<?= $c['id'] ?>" <?= (int)($_POST['comprador_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['nombre']) ?><?= $c['rfc'] ? ' · ' . h($c['rfc']) : '' ?></option><?php endforeach; ?>
            </select></div>
        <div style="grid-column:span 2;min-width:0;" class="solo-nuevo"><label style="<?= ESTILO_LABEL ?>">Nombre del cliente *</label><input type="text" name="cliente_nombre" maxlength="150" value="<?= h($_POST['cliente_nombre'] ?? '') ?>" style="<?= ESTILO_INPUT ?>"></div>
        <?= $campo('cliente_rfc', 'RFC (o CURP) *', 'maxlength="13"') ?>
        <?= $campo('cliente_curp', 'CURP', 'maxlength="18"') ?>
        <?= $campo('cliente_telefono', 'Teléfono *', 'maxlength="20" inputmode="tel" required') ?>
        <?= $campo('cliente_email', 'Correo', 'maxlength="150"') ?>
        <?= $campo('cliente_upp', 'UPP / PSG del cliente', 'maxlength="30"') ?>
        <?= $campo('cliente_direccion', 'Domicilio del cliente *', 'maxlength="255" required', 2) ?>
        <?= $campo('cliente_cp', 'C.P.', 'maxlength="10" inputmode="numeric"') ?>

        <div class="car-sec">Rancho del cliente (a donde van los animales)</div>
        <?= $campo('destino_predio', 'Predio / rancho destino', 'maxlength="150"') ?>
        <?= $campo('destino_upp', 'UPP destino', 'maxlength="30"') ?>
        <?= $campo('destino_domicilio', 'Domicilio destino', 'maxlength="255"', 2) ?>
        <?= $campo('destino_localidad', 'Localidad', 'maxlength="100"') ?>
        <?= $campo('destino_municipio', 'Municipio *', 'maxlength="100" required') ?>
        <?= $campo('destino_estado', 'Estado *', 'maxlength="60" required list="dl-estados"') ?>

        <div style="grid-column:1 / -1;"><label style="<?= ESTILO_LABEL ?>">Notas para el administrador</label><textarea name="notas" rows="2" maxlength="2000" style="<?= ESTILO_INPUT ?>"><?= h($_POST['notas'] ?? '') ?></textarea></div>
        <div style="grid-column:1 / -1;text-align:right;">
            <button type="submit" class="btn btn-primary" <?= $problemas ? 'disabled' : '' ?>>Enviar venta al administrador (<?= count($filas) ?> cabezas, <?= dinero($subtotal * (1 + $ivaPct / 100)) ?>)</button>
        </div>
    </form>
</div>
<datalist id="dl-estados"><?php foreach (['Guanajuato','Queretaro','Jalisco','Michoacan','San Luis Potosi','Aguascalientes','Zacatecas','Hidalgo','Estado de Mexico','Tamaulipas','Veracruz','Nuevo Leon','Coahuila','Durango','Chihuahua','Sonora','Sinaloa','Puebla','Tlaxcala','Morelos','Ciudad de Mexico'] as $e): ?><option value="<?= $e ?>"><?php endforeach; ?></datalist>
<script>
(function () {
    var sel = document.getElementById('selCliente'), CLIENTES = <?= json_encode($jsClientes, JSON_HEX_TAG | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT) ?>;
    var form = document.getElementById('formEnviar');
    function nuevo() { document.querySelectorAll('.solo-nuevo').forEach(function (e) { e.hidden = sel.value !== '0'; }); }
    function llenar() {
        var c = CLIENTES[sel.value];
        if (!c) return;
        Object.keys(c).forEach(function (k) {
            var el = form.elements[k];
            if (el && c[k] !== null && c[k] !== '') el.value = c[k];
        });
    }
    sel.addEventListener('change', function () { nuevo(); llenar(); }); nuevo();
    document.getElementById('formEnviar').addEventListener('submit', function (e) {
        if (sel.value === '0' && !this.cliente_nombre.value.trim()) { e.preventDefault(); this.cliente_nombre.focus(); return; }
        var b = this.querySelector('button[type=submit]'); b.disabled = true; b.textContent = 'Enviando...';
    });
})();
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
