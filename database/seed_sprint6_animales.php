<?php
// ============================================
// DATOS DE EJEMPLO (Sprint 6): 3 compras recibidas mas, con historia completa
// y varios bovinos EN CUARENTENA con tratamientos en distintos momentos para
// probar la agenda de medicamento:
//   - uno al que ya le toca la dosis (atrasada)
//   - uno que ya se aplico hoy y le vuelve a tocar manana (boton bloqueado)
//   - uno cada 12 h, uno cada 48 h y uno recien llegado sin tratamiento
// Uso:     php database/seed_sprint6_animales.php
// Borrar:  php database/seed_sprint6_animales.php --borrar
// (aretes 24036..., folios terminan en -EJ2, movimientos con "(ejemplo2)")
// ============================================

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require_once __DIR__ . '/../includes/config.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$HOY = date('Y-m-d');
const PREF = '24036';
const SUF = '-EJ2';
const REF = '(ejemplo2)';

function q($sql, $p = []) { global $pdo; $s = $pdo->prepare($sql); $s->execute($p); return $s; }
function ins($sql, $p = []) { global $pdo; q($sql, $p); return (int)$pdo->lastInsertId(); }
function dia($f, $n) { return date('Y-m-d', strtotime("$f $n day")); }

// ---------------------------------------------------------------- borrar
if (in_array('--borrar', $argv, true)) {
    $pdo->beginTransaction();
    $ids = q("SELECT id FROM bovinos WHERE id_siniiga LIKE '" . PREF . "%'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (q("SELECT corral_id, COUNT(*) n FROM bovinos WHERE id_siniiga LIKE '" . PREF . "%' AND corral_id IS NOT NULL GROUP BY corral_id")->fetchAll() as $r)
        q("UPDATE corrales_todos SET ocupacion_actual = GREATEST(ocupacion_actual - ?, 0) WHERE id = ?", [$r['n'], $r['corral_id']]);
    // Inventario: se deshace lo que entro y salio con referencia de ejemplo
    foreach (q("SELECT medicamento_id, SUM(IF(tipo = 'entrada', cantidad, -cantidad)) neto FROM movimientos_medicamento WHERE referencia LIKE ? GROUP BY medicamento_id", ['%' . REF . '%'])->fetchAll() as $r)
        q("UPDATE inventario_medicamentos SET stock_actual = stock_actual - ? WHERE medicamento_id = ?", [$r['neto'], $r['medicamento_id']]);
    q("DELETE FROM movimientos_medicamento WHERE referencia LIKE ?", ['%' . REF . '%']);
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        q("DELETE FROM alertas WHERE bovino_id IN ($in)");
        q("DELETE FROM tratamiento_dosis WHERE tratamiento_id IN (SELECT id FROM tratamientos WHERE bovino_id IN ($in))");
        foreach (['tratamientos', 'vacunaciones', 'pesajes', 'clasificaciones', 'revisiones', 'movimientos_bovino'] as $t) q("DELETE FROM $t WHERE bovino_id IN ($in)");
        q("UPDATE compra_bovinos SET bovino_id = NULL WHERE bovino_id IN ($in)");
        q("DELETE FROM bovinos WHERE id IN ($in)");
    }
    $compras = q("SELECT id FROM compras WHERE folio LIKE ?", ['%' . SUF])->fetchAll(PDO::FETCH_COLUMN);
    if ($compras) {
        $in = implode(',', array_map('intval', $compras));
        q("DELETE FROM alertas WHERE compra_id IN ($in)");
        q("DELETE FROM bajas_recepcion WHERE recepcion_id IN (SELECT id FROM recepciones WHERE compra_id IN ($in))");
        q("DELETE FROM recepciones WHERE compra_id IN ($in)");
        q("DELETE FROM compra_bovinos WHERE compra_id IN ($in)");
        q("DELETE FROM compras WHERE id IN ($in)");
    }
    $pdo->commit();
    echo "Datos de ejemplo del sprint 6 borrados\n";
    exit;
}

