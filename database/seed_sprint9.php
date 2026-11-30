<?php
/**
 * Datos de prueba del Sprint 9 (correr una sola vez desde la terminal):
 *   php database/seed_sprint9.php
 *
 *  - Novillos (castrados) separados en su corral N-1
 *  - Compra de Rancho Las Palmas: 20 bovinos, 2 llegaron muertos y 1 no coincide -> recepcion PENDIENTE (sin acuerdo)
 *  - Compra de Ganaderia El Mezquite: 12 bovinos, 1 muerto ya en reposicion (el reemplazo llega en 2 dias)
 *  - Algunos bovinos que casi no ganan peso (lista de venta rapida / sacrificio)
 *  - Pedido de alimento y de medicamento en camino (el alimentador / veterinario solo marcan "Ya llego")
 *  - Todos los corrales con animales con dieta asignada
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo desde la terminal'); }
$_SERVER['HTTP_HOST'] = 'ganaderia.local';
require __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/asignacion_corrales.php';
require_once __DIR__ . '/../includes/dietas_lib.php';
require_once __DIR__ . '/../includes/pedidos_lib.php';
require_once __DIR__ . '/../includes/reposiciones_lib.php';

$db = Database::getInstance()->getConnection();
if ($db->query("SELECT COUNT(*) FROM compras WHERE folio LIKE 'COMP-S9-%'")->fetchColumn()) exit("Ya se corrio el seed del sprint 9\n");

mt_srand(20261124);
$admin = (int)$db->query("SELECT id FROM usuarios WHERE rol = 'admin' ORDER BY id LIMIT 1")->fetchColumn();
$recep = (int)($db->query("SELECT id FROM usuarios WHERE rol = 'recepcionista' ORDER BY id LIMIT 1")->fetchColumn() ?: $admin);
$clasif = (int)($db->query("SELECT id FROM usuarios WHERE rol = 'clasificador' ORDER BY id LIMIT 1")->fetchColumn() ?: $admin);
$corralId = fn($n) => (int)$db->query("SELECT id FROM corrales_todos WHERE nombre = " . $db->quote($n))->fetchColumn();
$recepM = $corralId('RECEP-1');
$n1 = $corralId('N-1');

function arete() {
    global $db;
    do { $a = '2409' . str_pad((string)mt_rand(0, 99999999), 8, '0', STR_PAD_LEFT); }
    while ($db->query("SELECT COUNT(*) FROM bovinos WHERE id_siniiga = '$a'")->fetchColumn()
        || $db->query("SELECT COUNT(*) FROM compra_bovinos WHERE numero_arete = '$a'")->fetchColumn());
    return $a;
}
function corralPorPeso($sexo, $peso) {
    global $db;
    $st = $db->prepare("SELECT id FROM corrales_todos WHERE activo = 1 AND es_hospital = 0 AND es_venta = 0 AND es_recepcion = 0
                        AND tipo IN ('Machos','Hembras') AND sexo_permitido = ? AND ? BETWEEN peso_min AND peso_max ORDER BY id LIMIT 1");
    $st->execute([$sexo, $peso]);
    return (int)$st->fetchColumn();
}
function mov($bid, $orig, $dest, $tipo, $motivo, $usr, $fecha) {
    global $db;
    $db->prepare("INSERT INTO movimientos_bovino (bovino_id, corral_origen_id, corral_destino_id, tipo_movimiento, motivo, usuario_id, fecha) VALUES (?, ?, ?, ?, ?, ?, ?)")
       ->execute([$bid, $orig, $dest, $tipo, $motivo, $usr, $fecha]);
}

/**
 * Crea una compra con su recepcion. $resultado[i] = 'ok' | 'muerto' | 'no_coincide'
 * @return array [compra_id, recepcion_id, lineas]
 */
