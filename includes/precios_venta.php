<?php
/**
 * Precios de venta
 *  - Minimo por kg   = lo invertido en el animal / su peso actual (abajo de esto se pierde)
 *  - Recomendado     = minimo + margen (config margen_venta, 8% por omision), redondeado a 50 centavos arriba
 *  - Corral de venta = todos sus animales cuestan lo mismo por kg: minimo promedio del corral
 *                      (invertido total / peso total) y el precio que fije el admin, o el sugerido
 *  - El vendedor solo ve minimo y recomendado; para vender abajo del recomendado necesita
 *    un descuento autorizado por el admin (solicitudes_descuento).
 *
 *  PRECIO MINIMO ESTABLECIDO (piso) = lo invertido por kg + GANANCIA_MINIMA_VENTA %, redondeado a 50 centavos arriba.
 *  Es fijo (no hay pantalla para cambiarlo) y NADIE puede vender, pedir ni autorizar abajo de el:
 *  ni el precio del corral, ni un descuento, ni el precio final al autorizar la venta.
 *  Como lo invertido sube con cada dia de comida y medicina, el piso se recalcula siempre al momento.
 */
const GANANCIA_MINIMA_VENTA = 3;   // % minimo de ganancia sobre lo invertido: el rancho nunca vende perdiendo
require_once __DIR__ . '/costos.php';
require_once __DIR__ . '/alertas_lib.php';
require_once __DIR__ . '/asignacion_corrales.php';

function margenVenta() {
    // el margen del precio sugerido nunca puede ser menor a la ganancia minima establecida
    return max(GANANCIA_MINIMA_VENTA, (float)configValor('margen_venta', 8));
}

/** Precio minimo establecido por kg para un costo por kg (abajo de esto no se puede vender) */
function pisoPorKg($costoKg) {
    return $costoKg > 0 ? redondearPrecio($costoKg * (1 + GANANCIA_MINIMA_VENTA / 100)) : 0;
}

/** Redondea al siguiente multiplo de 0.50 */
function redondearPrecio($p) {
    return ceil(round($p * 2, 4)) / 2;
}

/**
 * Precios de todos los animales en corral (disponibles o no) y resumen de cada corral de venta.
 * @return array ['bovinos' => [id => [...]], 'corrales' => [corral_id => [...]]]
 */
