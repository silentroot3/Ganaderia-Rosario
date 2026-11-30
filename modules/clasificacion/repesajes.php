<?php
// ============================================
// CLASIFICACION - Lista de repesajes
// Cada vez que se vuelve a pesar un corral queda aqui: peso anterior y nuevo,
// cuanto gano, si cambio de categoria y si se movio de corral.
// Asi el clasificador ve todos los movimientos que salieron de cada pesaje.
// ============================================

$titulo = 'Repesajes';
$modulo = 'clasificacion';
$accion = 'ver';

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/ui.php';

$db = Database::getInstance()->getConnection();

$valFecha = fn($v, $def) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $v ?? '') ? $v : $def;
$desde = $valFecha($_GET['desde'] ?? '', date('Y-m-d', strtotime('-30 days')));
$hasta = $valFecha($_GET['hasta'] ?? '', date('Y-m-d'));
if ($desde > $hasta) [$desde, $hasta] = [$hasta, $desde];
$corral_id = (int)($_GET['corral'] ?? 0);
$soloCambios = !empty($_GET['cambios']);
$arete = trim($_GET['arete'] ?? '');

$where = ["p.observaciones = 'Repesaje en corral'", 'p.fecha BETWEEN ? AND ?'];
$params = [$desde, $hasta];
if ($corral_id) { $where[] = '(p.corral_id = ? OR p.corral_destino_id = ?)'; $params[] = $corral_id; $params[] = $corral_id; }
if ($soloCambios) $where[] = '(p.corral_destino_id IS NOT NULL OR p.categoria_nueva IS NOT NULL)';
if ($arete !== '') { $where[] = 'b.id_siniiga LIKE ?'; $params[] = '%' . $arete . '%'; }

