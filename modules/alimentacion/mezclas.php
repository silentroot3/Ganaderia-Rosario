<?php
// ============================================
// ALIMENTACION - Preparar mezcla por toneladas
// Los ingredientes salen de bodega en kg segun la receta; las comidas se sirven
// de la mezcla y al cerrarla lo que sobro regresa a la bodega.
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/dietas_lib.php';
require_once __DIR__ . '/../../includes/alertas_lib.php';
require_once __DIR__ . '/../../includes/ui.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ' . BASE_URL . '/login');
    exit;
}
Permisos::protegerPagina('alimentacion', 'ver');
$db = Database::getInstance()->getConnection();
$puede = Permisos::puedeCrear('alimentacion');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$puede) throw new Exception('No tienes permiso para preparar mezclas');
        exigirCSRF();
        if (($_POST['accion'] ?? '') === 'preparar') {
            // Siempre lo exacto de todos los corrales de la dieta para esta comida
            $hx = in_array($_POST['horario'] ?? '', ['mañana', 'tarde'], true) ? $_POST['horario'] : horarioActual();
            $r = prepararMezclaComida($db, (int)$_POST['dieta_id'], date('Y-m-d'), $hx, $_SESSION['user_id']);
            foreach ($r['bajos'] as $b) {
                crearAlerta('stock_bajo', "Stock bajo de {$b['nombre']}: quedan " . number_format($b['queda'], 1) . " kg. Hay que pedir.", 'admin', null, null, $b['ingrediente_id']);
            }
            header('Location: ' . BASE_URL . '/alimentacion/repartir?horario=' . urlencode($hx) . '&dieta=' . (int)$_POST['dieta_id']
                . '&msg=' . urlencode("Mezcla #{$r['id']} preparada: " . number_format($r['kg'], 0) . " kg para {$r['corrales']} corral(es)"));
            exit;
        } elseif (($_POST['accion'] ?? '') === 'cerrar') {
            $kg = cerrarMezcla($db, (int)$_POST['mezcla_id'], $_SESSION['user_id']);
            $msg = $kg > 0 ? 'Mezcla cerrada: ' . number_format($kg, 1) . ' kg que sobraron regresaron al inventario' : 'Mezcla cerrada (se sirvio completa)';
        } else {
            throw new Exception('Accion no valida');
        }
        header('Location: ' . BASE_URL . '/alimentacion/mezclas?msg=' . urlencode($msg));
        exit;
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $error = $e->getMessage();
    }
}

