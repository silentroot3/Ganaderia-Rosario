<?php
// ============================================
// VENTAS - Catalogo: corrales de venta con su precio por kg
// El vendedor aparta bovinos en SU carrito: puede marcar bovinos de varios corrales a la vez
// o apartar un corral completo. Los apartados por otro vendedor no aparecen ni se pueden marcar.
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/ventas_lib.php';
require_once __DIR__ . '/../../includes/ui.php';

Permisos::protegerPagina('ventas', 'ver');
$db = Database::getInstance()->getConnection();
$uid = (int)$_SESSION['user_id'];
$puedeVender = Permisos::puedeCrear('ventas');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$puedeVender) throw new Exception('Sin permiso para vender');
        exigirCSRF();
        $ids = array_map('intval', array_keys($_POST['sel'] ?? []));
        if (($_POST['accion'] ?? '') === 'quitar') {
            $n = quitarDelCarrito($db, $uid, [(int)($_POST['bovino_id'] ?? 0)]);
            $msg = $n ? 'Se quito del carrito' : 'No estaba en tu carrito';
        } else {
            // Corral completo: todos los que estan libres en ese corral
            if (($_POST['accion'] ?? '') === 'corral') {
                $cat = catalogoVenta($db, $uid);
                $c = $cat[(int)($_POST['corral_id'] ?? 0)] ?? null;
                if (!$c) throw new Exception('Corral no valido');
                $ids = array_map(fn($a) => (int)$a['id'], array_filter($c['animales'], fn($a) => !$a['mio']));
                if (!$ids) throw new Exception("No quedan bovinos libres en {$c['nombre']}");
            }
            if (!$ids) throw new Exception('Marca los bovinos que quieres apartar');
            $r = agregarAlCarrito($db, $uid, $ids);
            $msg = $r['agregados'] . ' bovino(s) agregados a tu carrito.';
            if ($r['ocupados']) $msg .= ' ' . count($r['ocupados']) . ' ya los habia apartado otro vendedor: ' . implode(', ', $r['ocupados']) . '.';
            if ($r['no_vendibles']) $msg .= ' No se pudieron apartar: ' . implode('; ', array_map(fn($a, $m) => "$a ($m)", array_keys($r['no_vendibles']), $r['no_vendibles'])) . '.';
        }
        header('Location: ' . BASE_URL . '/ventas/catalogo?msg=' . urlencode($msg));
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$catalogo = catalogoVenta($db, $uid);
$enviada = carritoEnviado($db, $uid);
$enCarrito = (int)$db->query("SELECT COUNT(*) FROM carrito_venta WHERE usuario_id = $uid AND venta_id IS NULL")->fetchColumn();
$libres = array_sum(array_column($catalogo, 'libres'));

$titulo = 'Corrales en venta';
$modulo = 'ventas';
$accion = 'ver';
require_once __DIR__ . '/../../includes/header.php';
?>

