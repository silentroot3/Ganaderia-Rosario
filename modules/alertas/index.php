<?php
// ============================================
// ALERTAS - Notificaciones del sistema
// ============================================

$titulo = 'Alertas';
$modulo = 'alertas';
$accion = 'ver';

require_once __DIR__ . '/../../includes/header.php';

require_once __DIR__ . '/../../includes/alertas_lib.php';
generarAlertasAutomaticas();   // revisa stock, enfermos sin medicina, pesajes, vacunas, corrales llenos

$db = Database::getInstance()->getConnection();
$rol = $_SESSION['rol'] ?? 'invitado';
$userId = $_SESSION['user_id'];

// LEIDA = ya la vi (sigue en el buzon hasta atenderla).  ATENDIDA = ya se resolvio (sale del buzon).
// Marcar como leida
if (isset($_GET['marcar_leida'])) {
    $alerta_id = (int)$_GET['marcar_leida'];
    $stmt = $db->prepare("
        UPDATE alertas 
        SET leida = 1, leida_por = ?, fecha_lectura = NOW()
        WHERE id = ? AND " . sqlAlertasVisibles() . "
    ");
    $stmt->execute([$userId, $alerta_id, $rol, $userId]);
    header('Location: ' . BASE_URL . '/alertas');
    exit;
}

// Marcar como atendida: ya se hizo lo que pedia, deja de aparecer
if (isset($_GET['marcar_atendida'])) {
    $stmt = $db->prepare("
        UPDATE alertas
        SET atendida = 1, atendida_por = ?, fecha_atendida = NOW(),
            leida = 1, leida_por = COALESCE(leida_por, ?), fecha_lectura = COALESCE(fecha_lectura, NOW())
        WHERE id = ? AND atendida = 0 AND " . sqlAlertasVisibles() . "
    ");
    $stmt->execute([$userId, $userId, (int)$_GET['marcar_atendida'], $rol, $userId]);
    header('Location: ' . BASE_URL . '/alertas?msg=atendida');
    exit;
}

// Marcar todas como leidas (siguen apareciendo hasta atenderlas)
if (isset($_GET['marcar_todas'])) {
    $stmt = $db->prepare("
        UPDATE alertas 
        SET leida = 1, leida_por = ?, fecha_lectura = NOW()
        WHERE leida = 0 AND atendida = 0 AND " . sqlAlertasVisibles() . "
    ");
    $stmt->execute([$userId, $rol, $userId]);
    header('Location: ' . BASE_URL . '/alertas?msg=todas_leidas');
    exit;
}

// Obtener alertas
$filtro = in_array($_GET['filtro'] ?? '', ['pendientes', 'atendidas', 'todas'], true) ? $_GET['filtro'] : 'pendientes';

$sql = "
    SELECT a.*, 
           b.id_siniiga AS bovino_siniiga,
           c.nombre AS corral_nombre,
           co.folio AS compra_folio
    FROM alertas a
    LEFT JOIN bovinos b ON a.bovino_id = b.id
    LEFT JOIN corrales c ON a.corral_id = c.id
    LEFT JOIN compras co ON a.compra_id = co.id
    WHERE " . sqlAlertasVisibles('a') . "
";
$params = [$rol, $userId];

if ($filtro === 'pendientes') {
    $sql .= " AND a.atendida = 0";
} elseif ($filtro === 'atendidas') {
    $sql .= " AND a.atendida = 1";
}

$sql .= " ORDER BY a.atendida ASC, a.leida ASC, " . ($filtro === 'atendidas' ? 'a.fecha_atendida' : 'a.created_at') . " DESC LIMIT 100";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$alertas = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Contar pendientes (sin atender) y, de ellas, las que no se han leido
$stmt = $db->prepare("
    SELECT COUNT(*) AS pendientes, COALESCE(SUM(leida = 0), 0) AS no_leidas FROM alertas
    WHERE atendida = 0 AND " . sqlAlertasVisibles() . "
");
$stmt->execute([$rol, $userId]);
$cuenta = $stmt->fetch(PDO::FETCH_ASSOC);
$totalPendientes = (int)$cuenta['pendientes'];
$totalNoLeidas = (int)$cuenta['no_leidas'];

// Configuracion de colores por tipo (sin emojis)
$tipoInfo = [
    'compra_pendiente' => ['color' => 'var(--f-amarillo)', 'texto' => 'var(--t-amarillo)', 'label' => 'Compra pendiente'],
    'stock_bajo' => ['color' => 'var(--f-rojo)', 'texto' => 'var(--t-rojo)', 'label' => 'Stock bajo'],
    'animal_enfermo' => ['color' => 'var(--f-rojo)', 'texto' => 'var(--t-rojo)', 'label' => 'Animal enfermo'],
    'animal_sin_pesar' => ['color' => 'var(--f-amarillo)', 'texto' => 'var(--t-amarillo)', 'label' => 'Sin pesar'],
    'corral_lleno' => ['color' => 'var(--f-rojo)', 'texto' => 'var(--t-rojo)', 'label' => 'Corral lleno'],
    'vacuna_proxima' => ['color' => 'var(--f-azul)', 'texto' => 'var(--t-azul)', 'label' => 'Vacuna proxima'],
    'retiro_activo' => ['color' => 'var(--f-amarillo)', 'texto' => 'var(--t-amarillo)', 'label' => 'Retiro activo'],
    'solicitud_compra' => ['color' => 'var(--f-morado)', 'texto' => 'var(--t-morado)', 'label' => 'Solicitud de compra'],
    'medicamento_bajo' => ['color' => 'var(--f-rojo)', 'texto' => 'var(--t-rojo)', 'label' => 'Medicamento bajo'],
    'medicamento_caducado' => ['color' => 'var(--f-amarillo)', 'texto' => 'var(--t-amarillo)', 'label' => 'Medicamento por caducar'],
    'solicitud_respuesta' => ['color' => 'var(--f-verde)', 'texto' => 'var(--t-verde)', 'label' => 'Respuesta a tu solicitud'],
    'dosis_pendiente' => ['color' => 'var(--f-amarillo)', 'texto' => 'var(--t-amarillo)', 'label' => 'Dosis por aplicar'],
    'baja_recepcion' => ['color' => 'var(--f-rojo)', 'texto' => 'var(--t-rojo)', 'label' => 'Bajas en recepción'],
    'pedido_en_camino' => ['color' => 'var(--f-azul)', 'texto' => 'var(--t-azul)', 'label' => 'Pedido en camino'],
    'bajo_rendimiento' => ['color' => 'var(--f-rojo)', 'texto' => 'var(--t-rojo)', 'label' => 'No gana peso'],
    'venta_por_autorizar' => ['color' => 'var(--f-amarillo)', 'texto' => 'var(--t-amarillo)', 'label' => 'Venta por autorizar'],
    'venta_respuesta' => ['color' => 'var(--f-verde)', 'texto' => 'var(--t-verde)', 'label' => 'Respuesta a tu venta'],
    'solicitud_descuento' => ['color' => 'var(--f-morado)', 'texto' => 'var(--t-morado)', 'label' => 'Solicitud de precio'],
    'otro' => ['color' => 'var(--f-gris)', 'texto' => 'var(--texto-2)', 'label' => 'Otro'],
];
?>

<?php if (isset($_GET['msg']) && $_GET['msg'] === 'todas_leidas'): ?>
    <div class="alert alert-success">Todas las alertas quedaron como leidas. Siguen en la lista hasta que las atiendas.</div>
<?php elseif (isset($_GET['msg']) && $_GET['msg'] === 'atendida'): ?>
    <div class="alert alert-success">Alerta atendida: ya no aparece en pendientes.</div>
<?php endif; ?>

<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 25px;">
    <div>
        <h1 style="margin-bottom: 5px;">Alertas</h1>
        <p style="color: var(--tenue);">
            <?php if ($totalPendientes > 0): ?>
                Tienes <strong><?= $totalPendientes ?></strong> alerta(s) por atender<?= $totalNoLeidas ? " (<strong>$totalNoLeidas</strong> sin leer)" : '' ?>.
                Solo desaparecen cuando se atienden.
            <?php else: ?>
                No tienes alertas por atender
            <?php endif; ?>
        </p>
    </div>
    
    <?php if ($totalNoLeidas > 0): ?>
        <a href="<?= BASE_URL ?>/alertas?marcar_todas=1" class="btn btn-secondary">
            Marcar todas como leidas
        </a>
    <?php endif; ?>
</div>

<div style="margin-bottom: 20px;">
    <a href="<?= BASE_URL ?>/alertas?filtro=pendientes"
       class="btn <?= $filtro === 'pendientes' ? 'btn-primary' : 'btn-secondary' ?> btn-sm">
        Por atender (<?= $totalPendientes ?>)
    </a>
    <a href="<?= BASE_URL ?>/alertas?filtro=atendidas"
       class="btn <?= $filtro === 'atendidas' ? 'btn-primary' : 'btn-secondary' ?> btn-sm">
        Atendidas
    </a>
    <a href="<?= BASE_URL ?>/alertas?filtro=todas" 
       class="btn <?= $filtro === 'todas' ? 'btn-primary' : 'btn-secondary' ?> btn-sm">
        Todas
    </a>
</div>

<?php if (count($alertas) > 0): ?>
    <div style="display: grid; gap: 10px;">
        <?php foreach ($alertas as $al): 
            $info = $tipoInfo[$al['tipo']] ?? $tipoInfo['otro'];
            $opacidad = $al['atendida'] ? '0.55' : '1';
        ?>
        <div style="padding: 15px; background: <?= $al['atendida'] ? 'var(--suave)' : $info['color'] ?>; border-radius: 8px; opacity: <?= $opacidad ?>;<?= !$al['atendida'] && $al['leida'] ? ' border-left: 4px solid ' . $info['texto'] . ';' : '' ?>">
            <div style="display: flex; justify-content: space-between; align-items: start;">
                <div style="flex: 1;">
                    <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 8px;">
                        <span style="background: <?= $info['color'] ?>; color: <?= $info['texto'] ?>; padding: 3px 10px; border-radius: 12px; font-size: 0.75rem; font-weight: 600; text-transform: uppercase;">
                            <?= $info['label'] ?>
                        </span>
                        <?php if ($al['atendida']): ?>
                            <span style="background: #28a745; color: white; padding: 2px 8px; border-radius: 10px; font-size: 0.7rem; font-weight: 600;">ATENDIDA</span>
                        <?php elseif (!$al['leida']): ?>
                            <span style="background: #dc3545; color: white; padding: 2px 8px; border-radius: 10px; font-size: 0.7rem; font-weight: 600;">
                                NUEVA
                            </span>
                        <?php else: ?>
                            <span style="background: var(--superficie); color: var(--texto-2); padding: 2px 8px; border-radius: 10px; font-size: 0.7rem; font-weight: 600; border: 1px solid var(--linea);">LEIDA · SIN ATENDER</span>
                        <?php endif; ?>
                    </div>
                    
                    <div style="font-weight: 600; margin-bottom: 5px;">
                        <?= htmlspecialchars($al['mensaje']) ?>
                    </div>
                    
                    <?php if ($al['compra_folio']): ?>
                        <div style="font-size: 0.85rem; color: var(--tenue);">
                            Compra: <?php if (Permisos::esAdmin()): ?><a href="<?= BASE_URL ?>/configuracion/compras/detalle?id=<?= $al['compra_id'] ?>" style="color: #1e88e5;"><?= htmlspecialchars($al['compra_folio']) ?></a>
                            <?php else: ?><strong><?= htmlspecialchars($al['compra_folio']) ?></strong><?php endif; ?>
                        </div>
                    <?php endif; ?>
                    
                    <?php if ($al['bovino_siniiga']): ?>
                        <div style="font-size: 0.85rem; color: var(--tenue);">
                            Bovino: <strong><?= htmlspecialchars($al['bovino_siniiga']) ?></strong>
                        </div>
                    <?php endif; ?>
                    
                    <div style="font-size: 0.75rem; color: var(--tenue); margin-top: 8px;">
                        <?= date('d/m/Y H:i', strtotime($al['created_at'])) ?>
                        <?php if ($al['atendida'] && $al['fecha_atendida']): ?> · atendida el <?= date('d/m/Y H:i', strtotime($al['fecha_atendida'])) ?><?php endif; ?>
                    </div>
                </div>
                
                <div style="display: flex; flex-direction: column; gap: 8px;">
                    <?php if ($al['tipo'] === 'compra_pendiente' && $al['compra_id'] && Permisos::puede('recepcion', 'crear')): ?>
                        <a href="<?= BASE_URL ?>/recepcion/recibir-compra?id=<?= $al['compra_id'] ?>" class="btn btn-primary btn-sm">
                            Recibir
                        </a>
                    <?php endif; ?>
                    
                    <?php
                    // [modulo requerido, url, texto]
                    $accionesAlerta = [
                        'solicitud_compra'     => ['solicitudes', '/solicitudes', 'Atender solicitud'],
                        'solicitud_respuesta'  => ['solicitudes', '/solicitudes?estado=todas', 'Ver mis solicitudes'],
                        'dosis_pendiente'      => ['sanidad', '/sanidad/agenda' . ($al['bovino_id'] ? '#b' . $al['bovino_id'] : ''), 'Abrir agenda'],
                        'baja_recepcion'       => ['recepcion', '/recepcion', 'Ver recepciones'],
                        'pedido_en_camino'     => [$rol === 'veterinario' ? 'tratamientos' : 'alimentacion', $rol === 'veterinario' ? '/tratamientos/inventario' : '/alimentacion', 'Ver pedido'],
                        'bajo_rendimiento'     => ['seguimiento', '/seguimiento#bajo-rendimiento', 'Ver lista'],
                        'venta_por_autorizar'  => ['ventas', $al['venta_id'] ? '/ventas/autorizar?id=' . $al['venta_id'] : '/ventas', 'Revisar venta'],
                        'venta_respuesta'      => ['ventas', $al['venta_id'] ? '/ventas/detalle?id=' . $al['venta_id'] : '/ventas', 'Ver venta'],
                        'solicitud_descuento'  => ['ventas', '/ventas', 'Ver ventas'],
                        'stock_bajo'           => ['solicitudes', '/solicitudes/crear?tipo=alimento' . ($al['ingrediente_id'] ? '&id=' . $al['ingrediente_id'] : ''), $rol === 'admin' ? 'Hacer pedido' : 'Solicitar alimento'],
                        'medicamento_bajo'     => ['tratamientos', '/tratamientos/inventario', 'Ver inventario'],
                        'medicamento_caducado' => ['tratamientos', '/tratamientos/inventario', 'Ver inventario'],
                        'animal_sin_pesar'     => ['seguimiento', '/seguimiento/registrar' . ($al['corral_id'] ? '?corral_id=' . $al['corral_id'] : ''), 'Pesar'],
                    ];
                    if ($al['tipo'] === 'animal_enfermo' && $al['bovino_id']) {
                        $accionesAlerta['animal_enfermo'] = ['sanidad', '/sanidad/atender?id=' . $al['bovino_id'], 'Atender'];
                    }
                    $ac = $accionesAlerta[$al['tipo']] ?? null;
                    if ($ac && Permisos::puedeVer($ac[0])): ?>
                        <a href="<?= BASE_URL . $ac[1] ?>" class="btn btn-primary btn-sm"><?= $ac[2] ?></a>
                    <?php endif; ?>

                    <?php if (!$al['atendida']): ?>
                        <a href="<?= BASE_URL ?>/alertas?marcar_atendida=<?= $al['id'] ?>" class="btn btn-sm" style="background:#28a745;color:#fff;">
                            Ya la atendí
                        </a>
                        <?php if (!$al['leida']): ?>
                        <a href="<?= BASE_URL ?>/alertas?marcar_leida=<?= $al['id'] ?>" class="btn btn-secondary btn-sm">
                            Marcar leida
                        </a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
<?php else: ?>
    <div class="table-container">
        <div style="padding: 60px 40px; text-align: center; color: var(--tenue);">
            <h3>No hay alertas</h3>
            <p>Cuando haya eventos importantes, apareceran aqui.</p>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
