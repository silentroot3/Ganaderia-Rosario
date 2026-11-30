<?php
/**
 * Datos de prueba del Sprint 11 (correr una sola vez desde la terminal):
 *   php database/seed_sprint11.php
 *
 *  - 3 compras nuevas con su recepcion (una con muertos y uno que no coincide -> hoja de recepcion con regresados)
 *  - Una recepcion de hoy con bovinos en RECEP sin clasificar (incluye becerros chicos de ~95 kg)
 *  - Solicitudes de compra: pendientes, aprobada y rechazada
 *  - Alimentacion de los ultimos dias (manana y tarde) en todos los corrales con dieta
 *  - Atenciones: enfermos en cuarentena con tratamiento de varias dosis (agenda), uno que ya termino
 *    (listo para pasar al clasificador) y vacunas / vitaminas aplicadas en su corral
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo desde la terminal'); }
$_SERVER['HTTP_HOST'] = 'ganaderia.local';
require __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/asignacion_corrales.php';
require_once __DIR__ . '/../includes/dietas_lib.php';
require_once __DIR__ . '/../includes/tratamientos_lib.php';

$db = Database::getInstance()->getConnection();
if ($db->query("SELECT COUNT(*) FROM compras WHERE folio LIKE 'COMP-S11-%'")->fetchColumn()) exit("Ya se corrio el seed del sprint 11\n");

mt_srand(20261126);
$uid = fn($rol) => (int)$db->query("SELECT id FROM usuarios WHERE rol = '$rol' AND activo = 1 ORDER BY id LIMIT 1")->fetchColumn();
$admin = $uid('admin');
$recep = $uid('recepcionista') ?: $admin;
$clasif = $uid('clasificador') ?: $admin;
$vet = $uid('veterinario') ?: $admin;
$alim = $uid('alimentador') ?: $admin;
$corralId = fn($n) => (int)$db->query("SELECT id FROM corrales_todos WHERE nombre = " . $db->quote($n))->fetchColumn();
$recepM = $corralId('RECEP-1');
$recepH = $corralId('RECEP-2');

function arete() {
    global $db;
    do { $a = '2411' . str_pad((string)mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT); }
    while ($db->query("SELECT COUNT(*) FROM bovinos WHERE id_siniiga = '$a'")->fetchColumn()
        || $db->query("SELECT COUNT(*) FROM compra_bovinos WHERE numero_arete = '$a'")->fetchColumn());
    return $a;
}
function corralPorPeso($sexo, $peso) {
    global $db;
    $st = $db->prepare("SELECT id FROM corrales_todos WHERE activo = 1 AND es_hospital = 0 AND es_venta = 0 AND es_recepcion = 0
                        AND tipo IN ('Machos','Hembras') AND sexo_permitido = ? AND ? BETWEEN peso_min AND peso_max
                        AND nombre REGEXP '^[MH]-' ORDER BY id LIMIT 1");
    $st->execute([$sexo, $peso]);
    return (int)$st->fetchColumn();
}
function mov($bid, $orig, $dest, $tipo, $motivo, $usr, $fecha) {
    global $db;
    $db->prepare("INSERT INTO movimientos_bovino (bovino_id, corral_origen_id, corral_destino_id, tipo_movimiento, motivo, usuario_id, fecha) VALUES (?, ?, ?, ?, ?, ?, ?)")
       ->execute([$bid, $orig, $dest, $tipo, $motivo, $usr, $fecha]);
}

/**
 * Compra con su recepcion. $resultado[i] = 'ok' | 'muerto' | 'no_coincide'.
 * $clasificar = false deja a los vivos en RECEP sin clasificar (para el clasificador).
 * $rangos = [mesesMin, mesesMax, pesoMin, pesoMax]
 */