function compraConRecepcion($provId, $folio, $diasAtras, array $resultado, $precioKg) {
    global $db, $admin, $recep, $clasif, $recepM;
    $p = $db->query("SELECT * FROM proveedores WHERE id = " . (int)$provId)->fetch(PDO::FETCH_ASSOC);
    $fCompra = date('Y-m-d', strtotime("-" . ($diasAtras + 2) . " day"));
    $fRecep = date('Y-m-d 10:30:00', strtotime("-$diasAtras day"));
    $lineas = [];
    foreach ($resultado as $i => $r) {
        $sexo = mt_rand(0, 100) < 65 ? 'MACHO' : 'HEMBRA';
        $lineas[] = ['arete' => arete(), 'sexo' => $sexo, 'meses' => mt_rand(8, 17), 'peso' => mt_rand(175, 330), 'r' => $r];
    }
    $pesoTot = array_sum(array_column($lineas, 'peso'));
    $db->prepare("INSERT INTO compras (folio, proveedor_id, motivo, origen_upp, origen_nombre, origen_municipio, origen_estado, cantidad_total, peso_total_compra,
                  precio_total, total_pagar, precio_por_kg, fecha_compra, fecha_llegada_estimada, fecha_llegada_real, estado, usuario_compra_id, usuario_recepcion_id)
                  VALUES (?, ?, 'Engorda', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'recibida', ?, ?)")
       ->execute([$folio, $provId, $p['upp'], $p['nombre'], $p['municipio'], $p['estado'], count($lineas), $pesoTot,
                  $pesoTot * $precioKg, $pesoTot * $precioKg, $precioKg, $fCompra, substr($fRecep, 0, 10), substr($fRecep, 0, 10), $admin, $recep]);
    $cid = (int)$db->lastInsertId();
    $recFolio = 'REC-' . date('Ymd', strtotime($fRecep)) . '-S9' . strtoupper(substr(md5($folio), 0, 2));
    $db->prepare("INSERT INTO recepciones (folio, compra_id, proveedor_id, usuario_id, fecha_recepcion, cantidad_animales, placas, chofer, estado, created_at)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'completado', ?)")
       ->execute([$recFolio, $cid, $provId, $recep, $fRecep, count($lineas), 'SLP-' . mt_rand(100, 999) . '-B', 'Jose Martinez', $fRecep]);
    $rid = (int)$db->lastInsertId();

    $vivos = 0; $bajas = 0; $peso = 0;
    foreach ($lineas as $n => &$l) {
        $db->prepare("INSERT INTO compra_bovinos (compra_id, numero_linea, numero_arete, sexo, raza, meses, peso_estimado) VALUES (?, ?, ?, ?, 'Cruzado', ?, ?)")
           ->execute([$cid, $n + 1, $l['arete'], $l['sexo'], $l['meses'], $l['peso']]);
        $l['cb'] = (int)$db->lastInsertId();
        if ($l['r'] !== 'ok') {
            $db->prepare("INSERT INTO bajas_recepcion (recepcion_id, compra_bovino_id, numero_arete, tipo, cantidad, motivo, estado, valor, usuario_id, created_at)
                          VALUES (?, ?, ?, ?, 1, ?, 'pendiente', ?, ?, ?)")
               ->execute([$rid, $l['cb'], $l['arete'], $l['r'] === 'muerto' ? 'muerte' : 'rechazo',
                          $l['r'] === 'muerto' ? 'Muerte en traslado' : 'No coincide el arete', round($l['peso'] * $precioKg, 2), $recep, $fRecep]);
            $l['baja'] = (int)$db->lastInsertId();
            $bajas++;
            continue;
        }
        $s = $l['sexo'] === 'MACHO' ? 'M' : 'H';
        $pesoReal = $l['peso'] + mt_rand(-8, 8);
        $cat = categoriaPorEdadPeso($s, $l['meses'], $pesoReal);
        $dest = corralPorPeso($s, $pesoReal);
        $recepCorral = $s === 'M' ? $recepM : (int)$db->query("SELECT id FROM corrales_todos WHERE nombre = 'RECEP-2'")->fetchColumn();
        $db->prepare("INSERT INTO bovinos (compra_id, recepcion_id, id_siniiga, numero_arete_compra, sexo, raza, peso_entrada, categoria, edad_meses, fecha_edad,
                      estado, corral_id, corral_original_id, created_at) VALUES (?, ?, ?, ?, ?, 'Cruzado', ?, ?, ?, ?, 'en_corral', ?, ?, ?)")
           ->execute([$cid, $rid, $l['arete'], $l['arete'], $s, $pesoReal, $cat, $l['meses'], substr($fRecep, 0, 10), $dest, $dest, $fRecep]);
        $bid = (int)$db->lastInsertId();
        $db->prepare("UPDATE compra_bovinos SET recibido = 1, bovino_id = ?, fecha_recepcion = ? WHERE id = ?")->execute([$bid, $fRecep, $l['cb']]);
        mov($bid, null, $recepCorral, 'recepcion', "Recepcion de compra $folio", $recep, $fRecep);
        $fClas = date('Y-m-d 16:00:00', strtotime($fRecep));
        mov($bid, $recepCorral, $dest, 'clasificacion', "Clasificado como $cat", $clasif, $fClas);
        $db->prepare("INSERT INTO clasificaciones (bovino_id, sexo, peso, edad_meses, usuario_id, fecha) VALUES (?, ?, ?, ?, ?, ?)")
           ->execute([$bid, $s, $pesoReal, $l['meses'], $clasif, $fClas]);
        // Repesaje a los 14 dias (si ya pasaron): ganancia normal ~1 kg/dia
        if ($diasAtras >= 15) {
            $ganancia = mt_rand(80, 125) / 100;
            $db->prepare("INSERT INTO pesajes (bovino_id, peso, fecha, hora, gdp, usuario_id, observaciones) VALUES (?, ?, ?, '08:30:00', ?, ?, 'Repesaje en corral')")
               ->execute([$bid, round($pesoReal + 14 * $ganancia, 1), date('Y-m-d', strtotime($fRecep . ' +14 day')), $ganancia, $clasif]);
        }
        $l['bovino_id'] = $bid;
        $vivos++; $peso += $pesoReal;
    }
    unset($l);
    $db->prepare("UPDATE recepciones SET cantidad_llegada = ?, cantidad_recibida = ?, cantidad_bajas = ?, peso_total_recibido = ? WHERE id = ?")
       ->execute([count(array_filter($resultado, fn($r) => $r !== 'no_coincide')), $vivos, $bajas, $peso, $rid]);
    return [$cid, $rid, $lineas, $recFolio];
}

$db->beginTransaction();
try {
    // 1) Novillos en su propio corral (N-1): el que estaba mezclado con toretes y 4 toretes que se castraron
    $nov = $db->query("SELECT * FROM bovinos WHERE sexo = 'M' AND (castrado = 1 OR categoria = 'Novillo') AND estado = 'en_corral' AND corral_id <> $n1")->fetchAll(PDO::FETCH_ASSOC);
    $cast = $db->query("SELECT * FROM bovinos WHERE categoria = 'Torete' AND estado = 'en_corral' AND en_hospital = 0
                        AND corral_id IN (SELECT id FROM corrales_todos WHERE nombre IN ('M-4','M-5')) ORDER BY id LIMIT 4")->fetchAll(PDO::FETCH_ASSOC);
    foreach (array_merge($nov, $cast) as $b) {
        $db->prepare("UPDATE bovinos SET categoria = 'Novillo', castrado = 1 WHERE id = ?")->execute([$b['id']]);
        moverBovinoACorral($db, $b['id'], $n1, $clasif, 'traslado', 'Castrado: novillos y toretes van separados');
    }
    echo count($nov) + count($cast) . " novillos en N-1\n";

    // 2) Compra con recepcion pendiente: 2 muertos y 1 que no coincide, sin acuerdo con el rancho
    $resA = array_fill(0, 20, 'ok'); $resA[4] = 'muerto'; $resA[11] = 'muerto'; $resA[16] = 'no_coincide';
    [$cA, $rA, , $folA] = compraConRecepcion(5, 'COMP-S9-PALMAS', 20, $resA, 82);
    actualizarEstadoCompra($db, $cA);
    crearAlerta('baja_recepcion', "Recepcion $folA (Rancho Las Palmas): 3 bovino(s) no entraron (2 muerto(s), 1 no coinciden). Avisa al rancho: si mandan otros o se finaliza restando su valor.",
        'admin', null, null, null, ['compra_id' => $cA]);

    // 3) Compra con un muerto que el rancho SI va a reponer (el reemplazo llega en 2 dias)
    $resB = array_fill(0, 12, 'ok'); $resB[7] = 'muerto';
    [$cB, $rB, $linB, $folB] = compraConRecepcion(6, 'COMP-S9-MEZQUITE', 10, $resB, 84);
    actualizarEstadoCompra($db, $cB);
    $db->prepare("UPDATE compras SET reposicion_nota = 'Manda otro becerro en el siguiente viaje', reposicion_fecha_estimada = ? WHERE id = ?")
       ->execute([date('Y-m-d', strtotime('+2 day')), $cB]);
    $db->commit();
    capturarReposicion($db, $linB[7]['baja'], ['arete' => arete(), 'sexo' => 'MACHO', 'peso' => 240, 'raza' => 'Cruzado', 'meses' => 11,
                                              'nota' => 'Llega en el siguiente viaje'], $admin);
    $db->beginTransaction();

    // 4) Bovinos que casi no ganan peso (candidatos a venta rapida o sacrificio)
    $lentos = $db->query("SELECT b.id, b.peso_entrada, DATE(b.created_at) f FROM bovinos b WHERE b.estado = 'en_corral' AND b.en_hospital = 0
                          AND b.corral_id IN (SELECT id FROM corrales_todos WHERE nombre IN ('M-2','H-3','M-3'))
                          AND DATEDIFF(CURDATE(), DATE(b.created_at)) >= 45 ORDER BY b.id LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($lentos as $i => $b) {
        $dias = (int)((strtotime('today') - strtotime($b['f'])) / 86400);
        $prom = [0.12, 0.2, 0.05, 0.28, -0.03][$i] ?? 0.1;
        $ant = $db->query("SELECT peso FROM pesajes WHERE bovino_id = {$b['id']} ORDER BY fecha DESC, id DESC LIMIT 1")->fetchColumn();
        $nuevo = round((float)$b['peso_entrada'] + $dias * $prom, 1);
        $gdpUlt = $ant ? round(($nuevo - (float)$ant) / 15, 3) : $prom;
        $db->prepare("INSERT INTO pesajes (bovino_id, peso, fecha, hora, gdp, usuario_id, observaciones) VALUES (?, ?, CURDATE(), '08:00:00', ?, ?, 'Repesaje en corral')")
           ->execute([$b['id'], $nuevo, $gdpUlt, $clasif]);
    }
    echo count($lentos) . " bovinos que casi no ganan peso\n";

    // 5) Todos los corrales con animales con dieta (N-1 = Desarrollo: novillos y toretes comen lo mismo)
    $desarrollo = (int)$db->query("SELECT id FROM dietas WHERE nombre = 'Desarrollo'")->fetchColumn();
    if (!$db->query("SELECT COUNT(*) FROM corral_dietas WHERE corral_id = $n1 AND activa = 1")->fetchColumn()) {
        $db->prepare("INSERT INTO corral_dietas (corral_id, dieta_id, activa, usuario_id) VALUES (?, ?, 1, ?)")->execute([$n1, $desarrollo, $admin]);
    }

    // Ocupacion real de cada corral
    $db->exec("UPDATE corrales_todos c SET ocupacion_actual = (SELECT COUNT(*) FROM bovinos b WHERE b.corral_id = c.id AND b.estado NOT IN ('vendido','muerto','devuelto'))");
    $db->commit();
} catch (Exception $e) {
    if ($db->inTransaction()) $db->rollBack();
    exit('ERROR: ' . $e->getMessage() . "\n");
}

// 6) Pedidos en camino: el alimentador y el veterinario solo marcan "Ya llego"
$_SESSION['user_id'] = $admin; $_SESSION['rol'] = 'admin';
$ing = $db->query("SELECT i.id, i.nombre, COALESCE(i.precio_unitario, 6) p FROM ingredientes i WHERE i.activo = 1 ORDER BY i.id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$med = $db->query("SELECT id FROM medicamentos WHERE activo = 1 ORDER BY id LIMIT 1")->fetchColumn();
foreach ([['alimento', $ing['id'], 2000, 'kg', round(2000 * $ing['p'], 2), 2, 'Forrajes del Valle'], ['medicamento', $med, 500, 'ml', 3750, 3, 'Veterinaria La Huasteca']] as $p) {
    [$tipo, $item, $cant, $uni, $costo, $dias, $prov] = $p;
    $db->prepare("INSERT INTO solicitudes_compra (folio, tipo, medicamento_id, ingrediente_id, cantidad, unidad, urgencia, motivo, rol_recibe, solicitante_id)
                  VALUES (?, ?, ?, ?, ?, ?, 'alta', 'Se acaba pronto (aviso del sistema)', ?, ?)")
       ->execute(['TMP' . bin2hex(random_bytes(4)), $tipo, $tipo === 'medicamento' ? $item : null, $tipo === 'alimento' ? $item : null, $cant, $uni, rolQueRecibe($tipo), $admin]);
    $sid = (int)$db->lastInsertId();
    $db->prepare("UPDATE solicitudes_compra SET folio = ? WHERE id = ?")->execute(['SOL-' . str_pad($sid, 5, '0', STR_PAD_LEFT), $sid]);
    marcarPedido($db, $sid, $prov, $costo, date('Y-m-d', strtotime("+$dias day")), $admin);
}
echo "Pedidos en camino creados\nListo.\n";
