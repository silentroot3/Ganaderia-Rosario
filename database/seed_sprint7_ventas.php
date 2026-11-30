<?php
// ============================================
// DATOS DE EJEMPLO (Sprint 7): mas bovinos con su recepcion completa
//  - 3 compras que llegaron hace 4, 3 y 2 meses: ya engordaron; los mas pesados
//    estan en VENTA-1 / VENTA-2 para probar el carrito de los vendedores
//  - 1 compra reciente (hace 12 dias) en sus corrales normales
//  - 2 vendedores de prueba para comprobar que uno no ve lo que aparto el otro
// Uso:     php database/seed_sprint7_ventas.php
// Borrar:  php database/seed_sprint7_ventas.php --borrar
// (aretes 24037..., folios terminan en -EJ3, movimientos con "(ejemplo3)",
//  vendedores vendedor1@elrosario.local y vendedor2@elrosario.local)
// ============================================

$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require_once __DIR__ . '/../includes/config.php';
$pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$HOY = date('Y-m-d');
const PREF = '24037';
const SUF = '-EJ3';
const REF = '(ejemplo3)';
const VENDEDORES = [
    ['Luis', 'Ramirez', 'vendedor1@elrosario.local', '4611234501'],
    ['Carmen', 'Ortiz', 'vendedor2@elrosario.local', '4611234502'],
];
const PASS_VENDEDORES = 'Ventas2026!';

function q($sql, $p = []) { global $pdo; $s = $pdo->prepare($sql); $s->execute($p); return $s; }
function ins($sql, $p = []) { global $pdo; q($sql, $p); return (int)$pdo->lastInsertId(); }
function dia($f, $n) { return date('Y-m-d', strtotime("$f $n day")); }