function preciosVenta($db) {
    $filas = $db->query("
        SELECT b.id, b.corral_id, " . sqlPesoActual('b') . " AS peso, c.nombre AS corral, c.es_venta, c.precio_venta_kg
        FROM bovinos b LEFT JOIN corrales c ON c.id = b.corral_id
        WHERE b.estado = 'en_corral'
    ")->fetchAll(PDO::FETCH_ASSOC);
    $costos = $filas ? costosBovinos(array_map(fn($f) => (int)$f['id'], $filas)) : [];
    $m = margenVenta();

    $corrales = [];
    foreach ($db->query("SELECT id, nombre, precio_venta_kg, precio_fecha, capacidad_maxima FROM corrales WHERE es_venta = 1 ORDER BY nombre") as $c) {
        $corrales[$c['id']] = $c + ['n' => 0, 'peso' => 0.0, 'costo' => 0.0, 'peso_min_animal' => null, 'peso_max_animal' => null];
    }
    foreach ($filas as $f) {
        if (!$f['es_venta'] || !isset($corrales[$f['corral_id']])) continue;
        $c = &$corrales[$f['corral_id']];
        $c['n']++;
        $c['peso'] += (float)$f['peso'];
        $c['costo'] += $costos[$f['id']]['total'] ?? 0;
        $c['peso_min_animal'] = $c['peso_min_animal'] === null ? (float)$f['peso'] : min($c['peso_min_animal'], (float)$f['peso']);
        $c['peso_max_animal'] = $c['peso_max_animal'] === null ? (float)$f['peso'] : max($c['peso_max_animal'], (float)$f['peso']);
        unset($c);
    }
    foreach ($corrales as &$c) {
        $c['minimo'] = $c['peso'] > 0 ? round($c['costo'] / $c['peso'], 2) : 0;
        $c['piso'] = pisoPorKg($c['minimo']);
        $c['sugerido'] = $c['minimo'] > 0 ? max($c['piso'], redondearPrecio($c['minimo'] * (1 + $m / 100))) : 0;
        $c['fijo'] = $c['precio_venta_kg'] !== null ? (float)$c['precio_venta_kg'] : null;
        // Si el precio fijado quedo abajo del piso (los costos subieron), se vende al piso
        $c['recomendado'] = max($c['fijo'] ?? $c['sugerido'], $c['piso']);
    }
    unset($c);

    $bovinos = [];
    foreach ($filas as $f) {
        $costo = $costos[$f['id']]['total'] ?? 0;
        $peso = (float)$f['peso'];
        if ($f['es_venta'] && isset($corrales[$f['corral_id']])) {
            $c = $corrales[$f['corral_id']];
            // El minimo de CADA animal sale de lo invertido en el (no del promedio del corral).
            // El margen de ganancia se aplica SI O SI a cada animal: si uno costo mas que el promedio,
            // su precio es su propio costo + margen (no solo el minimo establecido)
            $propio = $peso > 0 ? round($costo / $peso, 2) : 0;
            $min = max($c['minimo'], $propio);
            $piso = max($c['piso'], pisoPorKg($propio));
            $conMargen = $propio > 0 ? redondearPrecio($propio * (1 + $m / 100)) : 0;
            $rec = max($c['recomendado'], $piso, $conMargen);
        } else {
            $min = $peso > 0 ? round($costo / $peso, 2) : 0;
            $piso = pisoPorKg($min);
            $rec = $min > 0 ? max($piso, redondearPrecio($min * (1 + $m / 100))) : 0;
        }
        $bovinos[$f['id']] = ['minimo' => $min, 'piso' => $piso, 'recomendado' => $rec, 'peso' => $peso, 'costo' => $costo,
                              'corral_id' => $f['corral_id'], 'corral' => $f['corral'], 'es_venta' => (int)$f['es_venta']];
        // Valor real del corral: cada animal a su precio (algunos pueden ir arriba del precio del corral)
        if ($f['es_venta'] && isset($corrales[$f['corral_id']])) {
            $cc = &$corrales[$f['corral_id']];
            $cc['valor'] = ($cc['valor'] ?? 0) + $peso * $rec;
            // Rango de precio del corral: del animal mas barato al mas caro por kg
            $cc['precio_desde'] = isset($cc['precio_desde']) ? min($cc['precio_desde'], $rec) : $rec;
            $cc['precio_hasta'] = isset($cc['precio_hasta']) ? max($cc['precio_hasta'], $rec) : $rec;
            unset($cc);
        }
    }
    return ['bovinos' => $bovinos, 'corrales' => $corrales];
}

/** Descuentos autorizados que aun no se usan (del vendedor, o todos si es admin), con sus bovinos */
function descuentosAprobados($db, $usuario_id, $esAdmin) {
    $sql = "SELECT s.*, u.nombre AS vendedor FROM solicitudes_descuento s JOIN usuarios u ON u.id = s.usuario_id
            WHERE s.estado = 'aprobada'" . ($esAdmin ? '' : ' AND s.usuario_id = ' . (int)$usuario_id) . " ORDER BY s.id DESC";
    $out = [];
    foreach ($db->query($sql) as $s) { $s['bovinos'] = []; $out[$s['id']] = $s; }
    if ($out) {
        $ids = implode(',', array_keys($out));
        foreach ($db->query("SELECT solicitud_id, bovino_id FROM solicitud_descuento_bovinos WHERE solicitud_id IN ($ids)") as $r) {
            $out[$r['solicitud_id']]['bovinos'][] = (int)$r['bovino_id'];
        }
    }
    return $out;
}


/**
 * Revisa que un grupo de bovinos con su precio no quede abajo del precio minimo establecido.
 * $renglones: [['bovino_id', 'peso', 'precio', 'id_siniiga'?], ...]
 *  - cada precio por kg >= piso de su corral / animal
 *  - y el total >= lo invertido en esos animales + la ganancia minima (asi ningun grupo se vende perdiendo)
 * @return string|null mensaje de error, o null si esta bien
 */
function errorPrecioMinimo($db, array $renglones, ?array $precios = null) {
    $precios = $precios ?? preciosVenta($db);
    $importe = 0; $invertido = 0;
    foreach ($renglones as $r) {
        $p = $precios['bovinos'][$r['bovino_id']] ?? null;
        if (!$p) continue;   // ya no esta en corral: lo detecta otra validacion
        if ((float)$r['precio'] + 0.001 < $p['piso']) {
            return ($r['id_siniiga'] ?? 'Un bovino') . ': ' . dinero($r['precio']) . '/kg esta abajo del precio minimo establecido de ' . dinero($p['piso'])
                 . '/kg (lo invertido + ' . GANANCIA_MINIMA_VENTA . '% de ganancia). No se puede vender asi.';
        }
        $importe += (float)$r['peso'] * (float)$r['precio'];
        $invertido += (float)$p['costo'];
    }
    $necesario = $invertido * (1 + GANANCIA_MINIMA_VENTA / 100);
    if ($invertido > 0 && $importe + 0.01 < $necesario) {
        return 'Con esos precios la venta da ' . dinero($importe) . ' y en esos animales se invirtieron ' . dinero($invertido)
             . '. Lo minimo es ' . dinero($necesario) . ' (lo invertido + ' . GANANCIA_MINIMA_VENTA . '% de ganancia). No se puede vender asi.';
    }
    return null;
}

/**
 * Precio minimo establecido (por kg, parejo para todo el grupo) de un grupo de bovinos:
 * el mayor entre el minimo de sus corrales y lo invertido EN ESOS animales + la ganancia minima.
 */
function pisoGrupo($db, array $bovinoIds, ?array $precios = null) {
    $precios = $precios ?? preciosVenta($db);
    $kg = 0; $tot = 0; $inv = 0; $max = 0;
    foreach ($bovinoIds as $id) {
        $p = $precios['bovinos'][(int)$id] ?? null;
        if (!$p) continue;
        $kg += $p['peso']; $tot += $p['piso'] * $p['peso']; $inv += $p['costo']; $max = max($max, $p['piso']);
    }
    if ($kg <= 0) return 0;
    return max($max, redondearPrecio($tot / $kg), pisoPorKg($inv / $kg));
}
