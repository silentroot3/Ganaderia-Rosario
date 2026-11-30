<?php
// ============================================
// MODULO VETERINARIO - Dar de alta a un bovino
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/categorizacion.php';
require_once __DIR__ . '/../../includes/asignacion_corrales.php';

$bovino_id = (int)($_GET['id'] ?? 0);
if (!$bovino_id) {
    header('Location: ' . BASE_URL . '/sanidad');
    exit;
}

if (!isset($_SESSION['user_id'])) {
    header('Location: ' . BASE_URL . '/login');
    exit;
}

$error = '';

// ============================================
// PROCESAR POST ANTES DE CARGAR HEADER
// ============================================
// Permiso ANTES de procesar el formulario (no solo al mostrar la pantalla)
Permisos::protegerPagina('sanidad', 'editar');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Token de seguridad: el formulario debe venir de esta misma pagina
    if (!verificarCSRF($_POST['csrf_token'] ?? '')) {
        header('Location: ' . strtok($_SERVER['REQUEST_URI'], '#') . (strpos($_SERVER['REQUEST_URI'], '?') !== false ? '&' : '?') . 'msg=' . urlencode('La pagina habia expirado. Revisa los datos y vuelve a intentarlo.'));
        exit;
    }
    try {
        $db = Database::getInstance()->getConnection();
        $recep = pasarAlClasificador($db, $bovino_id, $_SESSION['user_id'], trim($_POST['notas'] ?? ''));
        header('Location: ' . BASE_URL . '/sanidad?msg=' . urlencode("Alta registrada. El bovino paso a $recep para que el clasificador lo pese y le asigne corral."));
        exit;
    } catch (Exception $e) {
        if (isset($db) && $db->inTransaction()) {
            $db->rollBack();
        }
        $error = $e->getMessage();
    }
}

// ============================================
// CARGAR HEADER
// ============================================
$titulo = 'Dar de Alta';
$modulo = 'sanidad';
$accion = 'editar';
require_once __DIR__ . '/../../includes/header.php';

$db = Database::getInstance()->getConnection();

$stmt = $db->prepare("
    SELECT b.*, 
           c.nombre AS corral_actual_nombre,
           r.folio AS folio_recepcion,
           p.nombre AS proveedor_nombre
    FROM bovinos b
    LEFT JOIN corrales c ON b.corral_id = c.id
    LEFT JOIN recepciones r ON b.recepcion_id = r.id
    LEFT JOIN proveedores p ON r.proveedor_id = p.id
    WHERE b.id = ?
");
$stmt->execute([$bovino_id]);
$bovino = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$bovino) {
    header('Location: ' . BASE_URL . '/sanidad');
    exit;
}

if (!$bovino['en_hospital']) {
    header('Location: ' . BASE_URL . '/sanidad/historial?id=' . $bovino_id);
    exit;
}

$cat = categorizarBovino($bovino['sexo'], $bovino['peso_entrada']);
$corralOriginal = null;
if ($bovino['corral_original_id']) {
    $stmt = $db->prepare("SELECT * FROM corrales WHERE id = ?");
    $stmt->execute([$bovino['corral_original_id']]);
    $corralOriginal = $stmt->fetch(PDO::FETCH_ASSOC);
}
$stmt = $db->prepare("SELECT COUNT(*) FROM tratamiento_dosis d JOIN tratamientos t ON t.id = d.tratamiento_id WHERE t.bovino_id = ? AND d.estado = 'pendiente'");
$stmt->execute([$bovino_id]);
$dosisPendientes = (int)$stmt->fetchColumn();

