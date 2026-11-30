<?php
/**
 * Alertas del sistema (HU-017) y notificaciones entre roles
 * Proyecto: Ganaderia El Rosario
 */

/**
 * Crea una alerta evitando duplicados: si ya existe una alerta SIN ATENDER (leida o no) del mismo
 * tipo, rol y objetivo (bovino/corral/ingrediente/solicitud/medicamento), solo
 * actualiza su mensaje (y si el mensaje cambio, la vuelve a poner como nueva).
 *
 * $extra: ['solicitud_id' => .., 'medicamento_id' => .., 'venta_id' => .., 'usuario_id' => solo para esa persona]
 * Cada solicitud tiene SU alerta: antes todas se juntaban en una y la respuesta del
 * admin sobrescribia el aviso original.
 */
function crearAlerta($tipo, $mensaje, $rol_destino = null, $bovino_id = null, $corral_id = null, $ingrediente_id = null, array $extra = []) {
    // Una alerta nunca debe tumbar la operacion principal (tratamiento, comida, venta...)
    try {
        return _crearAlerta($tipo, $mensaje, $rol_destino, $bovino_id, $corral_id, $ingrediente_id, $extra);
    } catch (Exception $e) {
        error_log('crearAlerta: ' . $e->getMessage() . ' (¿se aplicaron las migraciones de database/?)');
        return 0;
    }
}