if (q("SELECT COUNT(*) FROM compras WHERE folio LIKE ?", ['%' . SUF])->fetchColumn() > 0) {
    exit("Los datos de ejemplo del sprint 6 ya estan cargados (usa --borrar primero)\n");
}

mt_srand(2027);
$pdo->beginTransaction();

// ---------------------------------------------------------------- catalogos
$corrales = [];
foreach (q("SELECT id, nombre, peso_min, peso_max, sexo_permitido, es_hospital, es_recepcion FROM corrales")->fetchAll() as $c) $corrales[$c['id']] = $c;
$RECEP = ['M' => (int)q("SELECT id FROM corrales WHERE es_recepcion=1 AND sexo_permitido='M'")->fetchColumn(),
          'H' => (int)q("SELECT id FROM corrales WHERE es_recepcion=1 AND sexo_permitido='H'")->fetchColumn()];
$CUAR = q("SELECT id FROM corrales WHERE es_hospital=1 ORDER BY ocupacion_actual, id")->fetchAll(PDO::FETCH_COLUMN);
$med = [];
foreach (q("SELECT m.id, m.nombre, m.dias_retiro, COALESCE(i.precio_unitario,0) precio FROM medicamentos m LEFT JOIN inventario_medicamentos i ON i.medicamento_id=m.id")->fetchAll() as $m) $med[$m['nombre']] = $m;
$U = ['admin' => 1, 'recep' => 2, 'vet' => 3, 'clasif' => 4, 'alim' => 5];

function corralPorPeso($sexo, $peso) {
    global $corrales;
    foreach ($corrales as $c) {
        if ($c['es_hospital'] || $c['es_recepcion'] || $c['sexo_permitido'] !== $sexo) continue;
        if (!preg_match('/^[MH]-\d$/', $c['nombre'])) continue;
        if ($peso >= $c['peso_min'] && $peso <= $c['peso_max']) return (int)$c['id'];
    }
    return null;
}
function categoria($sexo, $meses) {
    if ($sexo === 'M') return $meses < 12 ? 'Becerro' : 'Torete';
    return $meses < 12 ? 'Becerra' : 'Vaquilla';
}
function movMed($nombre, $tipo, $cant, $fecha, $bovino_id, $ref) {
    global $med, $U;
    $m = $med[$nombre];
    q("UPDATE inventario_medicamentos SET stock_actual = stock_actual " . ($tipo === 'entrada' ? '+' : '-') . " ? WHERE medicamento_id = ?", [$cant, $m['id']]);
    q("INSERT INTO movimientos_medicamento (medicamento_id, tipo, cantidad, precio_unitario, referencia, bovino_id, usuario_id, fecha)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?)", [$m['id'], $tipo, $cant, $m['precio'], "$ref " . REF, $bovino_id, $U['vet'], $fecha]);
    return round($cant * $m['precio'], 2);
}
/**
 * Tratamiento con calendario. $aplicadas = cuantas dosis ya se aplicaron (null = todas las de fecha pasada).
 * Asi se puede dejar una dosis "atrasada" (fecha pasada pero pendiente).
 */
