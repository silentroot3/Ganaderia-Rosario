<?php
/**
 * Datos de prueba Sprint 10 (correr una sola vez):  php database/seed_sprint10_compras_ventas.php
 *  - Compradores con todos sus datos (para la hoja de venta y la guia; se autollenan si vuelven a comprar)
 *  - 4 compras de ganado ya recibidas (con su recepcion, bovinos clasificados en corrales y algun baja simple)
 *  - 9 ventas ya autorizadas en los ultimos 2 meses (clientes que repiten), con bovinos de varios corrales
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo desde la terminal'); }
$_SERVER['HTTP_HOST'] = 'ganaderia.local';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
require __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/asignacion_corrales.php';
require_once __DIR__ . '/../includes/ventas_lib.php';

$db = Database::getInstance()->getConnection();
if ($db->query("SELECT COUNT(*) FROM compras WHERE folio LIKE 'COMP-S10-%'")->fetchColumn()) exit("Ya se corrio el seed del sprint 10\n");
mt_srand(20261125);
$admin = 1;
$recep = (int)($db->query("SELECT id FROM usuarios WHERE rol = 'recepcionista' LIMIT 1")->fetchColumn() ?: 1);
$clasif = (int)($db->query("SELECT id FROM usuarios WHERE rol = 'clasificador' LIMIT 1")->fetchColumn() ?: 1);
$vendedores = $db->query("SELECT id FROM usuarios WHERE rol = 'vendedor' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN) ?: [1];

function arete10() {
    global $db;
    do { $a = '2410' . str_pad((string)mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT); }
    while ($db->query("SELECT COUNT(*) FROM bovinos WHERE id_siniiga = '$a'")->fetchColumn()
        || $db->query("SELECT COUNT(*) FROM compra_bovinos WHERE numero_arete = '$a'")->fetchColumn());
    return $a;
}
function corral10($sexo, $peso) {
    global $db;
    $st = $db->prepare("SELECT id FROM corrales_todos WHERE activo = 1 AND es_hospital = 0 AND es_venta = 0 AND es_recepcion = 0
                        AND tipo IN ('Machos','Hembras') AND sexo_permitido = ? AND ? BETWEEN peso_min AND peso_max ORDER BY id LIMIT 1");
    $st->execute([$sexo, $peso]);
    return (int)$st->fetchColumn();
}
function mov10($bid, $o, $d, $tipo, $motivo, $u, $f) {
    global $db;
    $db->prepare("INSERT INTO movimientos_bovino (bovino_id, corral_origen_id, corral_destino_id, tipo_movimiento, motivo, usuario_id, fecha) VALUES (?, ?, ?, ?, ?, ?, ?)")
       ->execute([$bid, $o, $d, $tipo, $motivo, $u, $f]);
}

$db->beginTransaction();
try {
    // 1) Compradores con sus datos completos
    $clientes = [
        ['Carnes Selectas del Bajío S.A. de C.V.', 'CSB0904157H2', null, '11-020-0345-001', 'Rancho San Rafael', '462 625 1840', 'compras@carnesbajio.mx', 'Av. Industrial 455, Col. Las Huertas', 'Irapuato', 'Irapuato', 'Guanajuato', '36550'],
        ['José Luis Hernández Ramírez', 'HERJ760312QK8', 'HERJ760312HQTRMS04', '22-014-0098-003', 'Rancho El Encino', '442 218 6623', null, 'Domicilio conocido S/N', 'La Griega', 'El Marqués', 'Querétaro', '76240'],
        ['Engordas Los Altos S.P.R. de R.L.', 'ELA120618MN3', null, '14-093-0211-002', 'Engorda Los Altos', '378 781 4410', 'ventas@engordaslosaltos.com', 'Carretera Tepatitlán-Arandas Km 12', 'San José de Gracia', 'Tepatitlán de Morelos', 'Jalisco', '47600'],
        ['María Guadalupe Torres Medina', 'TOMG820905LD1', 'TOMG820905MSPRDD07', '24-011-0154-001', 'Rancho La Cañada', '481 382 0975', null, 'Calle Hidalgo 12', 'Tamasopo', 'Tamasopo', 'San Luis Potosí', '79650'],
        ['Rastro TIF Huasteca S.A. de C.V.', 'RTH0510034B9', null, '30-189-0007-001', 'Rastro TIF Huasteca', '789 893 2201', 'recepcion@tifhuasteca.mx', 'Libramiento Poniente 1200', 'Tuxpan', 'Tuxpan', 'Veracruz', '92800'],
        ['Ganadera Hermanos Castillo', 'GHC150220RT5', null, '28-021-0333-004', 'Rancho Los Castillo', '831 234 5566', null, 'Ejido Nuevo Progreso, Lote 7', 'Nuevo Progreso', 'El Mante', 'Tamaulipas', '89880'],
    ];
    $compradorIds = [];
    $ins = $db->prepare("INSERT INTO compradores (nombre, rfc, curp, upp, predio, telefono, email, direccion, localidad, municipio, estado, cp) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    foreach ($clientes as $c) {
        $q = $db->prepare("SELECT id FROM compradores WHERE nombre = ?");
        $q->execute([$c[0]]);
        if (!($id = $q->fetchColumn())) { $ins->execute($c); $id = $db->lastInsertId(); }
        $compradorIds[] = (int)$id;
    }
    // Los que ya existian: completar sus datos
    $db->exec("UPDATE compradores SET upp = COALESCE(upp, '11-007-0420-002'), predio = COALESCE(predio, 'Rastro Municipal'), direccion = COALESCE(direccion, 'Prolongación Juárez 300'),
               localidad = COALESCE(localidad, 'León'), municipio = COALESCE(municipio, 'León'), estado = COALESCE(estado, 'Guanajuato'), cp = COALESCE(cp, '37000') WHERE nombre = 'Rastro Municipal de Prueba'");
    $db->exec("UPDATE compradores SET upp = COALESCE(upp, '19-039-0812-001'), predio = COALESCE(predio, 'Planta Carnes del Norte'), direccion = COALESCE(direccion, 'Av. Ruiz Cortines 2500'),
               localidad = COALESCE(localidad, 'Monterrey'), municipio = COALESCE(municipio, 'Monterrey'), estado = COALESCE(estado, 'Nuevo León'), cp = COALESCE(cp, '64000') WHERE nombre = 'Carnes del Norte SA'");
    echo count($compradorIds) . " compradores con datos completos\n";

    // 2) Compras ya recibidas
    $compras = [[2, 75, 78, 14], [3, 58, 80, 12], [4, 40, 82, 15], [6, 24, 84, 13]];   // proveedor, dias atras, $/kg, cabezas
    foreach ($compras as $n => [$prov, $dias, $pkg, $cab]) {
        $p = $db->query("SELECT * FROM proveedores WHERE id = $prov")->fetch(PDO::FETCH_ASSOC);
        $fRec = date('Y-m-d 09:45:00', strtotime("-$dias day"));
        $lineas = [];
        for ($i = 0; $i < $cab; $i++) $lineas[] = ['a' => arete10(), 's' => mt_rand(0, 100) < 60 ? 'MACHO' : 'HEMBRA', 'm' => mt_rand(8, 16), 'p' => mt_rand(180, 320)];
        $baja = $n % 2 === 0 ? mt_rand(0, $cab - 1) : -1;   // en la mitad de las compras llega 1 muerto (solo se registra)
        $kg = array_sum(array_column($lineas, 'p'));
        $folio = 'COMP-S10-' . ($n + 1);
        $db->prepare("INSERT INTO compras (folio, numero_reemo, proveedor_id, motivo, origen_upp, origen_nombre, origen_municipio, origen_estado, cantidad_total, peso_total_compra,
                      precio_total, total_pagar, precio_por_kg, fecha_compra, fecha_llegada_estimada, fecha_llegada_real, estado, usuario_compra_id, usuario_recepcion_id)
                      VALUES (?, ?, ?, 'Engorda', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'recibida', ?, ?)")
           ->execute([$folio, 'REEMO-' . mt_rand(100000, 999999), $prov, $p['upp'], $p['nombre'], $p['municipio'], $p['estado'], $cab, $kg, $kg * $pkg, $kg * $pkg, $pkg,
                      date('Y-m-d', strtotime("-" . ($dias + 3) . " day")), substr($fRec, 0, 10), substr($fRec, 0, 10), $admin, $recep]);
        $cid = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO recepciones (folio, compra_id, proveedor_id, usuario_id, fecha_recepcion, cantidad_animales, cantidad_llegada, cantidad_recibida, cantidad_bajas,
                      peso_total_recibido, placas, chofer, estado, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 'completado', ?)")
           ->execute(['REC-' . date('Ymd', strtotime($fRec)) . '-S10' . ($n + 1), $cid, $prov, $recep, $fRec, $cab, $cab, $cab - ($baja >= 0 ? 1 : 0), $baja >= 0 ? 1 : 0,
                      strtoupper(substr($p['estado'] ?? 'SLP', 0, 3)) . '-' . mt_rand(100, 999) . '-' . chr(65 + $n), ['Ramón Ortiz', 'Felipe Cruz', 'Arturo Salas', 'Hugo Medina'][$n], $fRec]);
        $rid = (int)$db->lastInsertId();
        $pesoRec = 0;
        foreach ($lineas as $k => $l) {
            $db->prepare("INSERT INTO compra_bovinos (compra_id, numero_linea, numero_arete, sexo, raza, meses, peso_estimado) VALUES (?, ?, ?, ?, 'Cruzado', ?, ?)")
               ->execute([$cid, $k + 1, $l['a'], $l['s'], $l['m'], $l['p']]);
            $cb = (int)$db->lastInsertId();
            if ($k === $baja) {
                $db->prepare("INSERT INTO bajas_recepcion (recepcion_id, compra_bovino_id, numero_arete, tipo, cantidad, motivo, usuario_id, created_at) VALUES (?, ?, ?, 'muerte', 1, 'Muerte en traslado', ?, ?)")
                   ->execute([$rid, $cb, $l['a'], $recep, $fRec]);
                continue;
            }
            $s = $l['s'] === 'MACHO' ? 'M' : 'H';
            $pr = $l['p'] + mt_rand(-6, 6);
            $cat = categoriaPorEdadPeso($s, $l['m'], $pr);
            $dest = corral10($s, $pr);
            $recepC = (int)$db->query("SELECT id FROM corrales_todos WHERE nombre = '" . ($s === 'M' ? 'RECEP-1' : 'RECEP-2') . "'")->fetchColumn();
            $db->prepare("INSERT INTO bovinos (compra_id, recepcion_id, id_siniiga, numero_arete_compra, sexo, raza, peso_entrada, categoria, edad_meses, fecha_edad, estado, corral_id, corral_original_id, created_at)
                          VALUES (?, ?, ?, ?, ?, 'Cruzado', ?, ?, ?, ?, 'en_corral', ?, ?, ?)")
               ->execute([$cid, $rid, $l['a'], $l['a'], $s, $pr, $cat, $l['m'], substr($fRec, 0, 10), $dest, $dest, $fRec]);
            $bid = (int)$db->lastInsertId();
            $db->prepare("UPDATE compra_bovinos SET recibido = 1, bovino_id = ?, fecha_recepcion = ? WHERE id = ?")->execute([$bid, $fRec, $cb]);
            mov10($bid, null, $recepC, 'recepcion', "Recepcion de compra $folio", $recep, $fRec);
            $fC = date('Y-m-d 16:00:00', strtotime($fRec));
            mov10($bid, $recepC, $dest, 'clasificacion', "Clasificado como $cat", $clasif, $fC);
            $db->prepare("INSERT INTO clasificaciones (bovino_id, sexo, peso, edad_meses, usuario_id, fecha) VALUES (?, ?, ?, ?, ?, ?)")->execute([$bid, $s, $pr, $l['m'], $clasif, $fC]);
            // repesajes cada 15 dias con ganancia normal
            $peso = $pr;
            for ($d = 15; $d < $dias; $d += 15) {
                $g = mt_rand(85, 130) / 100; $peso += 15 * $g;
                $db->prepare("INSERT INTO pesajes (bovino_id, peso, fecha, hora, gdp, usuario_id, observaciones) VALUES (?, ?, ?, '08:15:00', ?, ?, 'Repesaje en corral')")
                   ->execute([$bid, round($peso, 1), date('Y-m-d', strtotime("$fRec +$d day")), $g, $clasif]);
            }
            $pesoRec += $pr;
        }
        $db->prepare("UPDATE recepciones SET peso_total_recibido = ? WHERE id = ?")->execute([$pesoRec, $rid]);
    }
    echo count($compras) . " compras recibidas\n";

    // 3) Ventas autorizadas en los ultimos 2 meses (de varios corrales; clientes que repiten)
    $todosClientes = $db->query("SELECT * FROM compradores WHERE activo = 1")->fetchAll(PDO::FETCH_ASSOC);
    $porId = array_column($todosClientes, null, 'id');
    $plan = [[52, 0, 6], [45, 1, 4], [38, 2, 8], [31, 0, 5], [24, 3, 3], [17, 4, 10], [12, 2, 6], [7, 1, 4], [3, 5, 5]];   // dias atras, cliente, cabezas
    $ivaPct = (float)configValor('iva', 0);
    $nV = 0;
    foreach ($plan as $k => [$dias, $ci, $cab]) {
        $fecha = date('Y-m-d', strtotime("-$dias day"));
        $cl = $porId[$compradorIds[$ci]];
        // los mas pesados que ya llevaban 30+ dias en el rancho a esa fecha, de cualquier corral normal
        $st = $db->prepare("SELECT b.id, b.corral_id, b.edad_meses, b.fecha_edad, " . sqlPesoActual('b') . " AS peso FROM bovinos b
                            JOIN corrales_todos c ON c.id = b.corral_id
                            WHERE b.estado = 'en_corral' AND b.en_hospital = 0 AND c.es_hospital = 0 AND c.es_recepcion = 0 AND c.es_venta = 0
                              AND DATE(b.created_at) <= DATE_SUB(?, INTERVAL 30 DAY) AND b.id NOT IN (SELECT bovino_id FROM carrito_venta)
                            ORDER BY peso DESC LIMIT $cab");
        $st->execute([$fecha]);
        $bovs = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$bovs) continue;
        $pkg = [88, 89, 87, 90, 91, 89, 92, 90, 93][$k];
        $vend = $vendedores[$k % count($vendedores)];
        $sub = 0; $filas = [];
        foreach ($bovs as $b) { $p = round((float)$b['peso'] + mt_rand(-4, 6), 1); $filas[] = [$b, $p, round($p * $pkg, 2)]; $sub += round($p * $pkg, 2); }
        $iva = round($sub * $ivaPct / 100, 2);
        $hora = sprintf('%02d:%02d:00', mt_rand(9, 15), mt_rand(0, 59));
        $db->prepare("INSERT INTO ventas (folio, comprador_id, fecha, hora, subtotal, iva, total, factura, guia_senasica, motivo_movilizacion, destino_upp, destino_predio, destino_domicilio,
                      destino_localidad, destino_municipio, destino_estado, transporte_vehiculo, transporte_placas, transporte_chofer, enviada_at, autorizado_por, fecha_autorizacion, estado, usuario_id, created_at)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'activa', ?, ?)")
           ->execute(['TMP' . bin2hex(random_bytes(4)), $cl['id'], $fecha, $hora, $sub, $iva, $sub + $iva, 'GER-' . str_replace('-', '', $fecha) . '-' . str_replace(':', '', $hora),
                      'REEMO-V' . mt_rand(100000, 999999), stripos($cl['nombre'], 'rastro') !== false ? 'Sacrificio' : 'Engorda',
                      $cl['upp'], $cl['predio'], $cl['direccion'], $cl['localidad'], $cl['municipio'], $cl['estado'],
                      ['Kenworth T800 jaula ganadera', 'International 4300 redilas', 'Ford F-450 con remolque'][$k % 3], 'GTO-' . mt_rand(1000, 9999) . '-' . chr(65 + $k),
                      ['Raúl Pérez', 'Sergio Luna', 'Daniel Ríos'][$k % 3], "$fecha $hora", $admin, "$fecha " . sprintf('%02d:30:00', min(17, (int)substr($hora, 0, 2) + 1)), $vend, "$fecha $hora"]);
        $vid = (int)$db->lastInsertId();
        $db->prepare("UPDATE ventas SET folio = ? WHERE id = ?")->execute(['VTA-' . str_replace('-', '', $fecha) . '-' . str_pad($vid, 4, '0', STR_PAD_LEFT), $vid]);
        foreach ($filas as [$b, $p, $s]) {
            $db->prepare("INSERT INTO detalle_ventas (venta_id, bovino_id, peso_final, precio_kg, subtotal) VALUES (?, ?, ?, ?, ?)")->execute([$vid, $b['id'], $p, $pkg, $s]);
            $db->prepare("INSERT INTO pesajes (bovino_id, peso, fecha, hora, usuario_id, observaciones) VALUES (?, ?, ?, ?, ?, 'Peso final de venta')")->execute([$b['id'], $p, $fecha, $hora, $vend]);
            $edad = $b['edad_meses'] !== null ? edadVenta($b['edad_meses'], $b['fecha_edad'], $fecha) : null;
            $db->prepare("UPDATE bovinos SET estado = 'vendido', corral_id = NULL, fecha_salida = ?, edad_meses = COALESCE(?, edad_meses), fecha_edad = ? WHERE id = ?")
               ->execute(["$fecha $hora", $edad, $fecha, $b['id']]);
            mov10($b['id'], $b['corral_id'], null, 'venta', 'Venta', $admin, "$fecha $hora");
            // un animal vendido ya no tiene pesajes despues de la fecha de venta
            $db->prepare("DELETE FROM pesajes WHERE bovino_id = ? AND fecha > ?")->execute([$b['id'], $fecha]);
        }
        $nV++;
    }
    echo "$nV ventas autorizadas\n";

    $db->exec("UPDATE corrales_todos c SET ocupacion_actual = (SELECT COUNT(*) FROM bovinos b WHERE b.corral_id = c.id AND b.estado NOT IN ('vendido','muerto','devuelto'))");
    $db->commit();
} catch (Exception $e) {
    if ($db->inTransaction()) $db->rollBack();
    exit('ERROR: ' . $e->getMessage() . "\n");
}
echo "Listo.\n";