$dietas = dietasActivas($db);
$horario = in_array($_GET['horario'] ?? '', ['mañana', 'tarde'], true) ? $_GET['horario'] : horarioActual();
$itin = itinerarioComida($db, date('Y-m-d'), $horario);
$abiertas = mezclasAbiertas($db);
$preparado = kgMezclaPorDieta($db);
$historial = $db->query("
    SELECT m.*, d.nombre AS dieta, u.nombre AS un FROM mezclas m JOIN dietas d ON d.id = m.dieta_id
    LEFT JOIN usuarios u ON u.id = m.usuario_id WHERE m.estado = 'cerrada' ORDER BY m.fecha_cierre DESC LIMIT 15
")->fetchAll(PDO::FETCH_ASSOC);
$recetasJs = [];
foreach ($dietas as $d) $recetasJs[$d['id']] = array_map(fn($r) => ['n' => $r['nombre'], 'p' => (float)$r['porcentaje'], 's' => (float)$r['stock']], $d['receta']);
$dietaSel = (int)($_POST['dieta_id'] ?? ($_GET['dieta'] ?? 0));

$titulo = 'Preparar mezcla';
$modulo = 'alimentacion';
$accion = 'ver';
require_once __DIR__ . '/../../includes/header.php';
?>

<?php if (!empty($_GET['msg'])): ?><div class="alert alert-success"><?= h($_GET['msg']) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

<div style="margin-bottom: 20px; display: flex; gap: 10px; flex-wrap: wrap;">
    <a href="<?= BASE_URL ?>/alimentacion" class="btn btn-secondary">Volver</a>
    <a href="<?= BASE_URL ?>/alimentacion/dietas" class="btn btn-secondary">Ver dietas</a>
    <a href="<?= BASE_URL ?>/alimentacion/repartir" class="btn btn-primary">Itinerario de hoy</a>
</div>

<div class="table-container" style="margin-bottom: 25px;">
    <div class="table-header">
        <div><h2>Preparar mezcla · comida de la <?= h($horario) ?></h2>
            <small class="muted">Se prepara una sola mezcla por dieta con lo exacto que les toca a todos sus corrales. Después se reparte desde el itinerario.</small></div>
        <div class="segmentado">
            <?php foreach (['mañana', 'tarde'] as $hx): ?><a href="?horario=<?= urlencode($hx) ?>" class="<?= $horario === $hx ? 'on' : '' ?>"><?= ucfirst($hx) ?></a><?php endforeach; ?>
        </div>
    </div>
    <?php if (!$itin): ?><p style="padding:20px;color:var(--tenue);">Ningún corral con animales tiene dieta asignada.</p><?php endif; ?>
    <?php foreach ($itin as $did => $g): $pend = array_filter($g['corrales'], fn($c) => !$c['servido'] && !$c['linea']); ?>
    <div class="mz-dieta">
        <div class="mz-cab">
            <div><strong><?= h($g['dieta']['nombre']) ?></strong> · <?= count($g['corrales']) ?> corral(es)
                <div class="muted" style="font-size:.85rem;"><?= $pend ? h(implode(', ', array_map(fn($c) => $c['nombre'] . ' ' . number_format($c['kg'], 0) . ' kg', $pend))) : 'Todos sus corrales ya tienen mezcla o ya comieron' ?></div></div>
            <?php if ($pend && $puede): ?>
            <form method="POST" onsubmit="return confirm('Preparar <?= number_format($g['por_preparar'], 0) ?> kg de <?= h($g['dieta']['nombre']) ?> para <?= count($pend) ?> corral(es)?');">
                <?= csrfField() ?><input type="hidden" name="accion" value="preparar"><input type="hidden" name="dieta_id" value="<?= $did ?>"><input type="hidden" name="horario" value="<?= h($horario) ?>">
                <button class="btn btn-primary">Preparar <?= number_format($g['por_preparar'], 0) ?> kg</button>
            </form>
            <?php elseif ($pend): ?><strong><?= number_format($g['por_preparar'], 0) ?> kg</strong>
            <?php else: ?><span class="chip chip-verde">Lista</span><?php endif; ?>
        </div>
        <?php if ($pend && $g['dieta']['receta']): ?>
        <table class="mz-receta">
            <thead><tr><th>Sale de bodega</th><th>%</th><th>Cantidad</th><th>En bodega</th></tr></thead>
            <tbody>
            <?php foreach (desgloseMezcla($g['dieta'], $g['por_preparar']) as $x): $falta = $x['kg'] > $x['stock']; ?>
                <tr<?= $falta ? ' style="color:#dc3545;font-weight:700;"' : '' ?>><td><?= h($x['nombre']) ?></td><td><?= (float)$x['porcentaje'] ?> %</td>
                    <td><?= number_format($x['kg'], 1) ?> kg</td><td><?= number_format($x['stock'], 0) ?> kg<?= $falta ? ' (no alcanza)' : '' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</div>
<style>
.mz-dieta { padding: 14px 20px; border-top: 1px solid var(--linea); }
.mz-cab { display: flex; justify-content: space-between; gap: 12px; align-items: center; flex-wrap: wrap; }
.mz-receta { margin-top: 10px; font-size: .88rem; }
.segmentado { display: inline-flex; background: var(--superficie); border: 1px solid var(--linea-fuerte); border-radius: 8px; padding: 3px; gap: 3px; }
.segmentado a { padding: 6px 14px; border-radius: 6px; font-size: .86rem; color: var(--texto-2); }
.segmentado a.on { background: var(--azul); color: #fff; }
</style>

<div class="table-container" style="margin-bottom: 25px;">
    <div class="table-header"><h2>Mezclas abiertas (<?= count($abiertas) ?>)</h2></div>
    <?php if ($abiertas): ?>
    <table>
        <thead><tr><th>#</th><th>Dieta</th><th>Preparada</th><th>Preparado</th><th>Servido</th><th>Queda</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($abiertas as $m): ?>
            <tr>
                <td><strong><?= $m['id'] ?></strong></td>
                <td><?= h($m['dieta']) ?></td>
                <td><?= fechaHora($m['fecha']) ?></td>
                <td><?= number_format($m['kg_preparados'], 0) ?> kg</td>
                <td><?= number_format($m['kg_servidos'], 1) ?> kg</td>
                <td><strong><?= number_format($m['kg_restantes'], 1) ?> kg</strong></td>
                <td>
                    <?php if ($puede): ?>
                    <form method="POST" style="display:inline;">
                        <?= csrfField() ?><input type="hidden" name="accion" value="cerrar"><input type="hidden" name="mezcla_id" value="<?= $m['id'] ?>">
                        <button class="btn btn-secondary btn-sm" type="submit" onclick="return confirm('¿Cerrar la mezcla #<?= $m['id'] ?>? Los <?= number_format($m['kg_restantes'], 1) ?> kg que quedan regresan al inventario.')">Cerrar y regresar sobrante</button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?>
        <p style="padding: 20px; color: var(--tenue);">No hay mezclas abiertas.</p>
    <?php endif; ?>
</div>

<?php if ($historial): ?>
<div class="table-container">
    <div class="table-header"><h2>Mezclas cerradas</h2></div>
    <table>
        <thead><tr><th>#</th><th>Dieta</th><th>Preparada</th><th>Preparado</th><th>Servido</th><th>Regreso a bodega</th><th>Cerrada</th></tr></thead>
        <tbody>
        <?php foreach ($historial as $m): ?>
            <tr><td><?= $m['id'] ?></td><td><?= h($m['dieta']) ?></td><td><?= fechaHora($m['fecha']) ?></td>
                <td><?= number_format($m['kg_preparados'], 0) ?> kg</td><td><?= number_format($m['kg_servidos'], 1) ?> kg</td>
                <td><?= number_format($m['kg_devueltos'], 1) ?> kg</td><td><?= fechaHora($m['fecha_cierre']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>



<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