function tratamiento($bovino_id, $nombre, $dosis, $num, $cadaHoras, $inicio, $diag, $via = 'Intramuscular', $aplicadas = null) {
    global $med, $U, $HOY;
    $m = $med[$nombre];
    $total = round($dosis * $num, 2);
    $ultima = strtotime($inicio) + ($num - 1) * $cadaHoras * 3600;
    $fin = $m['dias_retiro'] > 0 ? date('Y-m-d', max($ultima, time()) + $m['dias_retiro'] * 86400) : null;
    $tid = ins("INSERT INTO tratamientos (bovino_id, medicamento_id, dosis, num_dosis, intervalo_horas, cantidad_total, via_administracion, diagnostico,
                dias_retiro, fecha_aplicacion, fecha_fin_retiro, costo, veterinario_id, estado, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 'en_curso', ?)",
        [$bovino_id, $m['id'], $dosis, $num, $cadaHoras, $total, $via, $diag, $m['dias_retiro'], $inicio, $fin, $U['vet'], $inicio]);
    $costo = movMed($nombre, 'salida', $total, $inicio, $bovino_id, "Tratamiento #$tid" . ($num > 1 ? " ($num dosis reservadas)" : ''));
    $pend = 0;
    for ($n = 1; $n <= $num; $n++) {
        $t = strtotime($inicio) + ($n - 1) * $cadaHoras * 3600;
        $cuando = date('Y-m-d H:i:s', $t);
        $hecha = $aplicadas === null ? $t <= time() : $n <= $aplicadas;
        if (!$hecha) $pend++;
        // se aplica unos minutos despues de la hora programada, como en la vida real
        $aplicada = $hecha ? date('Y-m-d H:i:s', $t + mt_rand(0, 25) * 60) : null;
        q("INSERT INTO tratamiento_dosis (tratamiento_id, numero, cantidad, fecha_programada, estado, fecha_aplicada, usuario_id) VALUES (?, ?, ?, ?, ?, ?, ?)",
          [$tid, $n, $dosis, $cuando, $hecha ? 'aplicada' : 'pendiente', $aplicada, $hecha ? $U['vet'] : null]);
    }
    q("UPDATE tratamientos SET costo = ?, estado = ? WHERE id = ?", [$costo, $pend ? 'en_curso' : 'terminado', $tid]);
    if ($fin && $fin >= $HOY) {
        q("INSERT INTO alertas (tipo, mensaje, bovino_id, rol_destino, created_at) VALUES ('retiro_activo', ?, ?, 'admin', ?)",
          [q("SELECT id_siniiga FROM bovinos WHERE id=?", [$bovino_id])->fetchColumn() . " en retiro por $nombre hasta " . date('d/m/Y', strtotime($fin)) . '.', $bovino_id, $inicio]);
    }
    return $tid;
}
function vacuna($bovino_id, $nombre, $ml, $fecha, $proxima = null) {
    global $med, $U;
    q("INSERT INTO vacunaciones (bovino_id, medicamento_id, fecha_aplicacion, proxima_dosis, veterinario_id, observaciones, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
      [$bovino_id, $med[$nombre]['id'], substr($fecha, 0, 10), $proxima, $U['vet'], "$ml ml", $fecha]);
    movMed($nombre, 'salida', $ml, $fecha, $bovino_id, "Vacuna $nombre");
}
function mover($bovino_id, $origen, $destino, $tipo, $motivo, $fecha, $usuario) {
    q("INSERT INTO movimientos_bovino (bovino_id, corral_origen_id, corral_destino_id, tipo_movimiento, motivo, usuario_id, fecha) VALUES (?, ?, ?, ?, ?, ?, ?)",
      [$bovino_id, $origen, $destino, $tipo, $motivo, $usuario, $fecha]);
}
function revision($bid, $fecha, $temp, $cc, $peso, $estado, $diag) {
    global $U;
    q("INSERT INTO revisiones (bovino_id, veterinario_id, fecha, temperatura, condicion_corporal, peso, estado, diagnostico_preliminar, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
      [$bid, $U['vet'], $fecha, $temp, $cc, $peso, $estado, $diag, $fecha]);
}

// Compra de medicamento para que alcance (entra al inventario con referencia de ejemplo)
foreach (['Vacuna Aftosa' => 100, 'Vacuna Clostridial' => 400, 'Ivermectina' => 200, 'Vitamina ADE' => 200,
          'Oxitetraciclina' => 300, 'Penicilina' => 300, 'Antibiotico Amplio Espectro' => 300, 'Vitamina B12' => 100] as $n => $c) {
    movMed($n, 'entrada', $c, dia($HOY, -50) . ' 10:00:00', null, 'Compra de medicamento');
}

