<?php
// ============================================
// VENTAS - El administrador revisa una venta que mando un vendedor
// El precio de cada bovino ya esta establecido: solo la autoriza (los animales salen del inventario
// y el vendedor ya puede imprimir la hoja de venta y la guia) o la regresa con una nota.
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/ventas_lib.php';
require_once __DIR__ . '/../../includes/ui.php';

if (!Permisos::esAdmin()) { header('Location: ' . BASE_URL . '/403'); exit; }
$db = Database::getInstance()->getConnection();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        exigirCSRF();
        if (($_POST['accion'] ?? '') === 'autorizar') {
            // El precio de cada bovino ya esta establecido: el admin solo autoriza (no lo cambia)
            $r = autorizarVenta($db, $id, $_SESSION['user_id'], [], $_POST['nota'] ?? '', $_POST['guia_senasica'] ?? '');
            $msg = "Venta {$r['folio']} autorizada: {$r['cabezas']} cabeza(s) salieron del inventario" . ($r['dosis'] ? " y {$r['dosis']} dosis apartadas regresaron al inventario" : '') . '.';
            header('Location: ' . BASE_URL . '/ventas/guia?id=' . $id . '&msg=' . urlencode($msg));
        } elseif (($_POST['accion'] ?? '') === 'rechazar') {
            rechazarVenta($db, $id, $_SESSION['user_id'], $_POST['nota_rechazo'] ?? '');
            header('Location: ' . BASE_URL . '/ventas?msg=' . urlencode('Venta rechazada; el vendedor ya tiene tu nota'));
        } else {
            throw new Exception('Accion no valida');
        }
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
        registrarLog($_SESSION['user_id'] ?? null, 'venta_autorizar_error', "Venta $id: " . mb_substr($error, 0, 230));
    }
}

