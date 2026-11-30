<?php
// ============================================
// ALIMENTACION - Itinerario del dia
// Por cada comida (mañana / tarde) y cada dieta:
//   1) "Preparar mezcla": una sola mezcla con lo exacto de TODOS los corrales de esa dieta
//      (ej. 5 corrales de Desarrollo = 5 raciones en una misma mezcla)
//   2) Se reparte y en cada corral solo se marca "Servido" (queda a tiempo o a destiempo).
// A un corral no se le da mas de lo calculado, asi no sobra comida.
// Un corral sin dieta no se puede alimentar: primero hay que asignarle una.
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/dietas_lib.php';
require_once __DIR__ . '/../../includes/ui.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ' . BASE_URL . '/login');
    exit;
}
Permisos::protegerPagina('alimentacion', 'ver');
$db = Database::getInstance()->getConnection();
$puede = Permisos::puedeCrear('alimentacion');
$hoy = date('Y-m-d');
$horario = in_array($_GET['horario'] ?? $_POST['horario'] ?? '', ['mañana', 'tarde'], true) ? ($_GET['horario'] ?? $_POST['horario']) : horarioActual();
$filtroDieta = (int)($_GET['dieta'] ?? $_POST['dieta_filtro'] ?? 0);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$puede) throw new Exception('No tienes permiso para servir comida');
        exigirCSRF();
        $acc = $_POST['accion'] ?? '';
        if ($acc === 'preparar') {
            $r = prepararMezclaComida($db, (int)$_POST['dieta_id'], $hoy, $horario, $_SESSION['user_id']);
            foreach ($r['bajos'] as $b) {
                crearAlerta('stock_bajo', "Stock bajo de {$b['nombre']}: quedan " . number_format($b['queda'], 0) . ' kg. Hay que pedir.', 'admin', null, null, $b['ingrediente_id']);
            }
            $msg = "Mezcla #{$r['id']} preparada: " . number_format($r['kg'], 0) . " kg para {$r['corrales']} corral(es). Repártela y marca cada corral.";
        } elseif ($acc === 'servir') {
            $aTiempo = servirLineaItinerario($db, (int)$_POST['linea_id'], $_SESSION['user_id']);
            $msg = 'Corral servido ' . ($aTiempo ? 'a tiempo' : 'a destiempo');
        } elseif ($acc === 'servir_todos') {
            $r = servirMezclaCompleta($db, (int)$_POST['mezcla_id'], $_SESSION['user_id']);
            $msg = "{$r['corrales']} corral(es) servidos" . ($r['a_tiempo'] < $r['corrales'] ? ' (' . ($r['corrales'] - $r['a_tiempo']) . ' a destiempo)' : ' a tiempo');
        } elseif ($acc === 'cerrar') {
            $kg = cerrarMezcla($db, (int)$_POST['mezcla_id'], $_SESSION['user_id']);
            $msg = $kg > 0 ? number_format($kg, 1) . ' kg que no se sirvieron regresaron a la bodega' : 'Mezcla cerrada';
        } else {
            throw new Exception('Accion no valida');
        }
        header('Location: ' . BASE_URL . '/alimentacion/repartir?horario=' . urlencode($horario) . ($filtroDieta ? '&dieta=' . $filtroDieta : '') . '&msg=' . urlencode($msg));
        exit;
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $error = $e->getMessage();
    }
}

$cfg = configComidas();
$it = itinerarioComida($db, $hoy, $horario);
$res = resumenItinerario($it);
$sinDieta = corralesSinDieta($db);
$dietasHoy = array_map(fn($g) => $g['dieta']['nombre'], $it);
$mostrar = $filtroDieta && isset($it[$filtroDieta]) ? [$filtroDieta => $it[$filtroDieta]] : $it;
$limite = date('H:i', strtotime("$hoy {$cfg['hora'][$horario]}") + $cfg['tolerancia'] * 60);

$titulo = 'Itinerario de comidas';
$modulo = 'alimentacion';
$accion = 'ver';
require_once __DIR__ . '/../../includes/header.php';
?>

<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

<div class="page-actions">
    <a href="<?= BASE_URL ?>/alimentacion" class="btn btn-secondary">&larr; Alimentación</a>
    <div class="segmentado">
        <?php foreach (['mañana', 'tarde'] as $hx): ?>
            <a href="?horario=<?= urlencode($hx) ?><?= $filtroDieta ? '&dieta=' . $filtroDieta : '' ?>" class="<?= $horario === $hx ? 'on' : '' ?>"><?= $hx === 'mañana' ? 'Mañana' : 'Tarde-noche' ?> · <?= h($cfg['hora'][$hx]) ?> · <?= $cfg['pct'][$hx] ?>%</a>
        <?php endforeach; ?>
    </div>
    <form method="GET" style="display:flex;gap:8px;align-items:center;">
        <input type="hidden" name="horario" value="<?= h($horario) ?>">
        <label for="fDieta" style="font-weight:600;">Dieta:</label>
        <select id="fDieta" name="dieta" onchange="this.form.submit()">
            <option value="0">Todas</option>
            <?php foreach ($dietasHoy as $did => $n): ?><option value="<?= $did ?>" <?= $filtroDieta === (int)$did ? 'selected' : '' ?>><?= h($n) ?></option><?php endforeach; ?>
        </select>
    </form>
