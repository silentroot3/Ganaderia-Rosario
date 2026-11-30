<?php
/**
 * Sistema de asignación automática de corrales
 * Basado en sexo y rango de peso
 */
require_once __DIR__ . "/alertas_lib.php";   // configValor()

function encontrarCorralAdecuado($sexo, $peso, $esHospital = false) {
    $db = Database::getInstance()->getConnection();
    
    if ($esHospital) {
        return corralCuarentena($db, $sexo);   // cuarentena del mismo sexo
    }
    
    $stmt = $db->prepare("
        SELECT * FROM corrales
        WHERE es_hospital = 0
          AND es_venta = 0
          AND (sexo_permitido = ? OR sexo_permitido = 'Mixto')
          AND peso_min IS NOT NULL
          AND peso_max IS NOT NULL
          AND ? BETWEEN peso_min AND peso_max
          AND estado != 'Mantenimiento'
          AND ocupacion_actual < capacidad_maxima
        ORDER BY ocupacion_actual ASC, id ASC
        LIMIT 1
    ");
    $stmt->execute([$sexo, $peso]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function asignarCorral($bovino_id, $corral_id, $usuario_id, $motivo = '', $tipo = 'clasificacion') {
    $db = Database::getInstance()->getConnection();
    
    try {
        $db->beginTransaction();
        
        $stmt = $db->prepare("SELECT corral_id FROM bovinos WHERE id = ?");
        $stmt->execute([$bovino_id]);
        $bovino = $stmt->fetch(PDO::FETCH_ASSOC);
        $corral_origen = $bovino['corral_id'] ?? null;
        
        $stmt = $db->prepare("
            UPDATE bovinos 
            SET corral_id = ?, 
                corral_original_id = IF(corral_original_id IS NULL, corral_id, corral_original_id)
            WHERE id = ?
        ");
        $stmt->execute([$corral_id, $bovino_id]);
        
        $db->prepare("UPDATE corrales SET ocupacion_actual = ocupacion_actual + 1 WHERE id = ?")
           ->execute([$corral_id]);
        
        if ($corral_origen) {
            $db->prepare("UPDATE corrales SET ocupacion_actual = GREATEST(ocupacion_actual - 1, 0) WHERE id = ?")
               ->execute([$corral_origen]);
        }
        
        $stmt = $db->prepare("
            INSERT INTO movimientos_bovino 
            (bovino_id, corral_origen_id, corral_destino_id, tipo_movimiento, motivo, usuario_id, fecha)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$bovino_id, $corral_origen, $corral_id, $tipo, $motivo, $usuario_id]);
        
        $db->commit();
        return true;
        
    } catch (Exception $e) {
        $db->rollBack();
        error_log("Error al asignar corral: " . $e->getMessage());
        return false;
    }
}

function enviarAHospital($bovino_id, $motivo, $usuario_id) {
    $db = Database::getInstance()->getConnection();
    
    $stmt = $db->prepare("SELECT sexo FROM bovinos WHERE id = ?");
    $stmt->execute([$bovino_id]);
    $hospital = corralCuarentena($db, $stmt->fetchColumn());   // cuarentena del mismo sexo
    
    if (!$hospital) {
        return ['success' => false, 'error' => 'No hay corral de cuarentena con espacio disponible'];
    }
    
    try {
        $db->beginTransaction();
        
        $stmt = $db->prepare("SELECT corral_id FROM bovinos WHERE id = ?");
        $stmt->execute([$bovino_id]);
        $bovino = $stmt->fetch(PDO::FETCH_ASSOC);
        $corral_origen = $bovino['corral_id'] ?? null;
        
        $db->prepare("
            UPDATE bovinos 
            SET corral_original_id = ?,
                corral_id = ?,
                en_hospital = 1,
                motivo_hospital = ?,
                fecha_entrada_hospital = NOW()
            WHERE id = ?
        ")->execute([$corral_origen, $hospital['id'], $motivo, $bovino_id]);
        
        $db->prepare("UPDATE corrales SET ocupacion_actual = ocupacion_actual + 1 WHERE id = ?")
           ->execute([$hospital['id']]);
        
        if ($corral_origen) {
            $db->prepare("UPDATE corrales SET ocupacion_actual = GREATEST(ocupacion_actual - 1, 0) WHERE id = ?")
               ->execute([$corral_origen]);
        }
        
        $db->prepare("
            INSERT INTO movimientos_bovino 
            (bovino_id, corral_origen_id, corral_destino_id, tipo_movimiento, motivo, usuario_id, fecha)
            VALUES (?, ?, ?, 'hospital', ?, ?, NOW())
        ")->execute([$bovino_id, $corral_origen, $hospital['id'], $motivo, $usuario_id]);
        
        $db->commit();
        
        return [
            'success' => true,
            'hospital_id' => $hospital['id']
        ];
        
    } catch (Exception $e) {
        $db->rollBack();
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

function darDeAlta($bovino_id, $usuario_id, $notas = '') {
    $db = Database::getInstance()->getConnection();
    
    try {
        $db->beginTransaction();
        
        $stmt = $db->prepare("SELECT corral_id, corral_original_id FROM bovinos WHERE id = ?");
        $stmt->execute([$bovino_id]);
        $bovino = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $hospital_actual = $bovino['corral_id'];
        $corral_destino = $bovino['corral_original_id'];
        
        if (!$corral_destino) {
            throw new Exception('No hay corral original registrado');
        }
        
        $db->prepare("
            UPDATE bovinos 
            SET corral_id = ?,
                en_hospital = 0,
                fecha_salida_hospital = NOW()
            WHERE id = ?
        ")->execute([$corral_destino, $bovino_id]);
        
        $db->prepare("UPDATE corrales SET ocupacion_actual = ocupacion_actual + 1 WHERE id = ?")
           ->execute([$corral_destino]);
        
        if ($hospital_actual) {
            $db->prepare("UPDATE corrales SET ocupacion_actual = GREATEST(ocupacion_actual - 1, 0) WHERE id = ?")
               ->execute([$hospital_actual]);
        }
        
        $db->prepare("
            INSERT INTO movimientos_bovino 
            (bovino_id, corral_origen_id, corral_destino_id, tipo_movimiento, motivo, usuario_id, fecha)
            VALUES (?, ?, ?, 'alta', ?, ?, NOW())
        ")->execute([$bovino_id, $hospital_actual, $corral_destino, $notas, $usuario_id]);
        
        $db->commit();
        return ['success' => true];
        
    } catch (Exception $e) {
        $db->rollBack();
        return ['success' => false, 'error' => $e->getMessage()];
    }
}

function obtenerCorralesDisponibles($sexo = null, $peso = null) {
    $db = Database::getInstance()->getConnection();
    
    $sql = "SELECT * FROM corrales WHERE estado != 'Mantenimiento' AND ocupacion_actual < capacidad_maxima";
    $params = [];
    
    if ($sexo && $peso) {
        $sql .= " AND es_hospital = 0 AND es_venta = 0 
                  AND (sexo_permitido = ? OR sexo_permitido = 'Mixto')
                  AND peso_min IS NOT NULL AND peso_max IS NOT NULL
                  AND ? BETWEEN peso_min AND peso_max";
        $params = [$sexo, $peso];
    }
    
    $sql .= " ORDER BY es_hospital ASC, es_venta ASC, ocupacion_actual ASC";
    
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Mueve un bovino a otro corral dentro de una transaccion ya abierta:
 * ajusta la ocupacion de ambos corrales y deja el movimiento en el historial.
 * corral_original_id queda en el destino (a donde regresa si luego va a cuarentena),
 * salvo que $actualizarOriginal sea false (animales en cuarentena conservan su corral de regreso).
 */
function moverBovinoACorral($db, $bovino_id, $destino_id, $usuario_id, $tipo, $motivo, $actualizarOriginal = true) {
    $stmt = $db->prepare("SELECT corral_id, sexo, id_siniiga FROM bovinos WHERE id = ?");
    $stmt->execute([$bovino_id]);
    $bov = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $origen_id = $bov['corral_id'] ?? null;
    if ((int)$origen_id === (int)$destino_id) return false;
    // Machos solo con machos y hembras solo con hembras (tambien en cuarentena). Los corrales Mixto (venta) aceptan ambos.
    $stmt = $db->prepare("SELECT nombre, sexo_permitido FROM corrales_todos WHERE id = ?");
    $stmt->execute([$destino_id]);
    $dest = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($dest && ($m = errorSexoCorral($bov, $dest))) throw new Exception($m);

    $db->prepare("UPDATE bovinos SET corral_id = ?, corral_original_id = IF(?, ?, corral_original_id) WHERE id = ?")
       ->execute([$destino_id, $actualizarOriginal ? 1 : 0, $destino_id, $bovino_id]);
    $db->prepare("UPDATE corrales SET ocupacion_actual = ocupacion_actual + 1 WHERE id = ?")->execute([$destino_id]);
    if ($origen_id) {
        $db->prepare("UPDATE corrales SET ocupacion_actual = GREATEST(ocupacion_actual - 1, 0) WHERE id = ?")->execute([$origen_id]);
    }
    $db->prepare("
        INSERT INTO movimientos_bovino (bovino_id, corral_origen_id, corral_destino_id, tipo_movimiento, motivo, usuario_id, fecha)
        VALUES (?, ?, ?, ?, ?, ?, NOW())
    ")->execute([$bovino_id, $origen_id, $destino_id, $tipo, $motivo, $usuario_id]);
    return true;
}

/**
 * MACHOS CON MACHOS, HEMBRAS CON HEMBRAS
 * Un corral de machos (o cuarentena de machos) no recibe hembras y al reves. Mixto acepta ambos.
 * @return string|null mensaje de error, o null si se puede
 */
function errorSexoCorral(array $bovino, array $corral) {
    $sexo = $bovino['sexo'] ?? '';
    $permitido = $corral['sexo_permitido'] ?? 'Mixto';
    if ($permitido === 'Mixto' || $permitido === '' || $permitido === $sexo || !$sexo) return null;
    return ($bovino['id_siniiga'] ?? 'El bovino') . ' es ' . ($sexo === 'M' ? 'macho' : 'hembra') . " y {$corral['nombre']} es de "
         . ($permitido === 'M' ? 'machos' : 'hembras') . ': no se juntan machos con hembras.';
}

/**
 * NOVILLOS Y TORETES NO SE JUNTAN
 * Un macho castrado (Novillo) y uno entero (Becerro / Torete / Toro) no pueden quedar en el mismo corral:
 *  - corral tipo 'Castrados' -> solo novillos;  corral tipo 'Machos' -> solo enteros
 *  - cualquier otro corral normal -> manda lo que ya hay adentro
 * Cuarentena, venta y recepcion no se revisan (son de paso).
 * @return string|null mensaje de error, o null si se puede
 */
function errorMezclaCastrados($db, array $bovino, array $corral) {
    if ($bovino['sexo'] !== 'M' || !empty($corral['es_hospital']) || !empty($corral['es_venta']) || !empty($corral['es_recepcion'])) return null;
    $castrado = (int)($bovino['castrado'] ?? 0) === 1 || ($bovino['categoria'] ?? '') === 'Novillo';
    if ($corral['tipo'] === 'Castrados' && !$castrado) {
        return "{$corral['nombre']} es corral de novillos (castrados) y {$bovino['id_siniiga']} es entero: no se juntan.";
    }
    if ($corral['tipo'] === 'Machos' && $castrado) {
        return "{$corral['nombre']} es corral de machos enteros (toretes) y {$bovino['id_siniiga']} es novillo (castrado): usa un corral de Castrados.";
    }
    $st = $db->prepare("SELECT COUNT(*) FROM bovinos WHERE corral_id = ? AND id <> ? AND sexo = 'M'
                        AND estado NOT IN ('vendido','muerto','devuelto') AND castrado <> ?");
    $st->execute([$corral['id'], (int)($bovino['id'] ?? 0), $castrado ? 1 : 0]);
    $n = (int)$st->fetchColumn();
    if ($n) {
        return "{$corral['nombre']} tiene $n " . ($castrado ? 'torete(s) entero(s)' : 'novillo(s) castrado(s)')
             . " y {$bovino['id_siniiga']} es " . ($castrado ? 'novillo (castrado)' : 'entero') . ': novillos y toretes no se juntan en el mismo corral.';
    }
    return null;
}

/** Edad promedio (meses hoy) de los animales de un corral, sin contar al bovino que se mueve */
function edadPromedioCorral($db, $corral_id, $excluir = 0) {
    $st = $db->prepare("SELECT AVG(" . sqlEdadActual('b') . ") FROM bovinos b WHERE b.corral_id = ? AND b.id <> ?
                        AND b.estado NOT IN ('vendido','muerto','devuelto') AND b.edad_meses IS NOT NULL");
    $st->execute([$corral_id, (int)$excluir]);
    $v = $st->fetchColumn();
    return $v === null || $v === false ? null : (float)$v;
}

/**
 * Aviso si el bovino es bastante mas chico que los del corral destino: los grandes no lo dejan comer o lo lastiman.
 * @return string|null mensaje de recomendacion, o null si no hay problema
 */
function avisoEdadCorral($db, array $bovino, array $corral) {
    if (!empty($corral['es_hospital']) || !empty($corral['es_venta']) || !empty($corral['es_recepcion'])) return null;
    $edad = edadActual($bovino['edad_meses'] ?? null, $bovino['fecha_edad'] ?? null);
    if ($edad === null) return null;
    $prom = edadPromedioCorral($db, $corral['id'], $bovino['id'] ?? 0);
    if ($prom === null) return null;
    $dif = max(1, (int)configValor('meses_diferencia_corral', 3));
    if ($prom - $edad < $dif) return null;
    return "{$bovino['id_siniiga']} tiene " . floor($edad) . " meses y en {$corral['nombre']} los animales tienen en promedio "
         . floor($prom) . " meses. No se recomienda moverlo: los mas grandes pueden no dejarlo comer o lastimarlo.";
}

/** Categorias que puede elegir el clasificador segun el sexo (M / H) */
function categoriasPorSexo($sexo) {
    return $sexo === 'M'
        ? ['Becerro' => 'Menos de 12 meses, entero', 'Torete' => '12 a 35 meses, entero', 'Novillo' => 'Castrado (no se junta con toretes)', 'Toro' => '36 meses o mas, entero']
        : ['Becerra' => 'Menos de 12 meses', 'Vaquilla' => '12 a 35 meses', 'Vaca' => '36 meses o mas'];
}

/** Fragmento SQL: peso actual del bovino (ultimo pesaje o, si no hay, el de entrada) */
function sqlPesoActual($alias = 'b') {
    return "COALESCE((SELECT pz.peso FROM pesajes pz WHERE pz.bovino_id = {$alias}.id ORDER BY pz.fecha DESC, pz.id DESC LIMIT 1), {$alias}.peso_entrada)";
}

/**
 * Registra un pesaje con su ganancia diaria (gdp) respecto al pesaje anterior o al peso de entrada.
 * $extra (opcional) guarda los cambios hechos en ese pesaje para verlos despues en la lista de repesajes:
 *   corral_id (donde se peso), corral_destino_id (si se movio), categoria_anterior, categoria_nueva
 */
function registrarPesaje($db, $bovino_id, $peso, $usuario_id, $observaciones = null, array $extra = []) {
    $stmt = $db->prepare("
        SELECT peso, fecha FROM pesajes WHERE bovino_id = ? ORDER BY fecha DESC, id DESC LIMIT 1
    ");
    $stmt->execute([$bovino_id]);
    $ant = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ant) {
        $stmt = $db->prepare("SELECT peso_entrada AS peso, DATE(created_at) AS fecha FROM bovinos WHERE id = ?");
        $stmt->execute([$bovino_id]);
        $ant = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    $dias = $ant && $ant['fecha'] ? (strtotime(date('Y-m-d')) - strtotime($ant['fecha'])) / 86400 : 0;
    $gdp = $dias > 0 && $ant['peso'] ? round(($peso - $ant['peso']) / $dias, 3) : null;
    $catAnt = $extra['categoria_anterior'] ?? null;
    $catNueva = $extra['categoria_nueva'] ?? null;
    $db->prepare("INSERT INTO pesajes (bovino_id, peso, peso_anterior, fecha, hora, gdp, usuario_id, observaciones,
                                       corral_id, corral_destino_id, categoria_anterior, categoria_nueva)
                  VALUES (?, ?, ?, CURDATE(), CURTIME(), ?, ?, ?, ?, ?, ?, ?)")
       ->execute([$bovino_id, $peso, $ant['peso'] ?? null, $gdp, $usuario_id, $observaciones,
                  $extra['corral_id'] ?? null, $extra['corral_destino_id'] ?? null,
                  $catAnt, $catNueva !== $catAnt ? $catNueva : null]);
}

/**
 * SALIDA DE VETERINARIA: el bovino ya sano regresa SIEMPRE al corral RECEP de su sexo,
 * para que el clasificador lo vuelva a pesar (pudo bajar de peso) y lo asigne a su corral.
 * El veterinario no clasifica ni elige corral normal. Se avisa al clasificador.
 * Si hay dosis pendientes no se puede (primero terminar o cancelar el tratamiento).
 * @return string nombre del corral RECEP al que se paso
 */
function pasarAlClasificador($db, $bovino_id, $usuario_id, $notas = '') {
    $st = $db->prepare("SELECT b.*, c.nombre AS corral_nombre, co.nombre AS corral_antes FROM bovinos b
                        LEFT JOIN corrales c ON c.id = b.corral_id LEFT JOIN corrales co ON co.id = b.corral_original_id
                        WHERE b.id = ?");
    $st->execute([$bovino_id]);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!$b || !$b['en_hospital']) throw new Exception('El bovino no esta en cuarentena');
    $st = $db->prepare("SELECT COUNT(*) FROM tratamiento_dosis d JOIN tratamientos t ON t.id = d.tratamiento_id
                        WHERE t.bovino_id = ? AND d.estado = 'pendiente'");
    $st->execute([$bovino_id]);
    if ($st->fetchColumn() > 0) throw new Exception('Aun tiene dosis pendientes. Aplicalas o cancelalas antes de pasarlo al clasificador.');

    $st = $db->prepare("SELECT * FROM corrales WHERE es_recepcion = 1
                        ORDER BY sexo_permitido = ? DESC, sexo_permitido = 'Mixto' DESC, ocupacion_actual, id LIMIT 1");
    $st->execute([$b['sexo']]);
    $recep = $st->fetch(PDO::FETCH_ASSOC);
    if (!$recep) throw new Exception('No hay corral de recepcion (RECEP) para regresarlo al clasificador');

    $propia = !$db->inTransaction();
    if ($propia) $db->beginTransaction();
    try {
        moverBovinoACorral($db, $bovino_id, $recep['id'], $usuario_id, 'alta',
            'Alta de veterinaria, pasa al clasificador' . ($notas ? ": $notas" : ''), false);
        $db->prepare("UPDATE bovinos SET en_hospital = 0, motivo_hospital = NULL, fecha_salida_hospital = NOW(), estado = 'recibido' WHERE id = ?")
           ->execute([$bovino_id]);
        if ($propia) $db->commit();
    } catch (Exception $e) {
        if ($propia && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $antes = $b['corral_antes'] ? " Antes estaba en {$b['corral_antes']}." : ' Aun no estaba clasificado.';
    crearAlerta('bovinos_por_clasificar',
        "{$b['id_siniiga']} salio de veterinaria y esta en {$recep['nombre']}: vuelve a pesarlo y asignale corral.$antes",
        'clasificador', $bovino_id, $recep['id']);
    return $recep['nombre'];
}

/**
 * CUARENTENA SEPARADA POR SEXO
 * Corral de cuarentena con espacio para el sexo del bovino (primero el de su sexo, si no hay uno Mixto).
 * Nunca manda un macho a una cuarentena de hembras ni al reves.
 */
function corralCuarentena($db, $sexo, $forUpdate = false) {
    $st = $db->prepare("SELECT * FROM corrales WHERE es_hospital = 1 AND estado != 'Mantenimiento'
                          AND ocupacion_actual < capacidad_maxima AND (sexo_permitido = ? OR sexo_permitido = 'Mixto')
                        ORDER BY sexo_permitido = ? DESC, ocupacion_actual, id LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->execute([$sexo, $sexo]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Corral de venta rapida (para los que dejaron de ganar peso), o null si no hay */
function corralVentaRapida($db) {
    return $db->query("SELECT * FROM corrales WHERE es_venta_rapida = 1 AND estado != 'Mantenimiento' ORDER BY ocupacion_actual, id LIMIT 1")
              ->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * SIN GANAR PESO
 * Por bovino: su peso mas alto (pesajes o peso de entrada), desde cuando lo tiene y su ultimo pesaje.
 * dias_sin_ganar = dias entre que alcanzo su peso mas alto y su ultimo pesaje (solo cuenta si ya se volvio a pesar).
 * Si llega a configuracion dias_sin_ganar_venta_rapida (30) se recomienda VENTA RAPIDA: comer sin engordar es perder dinero.
 * @return array [bovino_id => ['peso_max', 'fecha_max', 'fecha_ultimo', 'peso_ultimo', 'dias_sin_ganar']]
 */
function infoGananciaPeso($db, array $ids) {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    $in = implode(',', $ids);
    $hist = [];
    foreach ($db->query("SELECT id, peso_entrada AS peso, DATE(created_at) AS fecha FROM bovinos WHERE id IN ($in) AND peso_entrada > 0") as $r) {
        $hist[(int)$r['id']][] = $r;
    }
    foreach ($db->query("SELECT bovino_id AS id, peso, fecha FROM pesajes WHERE bovino_id IN ($in) ORDER BY fecha, id") as $r) {
        $hist[(int)$r['id']][] = $r;
    }
    $out = [];
    foreach ($hist as $id => $h) {
        $max = null; $fMax = null;
        foreach ($h as $p) {
            if ($max === null || (float)$p['peso'] > $max) { $max = (float)$p['peso']; $fMax = $p['fecha']; }
        }
        $ult = end($h);
        $out[$id] = ['peso_max' => $max, 'fecha_max' => $fMax, 'fecha_ultimo' => $ult['fecha'], 'peso_ultimo' => (float)$ult['peso'],
                     'dias_sin_ganar' => (int)((strtotime($ult['fecha']) - strtotime($fMax)) / 86400)];
    }
    return $out;
}

function diasParaVentaRapida() {
    return max(1, (int)configValor('dias_sin_ganar_venta_rapida', 30));
}

/**
 * REACOMODO DE CORRALES
 * Calcula a donde tiene que ir cada bovino para que quede en su corral:
 *  - Cuarentena: cada animal en la cuarentena de su sexo.
 *  - Corrales normales: por sexo, peso actual (ultimo pesaje, aunque tenga el pesaje pendiente) y castrado
 *    (novillos a corral de Castrados, enteros nunca a Castrados). Si varios corrales le quedan, el de rango mas angosto.
 *  - Los que llevan dias_sin_ganar_venta_rapida o mas sin ganar peso -> VENTA RAPIDA.
 * No toca RECEP (falta clasificar) ni los que ya estan en venta. Respeta la capacidad de cada corral.
 * @return array ['mover' => [...], 'sin_lugar' => [...]]
 */
function planReacomodo($db) {
    $corrales = $db->query("SELECT * FROM corrales WHERE estado != 'Mantenimiento' OR estado IS NULL")->fetchAll(PDO::FETCH_ASSOC);
    $porId = array_column($corrales, null, 'id');
    $ocup = array_map(fn($c) => (int)$c['ocupacion_actual'], $porId);
    $bovinos = $db->query("
        SELECT b.id, b.id_siniiga, b.sexo, b.castrado, b.categoria, b.en_hospital, b.corral_id, " . sqlPesoActual('b') . " AS peso_actual,
               c.nombre AS corral_nombre, c.es_hospital, c.es_venta, c.es_recepcion, c.sexo_permitido
        FROM bovinos b JOIN corrales_todos c ON c.id = b.corral_id
        WHERE b.estado NOT IN ('vendido', 'muerto', 'devuelto') AND c.es_recepcion = 0 AND c.es_venta = 0
        ORDER BY b.id_siniiga
    ")->fetchAll(PDO::FETCH_ASSOC);
    $ganancia = infoGananciaPeso($db, array_column($bovinos, 'id'));
    $diasVR = diasParaVentaRapida();
    $vr = null;
    foreach ($corrales as $c) if (!empty($c['es_venta_rapida'])) { $vr = $c; break; }

    $mover = []; $sinLugar = [];
    $libre = fn($id) => isset($porId[$id]) && $ocup[$id] < (int)$porId[$id]['capacidad_maxima'];
    foreach ($bovinos as $b) {
        $id = (int)$b['id'];
        $actual = (int)$b['corral_id'];
        $castrado = $b['sexo'] === 'M' && ((int)$b['castrado'] === 1 || $b['categoria'] === 'Novillo');
        $g = $ganancia[$id] ?? null;
        $destino = null; $motivo = '';

        if ($b['es_hospital']) {
            // Cuarentena: solo se separa por sexo
            if ($b['sexo_permitido'] === $b['sexo'] || $b['sexo_permitido'] === 'Mixto') continue;
            $cands = array_filter($corrales, fn($c) => $c['es_hospital'] && $c['sexo_permitido'] === $b['sexo']);
            $motivo = 'Cuarentena separada por sexo';
        } elseif ($vr && $g && $g['dias_sin_ganar'] >= $diasVR) {
            $cands = [$vr];
            $motivo = "Lleva {$g['dias_sin_ganar']} dias sin ganar peso (tope " . number_format($g['peso_max'], 0) . " kg el " . date('d/m/Y', strtotime($g['fecha_max'])) . '): venta rapida';
        } else {
            $peso = (float)$b['peso_actual'];
            $cands = array_filter($corrales, function ($c) use ($b, $peso, $castrado) {
                if ($c['es_hospital'] || $c['es_venta'] || $c['es_recepcion'] || $c['peso_min'] === null || $c['peso_max'] === null) return false;
                if ($c['sexo_permitido'] !== $b['sexo'] && $c['sexo_permitido'] !== 'Mixto') return false;
                if ($peso < (float)$c['peso_min'] || $peso > (float)$c['peso_max']) return false;
                if ($b['sexo'] === 'M' && $castrado && $c['tipo'] === 'Machos') return false;
                if ($b['sexo'] === 'M' && !$castrado && $c['tipo'] === 'Castrados') return false;
                return true;
            });
            // el mas especifico primero: novillos a Castrados, sexo exacto, rango de peso mas angosto
            $clave = fn($c) => [($castrado && $c['tipo'] === 'Castrados') ? 0 : 1, $c['sexo_permitido'] === $b['sexo'] ? 0 : 1,
                                (float)$c['peso_max'] - (float)$c['peso_min'], $c['nombre']];
            usort($cands, fn($x, $y) => $clave($x) <=> $clave($y));
            $cands = array_values($cands);
            if ($cands && (int)$cands[0]['id'] === $actual) continue;   // ya esta en su corral
            $motivo = 'Por su peso (' . number_format($peso, 0) . ' kg)' . ($castrado ? ', novillo' : '');
        }
        foreach ($cands as $c) {
            if ((int)$c['id'] === $actual) { $destino = false; break; }
            if ($libre((int)$c['id'])) { $destino = $c; break; }
        }
        if ($destino === false) continue;
        if (!$destino) {
            $sinLugar[] = $b + ['motivo' => $motivo . ($cands ? ': su corral esta lleno' : ': no hay corral para su peso')];
            continue;
        }
        $ocup[(int)$destino['id']]++;
        if (isset($ocup[$actual])) $ocup[$actual]--;
        $mover[] = $b + ['destino_id' => (int)$destino['id'], 'destino_nombre' => $destino['nombre'], 'motivo' => $motivo,
                         'cuarentena' => (bool)$b['es_hospital'], 'venta_rapida' => !empty($destino['es_venta_rapida'])];
    }
    return ['mover' => $mover, 'sin_lugar' => $sinLugar];
}

/** Hace los movimientos de planReacomodo. @return int movidos */
function aplicarReacomodo($db, array $plan, $usuario_id) {
    $n = 0;
    foreach ($plan['mover'] as $m) {
        // en cuarentena no se cambia su corral original (el veterinario lo regresa al clasificador)
        if (moverBovinoACorral($db, $m['id'], $m['destino_id'], $usuario_id, 'traslado', 'Reacomodo: ' . $m['motivo'], !$m['cuarentena'])) $n++;
    }
    return $n;
}