function compraConRecepcion($provId, $folio, $diasAtras, array $resultado, $precioKg, $clasificar = true, array $rangos = [8, 17, 175, 330]) {
    global $db, $admin, $recep, $clasif, $recepM, $recepH;
    $p = $db->query("SELECT * FROM proveedores WHERE id = " . (int)$provId)->fetch(PDO::FETCH_ASSOC);
    $fCompra = date('Y-m-d', strtotime("-" . ($diasAtras + 2) . " day"));
    $fRecep = date('Y-m-d 09:45:00', strtotime("-$diasAtras day"));
    $lineas = [];
    foreach ($resultado as $r) {
        $lineas[] = ['arete' => arete(), 'sexo' => mt_rand(0, 100) < 60 ? 'MACHO' : 'HEMBRA',
                     'meses' => mt_rand($rangos[0], $rangos[1]), 'peso' => mt_rand($rangos[2], $rangos[3]), 'r' => $r];
    }
    $pesoTot = array_sum(array_column($lineas, 'peso'));
    $db->prepare("INSERT INTO compras (folio, proveedor_id, motivo, origen_upp, origen_nombre, origen_municipio, origen_estado, cantidad_total, peso_total_compra,
                  precio_total, total_pagar, precio_por_kg, fecha_compra, fecha_llegada_estimada, fecha_llegada_real, estado, usuario_compra_id, usuario_recepcion_id, numero_reemo)
                  VALUES (?, ?, 'Engorda', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'recibida', ?, ?, ?)")
       ->execute([$folio, $provId, $p['upp'], $p['nombre'], $p['municipio'], $p['estado'], count($lineas), $pesoTot,
                  $pesoTot * $precioKg, $pesoTot * $precioKg, $precioKg, $fCompra, substr($fRecep, 0, 10), substr($fRecep, 0, 10), $admin, $recep,
                  'REEMO-' . mt_rand(100000, 999999)]);
    $cid = (int)$db->lastInsertId();
    $recFolio = 'REC-' . date('Ymd', strtotime($fRecep)) . '-S11' . strtoupper(substr(md5($folio), 0, 2));
    $db->prepare("INSERT INTO recepciones (folio, compra_id, proveedor_id, usuario_id, fecha_recepcion, cantidad_animales, placas, chofer, estado, created_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'completado', ?)")
       ->execute([$recFolio, $cid, $provId, $recep, $fRecep, count($lineas), 'GTO-' . mt_rand(100, 999) . '-C',
                  ['Ramon Perez', 'Luis Hernandez', 'Juan Ortiz'][mt_rand(0, 2)], $fRecep]);
    $rid = (int)$db->lastInsertId();

    $vivos = 0; $bajas = 0; $peso = 0; $ids = [];
    foreach ($lineas as $n => $l) {
        $db->prepare("INSERT INTO compra_bovinos (compra_id, numero_linea, numero_arete, sexo, raza, meses, peso_estimado) VALUES (?, ?, ?, ?, 'Cruzado', ?, ?)")
           ->execute([$cid, $n + 1, $l['arete'], $l['sexo'], $l['meses'], $l['peso']]);
        $cb = (int)$db->lastInsertId();
        if ($l['r'] !== 'ok') {
            $db->prepare("INSERT INTO bajas_recepcion (recepcion_id, compra_bovino_id, numero_arete, tipo, cantidad, motivo, usuario_id, created_at)
                          VALUES (?, ?, ?, ?, 1, ?, ?, ?)")
               ->execute([$rid, $cb, $l['arete'], $l['r'] === 'muerto' ? 'muerte' : 'rechazo',
                          $l['r'] === 'muerto' ? 'Llego muerto (golpe en el traslado)' : 'El arete no coincide con la guia', $recep, $fRecep]);
            $bajas++;
            continue;
        }
        $s = $l['sexo'] === 'MACHO' ? 'M' : 'H';
        $pesoReal = $l['peso'] + mt_rand(-6, 6);
        $recepCorral = $s === 'M' ? $recepM : $recepH;
        $enfermo = mt_rand(0, 100) < 8 ? 1 : 0;
        if ($clasificar) {
            $cat = categoriaPorEdadPeso($s, $l['meses'], $pesoReal);
            $dest = corralPorPeso($s, $pesoReal);
            $estado = 'en_corral';
        } else {
            $cat = 'Sin clasificar'; $dest = $recepCorral; $estado = 'recibido';
        }
        $db->prepare("INSERT INTO bovinos (compra_id, recepcion_id, id_siniiga, numero_arete_compra, sexo, raza, peso_entrada, categoria, edad_meses, fecha_edad,
                      estado, corral_id, corral_original_id, llego_enfermo, motivo_llegada, created_at) VALUES (?, ?, ?, ?, ?, 'Cruzado', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$cid, $rid, $l['arete'], $l['arete'], $s, $pesoReal, $cat, $l['meses'], substr($fRecep, 0, 10), $estado, $dest,
                      $clasificar ? $dest : null, $enfermo, $enfermo ? 'Cojea de una pata' : null, $fRecep]);
        $bid = (int)$db->lastInsertId();
        $db->prepare("UPDATE compra_bovinos SET recibido = 1, bovino_id = ?, fecha_recepcion = ? WHERE id = ?")->execute([$bid, $fRecep, $cb]);
        mov($bid, null, $recepCorral, 'recepcion', "Recepcion de compra $folio", $recep, $fRecep);
        if ($clasificar) {
            $fClas = date('Y-m-d 15:30:00', strtotime($fRecep));
            mov($bid, $recepCorral, $dest, 'clasificacion', "Clasificado como $cat", $clasif, $fClas);
            $db->prepare("INSERT INTO clasificaciones (bovino_id, sexo, peso, edad_meses, usuario_id, fecha) VALUES (?, ?, ?, ?, ?, ?)")
               ->execute([$bid, $s, $pesoReal, $l['meses'], $clasif, $fClas]);
        }
        $ids[] = $bid;
        $vivos++; $peso += $pesoReal;
    }
    $db->prepare("UPDATE recepciones SET cantidad_llegada = ?, cantidad_recibida = ?, cantidad_bajas = ?, peso_total_recibido = ? WHERE id = ?")
       ->execute([count(array_filter($resultado, fn($r) => $r !== 'no_coincide')), $vivos, $bajas, $peso, $rid]);
    return [$cid, $rid, $ids, $recFolio];
}

