<?php
// ============================================
// CLASIFICACION - Reacomodar corrales
// Muestra a donde tiene que ir cada bovino para quedar en su corral (por sexo, peso y castrado),
// separa la cuarentena por sexo y manda a VENTA RAPIDA los que llevan un mes sin ganar peso.
// El clasificador revisa la lista y confirma; nada se mueve sin confirmar.
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/asignacion_corrales.php';
require_once __DIR__ . '/../../includes/ui.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ' . BASE_URL . '/login');
    exit;
}
Permisos::protegerPagina('clasificacion', 'ver');
$db = Database::getInstance()->getConnection();
$puede = Permisos::puedeEditar('clasificacion');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$puede) throw new Exception('No tienes permiso para mover bovinos');
        exigirCSRF();
        $sel = array_flip(array_map('intval', $_POST['ids'] ?? []));
        if (!$sel) throw new Exception('Marca al menos un bovino');
        $db->beginTransaction();
        $plan = planReacomodo($db);   // se recalcula al momento, por si algo cambio
        $plan['mover'] = array_values(array_filter($plan['mover'], fn($m) => isset($sel[(int)$m['id']])));
        $n = aplicarReacomodo($db, $plan, $_SESSION['user_id']);
        $db->commit();
        registrarLog($_SESSION['user_id'], 'reacomodo_corrales', "$n bovinos reacomodados");
        header('Location: ' . BASE_URL . '/clasificacion/reacomodar?msg=' . urlencode("$n bovino(s) movidos a su corral"));
        exit;
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $error = $e->getMessage();
    }
}

$plan = planReacomodo($db);
$grupos = ['venta' => [], 'cuarentena' => [], 'peso' => []];
foreach ($plan['mover'] as $m) {
    $grupos[$m['venta_rapida'] ? 'venta' : ($m['cuarentena'] ? 'cuarentena' : 'peso')][] = $m;
}
$titulos = [
    'venta' => ['A venta rápida: llevan ' . diasParaVentaRapida() . ' días o más sin ganar peso', '#dc3545'],
    'cuarentena' => ['Cuarentena: cada uno en la de su sexo', '#6f42c1'],
    'peso' => ['A su corral por sexo y peso', '#0b4f86'],
];

$titulo = 'Reacomodar corrales';
$modulo = 'clasificacion';
$accion = 'ver';
require_once __DIR__ . '/../../includes/header.php';
?>

<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>
<?php if (!empty($_GET['msg'])): ?><div class="alert alert-success" style="margin-bottom:20px;"><?= h($_GET['msg']) ?></div><?php endif; ?>

<div style="margin-bottom:20px;display:flex;gap:10px;flex-wrap:wrap;">
    <a href="<?= BASE_URL ?>/clasificacion" class="btn btn-secondary">Volver</a>
    <a href="<?= BASE_URL ?>/clasificacion/repesajes" class="btn btn-secondary">Repesajes y movimientos</a>
</div>

<?php if (!$plan['mover'] && !$plan['sin_lugar']): ?>
    <div class="table-container"><p style="padding:30px;text-align:center;color:#28a745;font-weight:600;">Todos los bovinos están en el corral que les corresponde.</p></div>
<?php else: ?>
<form method="POST">
    <?= csrfField() ?>
    <?php foreach ($grupos as $k => $filas): if (!$filas) continue; [$tit, $color] = $titulos[$k]; ?>
    <div class="table-container" style="margin-bottom:20px;border-top:4px solid <?= $color ?>;">
        <div class="table-header"><h2 style="color:<?= $color ?>;"><?= h($tit) ?> (<?= count($filas) ?>)</h2></div>
        <div style="overflow-x:auto;">
        <table>
            <thead><tr>
                <th><?php if ($puede): ?><input type="checkbox" checked onclick="this.closest('table').querySelectorAll('.chk-mov').forEach(c => c.checked = this.checked)"><?php endif; ?></th>
                <th>Arete</th><th>Peso actual</th><th>Está en</th><th>Pasa a</th><th>Por qué</th>
            </tr></thead>
            <tbody>
            <?php foreach ($filas as $m): ?>
                <tr>
                    <td><?php if ($puede): ?><input type="checkbox" class="chk-mov" name="ids[]" value="<?= $m['id'] ?>" checked><?php endif; ?></td>
                    <td><a href="<?= BASE_URL ?>/trazabilidad/ver?arete=<?= urlencode($m['id_siniiga']) ?>"><strong><?= h($m['id_siniiga']) ?></strong></a>
                        <br><small style="color:var(--tenue);"><?= $m['sexo'] === 'M' ? 'Macho' : 'Hembra' ?> · <?= h($m['categoria']) ?></small></td>
                    <td><?= number_format((float)$m['peso_actual'], 1) ?> kg</td>
                    <td><?= h($m['corral_nombre']) ?></td>
                    <td><strong style="color:<?= $color ?>;"><?= h($m['destino_nombre']) ?></strong></td>
                    <td style="font-size:0.85rem;"><?= h($m['motivo']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
    <?php endforeach; ?>

    <?php if ($plan['sin_lugar']): ?>
    <div class="table-container" style="margin-bottom:20px;border-top:4px solid #e67e22;">
        <div class="table-header"><h2 style="color:#e67e22;">No se pueden mover (<?= count($plan['sin_lugar']) ?>)</h2>
            <small style="color:var(--tenue);">Haz espacio o crea un corral para ellos en Corrales.</small></div>
        <div style="overflow-x:auto;"><table>
            <thead><tr><th>Arete</th><th>Peso actual</th><th>Está en</th><th>Motivo</th></tr></thead>
            <tbody><?php foreach ($plan['sin_lugar'] as $m): ?>
                <tr><td><strong><?= h($m['id_siniiga']) ?></strong></td><td><?= number_format((float)$m['peso_actual'], 1) ?> kg</td><td><?= h($m['corral_nombre']) ?></td><td><?= h($m['motivo']) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </div>
    <?php endif; ?>

    <?php if ($puede && $plan['mover']): ?>
    <div style="display:flex;justify-content:flex-end;margin-bottom:30px;">
        <button type="submit" class="btn btn-primary" style="padding:12px 30px;">Mover los marcados</button>
    </div>
    <?php endif; ?>
</form>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
