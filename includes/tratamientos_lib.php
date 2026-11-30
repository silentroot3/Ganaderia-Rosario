<?php
/**
 * Tratamientos, inventario de medicamentos y retiro (HU-011)
 * Proyecto: Ganaderia El Rosario
 */
require_once __DIR__ . '/alertas_lib.php';

/**
 * Registra un tratamiento completo:
 *  - toma dias de retiro del medicamento (o el valor indicado por el veterinario)
 *  - con varias dosis (ej. 5 dosis cada 24 h) descuenta TODAS del inventario de una vez:
 *    quedan reservadas para este bovino; la primera se marca aplicada y las demas pendientes
 *  - calcula el costo (cantidad total * precio unitario del inventario)
 *  - si el stock queda en/bajo el minimo avisa a veterinario y administrador
 *
 * @return int id del tratamiento
 * @throws Exception si no hay stock suficiente o faltan datos
 */
function registrarTratamiento($bovino_id, $medicamento_id, $dosis, $via, $diagnostico,
                              $observaciones, $usuario_id, $dias_retiro = null,
                              $num_dosis = 1, $intervalo_horas = 24) {
    $db = Database::getInstance()->getConnection();

    $dosis = (float)$dosis;
    $num_dosis = max(1, min(60, (int)$num_dosis));
    $intervalo_horas = max(1, (int)$intervalo_horas);
    $total = round($dosis * $num_dosis, 2);
    if ($dosis <= 0) {
        throw new Exception('La dosis debe ser mayor a 0');
    }
    if (trim($diagnostico) === '') {
        throw new Exception('El diagnostico es obligatorio');
    }

    $propia = !$db->inTransaction();
    if ($propia) $db->beginTransaction();

    try {
        $stmt = $db->prepare("SELECT id, id_siniiga, estado FROM bovinos WHERE id = ? FOR UPDATE");
        $stmt->execute([$bovino_id]);
        $bov = $stmt->fetch();
        if (!$bov) throw new Exception('Bovino no encontrado');
        if (in_array($bov['estado'], ['vendido', 'muerto', 'devuelto'], true)) {
            throw new Exception('El bovino ya no esta en el rancho (' . $bov['estado'] . ')');
        }

        $stmt = $db->prepare("SELECT * FROM medicamentos WHERE id = ? AND activo = 1");
        $stmt->execute([$medicamento_id]);
        $med = $stmt->fetch();
        if (!$med) throw new Exception('Medicamento no valido');

        // Ya tiene este mismo medicamento en curso: las tomas que faltan se aplican desde la agenda
        $stmt = $db->prepare("
            SELECT t.id, t.num_dosis,
                   (SELECT COUNT(*) FROM tratamiento_dosis d WHERE d.tratamiento_id = t.id AND d.estado = 'aplicada') AS aplicadas
            FROM tratamientos t
            WHERE t.bovino_id = ? AND t.medicamento_id = ?
              AND EXISTS (SELECT 1 FROM tratamiento_dosis d WHERE d.tratamiento_id = t.id AND d.estado = 'pendiente')
            LIMIT 1
        ");
        $stmt->execute([$bovino_id, $medicamento_id]);
        if ($activo = $stmt->fetch()) {
            throw new Exception("{$bov['id_siniiga']} ya tiene un tratamiento en curso con {$med['nombre']} "
                . "(lleva {$activo['aplicadas']} de {$activo['num_dosis']} dosis). Aplica las que faltan desde la agenda "
                . "o cancela las restantes antes de recetar uno nuevo.");
        }

        $stmt = $db->prepare("SELECT * FROM inventario_medicamentos WHERE medicamento_id = ? FOR UPDATE");
        $stmt->execute([$medicamento_id]);
        $inv = $stmt->fetch();
        if (!$inv) {
            throw new Exception("{$med['nombre']} no esta en el inventario. Registre primero una entrada.");
        }
        if ((float)$inv['stock_actual'] < $total) {
            throw new Exception("Stock insuficiente de {$med['nombre']}: hay "
                . number_format($inv['stock_actual'], 2) . " {$inv['unidad']} y el tratamiento necesita "
                . number_format($total, 2) . ($num_dosis > 1 ? " ($num_dosis dosis de " . number_format($dosis, 2) . ")" : ''));
        }

        $dias = $dias_retiro === null || $dias_retiro === '' ? (int)$med['dias_retiro'] : max(0, (int)$dias_retiro);
        // El retiro cuenta desde la ultima dosis programada
        $ultimaDosis = time() + ($num_dosis - 1) * $intervalo_horas * 3600;
        $finRetiro = $dias > 0 ? date('Y-m-d', $ultimaDosis + $dias * 86400) : null;
        $costo = round($total * (float)($inv['precio_unitario'] ?? 0), 2);
        $via = $via !== '' && $via !== null ? $via : ($med['via_administracion'] ?? null);

        $db->prepare("
            INSERT INTO tratamientos
                (bovino_id, medicamento_id, dosis, num_dosis, intervalo_horas, cantidad_total, via_administracion, diagnostico,
                 dias_retiro, fecha_aplicacion, fecha_fin_retiro, costo, veterinario_id, observaciones, estado)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?)
        ")->execute([$bovino_id, $medicamento_id, $dosis, $num_dosis, $intervalo_horas, $total, $via, $diagnostico,
                     $dias, $finRetiro, $costo, $usuario_id, $observaciones ?: null,
                     $num_dosis > 1 ? 'en_curso' : 'terminado']);
        $tratamiento_id = (int)$db->lastInsertId();

        // Calendario de dosis: la 1a se aplica ahora, las demas quedan pendientes (ya descontadas = reservadas)
        $insDosis = $db->prepare("
            INSERT INTO tratamiento_dosis (tratamiento_id, numero, cantidad, fecha_programada, estado, fecha_aplicada, usuario_id)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        for ($n = 1; $n <= $num_dosis; $n++) {
            $cuando = date('Y-m-d H:i:s', time() + ($n - 1) * $intervalo_horas * 3600);
            $insDosis->execute([$tratamiento_id, $n, $dosis, $cuando,
                                $n === 1 ? 'aplicada' : 'pendiente', $n === 1 ? $cuando : null, $n === 1 ? $usuario_id : null]);
        }

        $db->prepare("UPDATE inventario_medicamentos SET stock_actual = stock_actual - ? WHERE medicamento_id = ?")
           ->execute([$total, $medicamento_id]);

        $db->prepare("
            INSERT INTO movimientos_medicamento
                (medicamento_id, tipo, cantidad, precio_unitario, referencia, bovino_id, usuario_id)
            VALUES (?, 'salida', ?, ?, ?, ?, ?)
        ")->execute([$medicamento_id, $total, $inv['precio_unitario'] ?? 0,
                     'Tratamiento #' . $tratamiento_id . ($num_dosis > 1 ? " ($num_dosis dosis reservadas)" : ''),
                     $bovino_id, $usuario_id]);

        $nuevoStock = (float)$inv['stock_actual'] - $total;

        if ($propia) $db->commit();

        // Avisos (fuera de la transaccion: no deben romper el tratamiento)
        if ($nuevoStock <= (float)$inv['stock_minimo']) {
            $msg = "Medicamento bajo: {$med['nombre']} quedan " . number_format($nuevoStock, 1)
                 . " {$inv['unidad']}. Solicite mas al administrador.";
            crearAlerta('medicamento_bajo', $msg, 'veterinario', null, null, null, ['medicamento_id' => $medicamento_id]);
            crearAlerta('medicamento_bajo', $msg, 'admin', null, null, null, ['medicamento_id' => $medicamento_id]);
        }
        if ($dias > 0) {
            crearAlerta('retiro_activo',
                "{$bov['id_siniiga']} en retiro por {$med['nombre']} hasta " . date('d/m/Y', strtotime($finRetiro)) . ".",
                'admin', $bovino_id);
        }

        return $tratamiento_id;
    } catch (Exception $e) {
        if ($propia && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Fecha en que el bovino puede venderse (null si no tiene retiro activo) */
function fechaFinRetiro($bovino_id) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("
        SELECT MAX(fecha_fin_retiro) FROM tratamientos
        WHERE bovino_id = ? AND fecha_fin_retiro >= CURDATE()
    ");
    $stmt->execute([$bovino_id]);
    $f = $stmt->fetchColumn();
    return $f ?: null;
}

function tieneRetiroActivo($bovino_id) {
    return fechaFinRetiro($bovino_id) !== null;
}

/** Fragmento SQL: el bovino NO tiene retiro activo (para listas de venta) */
function sqlSinRetiro($alias = 'b') {
    return "NOT EXISTS (SELECT 1 FROM tratamientos tr
                        WHERE tr.bovino_id = {$alias}.id AND tr.fecha_fin_retiro >= CURDATE())";
}

/**
 * Cuanto antes de la hora programada se permite aplicar una dosis
 * (10% del intervalo, entre 15 min y 2 h). Ej: cada 24 h -> se habilita 2 h antes.
 */
function toleranciaDosisSeg($intervalo_horas) {
    return (int)max(900, min(7200, $intervalo_horas * 3600 * 0.10));
}

/**
 * Siguiente dosis pendiente de un tratamiento y desde cuando se puede aplicar.
 * La siguiente toca "cada X horas" contadas desde la ultima que SI se aplico
 * (si se aplico tarde, la siguiente tambien se recorre).
 *
 * @return array|null ['dosis' => fila, 'toca' => ts, 'desde' => ts, 'puede' => bool,
 *                     'atrasada' => bool, 'mensaje' => texto corto, 'ultima' => ts|null]
 */
function siguienteDosis($tratamiento_id, $ahora = null) {
    $db = Database::getInstance()->getConnection();
    $ahora = $ahora ?? time();
    $stmt = $db->prepare("SELECT intervalo_horas FROM tratamientos WHERE id = ?");
    $stmt->execute([$tratamiento_id]);
    $intervalo = max(1, (int)$stmt->fetchColumn());

    $stmt = $db->prepare("SELECT * FROM tratamiento_dosis WHERE tratamiento_id = ? AND estado = 'pendiente' ORDER BY numero LIMIT 1");
    $stmt->execute([$tratamiento_id]);
    $d = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$d) return null;

    $stmt = $db->prepare("SELECT MAX(fecha_aplicada) FROM tratamiento_dosis WHERE tratamiento_id = ? AND estado = 'aplicada'");
    $stmt->execute([$tratamiento_id]);
    $ultima = $stmt->fetchColumn();
    return estadoDosis($d, $intervalo, $ultima ? strtotime($ultima) : null, $ahora);
}

