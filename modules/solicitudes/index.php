<?php
// ============================================
// SOLICITUDES DE COMPRA
// Veterinario / Alimentador piden -> Administrador aprueba y gestiona
// ============================================

$titulo = 'Solicitudes de compra';
$modulo = 'solicitudes';
$accion = 'ver';

// El POST se procesa ANTES de imprimir la pagina (para poder redirigir)
require_once __DIR__ . '/../../includes/config.php';
Permisos::protegerPagina($modulo, $accion);
require_once __DIR__ . '/../../includes/pedidos_lib.php';
require_once __DIR__ . '/../../includes/proveedores_lib.php';
require_once __DIR__ . '/../../includes/alertas_lib.php';
require_once __DIR__ . '/../../includes/ui.php';

$db = Database::getInstance()->getConnection();
$esAdmin = Permisos::esAdmin();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        exigirCSRF();
        $id = (int)($_POST['id'] ?? 0);
        $act = $_POST['accion'] ?? '';
        $volver = ['alimentacion' => '/alimentacion', 'medicamentos' => '/tratamientos/inventario'][$_POST['volver'] ?? ''] ?? '/solicitudes';

        $stmt = $db->prepare("SELECT s.*, u.rol AS rol_solicitante FROM solicitudes_compra s
                              INNER JOIN usuarios u ON u.id = s.solicitante_id WHERE s.id = ?");
        $stmt->execute([$id]);
        $s = $stmt->fetch();
        if (!$s) throw new Exception('Solicitud no encontrada');

        // Llego el pedido: lo marca quien lo recibe (alimentador / veterinario) o el admin. No captura nada.
        if ($act === 'llego') {
            $rolRecibe = $s['rol_recibe'] ?: rolQueRecibe($s['tipo']);
            if (!$esAdmin && ($_SESSION['rol'] ?? '') !== $rolRecibe) throw new Exception('Este pedido lo recibe el ' . $rolRecibe);
            $r = confirmarLlegada($db, $id, $_SESSION['user_id']);
            header('Location: ' . BASE_URL . $volver . '?msg=' . urlencode("Llegó {$r['item']}: " . number_format($r['cantidad'], 0) . " {$r['unidad']} ya están en la bodega"));
            exit;
        }

        if (!$esAdmin) throw new Exception('Solo el administrador gestiona solicitudes');
        $nombreItem = nombreProductoSolicitud($db, $s);
        $respuesta = trim($_POST['respuesta'] ?? '');

        if ($act === 'pedir') {
            marcarPedido($db, $id, $_POST['proveedor'] ?? '', $_POST['costo_total'] ?? 0, $_POST['fecha_llegada'] ?? '', $_SESSION['user_id'], $respuesta);
            header('Location: ' . BASE_URL . '/solicitudes?msg=' . urlencode("Pedido {$s['folio']} hecho. Se avisó al " . ($s['rol_recibe'] ?: rolQueRecibe($s['tipo'])) . ' el día que llega.'));
            exit;
        }
        if ($act === 'rechazar' && in_array($s['estado'], ['pendiente', 'aprobada'], true)) {
            $db->prepare("UPDATE solicitudes_compra SET estado = 'rechazada', respuesta_admin = COALESCE(NULLIF(?, ''), respuesta_admin),
                          resuelto_por = ?, fecha_resolucion = NOW() WHERE id = ?")->execute([$respuesta, $_SESSION['user_id'], $id]);
            resolverAlertas(['solicitud_compra'], ['solicitud_id' => $id], $_SESSION['user_id']);
            if ($s['rol_solicitante'] !== 'admin') {
                crearAlerta('solicitud_respuesta', "Tu solicitud {$s['folio']} de {$nombreItem} fue rechazada." . ($respuesta ? " Nota: $respuesta" : ''),
                    $s['rol_solicitante'], null, null, null, ['solicitud_id' => $id]);
            }
            registrarLog($_SESSION['user_id'], 'solicitud_rechazada', $s['folio']);
            header('Location: ' . BASE_URL . '/solicitudes?msg=' . urlencode('Solicitud ' . $s['folio'] . ' rechazada'));
            exit;
        }
        throw new Exception('Accion no valida para el estado actual');
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        $error = $e->getMessage();
    }
}

require_once __DIR__ . '/../../includes/header.php';