$stmt = $db->prepare("
    SELECT COUNT(*) as total, MAX(fecha_aplicacion) as ultimo
    FROM tratamientos WHERE bovino_id = ?
");
$stmt->execute([$bovino_id]);
$resumenTratamientos = $stmt->fetch(PDO::FETCH_ASSOC);
?>

<div class="table-container" style="margin-bottom: 25px;">
    <div class="table-header">
        <div>
            <h2>Dar de Alta: <?= htmlspecialchars($bovino['id_siniiga']) ?></h2>
            <p style="color: var(--tenue); font-size: 0.9rem; margin-top: 5px;">
                <?= $bovino['sexo'] === 'M' ? 'Macho' : 'Hembra' ?> |
                <?= number_format($bovino['peso_entrada'], 1) ?> kg |
                <?= htmlspecialchars($cat['subcategoria']) ?> |
                <?= htmlspecialchars($bovino['raza'] ?? 'Sin raza') ?>
            </p>
        </div>
        <a href="<?= BASE_URL ?>/sanidad/historial?id=<?= $bovino_id ?>" class="btn btn-secondary">Volver al historial</a>
    </div>
    
    <div style="padding: 20px; display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 15px;">
        <div style="padding: 12px; background: var(--f-rojo); border-radius: 6px;">
            <div style="font-size: 0.75rem; color: var(--tenue); text-transform: uppercase; font-weight: 600;">Motivo de cuarentena</div>
            <div style="font-size: 1rem; margin-top: 4px; color: var(--t-rojo); font-weight: 600;">
                <?= htmlspecialchars($bovino['motivo_hospital'] ?? 'N/A') ?>
            </div>
        </div>
        <div style="padding: 12px; background: var(--suave); border-radius: 6px;">
            <div style="font-size: 0.75rem; color: var(--tenue); text-transform: uppercase; font-weight: 600;">Fecha ingreso</div>
            <div style="font-size: 1rem; margin-top: 4px;">
                <?= $bovino['fecha_entrada_hospital'] ? date('d/m/Y H:i', strtotime($bovino['fecha_entrada_hospital'])) : 'N/A' ?>
            </div>
        </div>
        <div style="padding: 12px; background: var(--suave); border-radius: 6px;">
            <div style="font-size: 0.75rem; color: var(--tenue); text-transform: uppercase; font-weight: 600;">Tratamientos</div>
            <div style="font-size: 1rem; margin-top: 4px;">
                <?= $resumenTratamientos['total'] ?? 0 ?> aplicados
            </div>
        </div>
        <?php if ($corralOriginal): ?>
        <div style="padding: 12px; background: var(--f-verde); border-radius: 6px;">
            <div style="font-size: 0.75rem; color: var(--t-verde); text-transform: uppercase; font-weight: 600;">Estaba en (referencia)</div>
            <div style="font-size: 1rem; margin-top: 4px; color: var(--t-verde); font-weight: 600;">
                <?= htmlspecialchars($corralOriginal['nombre']) ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($error): ?>
    <div class="alert alert-error">ERROR: <?= htmlspecialchars($error) ?></div>
<?php endif; ?>

<div class="table-container">
    <div class="table-header">
        <h2>Pasar al clasificador</h2>
    </div>
    <form method="POST" style="padding: 25px;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(generarCSRF()) ?>">
        <div style="margin-bottom: 20px; padding: 15px; background: var(--f-azul, var(--suave)); border-radius: 8px; border-left: 4px solid #0b4f86;">
            Al dar de alta, el bovino se pasa al <strong>corral de recepción (RECEP)</strong>. El <strong>clasificador</strong> recibe un aviso
            para volver a pesarlo (pudo bajar de peso) y asignarle su corral<?= $corralOriginal ? ' (antes estaba en <strong>' . htmlspecialchars($corralOriginal['nombre']) . '</strong>)' : '' ?>.
            El veterinario no elige el corral.
        </div>
        <?php if ($dosisPendientes): ?>
            <div class="alert alert-error">Todavía tiene <?= $dosisPendientes ?> dosis pendiente(s). Aplícalas o cancélalas en la
                <a href="<?= BASE_URL ?>/sanidad/agenda#b<?= $bovino_id ?>">Agenda de medicamento</a> antes de darlo de alta.</div>
        <?php endif; ?>
        <div style="margin-bottom: 20px;">
            <label style="display: block; margin-bottom: 5px; font-weight: 600; font-size: 0.85rem;">Notas del alta</label>
            <textarea name="notas" rows="2" placeholder="Observaciones sobre la recuperacion..."
                      style="width: 100%; padding: 10px; border: 1px solid var(--linea); border-radius: 6px;"></textarea>
        </div>
        <div style="display: flex; gap: 10px; justify-content: flex-end;">
            <a href="<?= BASE_URL ?>/sanidad/historial?id=<?= $bovino_id ?>" class="btn btn-secondary">Cancelar</a>
            <button type="submit" class="btn" style="background: #28a745; color: white; padding: 12px 30px;" <?= $dosisPendientes ? 'disabled' : '' ?>>
                Dar de alta y pasar al clasificador
            </button>
        </div>
    </form>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