/** Calcula si una dosis pendiente ya se puede aplicar (sin consultar la BD) */
function estadoDosis(array $d, $intervalo_horas, $ultimaTs, $ahora = null) {
    $ahora = $ahora ?? time();
    $toca = strtotime($d['fecha_programada']);
    if ($ultimaTs) $toca = max($toca, $ultimaTs + $intervalo_horas * 3600);
    $desde = $toca - toleranciaDosisSeg($intervalo_horas);
    $puede = $ahora >= $desde;
    $atrasada = $ahora > $toca + 3600;
    if (!$puede) {
        $msg = 'Le vuelve a tocar ' . textoCuando($toca, $ahora) . ' (en ' . textoFalta($toca - $ahora) . ')';
    } elseif ($atrasada) {
        $msg = 'Atrasada ' . textoFalta($ahora - $toca) . ': tocaba ' . textoCuando($toca, $ahora);
    } else {
        $msg = 'Ya le toca (' . date('H:i', $toca) . ')';
    }
    return ['dosis' => $d, 'toca' => $toca, 'desde' => $desde, 'puede' => $puede,
            'atrasada' => $atrasada, 'mensaje' => $msg, 'ultima' => $ultimaTs];
}

/** "hoy 14:30", "mañana 09:00", "lun 24/11 09:00" */
function textoCuando($ts, $ahora = null) {
    $ahora = $ahora ?? time();
    $dias = (int)round((strtotime(date('Y-m-d', $ts)) - strtotime(date('Y-m-d', $ahora))) / 86400);
    if ($dias === 0) return 'hoy ' . date('H:i', $ts);
    if ($dias === 1) return 'mañana ' . date('H:i', $ts);
    if ($dias === -1) return 'ayer ' . date('H:i', $ts);
    $sem = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb'][(int)date('w', $ts)];
    return $sem . ' ' . date('d/m H:i', $ts);
}