<style>
.cat-barra { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:18px; }
.cat-carrito { margin-left:auto; }
.cat-grid { display:grid; gap:20px; }
.cat-corral { margin:0; }
.cat-precio { display:flex; align-items:baseline; gap:6px; flex-wrap:wrap; }
.cat-precio strong { font-size:1.9rem; color:#0b4f86; }
.cat-precio span { color:var(--tenue); }
.cat-tabla { overflow-x:auto; }
.cat-tabla tr.mio td { background:var(--f-verde); }
.chip-mio { background:#2e7d32; color:#fff; border-radius:10px; padding:1px 8px; font-size:.75rem; font-weight:600; }
.cat-barra-fija { position:sticky; bottom:0; display:flex; gap:14px; justify-content:flex-end; align-items:center; flex-wrap:wrap; padding:14px 0; margin-top:10px;
                  background:linear-gradient(transparent, var(--fondo) 30%); }
</style>

<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

<div class="cat-barra">
    <a href="<?= BASE_URL ?>/ventas" class="btn btn-secondary">Volver</a>
    <span class="muted"><?= $libres ?> bovino(s) disponibles en <?= count($catalogo) ?> corral(es) de venta</span>
    <a href="<?= BASE_URL ?>/ventas/carrito" class="btn btn-primary cat-carrito">Mi carrito (<?= $enCarrito ?>)</a>
</div>

<?php if ($enviada): ?>
<div class="alert alert-info" style="margin-bottom:18px;">
    Tu venta <strong><?= h($enviada['folio']) ?></strong> esta esperando la autorizacion del administrador. Cuando conteste podras apartar mas bovinos.
</div>
<?php endif; ?>

<div class="alert alert-info alert-fija" style="margin-bottom:18px;">
    Marca los bovinos que se lleva el cliente y agregalos a tu carrito. Mientras esten en tu carrito <strong>ningun otro vendedor los ve</strong>.
    Se liberan solos si no mandas la venta en <?= horasCarrito() ?> horas.
</div>

<?php if (!$catalogo): ?>
    <div class="table-container"><p style="padding:40px;text-align:center;color:var(--tenue);">No hay corrales de venta. El administrador los crea en Corrales.</p></div>
<?php endif; ?>

<form method="POST" id="formCatalogo"><?= csrfField() ?></form>
<div class="cat-grid">
<?php foreach ($catalogo as $c):
    // Rango de precio del corral: cada animal lleva su precio (lo invertido en el + la ganancia)
    $pr = array_column($c['animales'], 'precio');
    $desde = $pr ? min($pr) : $c['precio'];
    $hasta = $pr ? max($pr) : $c['precio']; ?>
    <div class="table-container cat-corral" data-precio="<?= $c['precio'] ?>">
        <div class="table-header">
            <div>
                <h2><?= h($c['nombre']) ?></h2>
                <div class="cat-precio">
                    <?php if ($hasta - $desde > 0.001): ?>
                        <span>de</span><strong><?= dinero($desde) ?></strong><span>a</span><strong><?= dinero($hasta) ?></strong><span>por kilo</span>
                    <?php else: ?>
                        <strong><?= dinero($desde) ?></strong><span>por kilo</span>
                    <?php endif; ?>
                </div>
            </div>
            <div style="text-align:right;">
                <span class="muted"><?= $c['libres'] ?> disponible(s)<?= $c['mios'] ? ' · ' . $c['mios'] . ' en tu carrito' : '' ?></span>
                <?php if ($c['otros']): ?><br><small style="color:var(--t-amarillo);font-weight:600;"><?= $c['otros'] ?> apartado(s) por otro vendedor</small><?php endif; ?>
                <?php if ($puedeVender && !$enviada && $c['libres']): ?>
                <br><button type="submit" form="formCatalogo" name="accion" value="corral" class="btn btn-secondary btn-sm" style="margin-top:6px;"
                        onclick="this.form.corral_id.value='<?= (int)$c['id'] ?>'; return confirm('¿Apartar los <?= $c['libres'] ?> bovinos libres de <?= h($c['nombre']) ?>?');">Apartar corral completo (<?= $c['libres'] ?>)</button>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($c['animales']): ?>
        <div class="cat-tabla">
        <table>
            <thead><tr><?php if ($puedeVender): ?><th><input type="checkbox" class="sel-todo" aria-label="Marcar todos"></th><?php endif; ?><th>Arete</th><th>Sexo</th><th>Categoria</th><th>Raza</th><th>Peso</th><th>Precio/kg</th><th>Importe aprox.</th></tr></thead>
            <tbody>
            <?php foreach ($c['animales'] as $a): ?>
                <tr class="<?= $a['mio'] ? 'mio' : '' ?>">
                    <?php if ($puedeVender): ?>
                    <td><?php if ($a['mio']): ?><span class="chip-mio">En tu carrito</span>
                        <?php elseif (!$enviada): ?><input type="checkbox" class="sel" form="formCatalogo" name="sel[<?= $a['id'] ?>]" value="1" data-imp="<?= round($a['peso'] * $a['precio'], 2) ?>" aria-label="Apartar <?= h($a['id_siniiga']) ?>"><?php endif; ?></td>
                    <?php endif; ?>
                    <td><strong style="font-family:monospace;"><?= h($a['id_siniiga']) ?></strong></td>
                    <td><?= $a['sexo'] === 'M' ? 'Macho' : 'Hembra' ?></td>
                    <td><?= h($a['categoria']) ?></td>
                    <td><?= h($a['raza'] ?? '-') ?></td>
                    <td><?= number_format($a['peso'], 1) ?> kg</td>
                    <td><?= dinero($a['precio']) ?></td>
                    <td><?= dinero($a['peso'] * $a['precio']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php else: ?>
            <p style="padding:25px 20px;color:var(--tenue);">Sin bovinos disponibles en este corral.</p>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
</div>
<?php if ($puedeVender && !$enviada && $libres): ?>
<input type="hidden" name="corral_id" value="" form="formCatalogo">
<div class="cat-barra-fija">
    <span id="selResumen" class="muted">Marca bovinos de uno o varios corrales</span>
    <button type="submit" form="formCatalogo" name="accion" value="agregar" class="btn btn-primary" id="btnApartar">Apartar marcados</button>
</div>
<?php endif; ?>

<script>
(function () {
    var form = document.getElementById('formCatalogo'), res = document.getElementById('selResumen');
    function contar() {
        var marc = document.querySelectorAll('.sel:checked'), imp = 0, corrales = {};
        marc.forEach(function (c) { imp += +c.dataset.imp || 0; corrales[c.closest('.cat-corral').querySelector('h2').textContent] = 1; });
        if (res) res.textContent = marc.length ? marc.length + ' bovino(s) de ' + Object.keys(corrales).length + ' corral(es) · aprox. $'
            + imp.toLocaleString('es-MX', {minimumFractionDigits: 2, maximumFractionDigits: 2}) : 'Marca bovinos de uno o varios corrales';
    }
    document.querySelectorAll('.cat-corral').forEach(function (f) {
        var todo = f.querySelector('.sel-todo');
        if (todo) todo.addEventListener('change', function () { f.querySelectorAll('.sel').forEach(function (c) { c.checked = todo.checked; }); contar(); });
    });
    document.addEventListener('change', function (e) { if (e.target.classList.contains('sel')) contar(); });
    if (form) form.addEventListener('submit', function (e) {
        var btn = e.submitter;
        if (btn && btn.value === 'agregar' && !document.querySelectorAll('.sel:checked').length) { e.preventDefault(); res.textContent = 'Marca al menos un bovino'; }
    });
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