$db->beginTransaction();
try {
    // 1) Compras y recepciones
    $r1 = array_fill(0, 15, 'ok'); $r1[3] = 'muerto'; $r1[9] = 'no_coincide';
    [, , , $f1] = compraConRecepcion(7, 'COMP-S11-SANTARITA', 12, $r1, 83);
    $r2 = array_fill(0, 10, 'ok');
    compraConRecepcion(8, 'COMP-S11-ALAMOS', 6, $r2, 85);
    // Hoy: becerros chicos aun en RECEP, el clasificador los asigna (rangos 4-7 meses, 85-160 kg)
    $r3 = array_fill(0, 8, 'ok'); $r3[5] = 'muerto';
    [, , $sinClasificar, $f3] = compraConRecepcion(4, 'COMP-S11-SANISIDRO', 0, $r3, 90, false, [4, 7, 85, 160]);
    foreach ([[$f1, 2, 'Rancho Santa Rita'], [$f3, 1, 'Rancho San Isidro']] as [$fo, $n, $rancho]) {
        crearAlerta('baja_recepcion', "Recepcion $fo ($rancho): $n bovino(s) no se recibieron y se regresan. Imprime la hoja de recepcion para el chofer.", 'admin');
    }
    crearAlerta('bovinos_por_clasificar', count($sinClasificar) . " becerros de la recepcion $f3 estan en RECEP: pesalos y asignales corral.", 'clasificador');
    echo "Compras/recepciones: 3 (" . count($sinClasificar) . " bovinos sin clasificar en RECEP)\n";

    // Ocupacion real de cada corral
    $db->exec("UPDATE corrales_todos c SET ocupacion_actual = (SELECT COUNT(*) FROM bovinos b WHERE b.corral_id = c.id AND b.estado NOT IN ('vendido','muerto','devuelto'))");

    // 2) Solicitudes de compra
    $ing = $db->query("SELECT id, nombre FROM ingredientes WHERE activo = 1 ORDER BY id LIMIT 3")->fetchAll(PDO::FETCH_ASSOC);
    $sol = [
        ['medicamento', 6, null, 500, 'ml', 'alta', 'Se esta acabando la penicilina', 'pendiente', $vet, null],
        ['medicamento', 1, null, 1000, 'ml', 'normal', 'Vacunacion del lote nuevo', 'pendiente', $vet, null],
        ['alimento', null, $ing[0]['id'] ?? null, 3000, 'kg', 'urgente', 'Alcanza para 4 dias', 'pendiente', $alim, null],
        ['alimento', null, $ing[1]['id'] ?? null, 1500, 'kg', 'normal', 'Reponer inventario', 'aprobada', $alim, 'Aprobado, se pide el lunes'],
        ['medicamento', 7, null, 300, 'ml', 'normal', 'Vitaminas para los que llegaron flacos', 'rechazada', $vet, 'Todavia hay suficiente en existencia'],
    ];
    foreach ($sol as [$tipo, $med, $ingId, $cant, $uni, $urg, $mot, $est, $quien, $resp]) {
        if ($tipo === 'alimento' && !$ingId) continue;
        $db->prepare("INSERT INTO solicitudes_compra (folio, tipo, medicamento_id, ingrediente_id, cantidad, unidad, urgencia, motivo, estado, rol_recibe, solicitante_id,
                      respuesta_admin, resuelto_por, fecha_resolucion) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute(['TMP' . bin2hex(random_bytes(4)), $tipo, $med, $ingId, $cant, $uni, $urg, $mot, $est, $tipo === 'medicamento' ? 'veterinario' : 'alimentador',
                      $quien, $resp, $resp ? $admin : null, $resp ? date('Y-m-d H:i:s') : null]);
        $sid = (int)$db->lastInsertId();
        $db->prepare("UPDATE solicitudes_compra SET folio = ? WHERE id = ?")->execute(['SOL-' . str_pad($sid, 5, '0', STR_PAD_LEFT), $sid]);
        if ($est === 'pendiente') crearAlerta('solicitud_compra', "Nueva solicitud SOL-" . str_pad($sid, 5, '0', STR_PAD_LEFT) . ": $mot", 'admin', null, null, null, ['solicitud_id' => $sid]);
    }
    echo "Solicitudes: " . count($sol) . "\n";

    // 3) Alimentacion: dias que faltan hasta ayer, manana y tarde
    $ultima = $db->query("SELECT MAX(fecha) FROM alimentaciones")->fetchColumn() ?: date('Y-m-d', strtotime('-4 day'));
    $raciones = array_filter(racionesCorrales($db), fn($f) => $f['dieta_usar'] && $f['kg_dia'] > 0);
    $nA = 0;
    for ($d = strtotime($ultima . ' +1 day'); $d < strtotime('today'); $d += 86400) {
        foreach ($raciones as $f) {
            foreach (['mañana' => [$f['kg_manana'], '07:30:00'], 'tarde' => [$f['kg_tarde'], '16:00:00']] as $hor => [$kg, $hora]) {
                if ($kg <= 0) continue;
                $real = max(1, round($kg * mt_rand(95, 104) / 100));
                $db->prepare("INSERT INTO alimentaciones (corral_id, dieta_id, cantidad_kg, kg_esperado, peso_corral, horario, usuario_id, fecha, hora, observaciones, created_at)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Reparto por lote', ?)")
                   ->execute([$f['id'], $f['dieta_usar']['id'], $real, $kg, $f['peso_total'], $hor, $alim, date('Y-m-d', $d), $hora, date('Y-m-d', $d) . ' ' . $hora]);
                $nA++;
            }
        }
    }
    echo "Alimentaciones: $nA\n";
    $db->commit();
} catch (Exception $e) {
    if ($db->inTransaction()) $db->rollBack();
    exit('ERROR: ' . $e->getMessage() . "\n");
}