</div>

<?php if ($sinDieta): ?>
<div class="alert alert-error alert-fija">
    <strong><?= count($sinDieta) ?> corral(es) con animales NO tienen dieta y no se pueden alimentar:</strong>
    <?= h(implode(', ', array_map(fn($c) => $c['nombre'] . ' (' . (int)$c['bovinos'] . ')', $sinDieta))) ?>.
    Sin dieta no se puede calcular cuánto les toca. <a href="<?= BASE_URL ?>/alimentacion/corrales"><strong>Asignar dieta</strong></a>
</div>
<?php endif; ?>

<div class="stats-grid">
    <div class="stat-card <?= $res['pendientes'] ? 'yellow' : 'green' ?>"><div class="stat-label">Corrales por servir</div><div class="stat-value"><?= $res['pendientes'] ?></div><div class="stat-desc"><?= $res['servidos'] ?> ya servidos · <?= number_format($res['kg'], 0) ?> kg faltan</div></div>
    <div class="stat-card"><div class="stat-label">Hora de la comida</div><div class="stat-value"><?= h($cfg['hora'][$horario]) ?></div><div class="stat-desc">a tiempo hasta las <?= h($limite) ?></div></div>
    <div class="stat-card <?= $res['tarde'] ? '' : 'green' ?>" <?= $res['tarde'] ? 'style="--acento:var(--rojo)"' : '' ?>><div class="stat-label">A destiempo</div><div class="stat-value"><?= $res['tarde'] ?></div><div class="stat-desc">corrales servidos tarde hoy</div></div>
</div>

<?php if (!$it): ?>
    <div class="vacio"><p>No hay corrales con animales y dieta asignada.</p><a class="btn btn-primary" href="<?= BASE_URL ?>/alimentacion/corrales">Asignar dietas</a></div>
<?php endif; ?>