// ---------------------------------------------------------------- escenario
// cuarentena_actual: [linea => [motivo, que tratamiento]]
$lotes = [
    ['prov' => 4, 'compra' => dia($HOY, -47), 'llega' => dia($HOY, -45), 'n' => 12, 'pkg' => 79, 'placas' => 'SLP-2290-A', 'chofer' => 'Hector Ruiz',
     'enfermo_alta' => [4 => 'Fiebre y decaimiento'], 'cuarentena' => []],
    ['prov' => 7, 'compra' => dia($HOY, -22), 'llega' => dia($HOY, -20), 'n' => 10, 'pkg' => 83, 'placas' => 'SLP-6612-C', 'chofer' => 'Martin Torres',
     'enfermo_alta' => [], 'cuarentena' => [], 'cojera' => 6],
    ['prov' => 8, 'compra' => dia($HOY, -6), 'llega' => dia($HOY, -4), 'n' => 10, 'pkg' => 86, 'placas' => 'QRO-3301-B', 'chofer' => 'Luis Mendoza',
     'enfermo_alta' => [],
     'cuarentena' => [
        2 => ['Neumonia: tos, secrecion nasal y fiebre', 'neumonia'],      // cada 24 h, ya se aplico hoy -> bloqueado hasta manana
        5 => ['Diarrea con deshidratacion', 'diarrea'],                    // cada 12 h
        7 => ['Infeccion en pata (pododermatitis)', 'atrasada'],           // cada 24 h, la de hoy ya toca (atrasada)
        8 => ['Herida en costado por alambre', 'herida'],                  // cada 48 h + curacion
        10 => ['Cojera, en observacion', 'sin_tratamiento'],               // recien llegado, sin medicina
     ]],
];

$reemo = (int)q("SELECT COALESCE(MAX(CAST(numero_reemo AS UNSIGNED)), 100000) FROM compras WHERE numero_reemo REGEXP '^[0-9]{6}$'")->fetchColumn();
$arete = 1;
$resumen = [];
$nCuar = 0;