// ---------------------------------------------------------------- borrar
if (in_array('--borrar', $argv, true)) {
    $pdo->beginTransaction();
    $ids = q("SELECT id FROM bovinos WHERE id_siniiga LIKE '" . PREF . "%'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (q("SELECT corral_id, COUNT(*) n FROM bovinos WHERE id_siniiga LIKE '" . PREF . "%' AND corral_id IS NOT NULL GROUP BY corral_id")->fetchAll() as $r)
        q("UPDATE corrales_todos SET ocupacion_actual = GREATEST(ocupacion_actual - ?, 0) WHERE id = ?", [$r['n'], $r['corral_id']]);
    foreach (q("SELECT medicamento_id, SUM(IF(tipo = 'entrada', cantidad, -cantidad)) neto FROM movimientos_medicamento WHERE referencia LIKE ? GROUP BY medicamento_id", ['%' . REF . '%'])->fetchAll() as $r)
        q("UPDATE inventario_medicamentos SET stock_actual = stock_actual - ? WHERE medicamento_id = ?", [$r['neto'], $r['medicamento_id']]);
    q("DELETE FROM movimientos_medicamento WHERE referencia LIKE ?", ['%' . REF . '%']);
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        q("DELETE FROM carrito_venta WHERE bovino_id IN ($in)");
        // Ventas (de prueba) hechas con estos bovinos
        $vs = q("SELECT DISTINCT venta_id FROM detalle_ventas WHERE bovino_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN);
        if ($vs) {
            $vin = implode(',', array_map('intval', $vs));
            q("UPDATE solicitudes_descuento SET venta_id = NULL WHERE venta_id IN ($vin)");
            q("DELETE FROM alertas WHERE venta_id IN ($vin)");
            q("DELETE FROM detalle_ventas WHERE venta_id IN ($vin)");
            q("DELETE FROM ventas WHERE id IN ($vin)");
        }
        q("DELETE FROM alertas WHERE bovino_id IN ($in)");
        q("DELETE FROM tratamiento_dosis WHERE tratamiento_id IN (SELECT id FROM tratamientos WHERE bovino_id IN ($in))");
        foreach (['tratamientos', 'vacunaciones', 'pesajes', 'clasificaciones', 'revisiones', 'movimientos_bovino', 'solicitud_descuento_bovinos'] as $t) q("DELETE FROM $t WHERE bovino_id IN ($in)");
        q("UPDATE compra_bovinos SET bovino_id = NULL WHERE bovino_id IN ($in)");
        q("DELETE FROM bovinos WHERE id IN ($in)");
    }
    q("DELETE FROM alimentaciones WHERE observaciones = 'Datos de ejemplo 3'");
    $compras = q("SELECT id FROM compras WHERE folio LIKE ?", ['%' . SUF])->fetchAll(PDO::FETCH_COLUMN);
    if ($compras) {
        $in = implode(',', array_map('intval', $compras));
        q("DELETE FROM alertas WHERE compra_id IN ($in)");
        q("DELETE FROM bajas_recepcion WHERE recepcion_id IN (SELECT id FROM recepciones WHERE compra_id IN ($in))");
        q("DELETE FROM recepciones WHERE compra_id IN ($in)");
        q("DELETE FROM compra_bovinos WHERE compra_id IN ($in)");
        q("DELETE FROM compras WHERE id IN ($in)");
    }
    // Vendedores de prueba (solo si no tienen ventas autorizadas)
    foreach (VENDEDORES as $v) {
        $uid = q("SELECT id FROM usuarios WHERE email = ?", [$v[2]])->fetchColumn();
        if (!$uid) continue;
        if (q("SELECT COUNT(*) FROM ventas WHERE usuario_id = ? AND estado = 'activa'", [$uid])->fetchColumn()) { echo "Se deja {$v[2]}: tiene ventas autorizadas\n"; continue; }
        q("DELETE FROM carrito_venta WHERE usuario_id = ?", [$uid]);
        q("DELETE FROM solicitud_descuento_bovinos WHERE solicitud_id IN (SELECT id FROM solicitudes_descuento WHERE usuario_id = ?)", [$uid]);
        q("DELETE FROM solicitudes_descuento WHERE usuario_id = ?", [$uid]);
        q("DELETE FROM alertas WHERE venta_id IN (SELECT id FROM ventas WHERE usuario_id = ? AND estado <> 'activa')", [$uid]);
        q("DELETE FROM ventas WHERE usuario_id = ? AND estado <> 'activa'", [$uid]);
        q("DELETE FROM alertas WHERE usuario_destino = ?", [$uid]);
        foreach (['sesiones', 'logs_actividad'] as $t) q("DELETE FROM $t WHERE usuario_id = ?", [$uid]);
        q("DELETE FROM usuarios WHERE id = ?", [$uid]);
    }
    $pdo->commit();
    echo "Datos de ejemplo del sprint 7 borrados\n";
    exit;
}

if (q("SELECT COUNT(*) FROM compras WHERE folio LIKE ?", ['%' . SUF])->fetchColumn() > 0) {
    exit("Los datos de ejemplo del sprint 7 ya estan cargados (usa --borrar primero)\n");
}

mt_srand(2028);
$pdo->beginTransaction();

// ---------------------------------------------------------------- vendedores de prueba
$vendedores = [];
foreach (VENDEDORES as $v) {
    $uid = q("SELECT id FROM usuarios WHERE email = ?", [$v[2]])->fetchColumn();
    if (!$uid) {
        $uid = ins("INSERT INTO usuarios (nombre, apellido, email, password, rol, telefono, activo) VALUES (?, ?, ?, ?, 'vendedor', ?, 1)",
                   [$v[0], $v[1], $v[2], password_hash(PASS_VENDEDORES, PASSWORD_BCRYPT, ['cost' => 12]), $v[3]]);
    }
    $vendedores[] = $v[2];
}

// ---------------------------------------------------------------- catalogos
$corrales = [];
foreach (q("SELECT id, nombre, peso_min, peso_max, sexo_permitido, es_hospital, es_recepcion, es_venta FROM corrales")->fetchAll() as $c) $corrales[$c['id']] = $c;
$RECEP = ['M' => (int)q("SELECT id FROM corrales WHERE es_recepcion=1 AND sexo_permitido='M'")->fetchColumn(),
          'H' => (int)q("SELECT id FROM corrales WHERE es_recepcion=1 AND sexo_permitido='H'")->fetchColumn()];
$VENTA = q("SELECT id FROM corrales WHERE es_venta=1 ORDER BY nombre")->fetchAll(PDO::FETCH_COLUMN);
$med = [];
foreach (q("SELECT m.id, m.nombre, m.dias_retiro, COALESCE(i.precio_unitario,0) precio FROM medicamentos m LEFT JOIN inventario_medicamentos i ON i.medicamento_id=m.id")->fetchAll() as $m) $med[$m['nombre']] = $m;
$dietas = q("SELECT id, categorias, porcentaje_peso FROM dietas WHERE activo = 1")->fetchAll();
$U = ['admin' => 1, 'recep' => 2, 'vet' => 3, 'clasif' => 4, 'alim' => 5];

function corralPorPeso($sexo, $peso) {
    global $corrales;
    foreach ($corrales as $c) {
        if ($c['es_hospital'] || $c['es_recepcion'] || $c['es_venta'] || $c['sexo_permitido'] !== $sexo) continue;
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
    q("INSERT INTO movimientos_medicamento (medicamento_id, tipo, cantidad, precio_unitario, referencia, bovino_id, usuario_id, fecha) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
      [$m['id'], $tipo, $cant, $m['precio'], "$ref " . REF, $bovino_id, $U['vet'], $fecha]);
    return round($cant * $m['precio'], 2);
}
function tratamiento1($bovino_id, $nombre, $dosis, $fecha, $diag, $via = 'Intramuscular') {
    global $med, $U;
    $m = $med[$nombre];
    $fin = $m['dias_retiro'] > 0 ? date('Y-m-d', strtotime($fecha) + $m['dias_retiro'] * 86400) : null;
    $tid = ins("INSERT INTO tratamientos (bovino_id, medicamento_id, dosis, num_dosis, intervalo_horas, cantidad_total, via_administracion, diagnostico,
                dias_retiro, fecha_aplicacion, fecha_fin_retiro, costo, veterinario_id, estado, created_at)
                VALUES (?, ?, ?, 1, 24, ?, ?, ?, ?, ?, ?, 0, ?, 'terminado', ?)",
        [$bovino_id, $m['id'], $dosis, $dosis, $via, $diag, $m['dias_retiro'], $fecha, $fin, $U['vet'], $fecha]);
    $costo = movMed($nombre, 'salida', $dosis, $fecha, $bovino_id, "Tratamiento #$tid");
    q("UPDATE tratamientos SET costo = ? WHERE id = ?", [$costo, $tid]);
    q("INSERT INTO tratamiento_dosis (tratamiento_id, numero, cantidad, fecha_programada, estado, fecha_aplicada, usuario_id) VALUES (?, 1, ?, ?, 'aplicada', ?, ?)",
      [$tid, $dosis, $fecha, $fecha, $U['vet']]);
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
function dietaDe($cat) {
    global $dietas;
    foreach ($dietas as $d) if (in_array($cat, explode(',', (string)$d['categorias']), true)) return $d;
    return $dietas[0];
}

// Compra de medicamento para que alcance el manejo de llegada
foreach (['Vacuna Aftosa' => 100, 'Vacuna Clostridial' => 400, 'Ivermectina' => 250, 'Vitamina ADE' => 250] as $n => $c) {
    movMed($n, 'entrada', $c, dia($HOY, -125) . ' 10:00:00', null, 'Compra de medicamento');
}

// ---------------------------------------------------------------- escenario
// venta_desde: a partir de que peso el clasificador lo paso a un corral de venta
$lotes = [
    ['prov' => 2, 'llega' => dia($HOY, -122), 'n' => 12, 'pkg' => 76, 'peso' => [230, 300], 'placas' => 'SLP-1180-A', 'chofer' => 'Raul Medina', 'venta_desde' => 360],
    ['prov' => 3, 'llega' => dia($HOY, -95),  'n' => 12, 'pkg' => 78, 'peso' => [240, 310], 'placas' => 'SLP-4407-B', 'chofer' => 'Javier Rios', 'venta_desde' => 365],
    ['prov' => 5, 'llega' => dia($HOY, -64),  'n' => 10, 'pkg' => 80, 'peso' => [270, 330], 'placas' => 'TAM-8830-C', 'chofer' => 'Oscar Vega',  'venta_desde' => 370],
    ['prov' => 6, 'llega' => dia($HOY, -12),  'n' => 8,  'pkg' => 84, 'peso' => [170, 240], 'placas' => 'TAM-2214-D', 'chofer' => 'Mario Cruz',  'venta_desde' => 9999],
];
$reemo = (int)q("SELECT COALESCE(MAX(CAST(numero_reemo AS UNSIGNED)), 100000) FROM compras WHERE numero_reemo REGEXP '^[0-9]{6}$'")->fetchColumn();
$arete = 1; $resumen = []; $animales = []; $nVenta = 0;

foreach ($lotes as $L) {
    $p = q("SELECT * FROM proveedores WHERE id = ?", [$L['prov']])->fetch();
    $fc = dia($L['llega'], -2);
    $folio = 'COMP-' . date('Ymd', strtotime($fc)) . SUF;
    $reemo++;
    $lista = [];
    for ($i = 1; $i <= $L['n']; $i++) {
        $sexo = $i % 3 === 0 ? 'H' : 'M';
        $lista[$i] = ['arete' => sprintf(PREF . '%07d', 3000 + $arete++), 'sexo' => $sexo, 'meses' => mt_rand(10, 18), 'peso' => mt_rand($L['peso'][0], $L['peso'][1])];
    }
    $pesoTotal = array_sum(array_column($lista, 'peso'));
    $cid = ins("INSERT INTO compras (folio, numero_reemo, proveedor_id, motivo, origen_upp, origen_nombre, origen_localidad, origen_municipio, origen_estado,
                cantidad_total, peso_total_compra, precio_por_kg, precio_total, fecha_compra, fecha_llegada_estimada, fecha_llegada_real, estado,
                usuario_compra_id, usuario_recepcion_id, created_at)
                VALUES (?, ?, ?, 'ENGORDA', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'recibida', ?, ?, ?)",
        [$folio, (string)$reemo, $p['id'], $p['upp'], $p['nombre'], $p['localidad'], $p['municipio'], $p['estado'],
         $L['n'], $pesoTotal, $L['pkg'], $pesoTotal * $L['pkg'], $fc, $L['llega'], $L['llega'] . ' 10:30:00', $U['admin'], $U['recep'], "$fc 12:00:00"]);
    $llegaDT = $L['llega'] . ' 10:30:00';
    $rid = ins("INSERT INTO recepciones (folio, compra_id, proveedor_id, usuario_id, fecha_recepcion, cantidad_animales, cantidad_llegada, cantidad_recibida,
                cantidad_bajas, peso_total_recibido, placas, chofer, estado, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, 'completado', ?)",
        ['REC-' . date('Ymd', strtotime($L['llega'])) . SUF, $cid, $p['id'], $U['recep'], $llegaDT, $L['n'], $L['n'], $L['n'], $L['placas'], $L['chofer'], $llegaDT]);
    $pesoRec = 0; $enVentaLote = 0;

    foreach ($lista as $i => $a) {
        $cbid = ins("INSERT INTO compra_bovinos (compra_id, numero_linea, numero_arete, sexo, raza, meses, peso_estimado, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            [$cid, $i, $a['arete'], $a['sexo'] === 'M' ? 'MACHO' : 'HEMBRA', $i % 4 === 0 ? 'Charolais' : ($i % 5 === 0 ? 'Brahman' : 'Cruzado'), $a['meses'], $a['peso'], "$fc 12:00:00"]);
        $raza = $i % 4 === 0 ? 'Charolais' : ($i % 5 === 0 ? 'Brahman' : 'Cruzado');
        $peso0 = $a['peso'] + mt_rand(-8, 4);
        $pesoRec += $peso0;
        $recep = $RECEP[$a['sexo']];
        $bid = ins("INSERT INTO bovinos (compra_id, recepcion_id, id_siniiga, numero_arete_compra, sexo, raza, peso_entrada, categoria, edad_meses,
                    estado, corral_id, corral_original_id, llego_enfermo, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'Sin clasificar', ?, 'recibido', ?, ?, 0, ?)",
            [$cid, $rid, $a['arete'], $a['arete'], $a['sexo'], $raza, $peso0, $a['meses'], $recep, $recep, $llegaDT]);
        q("UPDATE compra_bovinos SET recibido = 1, bovino_id = ?, fecha_recepcion = ? WHERE id = ?", [$bid, $llegaDT, $cbid]);
        mover($bid, null, $recep, 'recepcion', "Recepcion de compra $folio", $llegaDT, $U['recep']);

        $t0 = $L['llega'] . ' 12:00:00';
        q("INSERT INTO revisiones (bovino_id, veterinario_id, fecha, temperatura, condicion_corporal, peso, estado, diagnostico_preliminar, created_at) VALUES (?, ?, ?, ?, 3, ?, 'APTO', 'Sano a la llegada', ?)",
          [$bid, $U['vet'], $t0, round(38.3 + mt_rand(0, 6) / 10, 1), $peso0, $t0]);
        vacuna($bid, 'Vacuna Aftosa', 2, $t0);
        $ref = dia($L['llega'], 21);
        vacuna($bid, 'Vacuna Clostridial', 5, $t0, $ref <= $HOY ? null : $ref);
        if ($ref <= $HOY) vacuna($bid, 'Vacuna Clostridial', 5, "$ref 09:00:00");
        tratamiento1($bid, 'Ivermectina', max(1, round($peso0 / 50 * 2) / 2), $t0, 'Desparasitacion de llegada', 'Subcutanea');
        tratamiento1($bid, 'Vitamina ADE', 5, $t0, 'Vitaminas de llegada');

        // clasificacion
        $cat = categoria($a['sexo'], $a['meses']);
        $dC = dia($L['llega'], 1);
        $pesoC = $peso0 + mt_rand(-2, 2);
        $gdp = mt_rand(115, 160) / 100;
        $tC = "$dC 09:15:00";
        q("UPDATE bovinos SET categoria = ?, castrado = 0 WHERE id = ?", [$cat, $bid]);
        q("INSERT INTO pesajes (bovino_id, peso, fecha, hora, gdp, usuario_id, observaciones, created_at) VALUES (?, ?, ?, '09:15:00', ?, ?, 'Actualizado por clasificacion', ?)",
          [$bid, $pesoC, $dC, round($pesoC - $peso0, 3), $U['clasif'], $tC]);
        q("INSERT INTO clasificaciones (bovino_id, sexo, peso, edad_meses, usuario_id, fecha) VALUES (?, ?, ?, ?, ?, ?)", [$bid, $a['sexo'], $pesoC, $a['meses'], $U['clasif'], $tC]);
        $actual = corralPorPeso($a['sexo'], $pesoC) ?? $recep;
        mover($bid, $recep, $actual, 'clasificacion', "Clasificado como $cat", $tC, $U['clasif']);
        $seg = [[$L['llega'], $recep], [$dC, $actual]];

        // pesajes cada 14 dias; cambia de corral por peso y, ya pesado, pasa a un corral de venta
        $pesoAnt = $pesoC; $fAnt = $dC; $enVenta = false;
        for ($f = dia($dC, 14); $f <= $HOY; $f = dia($f, 14)) {
            $dd = (strtotime($f) - strtotime($fAnt)) / 86400;
            $nuevo = round($pesoAnt + $gdp * $dd + mt_rand(-30, 30) / 10, 1);
            $t = "$f 08:" . sprintf('%02d', mt_rand(0, 59)) . ':00';
            q("INSERT INTO pesajes (bovino_id, peso, fecha, hora, gdp, usuario_id, observaciones, created_at) VALUES (?, ?, ?, ?, ?, ?, 'Pesaje de control', ?)",
              [$bid, $nuevo, $f, substr($t, 11), round(($nuevo - $pesoAnt) / $dd, 3), $U['clasif'], $t]);
            $pesoAnt = $nuevo; $fAnt = $f;
            if (!$enVenta && $nuevo >= $L['venta_desde'] && $VENTA) {
                $dest = (int)$VENTA[$nVenta++ % count($VENTA)];
                mover($bid, $actual, $dest, 'traslado', "Listo para venta ($nuevo kg)", $t, $U['clasif']);
                $actual = $dest; $enVenta = true; $enVentaLote++;
                $seg[] = [$f, $dest];
                continue;
            }
            if ($enVenta) continue;
            $c = $corrales[$actual] ?? null;
            if ($c && $nuevo > $c['peso_max']) {
                $sig = corralPorPeso($a['sexo'], $nuevo);
                if ($sig && $sig !== $actual) {
                    mover($bid, $actual, $sig, 'traslado', "Cambio por peso ($nuevo kg)", $t, $U['clasif']);
                    $actual = $sig;
                    $seg[] = [$f, $sig];
                }
            }
            $edadF = $a['meses'] + (int)((strtotime($f) - strtotime($L['llega'])) / 2592000);
            if ($edadF >= 12 && in_array($cat, ['Becerro', 'Becerra'], true)) {
                $cat = $a['sexo'] === 'M' ? 'Torete' : 'Vaquilla';
                q("UPDATE bovinos SET categoria = ? WHERE id = ?", [$cat, $bid]);
                q("INSERT INTO clasificaciones (bovino_id, sexo, peso, edad_meses, usuario_id, fecha) VALUES (?, ?, ?, ?, ?, ?)", [$bid, $a['sexo'], $nuevo, $edadF, $U['clasif'], $t]);
            }
        }
        $edad = $a['meses'] + (int)((strtotime($HOY) - strtotime($L['llega'])) / 2592000);
        q("UPDATE bovinos SET estado = 'en_corral', corral_id = ?, corral_original_id = ?, edad_meses = ? WHERE id = ?", [$actual, $actual, $edad, $bid]);
        q("UPDATE corrales_todos SET ocupacion_actual = ocupacion_actual + 1 WHERE id = ?", [$actual]);
        $animales[] = ['seg' => $seg, 'peso0' => $peso0, 'gdp' => $gdp, 'llega' => $L['llega'], 'cat' => $cat];
    }
    q("UPDATE recepciones SET peso_total_recibido = ? WHERE id = ?", [$pesoRec, $rid]);
    $resumen[] = "$folio (REEMO $reemo, {$p['nombre']}): {$L['n']} recibidos" . ($enVentaLote ? ", $enVentaLote ya en corral de venta" : '');
}