$st = $db->prepare("SELECT v.*, c.nombre AS cliente, c.rfc, c.curp, c.upp AS cliente_upp, c.telefono, c.direccion,
                           u.nombre AS vendedor, u.apellido AS vendedor_ap
                    FROM ventas v JOIN compradores c ON c.id = v.comprador_id LEFT JOIN usuarios u ON u.id = v.usuario_id WHERE v.id = ?");
$st->execute([$id]);
$v = $st->fetch(PDO::FETCH_ASSOC);
if (!$v) { header('Location: ' . BASE_URL . '/ventas'); exit; }
if ($v['estado'] !== 'por_autorizar') { header('Location: ' . BASE_URL . '/ventas/detalle?id=' . $id); exit; }

$filas = renglonesCarrito($db, null, $id);
$problemas = array_filter($filas, fn($f) => $f['problema']);
$ivaPct = $v['subtotal'] > 0 ? (float)$v['iva'] / (float)$v['subtotal'] * 100 : 0;
$q = $db->prepare("SELECT s.* FROM solicitudes_descuento s WHERE s.id IN (SELECT solicitud_id FROM carrito_venta WHERE venta_id = ?) ORDER BY s.id DESC LIMIT 1");
$q->execute([$id]);
$desc = $q->fetch(PDO::FETCH_ASSOC);

$titulo = 'Autorizar venta ' . $v['folio'];
$modulo = 'ventas';
$accion = 'ver';
require_once __DIR__ . '/../../includes/header.php';
$dato = fn($l, $x) => '<div><small class="muted" style="display:block;font-size:.72rem;text-transform:uppercase;font-weight:600;">' . $l . '</small>' . ($x !== null && $x !== '' ? h($x) : '<span class="muted">—</span>') . '</div>';
?>

<style>
.au-datos { display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:12px 18px; padding:18px 20px; }
.au-tabla { overflow-x:auto; }
.au-tabla tr.mal td { background:var(--f-rojo); }
.au-tot { display:flex; gap:22px; flex-wrap:wrap; padding:14px 20px; border-top:1px solid var(--linea); align-items:baseline; }
.au-acciones { display:grid; grid-template-columns:repeat(auto-fit, minmax(min(100%, 340px), 1fr)); gap:18px; }
.au-acciones .table-container { margin:0; }
.au-form { padding:18px 20px; display:grid; gap:12px; }
.gan-neg { color:#dc3545; font-weight:700; } .gan-pos { color:#28a745; font-weight:700; }
</style>

<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>
<div style="margin-bottom:18px;"><a href="<?= BASE_URL ?>/ventas" class="btn btn-secondary">Volver</a></div>

<div class="table-container" style="margin-bottom:20px;">
    <div class="table-header"><h2>Venta <?= h($v['folio']) ?></h2><?= pill('Por autorizar', 'var(--f-amarillo)', 'var(--t-amarillo)') ?></div>
    <div class="au-datos">
        <?= $dato('Vendedor', trim($v['vendedor'] . ' ' . $v['vendedor_ap'])) ?>
        <?= $dato('Enviada', fechaHora($v['enviada_at'])) ?>
        <?= $dato('Cliente', $v['cliente']) ?>
        <?= $dato('RFC / CURP', trim(($v['rfc'] ?? '') . ' ' . ($v['curp'] ?? ''))) ?>
        <?= $dato('Telefono', $v['telefono']) ?>
        <?= $dato('Destino', trim(implode(', ', array_filter([$v['destino_predio'], $v['destino_localidad'], $v['destino_municipio'], $v['destino_estado']])))) ?>
        <?= $dato('UPP destino', $v['destino_upp']) ?>
    </div>
    <?php if ($v['notas_vendedor']): ?><p style="margin:0 20px 16px;padding:10px 14px;background:var(--suave);border-radius:8px;"><strong>Nota del vendedor:</strong> <?= h($v['notas_vendedor']) ?></p><?php endif; ?>
    <?php if ($desc && $desc['estado'] === 'aprobada'): ?><p style="margin:0 20px 16px;" class="muted">Lleva el precio especial que autorizaste (#<?= $desc['id'] ?>): <?= dinero($desc['precio_aprobado']) ?>/kg.</p><?php endif; ?>
</div>

<form method="POST" id="formAut">
    <?= csrfField() ?><input type="hidden" name="id" value="<?= $id ?>">
    <div class="table-container" style="margin-bottom:20px;">
        <div class="table-header"><h2>Animales (<?= count($filas) ?>)</h2><small class="muted">Cada bovino se vende a su precio establecido</small></div>
        <div class="au-tabla">
        <table>
            <thead><tr><th>Arete</th><th>Corral</th><th>Peso</th><th>Precio/kg</th><th>Importe</th><th>Costo (invertido)</th><th>Ganancia</th></tr></thead>
            <tbody>
            <?php foreach ($filas as $f): ?>
                <tr class="fila <?= $f['problema'] ? 'mal' : '' ?>" data-peso="<?= $f['peso'] ?>" data-precio="<?= $f['precio'] ?>" data-costo="<?= round($f['costo'], 2) ?>">
                    <td><strong style="font-family:monospace;"><?= h($f['id_siniiga']) ?></strong><?php if ($f['problema']): ?><br><small style="color:var(--t-rojo);font-weight:600;"><?= h($f['problema']) ?></small><?php endif; ?></td>
                    <td><?= h($f['corral'] ?? '-') ?></td>
                    <td><?= number_format($f['peso'], 1) ?> kg<?php if ($f['peso_final'] !== null && abs($f['peso'] - $f['peso_actual']) > 0.05): ?><br><small class="muted">ultimo pesaje <?= number_format($f['peso_actual'], 1) ?></small><?php endif; ?></td>
                    <td><strong><?= dinero($f['precio']) ?></strong></td>
                    <td class="imp"><?= dinero($f['subtotal']) ?></td>
                    <td><?= dinero($f['costo']) ?></td>
                    <td class="gan"></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <div class="au-tot">
            <span><strong><?= number_format(array_sum(array_column($filas, 'peso')), 1) ?></strong> kg</span>
            <span>Subtotal <strong id="tSub"></strong></span>
            <?php if ($ivaPct > 0): ?><span>IVA <?= number_format($ivaPct, 0) ?>% <strong id="tIva"></strong></span><?php endif; ?>
            <span>Total <strong id="tTot" style="font-size:1.4rem;color:#0b4f86;"></strong></span>
            <span>Ganancia <strong id="tGan"></strong></span>
        </div>
    </div>

    <div class="au-acciones">
        <div class="table-container" style="border-left:5px solid #28a745;">
            <div class="table-header"><h2>Autorizar</h2></div>
            <div class="au-form">
                <div><label style="<?= ESTILO_LABEL ?>">No. de guia SENASICA / REEMO (opcional)</label><input type="text" name="guia_senasica" maxlength="50" style="<?= ESTILO_INPUT ?>"></div>
                <div><label style="<?= ESTILO_LABEL ?>">Nota para el vendedor (opcional)</label><input type="text" name="nota" maxlength="500" style="<?= ESTILO_INPUT ?>"></div>
                <button type="submit" name="accion" value="autorizar" class="btn btn-primary" <?= $problemas ? 'disabled title="Hay animales que ya no se pueden vender"' : '' ?>
                        onclick="return confirm('¿Autorizar la venta? Los animales salen del inventario y se genera la guia de transito.');">Autorizar y generar guia</button>
                <?php if ($problemas): ?><small style="color:var(--t-rojo);">Hay animales que ya no se pueden vender: rechaza la venta para que el vendedor los quite.</small><?php endif; ?>
            </div>
        </div>
        <div class="table-container" style="border-left:5px solid #dc3545;">
            <div class="table-header"><h2>No autorizar</h2></div>
            <div class="au-form">
                <div><label style="<?= ESTILO_LABEL ?>">Razon para el vendedor *</label>
                    <input type="text" name="nota_rechazo" id="notaRech" maxlength="500" placeholder="Ej: Faltan datos del cliente" style="<?= ESTILO_INPUT ?>"></div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                    <?php foreach (['Faltan datos del cliente', 'Un animal ya no se puede vender'] as $t): ?>
                        <button type="button" class="btn btn-secondary btn-sm nota-rapida"><?= $t ?></button>
                    <?php endforeach; ?>
                </div>
                <button type="submit" name="accion" value="rechazar" class="btn" style="background:#dc3545;color:#fff;" onclick="if(!document.getElementById('notaRech').value.trim()){alert('Escribe la razon');return false;}return true;">Regresar al vendedor</button>
                <small class="muted">Los animales regresan al carrito del vendedor con tu nota.</small>
            </div>
        </div>
    </div>
</form>

<script>
(function () {
    var IVA = <?= json_encode($ivaPct) ?>;
    var money = function (n) { return '$' + n.toLocaleString('es-MX', {minimumFractionDigits: 2, maximumFractionDigits: 2}); };
    function calc() {
        var sub = 0, gan = 0;
        document.querySelectorAll('tr.fila').forEach(function (tr) {
            var p = +tr.dataset.precio || 0, imp = p * (+tr.dataset.peso), g = imp - (+tr.dataset.costo);
            tr.querySelector('.imp').textContent = money(imp);
            var c = tr.querySelector('.gan'); c.textContent = money(g); c.className = 'gan ' + (g < 0 ? 'gan-neg' : 'gan-pos');
            sub += imp; gan += g;
        });
        document.getElementById('tSub').textContent = money(sub);
        var ti = document.getElementById('tIva'); if (ti) ti.textContent = money(sub * IVA / 100);
        document.getElementById('tTot').textContent = money(sub * (1 + IVA / 100));
        var tg = document.getElementById('tGan'); tg.textContent = money(gan); tg.className = gan < 0 ? 'gan-neg' : 'gan-pos';
    }
    document.querySelectorAll('.nota-rapida').forEach(function (b) { b.addEventListener('click', function () { document.getElementById('notaRech').value = b.textContent; }); });
    calc();
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