foreach ($lotes as $L) {
    $p = q("SELECT * FROM proveedores WHERE id = ?", [$L['prov']])->fetch();
    $folio = 'COMP-' . date('Ymd', strtotime($L['compra'])) . SUF;
    $reemo++;
    $lista = [];
    for ($i = 1; $i <= $L['n']; $i++) {
        $sexo = ($i % 2 === 0) ? 'H' : 'M';
        $lista[$i] = ['arete' => sprintf(PREF . '%07d', 2000 + $arete++), 'sexo' => $sexo, 'meses' => mt_rand(7, 16), 'peso' => mt_rand(165, 300)];
    }
    $pesoTotal = array_sum(array_column($lista, 'peso'));
    $cid = ins("INSERT INTO compras (folio, numero_reemo, proveedor_id, motivo, origen_upp, origen_nombre, origen_localidad, origen_municipio, origen_estado,
                cantidad_total, peso_total_compra, precio_por_kg, precio_total, fecha_compra, fecha_llegada_estimada, fecha_llegada_real, estado,
                usuario_compra_id, usuario_recepcion_id, created_at)
                VALUES (?, ?, ?, 'ENGORDA', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'recibida', ?, ?, ?)",
        [$folio, (string)$reemo, $p['id'], $p['upp'], $p['nombre'], $p['localidad'], $p['municipio'], $p['estado'],
         $L['n'], $pesoTotal, $L['pkg'], $pesoTotal * $L['pkg'], $L['compra'], $L['llega'], $L['llega'] . ' 10:30:00',
         $U['admin'], $U['recep'], $L['compra'] . ' 12:00:00']);
    $llegaDT = $L['llega'] . ' 10:30:00';
    $rid = ins("INSERT INTO recepciones (folio, compra_id, proveedor_id, usuario_id, fecha_recepcion, cantidad_animales, placas, chofer, estado, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'completado', ?)",
        ['REC-' . date('Ymd', strtotime($L['llega'])) . SUF, $cid, $p['id'], $U['recep'], $llegaDT, $L['n'], $L['placas'], $L['chofer'], $llegaDT]);

    $pesoRec = 0;
    foreach ($lista as $i => $a) {
        $cbid = ins("INSERT INTO compra_bovinos (compra_id, numero_linea, numero_arete, sexo, raza, meses, peso_estimado, created_at)
                     VALUES (?, ?, ?, ?, 'Cruzado', ?, ?, ?)", [$cid, $i, $a['arete'], $a['sexo'] === 'M' ? 'MACHO' : 'HEMBRA', $a['meses'], $a['peso'], $L['compra'] . ' 12:00:00']);
        $peso0 = $a['peso'] + mt_rand(-8, 4);
        $pesoRec += $peso0;
        $cuar = $L['cuarentena'][$i] ?? null;
        $enfermo = $cuar[0] ?? ($L['enfermo_alta'][$i] ?? null);
        $recep = $RECEP[$a['sexo']];
        $bid = ins("INSERT INTO bovinos (compra_id, recepcion_id, id_siniiga, numero_arete_compra, sexo, raza, peso_entrada, categoria, edad_meses,
                    estado, corral_id, corral_original_id, llego_enfermo, motivo_llegada, created_at)
                    VALUES (?, ?, ?, ?, ?, 'Cruzado', ?, 'Sin clasificar', ?, 'recibido', ?, ?, ?, ?, ?)",
            [$cid, $rid, $a['arete'], $a['arete'], $a['sexo'], $peso0, $a['meses'], $recep, $recep, $enfermo ? 1 : 0, $enfermo, $llegaDT]);
        q("UPDATE compra_bovinos SET recibido = 1, bovino_id = ?, fecha_recepcion = ? WHERE id = ?", [$bid, $llegaDT, $cbid]);
        mover($bid, null, $recep, 'recepcion', "Recepcion de compra $folio" . ($enfermo ? " (llego enfermo: $enfermo)" : ''), $llegaDT, $U['recep']);

        // manejo de llegada
        $t0 = $L['llega'] . ' 12:00:00';
        revision($bid, $t0, $enfermo ? 39.7 : round(38.3 + mt_rand(0, 6) / 10, 1), $enfermo ? 2 : 3, $peso0, $enfermo ? 'OBSERVACION' : 'APTO', $enfermo ?: 'Sano a la llegada');
        vacuna($bid, 'Vacuna Aftosa', 2, $t0);
        $ref = dia($L['llega'], 21);
        vacuna($bid, 'Vacuna Clostridial', 5, $t0, $ref);
        if ($ref <= $HOY) {
            vacuna($bid, 'Vacuna Clostridial', 5, $ref . ' 09:00:00');
            q("UPDATE vacunaciones SET proxima_dosis = NULL WHERE bovino_id = ? AND fecha_aplicacion = ?", [$bid, $L['llega']]);
        }
        tratamiento($bid, 'Ivermectina', max(1, round($peso0 / 50 * 2) / 2), 1, 24, $t0, 'Desparasitacion de llegada', 'Subcutanea');
        tratamiento($bid, 'Vitamina ADE', 5, 1, 24, $t0, 'Vitaminas de llegada');

        // clasificacion al dia siguiente
        $cat = categoria($a['sexo'], $a['meses']);
        $dC = dia($L['llega'], 1);
        $pesoC = $peso0 + mt_rand(-2, 2);
        $gdp = mt_rand(105, 150) / 100;
        $tC = $dC . ' 09:15:00';
        q("UPDATE bovinos SET categoria = ?, castrado = 0 WHERE id = ?", [$cat, $bid]);
        q("INSERT INTO pesajes (bovino_id, peso, fecha, hora, gdp, usuario_id, observaciones, created_at) VALUES (?, ?, ?, '09:15:00', ?, ?, 'Actualizado por clasificacion', ?)",
          [$bid, $pesoC, $dC, round($pesoC - $peso0, 3), $U['clasif'], $tC]);
        q("INSERT INTO clasificaciones (bovino_id, sexo, peso, edad_meses, usuario_id, fecha) VALUES (?, ?, ?, ?, ?, ?)", [$bid, $a['sexo'], $pesoC, $a['meses'], $U['clasif'], $tC]);

        $actual = $recep;
        $enCuarentena = false;
        if ($cuar) {
            // ---------- sigue en cuarentena con tratamiento activo ----------
            $hosp = (int)$CUAR[$nCuar++ % count($CUAR)];
            $tipoCaso = $cuar[1];
            // llego enfermo: entra a cuarentena el mismo dia de la llegada (antes de su primer tratamiento)
            $entra = $tipoCaso === 'sin_tratamiento' ? date('Y-m-d H:i:s', time() - 3 * 3600) : $L['llega'] . ' 14:00:00';
            mover($bid, $actual, $hosp, 'hospital', "Clasificado como $cat y enviado a veterinaria: {$cuar[0]}", $entra, $U['clasif']);
            $actual = $hosp;
            q("UPDATE bovinos SET estado = 'en_cuarentena', en_hospital = 1, motivo_hospital = ?, fecha_entrada_hospital = ?, corral_id = ?, corral_original_id = NULL WHERE id = ?",
              [$cuar[0], $entra, $hosp, $bid]);
            $hoy8 = "$HOY 08:00:00";
            switch ($tipoCaso) {
                case 'neumonia':   // 5 dosis cada 24 h desde hace 2 dias a las 8:00 -> 3 aplicadas (la de hoy ya), le toca manana
                    revision($bid, dia($HOY, -2) . ' 08:00:00', 40.1, 2, $pesoC, 'OBSERVACION', 'Neumonia: estertores en pulmon derecho');
                    tratamiento($bid, 'Oxitetraciclina', round($pesoC / 20), 5, 24, dia($HOY, -2) . ' 08:00:00', $cuar[0], 'Intramuscular', time() >= strtotime($hoy8) ? 3 : 2);
                    tratamiento($bid, 'Vitamina B12', 5, 1, 24, dia($HOY, -2) . ' 08:10:00', 'Apoyo: vitaminas', 'Intramuscular');
                    break;
                case 'diarrea':    // 6 dosis cada 12 h desde ayer 07:00
                    revision($bid, dia($HOY, -1) . ' 07:00:00', 39.4, 2, $pesoC, 'OBSERVACION', 'Diarrea acuosa, deshidratacion leve');
                    tratamiento($bid, 'Antibiotico Amplio Espectro', round($pesoC / 20), 6, 12, dia($HOY, -1) . ' 07:00:00', $cuar[0]);
                    break;
                case 'atrasada':   // 4 dosis cada 24 h desde hace 3 dias 06:00: se aplicaron 3; la de hoy 06:00 YA TOCA (atrasada)
                    revision($bid, dia($HOY, -3) . ' 06:00:00', 39.2, 3, $pesoC, 'OBSERVACION', 'Pododermatitis pata trasera izquierda');
                    tratamiento($bid, 'Penicilina', round($pesoC / 25), 4, 24, dia($HOY, -3) . ' 06:00:00', $cuar[0], 'Intramuscular', 3);
                    break;
                case 'herida':     // 3 dosis cada 48 h, empezo hoy temprano + curacion
                    $ini = date('Y-m-d H:i:s', min(time() - 1800, strtotime("$HOY 09:00:00")));
                    revision($bid, $ini, 38.9, 3, $pesoC, 'OBSERVACION', 'Herida de 8 cm en costado izquierdo, se sutura');
                    tratamiento($bid, 'Penicilina', round($pesoC / 25), 3, 48, $ini, $cuar[0]);
                    break;
                case 'sin_tratamiento':
                    revision($bid, $entra, 38.7, 3, $pesoC, 'OBSERVACION', 'Cojera leve, se deja en observacion');
                    break;
            }
            $enCuarentena = true;
        } elseif ($enfermo) {
            // ---------- enfermo a la llegada que ya se recupero ----------
            $hosp = (int)$CUAR[0];
            mover($bid, $actual, $hosp, 'hospital', "Clasificado como $cat y enviado a veterinaria: $enfermo", $tC, $U['clasif']);
            $tH = $dC . ' 10:00:00';
            tratamiento($bid, 'Oxitetraciclina', 10, 5, 24, $tH, $enfermo);
            $alta = dia($dC, 6);
            $destino = corralPorPeso($a['sexo'], $pesoC + $gdp * 3);
            revision($bid, "$alta 11:00:00", 38.6, 3, $pesoC + 3, 'APTO', 'Recuperado, se da de alta');
            mover($bid, $hosp, $destino, 'alta', "Alta medica: recuperado de $enfermo", "$alta 11:00:00", $U['vet']);
            q("UPDATE bovinos SET fecha_entrada_hospital = ?, fecha_salida_hospital = ?, motivo_hospital = ? WHERE id = ?", [$tH, "$alta 11:00:00", $enfermo, $bid]);
            $actual = $destino;
        } else {
            $corral = corralPorPeso($a['sexo'], $pesoC);
            mover($bid, $actual, $corral, 'clasificacion', "Clasificado como $cat", $tC, $U['clasif']);
            $actual = $corral;
        }

        // pesajes cada 14 dias (los de cuarentena no)
        $pesoAnt = $pesoC; $fAnt = $dC;
        if (!$enCuarentena) {
            for ($f = dia($dC, 14); $f <= $HOY; $f = dia($f, 14)) {
                $dd = (strtotime($f) - strtotime($fAnt)) / 86400;
                $nuevo = round($pesoAnt + $gdp * $dd + mt_rand(-30, 30) / 10, 1);
                $t = "$f 08:" . sprintf('%02d', mt_rand(0, 59)) . ':00';
                q("INSERT INTO pesajes (bovino_id, peso, fecha, hora, gdp, usuario_id, observaciones, created_at) VALUES (?, ?, ?, ?, ?, ?, 'Pesaje de control', ?)",
                  [$bid, $nuevo, $f, substr($t, 11), round(($nuevo - $pesoAnt) / $dd, 3), $U['clasif'], $t]);
                $pesoAnt = $nuevo; $fAnt = $f;
                $c = $corrales[$actual] ?? null;
                if ($c && !$c['es_hospital'] && $nuevo > $c['peso_max']) {
                    $sig = corralPorPeso($a['sexo'], $nuevo);
                    if ($sig && $sig !== $actual) {
                        mover($bid, $actual, $sig, 'traslado', "Cambio por peso ($nuevo kg)", $t, $U['clasif']);
                        $actual = $sig;
                    }
                }
            }
        }

        // cojera tratada en su corral (ya termino)
        if (!empty($L['cojera']) && $L['cojera'] === $i) {
            tratamiento($bid, 'Penicilina', round($pesoAnt / 25), 3, 24, dia($HOY, -12) . ' 08:30:00', 'Cojera pata delantera derecha');
        }

        $edad = $a['meses'] + (int)((strtotime($HOY) - strtotime($L['llega'])) / 2592000);
        if (!$enCuarentena) {
            q("UPDATE bovinos SET estado = 'en_corral', corral_id = ?, corral_original_id = ?, edad_meses = ? WHERE id = ?", [$actual, $actual, $edad, $bid]);
        } else {
            q("UPDATE bovinos SET edad_meses = ? WHERE id = ?", [$edad, $bid]);
        }
        q("UPDATE corrales_todos SET ocupacion_actual = ocupacion_actual + 1 WHERE id = ?", [$actual]);
    }
    q("UPDATE recepciones SET cantidad_llegada = ?, cantidad_recibida = ?, cantidad_bajas = 0, peso_total_recibido = ? WHERE id = ?",
      [$L['n'], $L['n'], $pesoRec, $rid]);
    $resumen[] = "$folio (REEMO $reemo, {$p['nombre']}): {$L['n']} recibidos" . ($L['cuarentena'] ? ', ' . count($L['cuarentena']) . ' en cuarentena' : '');
}

$pdo->commit();
echo implode("\n", $resumen), "\n";
echo q("SELECT COUNT(*) FROM bovinos WHERE id_siniiga LIKE '" . PREF . "%'")->fetchColumn(), " bovinos de ejemplo cargados\n";