$estadoFiltro = $_GET['estado'] ?? 'abiertas';
$where = [];
$params = [];
if (!$esAdmin) { $where[] = "(s.solicitante_id = ? OR s.rol_recibe = ?)"; $params[] = $_SESSION['user_id']; $params[] = $_SESSION['rol'] ?? ''; }
if ($estadoFiltro === 'abiertas') $where[] = "s.estado IN ('pendiente','aprobada','pedida')";
elseif (in_array($estadoFiltro, ['pendiente','aprobada','pedida','recibida','rechazada'], true)) { $where[] = "s.estado = ?"; $params[] = $estadoFiltro; }
$sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$stmt = $db->prepare("
    SELECT s.*, COALESCE(m.nombre, i.nombre) AS item, u.nombre AS sol_nombre, u.apellido AS sol_apellido, u.rol AS sol_rol,
           ur.nombre AS res_nombre
    FROM solicitudes_compra s
    LEFT JOIN medicamentos m ON m.id = s.medicamento_id
    LEFT JOIN ingredientes i ON i.id = s.ingrediente_id
    INNER JOIN usuarios u ON u.id = s.solicitante_id
    LEFT JOIN usuarios ur ON ur.id = s.resuelto_por
    $sqlWhere
    ORDER BY FIELD(s.urgencia,'urgente','alta','normal'), s.created_at DESC
    LIMIT 200
");
$stmt->execute($params);
$solicitudes = $stmt->fetchAll();

$colEstado = ['pendiente' => ['var(--f-amarillo)','var(--t-amarillo)'], 'aprobada' => ['var(--f-azul)','var(--t-azul)'], 'pedida' => ['var(--f-morado)','var(--t-morado)'],
              'recibida' => ['var(--f-verde)','var(--t-verde)'], 'rechazada' => ['var(--f-rojo)','var(--t-rojo)']];
?>

<div style="display:flex;gap:10px;margin-bottom:20px;flex-wrap:wrap;">
    <?php if (Permisos::puedeCrear('solicitudes')): ?>
        <a href="<?= BASE_URL ?>/solicitudes/crear" class="btn btn-primary">+ Nueva solicitud</a>
    <?php endif; ?>
    <?php foreach (['abiertas' => 'Abiertas', 'recibida' => 'Recibidas', 'rechazada' => 'Rechazadas', 'todas' => 'Todas'] as $k => $l): ?>
        <a href="<?= BASE_URL ?>/solicitudes?estado=<?= $k ?>" class="btn <?= $estadoFiltro === $k ? 'btn-primary' : 'btn-secondary' ?> btn-sm"><?= $l ?></a>
    <?php endforeach; ?>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

<div class="table-container">
    <div class="table-header"><h2>Solicitudes (<?= count($solicitudes) ?>)</h2></div>
    <?php if ($solicitudes): ?>
    <table>
        <thead><tr><th>Folio</th><th>Fecha</th><th>Producto</th><th>Cantidad</th><th>Urgencia</th><th>Solicita</th><th>Motivo</th><th>Estado</th><th><?= $esAdmin ? 'Gestionar' : '' ?></th></tr></thead>
        <tbody>
        <?php foreach ($solicitudes as $s): $c = $colEstado[$s['estado']]; ?>
            <tr>
                <td><strong><?= h($s['folio']) ?></strong></td>
                <td><?= fechaCorta($s['created_at']) ?></td>
                <td><?= h($s['item']) ?> <small style="color:var(--tenue);">(<?= h($s['tipo']) ?>)</small></td>
                <td><?= number_format($s['cantidad'], 1) . ' ' . h($s['unidad']) ?></td>
                <td><?= $s['urgencia'] === 'urgente' ? pill('URGENTE', '#dc3545', '#fff') : ($s['urgencia'] === 'alta' ? pill('Alta', 'var(--f-amarillo)', 'var(--t-amarillo)') : 'Normal') ?></td>
                <td><?= h($s['sol_nombre'] . ' ' . $s['sol_apellido']) ?> <small style="color:var(--tenue);">(<?= h($s['sol_rol']) ?>)</small></td>
                <td><?= h($s['motivo']) ?><?php if ($s['respuesta_admin']): ?><br><small style="color:var(--tenue);">Admin: <?= h($s['respuesta_admin']) ?></small><?php endif; ?></td>
                <td><?= pill($s['estado'], $c[0], $c[1]) ?><?php if ($s['proveedor_destino']): ?><br><small style="color:var(--tenue);"><?= h($s['proveedor_destino']) ?></small><?php endif; ?>
                    <?php if ($s['fecha_resolucion']): ?><br><small style="color:var(--tenue);">Atendida <?= fechaHora($s['fecha_resolucion']) ?><?= $s['res_nombre'] ? ' por ' . h($s['res_nombre']) : '' ?></small>
                    <?php elseif ($s['estado'] === 'pendiente'): ?><br><small style="color:var(--t-amarillo);">Esperando al administrador</small><?php endif; ?></td>
                <td>
                    <?php if ($s['estado'] === 'pedida'): ?>
                        <div style="font-size:.85rem;margin-bottom:6px;">Llega <strong><?= $s['fecha_llegada_estimada'] ? fechaCorta($s['fecha_llegada_estimada']) : '—' ?></strong>
                            <?php if ($esAdmin && $s['costo_total']): ?><br>Costo total <strong><?= dinero($s['costo_total']) ?></strong><?php endif; ?></div>
                        <?php if ($esAdmin || ($_SESSION['rol'] ?? '') === ($s['rol_recibe'] ?: rolQueRecibe($s['tipo']))): ?>
                        <form method="POST" onsubmit="return confirm('¿Ya llegó? Se suma <?= number_format($s['cantidad'], 0) ?> <?= h($s['unidad']) ?> a la bodega.');">
                            <?= csrfField() ?><input type="hidden" name="id" value="<?= $s['id'] ?>">
                            <button name="accion" value="llego" class="btn btn-primary btn-sm">Ya llegó</button>
                        </form>
                        <?php else: ?><small class="muted">Lo recibe el <?= h($s['rol_recibe']) ?></small><?php endif; ?>
                    <?php elseif ($esAdmin && in_array($s['estado'], ['pendiente','aprobada'], true)): ?>
                    <form method="POST" style="display:flex;flex-direction:column;gap:5px;min-width:220px;">
                        <?= csrfField() ?><input type="hidden" name="id" value="<?= $s['id'] ?>">
                        <input type="text" name="proveedor" list="dl-prov-<?= h($s['tipo']) ?>" autocomplete="off" placeholder="Proveedor" value="<?= h($s['proveedor_destino']) ?>" style="padding:6px;border:1px solid var(--linea);border-radius:6px;">
                        <div style="display:flex;gap:5px;">
                            <input type="number" step="0.01" min="0.01" name="costo_total" placeholder="Costo total $" title="Lo que costó en total" style="padding:6px;border:1px solid var(--linea);border-radius:6px;width:55%;">
                            <input type="date" name="fecha_llegada" min="<?= date('Y-m-d') ?>" title="Día en que llega" style="padding:6px;border:1px solid var(--linea);border-radius:6px;width:45%;">
                        </div>
                        <input type="text" name="respuesta" placeholder="Nota (opcional)" style="padding:6px;border:1px solid var(--linea);border-radius:6px;">
                        <div style="display:flex;gap:5px;flex-wrap:wrap;">
                            <button name="accion" value="pedir" class="btn btn-primary btn-sm">Hacer pedido</button>
                            <button name="accion" value="rechazar" class="btn btn-danger btn-sm" formnovalidate onclick="return confirm('Rechazar solicitud?')">Rechazar</button>
                        </div>
                    </form>
                    <?php elseif ($s['estado'] === 'recibida'): ?>
                        <small class="muted">Llegó <?= fechaHora($s['fecha_recibida']) ?></small>
                    <?php endif; ?>
                    <?php if ($esAdmin && in_array($s['estado'], ['pedida','recibida'], true)): ?>
                        <a href="<?= BASE_URL ?>/solicitudes/hoja?id=<?= $s['id'] ?>" target="_blank" class="btn btn-secondary btn-sm" style="margin-top:6px;display:inline-block;">Hoja de compra</a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?>
        <div style="padding:40px;text-align:center;color:var(--tenue);">No hay solicitudes.</div>
    <?php endif; ?>
</div>

<?php if ($esAdmin) echo datalistProveedores($db, 'medicamento') . datalistProveedores($db, 'alimento'); ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
