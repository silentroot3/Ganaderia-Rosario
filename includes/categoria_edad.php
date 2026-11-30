<?php
/**
 * Categoria y edad del bovino.
 *
 * EDAD QUE AVANZA SOLA
 *  bovinos.edad_meses es la edad que tenia el animal en bovinos.fecha_edad (el dia que llego al rancho,
 *  o el dia que el clasificador la corrigio). La edad de hoy se calcula sumando los dias que han pasado:
 *      edad hoy = edad_meses + dias desde fecha_edad / 30.4375
 *  Asi nadie tiene que andar cambiando la edad de cada animal.
 *
 * EDAD AL VENDER
 *  Se vende al mes mas proximo: si le faltan pocos dias (configuracion dias_redondeo_edad, 10 por defecto)
 *  para cumplir el siguiente mes, se vende con ese mes; si no, con los meses que ya cumplio.
 *      16 meses al llegar + 4 meses y 25 dias en el rancho -> 21 meses (le faltaban 5 dias)
 *      16 meses al llegar + 4 meses y 3 dias en el rancho  -> 20 meses
 *
 * CATEGORIAS
 *  Hembras: Becerra (<12 m) | Vaquilla (12-35 m) | Vaca (36+ m)
 *  Machos:  Becerro (<12 m) | Torete (12-35 m, entero) | Toro (36+ m, entero) | Novillo (castrado)
 *  Novillos (castrados) y toretes (enteros) NO se juntan en el mismo corral.
 */

const DIAS_POR_MES = 30.4375;

/** Edad (meses, con decimales) que tiene hoy un bovino */
function edadActual($edadMeses, $fechaEdad, $hoy = null) {
    if ($edadMeses === null || $edadMeses === '') return null;
    $base = (float)$edadMeses;
    if (!$fechaEdad) return $base;
    $dias = (strtotime($hoy ?: date('Y-m-d')) - strtotime(substr($fechaEdad, 0, 10))) / 86400;
    return $base + max(0, $dias) / DIAS_POR_MES;
}

/** Meses cumplidos hoy (entero, sin redondear hacia arriba) */
function edadMesesHoy($edadMeses, $fechaEdad, $hoy = null) {
    $e = edadActual($edadMeses, $fechaEdad, $hoy);
    return $e === null ? null : (int)floor($e + 1e-9);
}

/** Edad con la que se vende: al mes mas proximo segun los dias que le faltan */
function edadVenta($edadMeses, $fechaEdad, $hoy = null, $diasRedondeo = null) {
    $e = edadActual($edadMeses, $fechaEdad, $hoy);
    if ($e === null) return null;
    if ($diasRedondeo === null) {
        $diasRedondeo = function_exists('configValor') ? (int)configValor('dias_redondeo_edad', 10) : 10;
    }
    $cumplidos = (int)floor($e + 1e-9);
    $faltanDias = ($cumplidos + 1 - $e) * DIAS_POR_MES;
    return $faltanDias <= $diasRedondeo ? $cumplidos + 1 : $cumplidos;
}

/** Texto corto: "18 meses (llego con 16)" */
function textoEdad($edadMeses, $fechaEdad, $conLlegada = false) {
    $hoy = edadMesesHoy($edadMeses, $fechaEdad);
    if ($hoy === null) return '-';
    $t = $hoy . ' meses';
    if ($conLlegada && (int)$edadMeses !== $hoy) $t .= ' <small class="muted">(llegó con ' . (int)$edadMeses . ')</small>';
    return $t;
}

/** Fragmento SQL: edad de hoy en meses (con decimales) */
function sqlEdadActual($alias = 'b') {
    return "({$alias}.edad_meses + GREATEST(DATEDIFF(CURDATE(), COALESCE({$alias}.fecha_edad, DATE({$alias}.created_at))), 0) / " . DIAS_POR_MES . ")";
}

/**
 * RANGO DE EDAD DE CADA CATEGORIA (meses cumplidos, [minimo, maximo]; null = sin limite)
 * No se puede clasificar un bovino en una categoria que no corresponde a su edad
 * (ej. un animal de 30 meses no puede ser Becerro). El Novillo es por castracion, no por edad.
 * Si no se conoce la edad del animal no se restringe.
 */
const RANGOS_EDAD_CATEGORIA = [
    'Becerro'  => [0, 11],  'Becerra'  => [0, 11],
    'Torete'   => [12, 35], 'Vaquilla' => [12, 35],
    'Toro'     => [36, null], 'Vaca'   => [36, null],
    'Novillo'  => [null, null],
];

/** Texto del rango: "menos de 12 meses", "12 a 35 meses", "36 meses o mas" */
function textoRangoCategoria($categoria) {
    [$min, $max] = RANGOS_EDAD_CATEGORIA[$categoria] ?? [null, null];
    if ($min === null && $max === null) return 'cualquier edad';
    if (!$min) return 'menos de ' . ($max + 1) . ' meses';
    if ($max === null) return "$min meses o mas";
    return "$min a $max meses";
}

/** Si la categoria corresponde a la edad (meses cumplidos). Sin edad conocida no se restringe. */
function categoriaValidaPorEdad($categoria, $meses) {
    if ($meses === null || $meses === '' || (int)$meses <= 0) return true;
    [$min, $max] = RANGOS_EDAD_CATEGORIA[$categoria] ?? [null, null];
    $meses = (int)$meses;
    return ($min === null || $meses >= $min) && ($max === null || $meses <= $max);
}

/** Mensaje de error si la categoria no corresponde a la edad, o null si esta bien */
function errorCategoriaEdad($categoria, $meses, $arete = '') {
    if (categoriaValidaPorEdad($categoria, $meses)) return null;
    return ($arete ? "$arete: " : '') . "con " . (int)$meses . " meses no puede ser $categoria ($categoria es de "
         . textoRangoCategoria($categoria) . ')';
}

function categoriaPorEdadPeso($sexo, $meses, $peso) {
    $meses = $meses !== null && $meses !== '' ? (int)$meses : null;
    $peso = (float)$peso;
    $macho = in_array($sexo, ['M', 'MACHO'], true);

    if ($meses !== null && $meses > 0) {
        if ($meses < 12) return $macho ? 'Becerro' : 'Becerra';
        if ($meses < 36) return $macho ? 'Torete' : 'Vaquilla';
        return $macho ? 'Toro' : 'Vaca';
    }
    if ($peso > 0) {
        if ($peso < 200) return $macho ? 'Becerro' : 'Becerra';
        if ($peso < ($macho ? 450 : 400)) return $macho ? 'Torete' : 'Vaquilla';
        return $macho ? 'Toro' : 'Vaca';
    }
    return 'Sin clasificar';
}

/**
 * Categoria que le toca HOY por su edad (respeta si es castrado: un novillo sigue siendo novillo).
 * Sirve para avisar al repesar que ya cambio de etapa (ej. Becerro que cumplio 12 meses -> Torete).
 */
function categoriaSugeridaHoy($sexo, $castrado, $edadMeses, $fechaEdad, $peso) {
    if ($sexo === 'M' && (int)$castrado === 1) return 'Novillo';
    return categoriaPorEdadPeso($sexo, edadMesesHoy($edadMeses, $fechaEdad), $peso);
}