function _crearAlerta($tipo, $mensaje, $rol_destino, $bovino_id, $corral_id, $ingrediente_id, array $extra = []) {
    $db = Database::getInstance()->getConnection();
    $sol = isset($extra['solicitud_id']) ? (int)$extra['solicitud_id'] : null;
    $med = isset($extra['medicamento_id']) ? (int)$extra['medicamento_id'] : null;
    $usr = isset($extra['usuario_id']) ? (int)$extra['usuario_id'] : null;
    $vta = isset($extra['venta_id']) ? (int)$extra['venta_id'] : null;
    $cmp = isset($extra['compra_id']) ? (int)$extra['compra_id'] : null;
    $mensaje = mb_substr($mensaje, 0, 255);

    $stmt = $db->prepare("
        SELECT id FROM alertas
        WHERE atendida = 0 AND tipo = ?
          AND rol_destino <=> ?
          AND bovino_id <=> ?
          AND corral_id <=> ?
          AND ingrediente_id <=> ?
          AND solicitud_id <=> ?
          AND medicamento_id <=> ?
          AND usuario_destino <=> ?
          AND venta_id <=> ?
          AND compra_id <=> ?
        LIMIT 1
    ");
    $stmt->execute([$tipo, $rol_destino, $bovino_id, $corral_id, $ingrediente_id, $sol, $med, $usr, $vta, $cmp]);
    $existente = $stmt->fetchColumn();

    if ($existente) {
        $db->prepare("UPDATE alertas SET leida = IF(mensaje <> ?, 0, leida), created_at = IF(mensaje <> ?, NOW(), created_at), mensaje = ? WHERE id = ?")
           ->execute([$mensaje, $mensaje, $mensaje, $existente]);
        return (int)$existente;
    }

    $db->prepare("
        INSERT INTO alertas (tipo, mensaje, bovino_id, corral_id, ingrediente_id, compra_id, solicitud_id, medicamento_id, venta_id, rol_destino, usuario_destino)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([$tipo, $mensaje, $bovino_id, $corral_id, $ingrediente_id, $cmp, $sol, $med, $vta, $rol_destino, $usr]);
    return (int)$db->lastInsertId();
}

/**
 * Marca como ATENDIDAS las alertas pendientes que cumplan los filtros (ya se resolvio lo que pedian).
 * Ej: resolverAlertas(['solicitud_compra'], ['solicitud_id' => 7], $uid)
 */
function resolverAlertas(array $tipos, array $filtros, $usuario_id = null) {
    try {
        $db = Database::getInstance()->getConnection();
        $permitidos = ['solicitud_id', 'medicamento_id', 'venta_id', 'compra_id', 'ingrediente_id', 'bovino_id', 'rol_destino', 'usuario_destino'];
        $where = ['atendida = 0', 'tipo IN (' . implode(',', array_fill(0, count($tipos), '?')) . ')'];
        $params = array_values($tipos);
        foreach ($filtros as $col => $val) {
            if (!in_array($col, $permitidos, true)) continue;
            $where[] = "$col = ?";
            $params[] = $val;
        }
        $db->prepare("UPDATE alertas SET atendida = 1, atendida_por = ?, fecha_atendida = NOW(), leida = 1, fecha_lectura = COALESCE(fecha_lectura, NOW())
                      WHERE " . implode(' AND ', $where))
           ->execute(array_merge([$usuario_id], $params));
    } catch (Exception $e) {
        error_log('resolverAlertas: ' . $e->getMessage());
    }
}

/** Condicion SQL: alertas que le tocan al usuario (por su rol, y las personales solo a el). Parametros: [rol, user_id] */
function sqlAlertasVisibles($alias = '') {
    $a = $alias ? "$alias." : '';
    return "({$a}rol_destino = ? OR {$a}rol_destino IS NULL OR {$a}rol_destino = '') AND ({$a}usuario_destino IS NULL OR {$a}usuario_destino = ?)";
}

/** Lee un valor de la tabla configuracion */
function configValor($clave, $default = null) {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            $db = Database::getInstance()->getConnection();
            foreach ($db->query("SELECT clave, valor FROM configuracion")->fetchAll() as $r) {
                $cache[$r['clave']] = $r['valor'];
            }
        } catch (Exception $e) {
            error_log('configValor: ' . $e->getMessage());
        }
    }
    return array_key_exists($clave, $cache) && $cache[$clave] !== null && $cache[$clave] !== ''
        ? $cache[$clave] : $default;
}

/**
 * Revisa el estado del rancho y genera las alertas que correspondan.
 * Se llama desde el dashboard y desde /alertas (maximo una vez cada 5 min por sesion).
 */
function generarAlertasAutomaticas($forzar = false) {
    if (!$forzar && isset($_SESSION['alertas_gen']) && (time() - $_SESSION['alertas_gen']) < 300) {
        return;
    }
    $_SESSION['alertas_gen'] = time();

    $db = Database::getInstance()->getConnection();

    try {
        // 1) Alimento bajo el minimo -> alimentador y admin
        $stmt = $db->query("
            SELECT i.id, i.nombre, inv.stock_actual, inv.stock_minimo, inv.unidad
            FROM inventario_alimento inv
            INNER JOIN ingredientes i ON i.id = inv.ingrediente_id
            WHERE i.activo = 1 AND inv.stock_actual <= inv.stock_minimo
        ");
        foreach ($stmt->fetchAll() as $r) {
            $msg = "Stock bajo de {$r['nombre']}: quedan " . number_format($r['stock_actual'], 1)
                 . " {$r['unidad']} (minimo " . number_format($r['stock_minimo'], 1) . "). Solicite mas.";
            crearAlerta('stock_bajo', $msg, 'alimentador', null, null, $r['id']);
            crearAlerta('stock_bajo', $msg, 'admin', null, null, $r['id']);
        }

        // 2) Medicamentos bajo el minimo -> veterinario y admin
        $stmt = $db->query("
            SELECT m.id, m.nombre, inv.stock_actual, inv.stock_minimo, inv.unidad, inv.fecha_caducidad
            FROM inventario_medicamentos inv
            INNER JOIN medicamentos m ON m.id = inv.medicamento_id
            WHERE m.activo = 1
        ");
        foreach ($stmt->fetchAll() as $r) {
            if ($r['stock_actual'] <= $r['stock_minimo']) {
                $msg = "Medicamento bajo: {$r['nombre']} quedan " . number_format($r['stock_actual'], 1)
                     . " {$r['unidad']} (minimo " . number_format($r['stock_minimo'], 1) . ").";
                crearAlerta('medicamento_bajo', $msg, 'veterinario', null, null, null, ['medicamento_id' => $r['id']]);
                crearAlerta('medicamento_bajo', $msg, 'admin', null, null, null, ['medicamento_id' => $r['id']]);
            }
            // La caducidad la revisan en fisico: no se genera alerta
        }


        // 2c) Dosis que ya tocan (o atrasadas) -> veterinario, una alerta por bovino
        $stmt = $db->query("
            SELECT t.bovino_id, b.id_siniiga, COUNT(*) n, MIN(d.fecha_programada) primera
            FROM tratamiento_dosis d
            JOIN tratamientos t ON t.id = d.tratamiento_id
            JOIN bovinos b ON b.id = t.bovino_id
            WHERE d.estado = 'pendiente' AND d.fecha_programada <= NOW()
              AND b.estado NOT IN ('vendido','muerto','devuelto')
            GROUP BY t.bovino_id, b.id_siniiga
        ");
        foreach ($stmt->fetchAll() as $r) {
            $atraso = (time() - strtotime($r['primera'])) / 3600;
            crearAlerta('dosis_pendiente',
                "{$r['id_siniiga']}: le toca medicamento" . ($r['n'] > 1 ? " ({$r['n']} dosis)" : '')
                . ($atraso >= 2 ? ', atrasada ' . floor($atraso) . ' h' : '') . '. Revisa la agenda.',
                'veterinario', $r['bovino_id']);
        }
        // Las alertas de dosis de bovinos que ya no deben nada se dan por atendidas
        $db->exec("UPDATE alertas a SET a.atendida = 1, a.fecha_atendida = NOW(), a.leida = 1, a.fecha_lectura = COALESCE(a.fecha_lectura, NOW())
                   WHERE a.tipo = 'dosis_pendiente' AND a.atendida = 0 AND NOT EXISTS (
                       SELECT 1 FROM tratamiento_dosis d JOIN tratamientos t ON t.id = d.tratamiento_id
                       WHERE t.bovino_id = a.bovino_id AND d.estado = 'pendiente' AND d.fecha_programada <= NOW())");

        // 3) Enfermos (en cuarentena) sin medicina despues de 24 h -> veterinario (urgente)
        $horas = max(1, (int)configValor('alerta_dias_sin_medicina', 1)) * 24;
        $stmt = $db->prepare("
            SELECT b.id, b.id_siniiga
            FROM bovinos b
            WHERE b.en_hospital = 1
              AND b.fecha_entrada_hospital IS NOT NULL
              AND b.fecha_entrada_hospital < (NOW() - INTERVAL ? HOUR)
              AND NOT EXISTS (
                    SELECT 1 FROM tratamientos t
                    WHERE t.bovino_id = b.id AND t.fecha_aplicacion >= b.fecha_entrada_hospital)
        ");
        $stmt->execute([$horas]);
        foreach ($stmt->fetchAll() as $r) {
            crearAlerta('animal_enfermo',
                "URGENTE: {$r['id_siniiga']} lleva mas de {$horas} h en cuarentena sin medicina.",
                'veterinario', $r['id']);
        }
        // Ya salio de cuarentena, o ya tiene medicina desde que entro: la alerta queda atendida
        $db->exec("UPDATE alertas a JOIN bovinos b ON b.id = a.bovino_id
                   SET a.atendida = 1, a.fecha_atendida = NOW(), a.leida = 1, a.fecha_lectura = COALESCE(a.fecha_lectura, NOW())
                   WHERE a.tipo = 'animal_enfermo' AND a.atendida = 0
                     AND (b.en_hospital = 0 OR b.estado IN ('vendido','muerto','devuelto')
                          OR (a.mensaje LIKE '%sin medicina%' AND EXISTS (
                              SELECT 1 FROM tratamientos t WHERE t.bovino_id = b.id AND t.fecha_aplicacion >= b.fecha_entrada_hospital)))");

        // 4) Corrales con bovinos sin pesar -> clasificador
        $dias = (int)configValor('alerta_dias_sin_pesar', 15);
        $stmt = $db->prepare("
            SELECT c.id, c.nombre, COUNT(*) AS n
            FROM bovinos b
            INNER JOIN corrales c ON c.id = b.corral_id
            WHERE b.estado = 'en_corral' AND c.es_hospital = 0
              AND COALESCE((SELECT MAX(p.fecha) FROM pesajes p WHERE p.bovino_id = b.id), DATE(b.created_at))
                  < (CURDATE() - INTERVAL ? DAY)
            GROUP BY c.id, c.nombre
        ");
        $stmt->execute([$dias]);
        foreach ($stmt->fetchAll() as $r) {
            crearAlerta('animal_sin_pesar',
                "Corral {$r['nombre']}: {$r['n']} bovino(s) sin pesar en {$dias}+ dias.",
                'clasificador', null, $r['id']);
        }

        // 5) Vacunas proximas -> veterinario
        $diasVac = (int)configValor('alerta_dias_vacuna', 3);
        $stmt = $db->prepare("
            SELECT v.bovino_id, b.id_siniiga, m.nombre, v.proxima_dosis
            FROM vacunaciones v
            INNER JOIN bovinos b ON b.id = v.bovino_id
            INNER JOIN medicamentos m ON m.id = v.medicamento_id
            WHERE v.proxima_dosis IS NOT NULL
              AND v.proxima_dosis BETWEEN CURDATE() AND (CURDATE() + INTERVAL ? DAY)
              AND b.estado NOT IN ('vendido','muerto','devuelto')
        ");
        $stmt->execute([$diasVac]);
        foreach ($stmt->fetchAll() as $r) {
            crearAlerta('vacuna_proxima',
                "{$r['id_siniiga']}: {$r['nombre']} toca el " . date('d/m/Y', strtotime($r['proxima_dosis'])) . ".",
                'veterinario', $r['bovino_id']);
        }

        // 6) Corrales llenos -> clasificador
        $stmt = $db->query("
            SELECT id, nombre FROM corrales
            WHERE es_hospital = 0 AND es_venta = 0 AND estado != 'Mantenimiento'
              AND capacidad_maxima > 0 AND ocupacion_actual >= capacidad_maxima
        ");
        foreach ($stmt->fetchAll() as $r) {
            crearAlerta('corral_lleno', "El corral {$r['nombre']} esta lleno.", 'clasificador', null, $r['id']);
        }
    } catch (Exception $e) {
        error_log('generarAlertasAutomaticas: ' . $e->getMessage());
    }
}
