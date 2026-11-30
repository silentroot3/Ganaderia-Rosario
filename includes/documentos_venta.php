<?php
/**
 * Datos comunes de la guia de transito y de la hoja de venta (documentos para el cliente: sin notas internas).
 */
require_once __DIR__ . '/ventas_lib.php';

function cargarDocumentoVenta($db, $id) {
    $st = $db->prepare("SELECT v.*, c.nombre AS cliente, c.rfc, c.curp, c.upp AS cliente_upp, c.predio AS cliente_predio, c.telefono AS cliente_tel,
                               c.email AS cliente_email, c.direccion AS cliente_dir, c.localidad AS cliente_loc, c.municipio AS cliente_mun,
                               c.estado AS cliente_edo, c.cp AS cliente_cp, u.nombre AS vendedor, u.apellido AS vendedor_ap
                        FROM ventas v JOIN compradores c ON c.id = v.comprador_id
                        LEFT JOIN usuarios u ON u.id = v.usuario_id WHERE v.id = ?");
    $st->execute([(int)$id]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    if (!$v || !puedeVerVenta($v)) { header('Location: ' . BASE_URL . '/ventas'); exit; }
    if ($v['estado'] !== 'activa') {
        header('Location: ' . BASE_URL . '/ventas/detalle?id=' . (int)$id . '&error=' . urlencode('Los documentos se generan cuando el administrador autoriza la venta'));
        exit;
    }
    $st = $db->prepare("SELECT dv.*, b.id_siniiga, b.sexo, b.raza, b.categoria, b.edad_meses, b.fecha_edad
                        FROM detalle_ventas dv JOIN bovinos b ON b.id = dv.bovino_id WHERE dv.venta_id = ? ORDER BY b.id_siniiga");
    $st->execute([(int)$id]);
    $det = $st->fetchAll(PDO::FETCH_ASSOC);
    $fechaVenta = substr($v['fecha_autorizacion'] ?: $v['fecha'], 0, 10);
    foreach ($det as &$d) $d['edad'] = $d['edad_meses'] !== null ? edadVenta($d['edad_meses'], $d['fecha_edad'], $fechaVenta) : null;
    unset($d);
    $r = [];
    foreach (['nombre', 'propietario', 'rfc', 'upp', 'direccion', 'localidad', 'municipio', 'estado', 'cp', 'telefono', 'email'] as $k) $r[$k] = configValor("empresa_$k", '');
    return [$v, $det, $r];
}

require_once __DIR__ . '/documentos_estilos.php';