// 4) Atenciones del veterinario (con las reglas del sistema: curativos -> cuarentena)
$_SESSION['user_id'] = $vet; $_SESSION['rol'] = 'veterinario';
$sanos = $db->query("SELECT b.id, b.corral_id FROM bovinos b JOIN corrales c ON c.id = b.corral_id
                     WHERE b.estado = 'en_corral' AND b.en_hospital = 0 AND c.es_hospital = 0 AND c.es_recepcion = 0 AND c.es_venta = 0
                     AND c.nombre REGEXP '^[MHN]-' AND NOT EXISTS (SELECT 1 FROM carrito_venta cv WHERE cv.bovino_id = b.id)
                     ORDER BY RAND(11) LIMIT 18")->fetchAll(PDO::FETCH_ASSOC);
$enfermos = [
    ['Neumonia: tos y moco', 5, 10, 5, 24],
    ['Pododermatitis (cojera)', 6, 8, 3, 24],
    ['Diarrea con fiebre', 10, 6, 4, 24],
    ['Herida infectada en el costado', 6, 8, 3, 48],
];
$hosp = function () use ($db) {
    return $db->query("SELECT * FROM corrales WHERE es_hospital = 1 AND estado != 'Mantenimiento' AND ocupacion_actual < capacidad_maxima ORDER BY ocupacion_actual, id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
};
$i = 0; $nE = 0; $nP = 0;
foreach ($enfermos as [$diag, $med, $ml, $nd, $int]) {
    $b = $sanos[$i++] ?? null; if (!$b) break;
    $h = $hosp(); if (!$h) break;
    $db->beginTransaction();
    moverBovinoACorral($db, $b['id'], $h['id'], $vet, 'hospital', "Enfermo, a cuarentena: $diag", false);
    $db->prepare("UPDATE bovinos SET en_hospital = 1, motivo_hospital = ?, fecha_entrada_hospital = NOW() - INTERVAL 1 DAY, estado = 'en_cuarentena', corral_original_id = ? WHERE id = ?")
       ->execute([$diag, $b['corral_id'], $b['id']]);
    registrarTratamiento($b['id'], $med, $ml, 'Intramuscular', $diag, 'Revisar temperatura diario', $vet, null, $nd, $int);
    $db->commit();
    $nE++;
}
// Uno que ya termino su medicamento (1 sola dosis): listo para "Pasar al clasificador"
if (($b = $sanos[$i++] ?? null) && ($h = $hosp())) {
    $db->beginTransaction();
    moverBovinoACorral($db, $b['id'], $h['id'], $vet, 'hospital', 'Enfermo, a cuarentena: fiebre', false);
    $db->prepare("UPDATE bovinos SET en_hospital = 1, motivo_hospital = 'Fiebre (ya mejoro)', fecha_entrada_hospital = NOW() - INTERVAL 3 DAY, estado = 'en_cuarentena', corral_original_id = ? WHERE id = ?")
       ->execute([$b['corral_id'], $b['id']]);
    registrarTratamiento($b['id'], 10, 7, 'Intramuscular', 'Fiebre', 'Dosis unica', $vet, null, 1, 24);
    $db->commit();
    $nE++;
}
// Preventivos en su corral (no se mueven)
foreach (array_slice($sanos, $i, 10) as $k => $b) {
    $med = [1, 3, 4, 7, 8][$k % 5];
    registrarTratamiento($b['id'], $med, [1 => 2, 3 => 5, 4 => 3, 7 => 5, 8 => 5][$med], $med === 4 ? 'Subcutanea' : 'Intramuscular',
                         'Preventivo del lote', 'Aplicado en su corral', $vet, null, 1, 24);
    $nP++;
}
$db->exec("UPDATE corrales_todos c SET ocupacion_actual = (SELECT COUNT(*) FROM bovinos b WHERE b.corral_id = c.id AND b.estado NOT IN ('vendido','muerto','devuelto'))");
echo "Atenciones: $nE enfermos en cuarentena, $nP preventivos en su corral\nListo.\n";
