<?php
/**
 * Pedidos de alimento y medicamento (Sprint 9)
 *
 *  1. El sistema avisa al ADMINISTRADOR cuando algo se va a acabar (o el alimentador/veterinario lo solicita).
 *  2. El admin hace el pedido: proveedor, COSTO TOTAL de la compra y el dia en que llega.
 *     -> al alimentador (alimento) o al veterinario (medicamento) le llega el aviso "tal dia llega ...",
 *        para que tenga listo el almacen.
 *  3. Cuando llega, el alimentador / veterinario SOLO marca "Ya llego" (no captura nada):
 *     entra a la bodega la cantidad pedida, al precio = costo total / cantidad, y cuenta en los gastos.
 */
require_once __DIR__ . '/inventario_lib.php';
require_once __DIR__ . '/proveedores_lib.php';
require_once __DIR__ . '/alertas_lib.php';

function rolQueRecibe($tipo) {
    return $tipo === 'alimento' ? 'alimentador' : 'veterinario';
}

function nombreProductoSolicitud($db, array $s) {
    $q = $s['tipo'] === 'medicamento'
        ? $db->prepare("SELECT nombre FROM medicamentos WHERE id = ?")
        : $db->prepare("SELECT nombre FROM ingredientes WHERE id = ?");
    $q->execute([$s['tipo'] === 'medicamento' ? $s['medicamento_id'] : $s['ingrediente_id']]);
    return (string)$q->fetchColumn();
}

/** El admin hace el pedido al proveedor (costo total + fecha de llegada) y avisa a quien lo va a recibir */
function marcarPedido($db, $sol_id, $proveedor, $costoTotal, $fechaLlegada, $usuario_id, $nota = '') {
    $proveedor = trim((string)$proveedor);
    $costoTotal = round((float)$costoTotal, 2);
    if ($proveedor === '') throw new Exception('Indica a qué proveedor se hizo el pedido');
    if ($costoTotal <= 0) throw new Exception('Captura cuánto costó en total la compra');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$fechaLlegada)) throw new Exception('Indica qué día llega');

    $st = $db->prepare("SELECT * FROM solicitudes_compra WHERE id = ?");
    $st->execute([$sol_id]);
    $s = $st->fetch(PDO::FETCH_ASSOC);
    if (!$s) throw new Exception('Solicitud no encontrada');
    if (!in_array($s['estado'], ['pendiente', 'aprobada', 'pedida'], true)) throw new Exception('La solicitud ya no esta abierta');
    $rol = $s['rol_recibe'] ?: rolQueRecibe($s['tipo']);

    $db->prepare("UPDATE solicitudes_compra SET estado = 'pedida', proveedor_destino = ?, proveedor_id = ?, costo_total = ?,
                  precio_unitario = ?, fecha_llegada_estimada = ?, rol_recibe = ?, respuesta_admin = COALESCE(NULLIF(?, ''), respuesta_admin),
                  resuelto_por = ?, fecha_resolucion = NOW() WHERE id = ?")
       ->execute([$proveedor, proveedorId($db, $proveedor, $s['tipo']), $costoTotal, round($costoTotal / (float)$s['cantidad'], 4),
                  $fechaLlegada, $rol, trim((string)$nota), $usuario_id, $sol_id]);

    $item = nombreProductoSolicitud($db, $s);
    resolverAlertas(['solicitud_compra'], ['solicitud_id' => $sol_id], $usuario_id);
    crearAlerta('pedido_en_camino', "El " . date('d/m/Y', strtotime($fechaLlegada)) . " llegan " . number_format($s['cantidad'], 0) . " {$s['unidad']} de $item ({$s['folio']})."
        . ($s['tipo'] === 'alimento' ? ' Ten listo el almacén de comida.' : ' Ten listo dónde guardarlo.') . ' Cuando llegue, marca "Ya llegó".',
        $rol, null, null, $s['ingrediente_id'], ['solicitud_id' => $sol_id, 'medicamento_id' => $s['medicamento_id']]);
    registrarLog($usuario_id, 'solicitud_pedida', "{$s['folio']} $item, $costoTotal, llega $fechaLlegada");
    return $s;
}

/** Quien recibe solo marca que llego: entra la cantidad pedida a la bodega */
function confirmarLlegada($db, $sol_id, $usuario_id) {
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT * FROM solicitudes_compra WHERE id = ? FOR UPDATE");
        $st->execute([$sol_id]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if (!$s) throw new Exception('Pedido no encontrado');
        if ($s['estado'] !== 'pedida') throw new Exception('Este pedido no está en camino');
        $precio = (float)$s['cantidad'] > 0 && (float)$s['costo_total'] > 0 ? (float)$s['costo_total'] / (float)$s['cantidad'] : (float)$s['precio_unitario'];
        if ($s['tipo'] === 'medicamento') {
            entradaMedicamento($s['medicamento_id'], $s['cantidad'], $precio, '', null, $s['proveedor_destino'] ?? '', null, $usuario_id, 'Pedido ' . $s['folio']);
        } else {
            entradaAlimento($s['ingrediente_id'], $s['cantidad'], $precio, $s['proveedor_destino'] ?? '', $usuario_id, 'Pedido ' . $s['folio']);
        }
        $db->prepare("UPDATE solicitudes_compra SET estado = 'recibida', cantidad_recibida = cantidad, fecha_recibida = NOW(), recibido_por = ? WHERE id = ?")
           ->execute([$usuario_id, $sol_id]);
        $db->commit();
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $item = nombreProductoSolicitud($db, $s);
    resolverAlertas(['pedido_en_camino'], ['solicitud_id' => $sol_id], $usuario_id);
    if ($s['tipo'] === 'alimento') resolverAlertas(['stock_bajo'], ['ingrediente_id' => $s['ingrediente_id']], $usuario_id);
    else resolverAlertas(['medicamento_bajo'], ['medicamento_id' => $s['medicamento_id']], $usuario_id);
    unset($_SESSION['alertas_gen']);
    if (($_SESSION['rol'] ?? '') !== 'admin') {
        crearAlerta('solicitud_respuesta', "Llegó el pedido {$s['folio']}: " . number_format($s['cantidad'], 0) . " {$s['unidad']} de $item. Ya está en la bodega.",
            'admin', null, null, null, ['solicitud_id' => $sol_id]);
    }
    registrarLog($usuario_id, 'solicitud_recibida', "{$s['folio']} $item");
    return $s + ['item' => $item];
}

/** Pedidos en camino de un tipo (alimento / medicamento) */
function pedidosEnCamino($db, $tipo) {
    $join = $tipo === 'alimento' ? "JOIN ingredientes x ON x.id = s.ingrediente_id" : "JOIN medicamentos x ON x.id = s.medicamento_id";
    $st = $db->prepare("SELECT s.*, x.nombre AS item FROM solicitudes_compra s $join WHERE s.tipo = ? AND s.estado = 'pedida'
                        ORDER BY s.fecha_llegada_estimada IS NULL, s.fecha_llegada_estimada");
    $st->execute([$tipo]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