/** 5400 -> "1 h 30 min" */
function textoFalta($seg) {
    $seg = max(0, (int)$seg);
    $d = intdiv($seg, 86400); $h = intdiv($seg % 86400, 3600); $m = intdiv($seg % 3600, 60);
    if ($d > 0) return $d . ' d' . ($h ? " $h h" : '');
    if ($h > 0) return $h . ' h' . ($m ? " $m min" : '');
    return max(1, $m) . ' min';
}

/**
 * Aplica la SIGUIENTE dosis pendiente de su tratamiento, solo si ya le toca.
 * - No deja aplicar dos veces la misma toma ni adelantarse (ej. cada 24 h: hasta el dia siguiente)
 * - Si se aplica tarde, las dosis que faltan se recorren para respetar el intervalo
 * - Cuando ya no quedan dosis el tratamiento termina y el retiro cuenta desde la ultima
 */
function aplicarDosis($dosis_id, $usuario_id, $observacion = '') {
    $db = Database::getInstance()->getConnection();
    $propia = !$db->inTransaction();
    if ($propia) $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT * FROM tratamiento_dosis WHERE id = ?");
        $stmt->execute([$dosis_id]);
        $d = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$d) throw new Exception('Dosis no encontrada');

        // Bloquea el tratamiento: dos clics al mismo tiempo no aplican dos dosis
        $stmt = $db->prepare("SELECT * FROM tratamientos WHERE id = ? FOR UPDATE");
        $stmt->execute([$d['tratamiento_id']]);
        $t = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$t) throw new Exception('Tratamiento no encontrado');

        $sig = siguienteDosis($t['id']);
        if (!$sig) throw new Exception('Este tratamiento ya no tiene dosis pendientes');
        if ((int)$sig['dosis']['id'] !== (int)$dosis_id) {
            throw new Exception("Primero va la dosis {$sig['dosis']['numero']} de {$t['num_dosis']}");
        }
        if (!$sig['puede']) {
            throw new Exception('Aun no le toca. ' . $sig['mensaje'] . '.');
        }

        $ahora = time();
        $db->prepare("UPDATE tratamiento_dosis SET estado = 'aplicada', fecha_aplicada = FROM_UNIXTIME(?), usuario_id = ? WHERE id = ?")
           ->execute([$ahora, $usuario_id, $dosis_id]);

        // Recorrer las que faltan para que respeten "cada X horas" desde esta aplicacion
        $intervalo = max(1, (int)$t['intervalo_horas']);
        $stmt = $db->prepare("SELECT id, numero FROM tratamiento_dosis WHERE tratamiento_id = ? AND estado = 'pendiente' ORDER BY numero");
        $stmt->execute([$t['id']]);
        $upd = $db->prepare("UPDATE tratamiento_dosis SET fecha_programada = FROM_UNIXTIME(?) WHERE id = ?");
        $k = 0; $ultimaProgramada = $ahora;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $k++;
            $ultimaProgramada = $ahora + $k * $intervalo * 3600;
            $upd->execute([$ultimaProgramada, $p['id']]);
        }

        // Retiro: desde la ultima dosis (programada o, si ya termino, la aplicada)
        $finRetiro = $t['dias_retiro'] > 0 ? date('Y-m-d', $ultimaProgramada + $t['dias_retiro'] * 86400) : null;
        $db->prepare("UPDATE tratamientos SET estado = IF(?, 'terminado', estado), fecha_fin_retiro = COALESCE(?, fecha_fin_retiro),
                             observaciones = IF(? = '', observaciones, CONCAT_WS(' | ', observaciones, ?))
                      WHERE id = ?")
           ->execute([$k === 0 ? 1 : 0, $finRetiro, $observacion, "Dosis {$d['numero']}: $observacion", $t['id']]);

        if ($propia) $db->commit();
        $d['restantes'] = $k;
        $d['siguiente'] = $k > 0 ? $ahora + $intervalo * 3600 : null;
        return $d;
    } catch (Exception $e) {
        if ($propia && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Tratamientos en curso de un bovino con su siguiente dosis calculada */
function tratamientosActivos($bovino_id) {
    $db = Database::getInstance()->getConnection();
    $stmt = $db->prepare("
        SELECT t.*, m.nombre AS medicamento, COALESCE(i.unidad, 'ml') AS unidad
        FROM tratamientos t
        JOIN medicamentos m ON m.id = t.medicamento_id
        LEFT JOIN inventario_medicamentos i ON i.medicamento_id = t.medicamento_id
        WHERE t.bovino_id = ? AND EXISTS (SELECT 1 FROM tratamiento_dosis d WHERE d.tratamiento_id = t.id AND d.estado = 'pendiente')
        ORDER BY t.fecha_aplicacion
    ");
    $stmt->execute([$bovino_id]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $q = $db->prepare("SELECT * FROM tratamiento_dosis WHERE tratamiento_id = ? ORDER BY numero");
        $q->execute([$t['id']]);
        $t['dosis_lista'] = $q->fetchAll(PDO::FETCH_ASSOC);
        $t['siguiente'] = siguienteDosis($t['id']);
        $out[] = $t;
    }
    return $out;
}

/**
 * Cancela las dosis que faltan de un tratamiento y regresa ese medicamento reservado al stock
 * (ej. el animal se recupero antes). El costo y el retiro se ajustan a lo realmente aplicado.
 */
function cancelarDosisPendientes($tratamiento_id, $usuario_id, $motivo = '') {
    $db = Database::getInstance()->getConnection();
    $propia = !$db->inTransaction();
    if ($propia) $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT * FROM tratamientos WHERE id = ? FOR UPDATE");
        $stmt->execute([$tratamiento_id]);
        $t = $stmt->fetch();
        if (!$t) throw new Exception('Tratamiento no encontrado');

        $stmt = $db->prepare("SELECT COUNT(*), COALESCE(SUM(cantidad), 0) FROM tratamiento_dosis WHERE tratamiento_id = ? AND estado = 'pendiente'");
        $stmt->execute([$tratamiento_id]);
        [$n, $devolver] = $stmt->fetch(PDO::FETCH_NUM);
        if ((int)$n === 0) throw new Exception('Este tratamiento ya no tiene dosis pendientes');

        $db->prepare("UPDATE tratamiento_dosis SET estado = 'cancelada', usuario_id = ? WHERE tratamiento_id = ? AND estado = 'pendiente'")
           ->execute([$usuario_id, $tratamiento_id]);
        $db->prepare("UPDATE inventario_medicamentos SET stock_actual = stock_actual + ? WHERE medicamento_id = ?")
           ->execute([$devolver, $t['medicamento_id']]);
        $stmt = $db->prepare("SELECT precio_unitario FROM inventario_medicamentos WHERE medicamento_id = ?");
        $stmt->execute([$t['medicamento_id']]);
        $precio = (float)$stmt->fetchColumn();
        $db->prepare("
            INSERT INTO movimientos_medicamento (medicamento_id, tipo, cantidad, precio_unitario, referencia, bovino_id, usuario_id)
            VALUES (?, 'entrada', ?, ?, ?, ?, ?)
        ")->execute([$t['medicamento_id'], $devolver, $precio,
                     "Devolucion de $n dosis no aplicadas, tratamiento #$tratamiento_id", $t['bovino_id'], $usuario_id]);

        // Retiro desde la ultima dosis realmente aplicada
        $stmt = $db->prepare("SELECT MAX(fecha_aplicada) FROM tratamiento_dosis WHERE tratamiento_id = ? AND estado = 'aplicada'");
        $stmt->execute([$tratamiento_id]);
        $ultima = $stmt->fetchColumn();
        $finRetiro = $t['dias_retiro'] > 0 && $ultima ? date('Y-m-d', strtotime($ultima) + $t['dias_retiro'] * 86400) : null;
        $db->prepare("
            UPDATE tratamientos
            SET estado = 'cancelado', costo = GREATEST(costo - ?, 0), fecha_fin_retiro = ?,
                observaciones = CONCAT_WS(' | ', observaciones, ?)
            WHERE id = ?
        ")->execute([round($devolver * $precio, 2), $finRetiro,
                     "Cancelado: $n dosis devueltas al inventario" . ($motivo ? " ($motivo)" : ''), $tratamiento_id]);
        if ($propia) $db->commit();
        return [(int)$n, (float)$devolver];
    } catch (Exception $e) {
        if ($propia && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/**
 * ALARGAR UN TRATAMIENTO: el veterinario decide dejarlo mas tiempo con el medicamento.
 * Agrega $extra dosis al final (misma cantidad y mismo "cada X horas"), las aparta del inventario,
 * y recalcula costo, total de dosis y fin del retiro.
 * @return array ['agregadas' => n, 'total' => num_dosis nuevo, 'termina' => ts de la ultima dosis]
 */
function alargarTratamiento($tratamiento_id, $extra, $usuario_id, $motivo = '') {
    $extra = (int)$extra;
    if ($extra < 1 || $extra > 30) throw new Exception('Indica cuantas dosis mas (de 1 a 30)');
    $db = Database::getInstance()->getConnection();
    $propia = !$db->inTransaction();
    if ($propia) $db->beginTransaction();
    try {
        $stmt = $db->prepare("SELECT t.*, m.nombre AS medicamento, b.id_siniiga, b.estado AS estado_bovino
                              FROM tratamientos t JOIN medicamentos m ON m.id = t.medicamento_id JOIN bovinos b ON b.id = t.bovino_id
                              WHERE t.id = ? FOR UPDATE");
        $stmt->execute([$tratamiento_id]);
        $t = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$t) throw new Exception('Tratamiento no encontrado');
        if (in_array($t['estado_bovino'], ['vendido', 'muerto', 'devuelto'], true)) throw new Exception('El bovino ya no esta en el rancho');

        $stmt = $db->prepare("SELECT COUNT(*) FROM tratamiento_dosis WHERE tratamiento_id = ? AND estado = 'pendiente'");
        $stmt->execute([$tratamiento_id]);
        if ((int)$stmt->fetchColumn() === 0) {
            throw new Exception('Este tratamiento ya termino. Para seguir medicandolo receta uno nuevo.');
        }

        $dosis = (float)$t['dosis'];
        $cantidad = round($dosis * $extra, 2);
        $stmt = $db->prepare("SELECT * FROM inventario_medicamentos WHERE medicamento_id = ? FOR UPDATE");
        $stmt->execute([$t['medicamento_id']]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv || (float)$inv['stock_actual'] < $cantidad) {
            throw new Exception("No alcanza {$t['medicamento']}: hay " . number_format((float)($inv['stock_actual'] ?? 0), 2) . ' '
                . ($inv['unidad'] ?? 'ml') . " y $extra dosis mas necesitan " . number_format($cantidad, 2) . '. Pide mas en Solicitudes.');
        }

        // Las nuevas van despues de la ultima, cada X horas
        $intervalo = max(1, (int)$t['intervalo_horas']);
        $stmt = $db->prepare("SELECT MAX(fecha_programada) FROM tratamiento_dosis WHERE tratamiento_id = ? AND estado = 'pendiente'");
        $stmt->execute([$tratamiento_id]);
        $ultFecha = $stmt->fetchColumn();
        $stmt = $db->prepare("SELECT MAX(numero) FROM tratamiento_dosis WHERE tratamiento_id = ?");
        $stmt->execute([$tratamiento_id]);
        $num = (int)$stmt->fetchColumn();
        $base = strtotime($ultFecha);
        $ins = $db->prepare("INSERT INTO tratamiento_dosis (tratamiento_id, numero, cantidad, fecha_programada, estado) VALUES (?, ?, ?, FROM_UNIXTIME(?), 'pendiente')");
        for ($k = 1; $k <= $extra; $k++) {
            $ins->execute([$tratamiento_id, $num + $k, $dosis, $base + $k * $intervalo * 3600]);
        }
        $termina = $base + $extra * $intervalo * 3600;

        $precio = (float)($inv['precio_unitario'] ?? 0);
        $db->prepare("UPDATE inventario_medicamentos SET stock_actual = stock_actual - ? WHERE medicamento_id = ?")->execute([$cantidad, $t['medicamento_id']]);
        $db->prepare("INSERT INTO movimientos_medicamento (medicamento_id, tipo, cantidad, precio_unitario, referencia, bovino_id, usuario_id)
                      VALUES (?, 'salida', ?, ?, ?, ?, ?)")
           ->execute([$t['medicamento_id'], $cantidad, $precio, "Tratamiento #$tratamiento_id alargado ($extra dosis mas reservadas)", $t['bovino_id'], $usuario_id]);

        $finRetiro = $t['dias_retiro'] > 0 ? date('Y-m-d', $termina + $t['dias_retiro'] * 86400) : $t['fecha_fin_retiro'];
        $nuevoTotal = (int)$t['num_dosis'] + $extra;
        $db->prepare("UPDATE tratamientos SET num_dosis = ?, cantidad_total = cantidad_total + ?, costo = costo + ?, fecha_fin_retiro = ?, estado = 'en_curso',
                             observaciones = CONCAT_WS(' | ', observaciones, ?) WHERE id = ?")
           ->execute([$nuevoTotal, $cantidad, round($cantidad * $precio, 2), $finRetiro,
                      'Alargado ' . date('d/m/Y') . ": +$extra dosis" . ($motivo !== '' ? " ($motivo)" : ''), $tratamiento_id]);
        $nuevoStock = (float)$inv['stock_actual'] - $cantidad;
        if ($propia) $db->commit();

        if ($nuevoStock <= (float)$inv['stock_minimo']) {
            $msg = "Medicamento bajo: {$t['medicamento']} quedan " . number_format($nuevoStock, 1) . " {$inv['unidad']}. Solicite mas al administrador.";
            crearAlerta('medicamento_bajo', $msg, 'veterinario', null, null, null, ['medicamento_id' => (int)$t['medicamento_id']]);
            crearAlerta('medicamento_bajo', $msg, 'admin', null, null, null, ['medicamento_id' => (int)$t['medicamento_id']]);
        }
        if ($t['dias_retiro'] > 0 && $finRetiro) {
            crearAlerta('retiro_activo', "{$t['id_siniiga']} en retiro por {$t['medicamento']} hasta " . date('d/m/Y', strtotime($finRetiro)) . '.', 'admin', (int)$t['bovino_id']);
        }
        return ['agregadas' => $extra, 'total' => $nuevoTotal, 'termina' => $termina];
    } catch (Exception $e) {
        if ($propia && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Medicamento apartado en dosis pendientes, por medicamento_id */
function medicamentoReservado() {
    $db = Database::getInstance()->getConnection();
    return $db->query("
        SELECT t.medicamento_id, SUM(d.cantidad)
        FROM tratamiento_dosis d JOIN tratamientos t ON t.id = d.tratamiento_id
        WHERE d.estado = 'pendiente' GROUP BY t.medicamento_id
    ")->fetchAll(PDO::FETCH_KEY_PAIR);
}