<?php foreach ($mostrar as $did => $g):
    $abiertas = array_filter($g['mezclas'], fn($m) => $m['estado'] === 'abierta'); ?>
    <div class="table-container">
        <div class="table-header">
            <div>
                <h2>Dieta <?= h($g['dieta']['nombre']) ?></h2>
                <small class="muted"><?= count($g['corrales']) ?> corral(es) · <?= number_format($g['kg_total'], 0) ?> kg en la comida de la <?= h($horario) ?> · <?= $g['servidos'] ?> servidos</small>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <?php if ($g['por_preparar'] > 0 && $puede): ?>
                    <form method="POST" onsubmit="return confirm('Preparar <?= number_format($g['por_preparar'], 0) ?> kg de <?= h($g['dieta']['nombre']) ?>? Los ingredientes salen de la bodega.');">
                        <?= csrfField() ?><input type="hidden" name="horario" value="<?= h($horario) ?>"><input type="hidden" name="dieta_filtro" value="<?= $filtroDieta ?>">
                        <input type="hidden" name="accion" value="preparar"><input type="hidden" name="dieta_id" value="<?= $did ?>">
                        <button class="btn btn-primary btn-sm">1. Preparar mezcla: <?= number_format($g['por_preparar'], 0) ?> kg</button>
                    </form>
                <?php elseif ($g['por_preparar'] > 0): ?>
                    <span class="chip chip-amarillo">Falta preparar <?= number_format($g['por_preparar'], 0) ?> kg</span>
                <?php endif; ?>
                <?php foreach ($abiertas as $m): if ($puede): ?>
                    <form method="POST">
                        <?= csrfField() ?><input type="hidden" name="horario" value="<?= h($horario) ?>"><input type="hidden" name="dieta_filtro" value="<?= $filtroDieta ?>">
                        <input type="hidden" name="accion" value="servir_todos"><input type="hidden" name="mezcla_id" value="<?= $m['id'] ?>">
                        <button class="btn btn-secondary btn-sm">Marcar todos servidos (mezcla #<?= $m['id'] ?>)</button>
                    </form>
                <?php endif; endforeach; ?>
                <?php if (!$g['pendientes']): ?><span class="chip chip-verde">Comida completa</span><?php endif; ?>
            </div>
        </div>
        <?php if ($g['dieta']['receta'] && $g['por_preparar'] > 0): ?>
            <div class="receta muted">Para preparar: <?= h(implode(' · ', array_map(fn($p) => $p['nombre'] . ' ' . number_format($p['kg'], 1) . ' kg', desgloseMezcla($g['dieta'], $g['por_preparar'])))) ?></div>
        <?php endif; ?>
        <div style="overflow-x:auto;">
        <table>
            <thead><tr><th>Corral</th><th>Animales</th><th>Peso total</th><th>Le toca</th><th>Mezcla</th><th>Estado</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($g['corrales'] as $c): $l = $c['linea']; ?>
                <tr class="<?= $c['servido'] ? 'fila-hecha' : '' ?>">
                    <td><strong><?= h($c['nombre']) ?></strong><?= $c['es_hospital'] ? ' <span class="chip chip-rojo">Cuarentena</span>' : '' ?></td>
                    <td><?= (int)$c['bovinos'] ?></td>
                    <td><?= number_format($c['peso_total'], 0) ?> kg</td>
                    <td><strong><?= number_format($c['kg'], 0) ?> kg</strong></td>
                    <td><?= $l ? '#' . (int)$l['mezcla_id'] : '<span class="muted">sin preparar</span>' ?></td>
                    <td>
                        <?php if ($c['servido']): ?>
                            <?= $c['a_tiempo'] === false ? '<span class="chip chip-rojo">Servido a destiempo</span>' : '<span class="chip chip-verde">Servido a tiempo</span>' ?>
                            <?php if ($c['hora_servido']): ?><small class="muted"><?= h(substr($c['hora_servido'], -8, 5)) ?></small><?php endif; ?>
                        <?php elseif ($l): ?><span class="chip chip-azul">Listo para servir</span>
                        <?php else: ?><span class="chip chip-gris">Pendiente</span><?php endif; ?>
                    </td>
                    <td>
                        <?php if ($puede && $l && !$c['servido'] && $l['mezcla_estado'] === 'abierta'): ?>
                        <form method="POST">
                            <?= csrfField() ?><input type="hidden" name="horario" value="<?= h($horario) ?>"><input type="hidden" name="dieta_filtro" value="<?= $filtroDieta ?>">
                            <input type="hidden" name="accion" value="servir"><input type="hidden" name="linea_id" value="<?= $l['id'] ?>">
                            <button class="btn btn-primary btn-sm">2. Servido</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php foreach ($abiertas as $m):
            $st = $db->prepare("SELECT COUNT(*) FROM mezcla_corrales WHERE mezcla_id = ? AND servido = 0"); $st->execute([$m['id']]);
            $faltan = (int)$st->fetchColumn();
            if ($faltan && $puede): ?>
            <div class="pie-mezcla">
                <small class="muted">Mezcla #<?= $m['id'] ?>: quedan <?= number_format($m['kg_restantes'], 0) ?> kg para <?= $faltan ?> corral(es). Si un corral ya no se puede servir (se vació o se movieron los animales), cierra la mezcla y lo que no se sirvió regresa a la bodega.</small>
                <form method="POST" onsubmit="return confirm('¿Cerrar la mezcla #<?= $m['id'] ?>? Lo que no se sirvió regresa a la bodega.');">
                    <?= csrfField() ?><input type="hidden" name="horario" value="<?= h($horario) ?>"><input type="hidden" name="accion" value="cerrar"><input type="hidden" name="mezcla_id" value="<?= $m['id'] ?>">
                    <button class="btn btn-secondary btn-sm">Cerrar mezcla</button>
                </form>
            </div>
        <?php endif; endforeach; ?>
    </div>
<?php endforeach; ?>

<p class="nota-pie">Cada corral recibe exactamente lo calculado (<?= $cfg['pct']['mañana'] ?>% en la mañana y <?= $cfg['pct']['tarde'] ?>% en la tarde de su ración diaria),
    así no sobra comida. Se marca <strong>a tiempo</strong> si se sirve antes de las <?= h($limite) ?>.</p>

<style>
.segmentado { display: inline-flex; background: var(--superficie); border: 1px solid var(--linea-fuerte); border-radius: 8px; padding: 3px; gap: 3px; flex-wrap: wrap; }
.segmentado a { padding: 6px 14px; border-radius: 6px; font-size: .86rem; font-weight: 500; color: var(--texto-2); }
.segmentado a:hover { text-decoration: none; background: var(--fondo); }
.segmentado a.on { background: var(--azul); color: #fff; }
.fila-hecha td { color: var(--tenue); }
.receta { padding: 8px 20px; font-size: .85rem; border-bottom: 1px solid var(--linea); }
.pie-mezcla { display: flex; gap: 12px; align-items: center; justify-content: space-between; flex-wrap: wrap; padding: 12px 20px; border-top: 1px solid var(--linea); }
.chip-amarillo { background: var(--f-amarillo); color: var(--t-amarillo); }
</style>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
