<?php
/**
 * Bovinos que NO ganan peso (Sprint 9)
 * Un animal que no engorda solo genera gasto (comida y medicina). Se marca como candidato a
 * VENTA RAPIDA o SACRIFICIO cuando, con al menos 30 dias en el rancho y un pesaje despues de llegar,
 * su ganancia diaria de peso promedio desde que llego queda debajo del minimo (configuracion
 * ganancia_minima_kg, 0.40 kg/dia por defecto), o en el ultimo pesaje bajo de peso.
 */
require_once __DIR__ . '/alertas_lib.php';
require_once __DIR__ . '/costos.php';

function bovinosBajoRendimiento($db) {
    $min = (float)configValor('ganancia_minima_kg', 0.40);
    $filas = $db->query("
        SELECT b.id, b.id_siniiga, b.sexo, b.categoria, b.peso_entrada, b.edad_meses, b.fecha_edad, c.nombre AS corral,
               DATEDIFF(CURDATE(), DATE(b.created_at)) AS dias_rancho,
               DATEDIFF(up.fecha, DATE(b.created_at)) AS dias_hasta_peso,
               up.peso AS peso_actual, up.fecha AS fecha_peso, up.gdp AS ganancia_ultima,
               (SELECT COUNT(*) FROM pesajes p WHERE p.bovino_id = b.id) AS n_pesajes
        FROM bovinos b
        LEFT JOIN corrales c ON c.id = b.corral_id
        JOIN pesajes up ON up.id = (SELECT p3.id FROM pesajes p3 WHERE p3.bovino_id = b.id ORDER BY p3.fecha DESC, p3.id DESC LIMIT 1)
        WHERE b.estado = 'en_corral' AND b.en_hospital = 0 AND b.peso_entrada > 0
          AND DATEDIFF(CURDATE(), DATE(b.created_at)) >= 30
          AND DATEDIFF(up.fecha, DATE(b.created_at)) >= 14
    ")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($filas as $f) {
        $dias = max(1, (int)$f['dias_hasta_peso']);
        $prom = ((float)$f['peso_actual'] - (float)$f['peso_entrada']) / $dias;
        $bajo = $f['ganancia_ultima'] !== null && (float)$f['ganancia_ultima'] < 0;
        if ($prom >= $min && !$bajo) continue;
        $f['ganancia_promedio'] = round($prom, 3);
        $f['motivo'] = $bajo ? 'Bajó de peso en el último pesaje' : 'Gana menos de ' . number_format($min, 2) . ' kg al día';
        $out[(int)$f['id']] = $f;
    }
    if ($out) {
        $costos = costosBovinos(array_keys($out));
        foreach ($out as $id => &$f) $f['invertido'] = $costos[$id]['total'] ?? 0;
        unset($f);
    }
    uasort($out, fn($a, $b) => $a['ganancia_promedio'] <=> $b['ganancia_promedio']);
    return $out;
}

/** Un aviso al admin por animal (no se repite mientras no lo lea) */
function avisarBajoRendimiento($db, ?array $lista = null) {
    foreach ($lista ?? bovinosBajoRendimiento($db) as $f) {
        crearAlerta('bajo_rendimiento', "{$f['id_siniiga']} ({$f['corral']}) no está ganando peso: " . number_format($f['ganancia_promedio'], 2)
            . " kg/día desde que llegó. Candidato a venta rápida o sacrificio.", 'admin', (int)$f['id']);
    }
}
