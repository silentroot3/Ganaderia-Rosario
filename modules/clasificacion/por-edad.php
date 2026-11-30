<?php
// ============================================
// CLASIFICACION - Categoria que ya no corresponde a la edad
// La edad sube sola con los dias en el rancho; cuando un animal pasa de etapa
// (ej. Becerro que cumple 12 meses -> Torete) aparece aqui para que el
// clasificador le ponga la categoria que le toca. Nada se cambia solo.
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

/** Bovinos activos cuya categoria no corresponde a su edad de hoy, con la que les toca */
function bovinosFueraDeEdad($db) {
    $cats = "'" . implode("','", array_keys(RANGOS_EDAD_CATEGORIA)) . "'";
    $rows = $db->query("
        SELECT b.id, b.id_siniiga, b.sexo, b.categoria, b.castrado, b.edad_meses, b.fecha_edad, b.peso_entrada,
               " . sqlPesoActual('b') . " AS peso_actual, co.nombre AS corral_nombre
        FROM bovinos b LEFT JOIN corrales co ON co.id = b.corral_id
        WHERE b.estado NOT IN ('vendido', 'muerto', 'devuelto') AND b.categoria IN ($cats) AND b.edad_meses > 0
        ORDER BY co.nombre, b.id_siniiga
    ")->fetchAll(PDO::FETCH_ASSOC);
    $fuera = [];
    foreach ($rows as $r) {
        $r['meses_hoy'] = edadMesesHoy($r['edad_meses'], $r['fecha_edad']);
        if (categoriaValidaPorEdad($r['categoria'], $r['meses_hoy'])) continue;
        $r['le_toca'] = categoriaSugeridaHoy($r['sexo'], $r['castrado'], $r['edad_meses'], $r['fecha_edad'], $r['peso_actual']);
        $fuera[(int)$r['id']] = $r;
    }
    return $fuera;
}

$fuera = bovinosFueraDeEdad($db);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$puede) throw new Exception('No tienes permiso para cambiar categorias');
        exigirCSRF();
        $sel = array_map('intval', $_POST['ids'] ?? []);
        if (!$sel) throw new Exception('Marca al menos un bovino');
        $db->beginTransaction();
        $n = 0;
        $st = $db->prepare("UPDATE bovinos SET categoria = ? WHERE id = ?");
        foreach ($sel as $id) {
            if (!isset($fuera[$id])) continue;   // ya se corrigio o ya no esta activo
            $b = $fuera[$id];
            if (!isset(categoriasPorSexo($b['sexo'])[$b['le_toca']]) || !categoriaValidaPorEdad($b['le_toca'], $b['meses_hoy'])) continue;
            $st->execute([$b['le_toca'], $id]);
            $n++;
        }
        $db->commit();
        registrarLog($_SESSION['user_id'], 'categoria_por_edad', "$n bovinos con categoria actualizada por su edad");
        header('Location: ' . BASE_URL . '/clasificacion/por-edad?msg=' . urlencode("$n bovino(s) con su categoria actualizada"));
        exit;
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $error = $e->getMessage();
    }
}

$titulo = 'Categoria por edad';
$modulo = 'clasificacion';
$accion = 'ver';
require_once __DIR__ . '/../../includes/header.php';
?>

<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>
<?php if (!empty($_GET['msg'])): ?><div class="alert alert-success" style="margin-bottom:20px;"><?= h($_GET['msg']) ?></div><?php endif; ?>

<div style="margin-bottom:20px;"><a href="<?= BASE_URL ?>/clasificacion" class="btn btn-secondary">Volver</a></div>

<div class="table-container">
    <div class="table-header">
        <h2>Bovinos con una categoria que no corresponde a su edad (<?= count($fuera) ?>)</h2>
        <small style="color:var(--tenue);">
            <?php foreach (['Becerro', 'Torete', 'Toro', 'Becerra', 'Vaquilla', 'Vaca'] as $c): ?><?= $c ?>: <?= textoRangoCategoria($c) ?> &nbsp; <?php endforeach; ?>
        </small>
    </div>
    <?php if (!$fuera): ?>
        <p style="padding:30px;text-align:center;color:#28a745;font-weight:600;">Todos los bovinos tienen la categoria que corresponde a su edad.</p>
    <?php else: ?>
    <form method="POST">
        <?= csrfField() ?>
        <div style="overflow-x:auto;">
        <table>
            <thead><tr>
                <th><?php if ($puede): ?><input type="checkbox" checked onclick="document.querySelectorAll('.chk-edad').forEach(c => c.checked = this.checked)"><?php endif; ?></th>
                <th>Arete</th><th>Corral</th><th>Edad hoy</th><th>Categoria actual</th><th>Le toca</th><th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($fuera as $b): ?>
                <tr>
                    <td><?php if ($puede): ?><input type="checkbox" class="chk-edad" name="ids[]" value="<?= $b['id'] ?>" checked><?php endif; ?></td>
                    <td><strong><?= h($b['id_siniiga']) ?></strong><br><small style="color:var(--tenue);"><?= $b['sexo'] === 'M' ? 'Macho' : 'Hembra' ?></small></td>
                    <td><?= h($b['corral_nombre'] ?? 'Sin corral') ?></td>
                    <td><?= (int)$b['meses_hoy'] ?> meses <?= (int)$b['edad_meses'] !== (int)$b['meses_hoy'] ? '<small class="muted">(llegó con ' . (int)$b['edad_meses'] . ')</small>' : '' ?></td>
                    <td style="color:#dc3545;font-weight:600;"><?= h($b['categoria']) ?></td>
                    <td style="color:#28a745;font-weight:700;"><?= h($b['le_toca']) ?></td>
                    <td><?php if ($puede): ?><a href="<?= BASE_URL ?>/clasificacion/asignar?id=<?= $b['id'] ?>" style="font-size:0.85rem;">Revisar (edad mal capturada)</a><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php if ($puede): ?>
        <div style="padding:20px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
            <small style="color:var(--tenue);">Si la edad esta mal capturada, usa "Revisar" para corregirla en lugar de cambiar la categoria.</small>
            <button type="submit" class="btn btn-primary" style="padding:12px 30px;">Poner la categoria que le toca a los marcados</button>
        </div>
        <?php endif; ?>
    </form>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