$stmt = $db->prepare("
    SELECT p.id, p.fecha, p.hora, p.peso, p.peso_anterior, p.gdp, p.categoria_anterior, p.categoria_nueva,
           b.id AS bovino_id, b.id_siniiga, b.sexo,
           co.nombre AS corral_pesado, cd.nombre AS corral_destino, u.nombre AS usuario
    FROM pesajes p
    JOIN bovinos b ON b.id = p.bovino_id
    LEFT JOIN corrales co ON co.id = p.corral_id
    LEFT JOIN corrales cd ON cd.id = p.corral_destino_id
    LEFT JOIN usuarios u ON u.id = p.usuario_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY p.fecha DESC, co.nombre, p.hora DESC, b.id_siniiga
    LIMIT 1000
");
$stmt->execute($params);
$filas = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Se agrupan por jornada: mismo dia y mismo corral pesado
$jornadas = [];
foreach ($filas as $f) {
    $k = $f['fecha'] . '|' . ($f['corral_pesado'] ?? '-');
    $jornadas[$k] ??= ['fecha' => $f['fecha'], 'corral' => $f['corral_pesado'] ?? 'Corral no registrado', 'filas' => [], 'movidos' => 0, 'recat' => 0, 'gan' => 0, 'nGan' => 0];
    $j = &$jornadas[$k];
    $j['filas'][] = $f;
    if ($f['corral_destino']) $j['movidos']++;
    if ($f['categoria_nueva']) $j['recat']++;
    if ($f['peso_anterior'] !== null) { $j['gan'] += $f['peso'] - $f['peso_anterior']; $j['nGan']++; }
    unset($j);
}
$totMovidos = array_sum(array_column($jornadas, 'movidos'));
$totRecat = array_sum(array_column($jornadas, 'recat'));

$corrales = $db->query("SELECT id, nombre FROM corrales WHERE es_hospital = 0 AND es_recepcion = 0 ORDER BY nombre")->fetchAll(PDO::FETCH_ASSOC);
$kg = fn($n, $d = 1) => number_format((float)$n, $d) . ' kg';
?>

<?php if (!empty($_GET['msg'])): ?><div class="alert alert-success" style="margin-bottom:20px;"><?= h($_GET['msg']) ?></div><?php endif; ?>

<div style="margin-bottom:20px;display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
    <a href="<?= BASE_URL ?>/clasificacion" class="btn btn-secondary">Volver</a>
    <a href="<?= BASE_URL ?>/clasificacion/pesar<?= $corral_id ? '?corral=' . $corral_id : '' ?>" class="btn btn-primary">Volver a pesar un corral</a>
</div>

<form method="GET" class="table-container" style="padding:15px 20px;margin-bottom:20px;display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;">
    <div><label class="rp-lbl">Desde</label><input type="date" name="desde" value="<?= h($desde) ?>" style="<?= ESTILO_INPUT ?>"></div>
    <div><label class="rp-lbl">Hasta</label><input type="date" name="hasta" value="<?= h($hasta) ?>" style="<?= ESTILO_INPUT ?>"></div>
    <div><label class="rp-lbl">Corral</label>
        <select name="corral" style="<?= ESTILO_INPUT ?> min-width:160px;">
            <option value="">Todos</option>
            <?php foreach ($corrales as $c): ?><option value="<?= $c['id'] ?>" <?= $corral_id === (int)$c['id'] ? 'selected' : '' ?>><?= h($c['nombre']) ?></option><?php endforeach; ?>
        </select></div>
    <div><label class="rp-lbl">Arete</label><input type="text" name="arete" value="<?= h($arete) ?>" placeholder="Buscar arete" style="<?= ESTILO_INPUT ?>"></div>
    <label style="display:flex;gap:6px;align-items:center;padding-bottom:10px;"><input type="checkbox" name="cambios" value="1" <?= $soloCambios ? 'checked' : '' ?>> Solo los que se movieron o cambiaron de categoría</label>
    <button class="btn btn-primary">Filtrar</button>
</form>

<div class="stats-grid" style="margin-bottom:20px;">
    <div class="stat-card"><div class="stat-label">Animales repesados</div><div class="stat-value"><?= count($filas) ?></div><div class="stat-desc"><?= count($jornadas) ?> jornada(s) de pesaje</div></div>
    <div class="stat-card" style="border-left-color:#e67e22;"><div class="stat-label">Cambiados de corral</div><div class="stat-value"><?= $totMovidos ?></div></div>
    <div class="stat-card" style="border-left-color:#0b4f86;"><div class="stat-label">Con categoría nueva</div><div class="stat-value"><?= $totRecat ?></div></div>
</div>

<?php if (!$jornadas): ?>
    <div class="table-container"><p style="padding:30px;color:var(--tenue);text-align:center;">No hay repesajes con estos filtros.</p></div>
<?php endif; ?>

<?php foreach ($jornadas as $j): ?>
<div class="table-container" style="margin-bottom:20px;">
    <div class="table-header">
        <h2><?= fechaCorta($j['fecha']) ?> &middot; <?= h($j['corral']) ?> &middot; <?= count($j['filas']) ?> pesados</h2>
        <small style="color:var(--tenue);">
            <?= $j['nGan'] ? 'Ganancia promedio ' . $kg($j['gan'] / $j['nGan']) : '' ?>
            <?= $j['movidos'] ? ' · <strong style="color:#e67e22;">' . $j['movidos'] . ' cambiados de corral</strong>' : '' ?>
            <?= $j['recat'] ? ' · <strong style="color:#0b4f86;">' . $j['recat'] . ' con categoría nueva</strong>' : '' ?>
        </small>
    </div>
    <div style="overflow-x:auto;">
    <table>
        <thead><tr><th>Arete</th><th>Peso anterior</th><th>Peso nuevo</th><th>Cambio</th><th>Ganancia diaria</th><th>Categoría</th><th>Corral</th><th>Quién</th></tr></thead>
        <tbody>
        <?php foreach ($j['filas'] as $f): $dif = $f['peso_anterior'] !== null ? $f['peso'] - $f['peso_anterior'] : null; ?>
            <tr<?= $f['corral_destino'] || $f['categoria_nueva'] ? ' class="rp-cambio"' : '' ?>>
                <td><a href="<?= BASE_URL ?>/trazabilidad/ver?arete=<?= urlencode($f['id_siniiga']) ?>"><strong><?= h($f['id_siniiga']) ?></strong></a>
                    <br><small style="color:var(--tenue);"><?= $f['sexo'] === 'M' ? 'Macho' : 'Hembra' ?><?= $f['hora'] ? ' · ' . substr($f['hora'], 0, 5) : '' ?></small></td>
                <td><?= $f['peso_anterior'] !== null ? $kg($f['peso_anterior']) : '-' ?></td>
                <td><strong><?= $kg($f['peso']) ?></strong></td>
                <td style="color:<?= $dif === null ? 'inherit' : ($dif >= 0 ? '#28a745' : '#dc3545') ?>;font-weight:600;"><?= $dif === null ? '-' : ($dif >= 0 ? '+' : '') . $kg($dif) ?></td>
                <td><?= $f['gdp'] !== null ? $kg($f['gdp'], 2) : '-' ?></td>
                <td><?php if ($f['categoria_nueva']): ?><span style="color:var(--tenue);"><?= h($f['categoria_anterior']) ?></span> → <strong style="color:#0b4f86;"><?= h($f['categoria_nueva']) ?></strong>
                    <?php else: ?><?= h($f['categoria_anterior'] ?? '-') ?><?php endif; ?></td>
                <td><?php if ($f['corral_destino']): ?><span style="color:var(--tenue);"><?= h($f['corral_pesado'] ?? '-') ?></span> → <strong style="color:#e67e22;"><?= h($f['corral_destino']) ?></strong>
                    <?php else: ?>Se quedó en <?= h($f['corral_pesado'] ?? '-') ?><?php endif; ?></td>
                <td><?= h($f['usuario'] ?? '-') ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endforeach; ?>

<style>
.rp-lbl { display:block; font-size:0.8rem; font-weight:600; margin-bottom:4px; }
tr.rp-cambio td { background:var(--f-amarillo); }
</style>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
