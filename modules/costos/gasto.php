<?php
// ============================================
// COSTOS - Gasto especial del rancho (solo para ocasiones especiales)
// La comida y el medicamento ya se cargan solos a cada animal (al comprarlos y al usarlos),
// por eso aqui solo van gastos del rancho que no son de un animal (ej. reparacion de bascula).
// No se reparten entre los animales: se restan de la ganancia en Reportes.
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/costos.php';
require_once __DIR__ . '/../../includes/ui.php';

$db = Database::getInstance()->getConnection();
Permisos::protegerPagina('costos', 'ver');
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        Permisos::protegerPagina('costos', 'crear');
        exigirCSRF();
        $monto = round((float)($_POST['monto'] ?? 0), 2);
        $fecha = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['fecha'] ?? '') ? $_POST['fecha'] : date('Y-m-d');
        $desc = trim($_POST['descripcion'] ?? '');
        if ($monto <= 0) throw new Exception('El monto debe ser mayor a 0');
        if ($desc === '') throw new Exception('Escribe en qué se gastó');
        $db->prepare("INSERT INTO costos (bovino_id, tipo, descripcion, monto, fecha, usuario_id) VALUES (NULL, 'operativo', ?, ?, ?, ?)")
           ->execute([mb_substr($desc, 0, 255), $monto, $fecha, $_SESSION['user_id']]);
        registrarLog($_SESSION['user_id'], 'gasto_especial', "$desc $monto");
        header('Location: ' . BASE_URL . '/costos/gasto?msg=' . urlencode('Gasto especial registrado'));
        exit;
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$gastos = $db->query("SELECT c.*, u.nombre AS quien FROM costos c LEFT JOIN usuarios u ON u.id = c.usuario_id
                      WHERE c.bovino_id IS NULL AND c.tipo <> 'compra' ORDER BY c.fecha DESC, c.id DESC LIMIT 50")->fetchAll();

$titulo = 'Gasto especial';
$modulo = 'costos';
$accion = 'crear';
require_once __DIR__ . '/../../includes/header.php';
?>
<div class="table-container" style="max-width:700px;margin:0 auto 25px;">
    <div class="table-header"><h2>Gasto especial del rancho</h2><a href="<?= BASE_URL ?>/costos" class="btn btn-secondary">Volver</a></div>
    <?php if ($error): ?><div class="alert alert-error" style="margin:20px;"><?= h($error) ?></div><?php endif; ?>
    <form method="POST" style="padding:25px;">
        <?= csrfField() ?>
        <p class="muted" style="margin-bottom:15px;">Solo para ocasiones especiales. La comida y el medicamento <strong>no</strong> se registran aquí: se suman solos a cada animal al comprarlos y usarlos.
            Este gasto no se reparte entre los animales; se resta de la ganancia en Reportes.</p>
        <div style="margin-bottom:15px;"><label style="<?= ESTILO_LABEL ?>">¿En qué se gastó? *</label>
            <input type="text" name="descripcion" required maxlength="255" value="<?= h($_POST['descripcion'] ?? '') ?>" placeholder="Ej: reparación de la báscula" style="<?= ESTILO_INPUT ?>"></div>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:15px;margin-bottom:20px;">
            <div><label style="<?= ESTILO_LABEL ?>">Monto *</label><input type="number" name="monto" step="0.01" min="0.01" required value="<?= h($_POST['monto'] ?? '') ?>" style="<?= ESTILO_INPUT ?>"></div>
            <div><label style="<?= ESTILO_LABEL ?>">Fecha</label><input type="date" name="fecha" max="<?= date('Y-m-d') ?>" value="<?= h($_POST['fecha'] ?? date('Y-m-d')) ?>" style="<?= ESTILO_INPUT ?>"></div>
        </div>
        <div style="text-align:right;"><button class="btn btn-primary" type="submit">Guardar gasto</button></div>
    </form>
</div>

<?php if ($gastos): ?>
<div class="table-container" style="max-width:900px;margin:0 auto;">
    <div class="table-header"><h2>Gastos especiales registrados</h2></div>
    <table>
        <thead><tr><th>Fecha</th><th>Descripción</th><th>Monto</th><th>Registró</th></tr></thead>
        <tbody>
        <?php foreach ($gastos as $g): ?><tr><td><?= fechaCorta($g['fecha']) ?></td><td><?= h($g['descripcion']) ?></td><td><?= dinero($g['monto']) ?></td><td><?= h($g['quien']) ?></td></tr><?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