// ---------------------------------------------------------------- comida diaria (solo dias/corrales sin registro)
$existe = array_flip(q("SELECT CONCAT(corral_id,'|',fecha,'|',horario) FROM alimentaciones")->fetchAll(PDO::FETCH_COLUMN));
$nAlim = 0;
for ($d = min(array_column($animales, 'llega')); $d < $HOY; $d = dia($d, 1)) {
    $porCorral = [];
    foreach ($animales as $a) {
        if ($d < $a['llega']) continue;
        $corral = null;
        foreach ($a['seg'] as $s) if ($s[0] <= $d) $corral = $s[1];
        if (!$corral) continue;
        $porCorral[$corral]['peso'] = ($porCorral[$corral]['peso'] ?? 0) + $a['peso0'] + $a['gdp'] * (strtotime($d) - strtotime($a['llega'])) / 86400;
        $porCorral[$corral]['cat'] = $a['cat'];
    }
    foreach ($porCorral as $corral => $x) {
        $dieta = dietaDe($corrales[$corral]['es_recepcion'] ? 'Sin clasificar' : $x['cat']);
        $kg = round($x['peso'] * $dieta['porcentaje_peso'] / 100 / 2, 1);
        foreach (['mañana' => '07:30:00', 'tarde' => '16:00:00'] as $h => $hora) {
            if (isset($existe["$corral|$d|$h"])) continue;
            q("INSERT INTO alimentaciones (corral_id, dieta_id, cantidad_kg, horario, usuario_id, fecha, hora, observaciones, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'Datos de ejemplo 3', ?)",
              [$corral, $dieta['id'], $kg, $h, $U['alim'], $d, $hora, "$d $hora"]);
            $nAlim++;
        }
    }
}

$pdo->commit();
echo implode("\n", $resumen), "\n";
echo q("SELECT COUNT(*) FROM bovinos WHERE id_siniiga LIKE '" . PREF . "%'")->fetchColumn(), " bovinos de ejemplo, $nAlim comidas registradas\n";
echo "Vendedores de prueba: " . implode(', ', $vendedores) . " (contrasena: " . PASS_VENDEDORES . ")\n";
