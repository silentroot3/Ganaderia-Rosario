<?php
/**
 * Ventas con carrito por vendedor (Sprint 7)
 *
 *  1. El vendedor ve los corrales de venta con su precio por kg y aparta bovinos en SU carrito.
 *     Un bovino solo puede estar en un carrito (llave primaria de carrito_venta = bovino_id):
 *     a los demas vendedores ya no les aparece.
 *  2. Si el cliente negocia, el vendedor pide otro precio al admin (solicitudes_descuento);
 *     si lo autoriza, ese precio queda en los renglones de su carrito.
 *  3. Con los datos del cliente y del destino manda la venta "por autorizar".
 *  4. El admin la autoriza (los animales salen del inventario y se genera la guia de transito)
 *     o la rechaza con una nota (los animales regresan al carrito del vendedor).
 *
 * Solo el admin ve costos y ganancias; el vendedor solo el precio por kg de cada corral.
 */
require_once __DIR__ . '/precios_venta.php';
require_once __DIR__ . '/tratamientos_lib.php';
require_once __DIR__ . '/bajas_lib.php';
require_once __DIR__ . '/alertas_lib.php';

const MOTIVOS_MOVILIZACION = ['Engorda', 'Sacrificio', 'Reproduccion', 'Exposicion', 'Otro'];

/** Horas que dura apartado un bovino en un carrito (las ventas enviadas no caducan) */
function horasCarrito() {
    return max(1, (int)configValor('carrito_horas', 48));
}

/** Libera los bovinos apartados hace mas de N horas que no estan en una venta enviada */
function limpiarCarritos($db) {
    $db->prepare("DELETE FROM carrito_venta WHERE venta_id IS NULL AND agregado_at < NOW() - INTERVAL ? HOUR")
       ->execute([horasCarrito()]);
}

/** Condicion SQL: el bovino se puede vender (en corral de venta, sano y sin retiro de medicina) */
function sqlVendible($b = 'b', $c = 'c') {
    return "$b.estado = 'en_corral' AND $b.en_hospital = 0 AND $c.es_venta = 1 AND " . sqlSinRetiro($b);
}

/** Por que un bovino ya no se puede vender (null = si se puede) */
function motivoNoVendible($db, $bovino_id) {
    $q = $db->prepare("SELECT b.id_siniiga, b.estado, b.en_hospital, c.es_venta FROM bovinos b LEFT JOIN corrales c ON c.id = b.corral_id WHERE b.id = ?");
    $q->execute([$bovino_id]);
    $b = $q->fetch(PDO::FETCH_ASSOC);
    if (!$b) return 'ya no existe';
    if ($b['estado'] !== 'en_corral') return 'ya no esta en corral (' . $b['estado'] . ')';
    if ($b['en_hospital']) return 'esta en cuarentena';
    if (!$b['es_venta']) return 'ya no esta en un corral de venta';
    if (tieneRetiroActivo($bovino_id)) return 'tiene medicina en retiro hasta ' . fechaCorta(fechaFinRetiro($bovino_id));
    return null;
}

/**
 * Corrales de venta con su precio y los bovinos que ESTE usuario puede ver:
 * los libres y los de su propio carrito (los apartados por otros no aparecen).
 */
function catalogoVenta($db, $usuario_id) {
    limpiarCarritos($db);
    $precios = preciosVenta($db);
    $filas = $db->prepare("
        SELECT b.id, b.id_siniiga, b.sexo, b.categoria, b.raza, b.corral_id, " . sqlPesoActual('b') . " AS peso,
               cv.usuario_id AS apartado_por
        FROM bovinos b
        JOIN corrales c ON c.id = b.corral_id
        LEFT JOIN carrito_venta cv ON cv.bovino_id = b.id
        WHERE " . sqlVendible() . " AND (cv.bovino_id IS NULL OR cv.usuario_id = ?)
        ORDER BY c.nombre, peso DESC
    ");
    $filas->execute([$usuario_id]);
    $out = [];
    foreach ($precios['corrales'] as $cid => $c) {
        $out[$cid] = ['id' => $cid, 'nombre' => $c['nombre'], 'precio' => (float)$c['recomendado'], 'animales' => [], 'libres' => 0, 'mios' => 0, 'otros' => 0];
    }
    // Cuantos de cada corral ya aparto OTRO vendedor (no se ven ni se pueden marcar)
    $otros = $db->prepare("SELECT b.corral_id, COUNT(*) FROM carrito_venta cv JOIN bovinos b ON b.id = cv.bovino_id WHERE cv.usuario_id <> ? GROUP BY b.corral_id");
    $otros->execute([$usuario_id]);
    foreach ($otros->fetchAll(PDO::FETCH_KEY_PAIR) as $cid => $n) if (isset($out[$cid])) $out[$cid]['otros'] = (int)$n;
    foreach ($filas->fetchAll(PDO::FETCH_ASSOC) as $f) {
        if (!isset($out[$f['corral_id']])) continue;
        $f['mio'] = $f['apartado_por'] !== null;
        $f['precio'] = (float)($precios['bovinos'][$f['id']]['recomendado'] ?? $out[$f['corral_id']]['precio']);
        $out[$f['corral_id']]['animales'][] = $f;
        $f['mio'] ? $out[$f['corral_id']]['mios']++ : $out[$f['corral_id']]['libres']++;
    }
    return $out;
}

/**
 * Aparta bovinos en el carrito del usuario. Si otro vendedor ya lo aparto, no se agrega.
 * @return array ['agregados' => n, 'ocupados' => [aretes], 'no_vendibles' => [arete => motivo]]
 */
function agregarAlCarrito($db, $usuario_id, array $bovinos) {
    limpiarCarritos($db);
    if (carritoEnviado($db, $usuario_id)) throw new Exception('Tienes una venta esperando autorizacion: espera la respuesta del administrador antes de apartar mas.');
    $res = ['agregados' => 0, 'ocupados' => [], 'no_vendibles' => []];
    $ins = $db->prepare("INSERT IGNORE INTO carrito_venta (bovino_id, usuario_id) VALUES (?, ?)");
    $are = $db->prepare("SELECT id_siniiga FROM bovinos WHERE id = ?");
    foreach (array_unique(array_map('intval', $bovinos)) as $bid) {
        $are->execute([$bid]);
        $arete = (string)$are->fetchColumn();
        if ($m = motivoNoVendible($db, $bid)) { $res['no_vendibles'][$arete] = $m; continue; }
        $ins->execute([$bid, $usuario_id]);
        if ($ins->rowCount() === 1) { $res['agregados']++; continue; }
        // Ya estaba: si es de otro vendedor se avisa (si es mio, no pasa nada)
        $q = $db->prepare("SELECT usuario_id FROM carrito_venta WHERE bovino_id = ?");
        $q->execute([$bid]);
        if ((int)$q->fetchColumn() !== (int)$usuario_id) $res['ocupados'][] = $arete;
    }
    return $res;
}

function quitarDelCarrito($db, $usuario_id, array $bovinos) {
    if (carritoEnviado($db, $usuario_id)) throw new Exception('La venta ya se envio al administrador; espera su respuesta.');
    $ids = array_map('intval', $bovinos);
    if (!$ids) return 0;
    $st = $db->prepare("DELETE FROM carrito_venta WHERE usuario_id = ? AND venta_id IS NULL AND bovino_id IN (" . implode(',', $ids) . ")");
    $st->execute([$usuario_id]);
    return $st->rowCount();
}

/** Venta del usuario que espera autorizacion (sus renglones del carrito quedan bloqueados) */
function carritoEnviado($db, $usuario_id) {
    $q = $db->prepare("SELECT v.* FROM ventas v WHERE v.usuario_id = ? AND v.estado = 'por_autorizar' ORDER BY v.id DESC LIMIT 1");
    $q->execute([$usuario_id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Renglones de un carrito (o de una venta por autorizar) con precio y subtotal.
 * precio = el especial autorizado o, si no hay, el del corral.
 */
function renglonesCarrito($db, $usuario_id = null, $venta_id = null) {
    limpiarCarritos($db);
    $precios = preciosVenta($db);
    $where = $venta_id ? 'cv.venta_id = ?' : 'cv.usuario_id = ?';
    $st = $db->prepare("
        SELECT cv.*, b.id_siniiga, b.sexo, b.categoria, b.raza, b.corral_id, c.nombre AS corral, " . sqlPesoActual('b') . " AS peso_actual
        FROM carrito_venta cv
        JOIN bovinos b ON b.id = cv.bovino_id
        LEFT JOIN corrales c ON c.id = b.corral_id
        WHERE $where
        ORDER BY c.nombre, b.id_siniiga
    ");
    $st->execute([$venta_id ?: $usuario_id]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        // precio de lista del animal: el del corral, o su minimo establecido si costo mas que el promedio
        $corralPrecio = (float)($precios['bovinos'][$r['bovino_id']]['recomendado'] ?? ($precios['corrales'][$r['corral_id']]['recomendado'] ?? 0));
        $r['precio_corral'] = $corralPrecio;
        // Precio establecido: no se negocia. Al enviar la venta queda congelado tal como se mando.
        $r['precio'] = $r['venta_id'] !== null && $r['precio_kg'] !== null ? (float)$r['precio_kg'] : $corralPrecio;
        // El peso no se modifica al vender: mientras esta en el carrito es el ultimo pesaje registrado;
        // al enviar la venta queda congelado (peso_final) tal como se mando
        $r['peso'] = $r['venta_id'] !== null && $r['peso_final'] !== null ? (float)$r['peso_final'] : (float)$r['peso_actual'];
        $r['subtotal'] = round($r['peso'] * $r['precio'], 2);
        $r['problema'] = motivoNoVendible($db, $r['bovino_id']);
        $r['costo'] = $precios['bovinos'][$r['bovino_id']]['costo'] ?? 0;      // solo se muestra al admin
        $r['minimo'] = $precios['bovinos'][$r['bovino_id']]['minimo'] ?? 0;    // solo se muestra al admin
        $r['piso'] = $precios['bovinos'][$r['bovino_id']]['piso'] ?? 0;        // precio minimo establecido
        $out[] = $r;
    }
    return $out;
}

/**
 * El vendedor pide otro precio por kilo para los bovinos de su carrito.
 * @return int id de la solicitud
 */
function pedirPrecioCarrito($db, $usuario_id, $precio, $motivo, $cliente = '') {
    $precio = round((float)$precio, 2);
    $motivo = trim((string)$motivo);
    if ($precio <= 0) throw new Exception('Escribe el precio por kilo que pide el cliente');
    if (mb_strlen($motivo) < 10) throw new Exception('Explica brevemente por que se pide ese precio');
    if (carritoEnviado($db, $usuario_id)) throw new Exception('La venta ya se envio al administrador.');
    $r = renglonesCarrito($db, $usuario_id);
    if (!$r) throw new Exception('Tu carrito esta vacio');
    $kg = array_sum(array_column($r, 'peso'));
    $rec = $kg > 0 ? round(array_sum(array_map(fn($x) => $x['precio_corral'] * $x['peso'], $r)) / $kg, 2) : 0;
    $min = $kg > 0 ? round(array_sum(array_map(fn($x) => $x['minimo'] * $x['peso'], $r)) / $kg, 2) : 0;
    if ($precio >= $rec) throw new Exception('Ese precio no es menor al de los corrales (' . dinero($rec) . '/kg); puedes vender directo.');
    $piso = pisoGrupo($db, array_column($r, 'bovino_id'));
    if ($precio + 0.001 < $piso) throw new Exception('No se puede pedir menos de ' . dinero($piso) . '/kg: es el precio minimo establecido para estos animales (abajo de eso el rancho pierde).');
    $q = $db->prepare("SELECT COUNT(*) FROM solicitudes_descuento WHERE usuario_id = ? AND estado = 'pendiente'");
    $q->execute([$usuario_id]);
    if ($q->fetchColumn()) throw new Exception('Ya tienes una solicitud de precio esperando respuesta del administrador.');

    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO solicitudes_descuento (usuario_id, cliente, cantidad, precio_recomendado, precio_minimo, precio_solicitado, motivo)
                      VALUES (?, ?, ?, ?, ?, ?, ?)")
           ->execute([$usuario_id, trim((string)$cliente) ?: null, count($r), $rec, $min, $precio, mb_substr($motivo, 0, 1000)]);
        $sid = (int)$db->lastInsertId();
        $ins = $db->prepare("INSERT INTO solicitud_descuento_bovinos (solicitud_id, bovino_id) VALUES (?, ?)");
        foreach ($r as $x) $ins->execute([$sid, $x['bovino_id']]);
        $db->prepare("UPDATE carrito_venta SET solicitud_id = ? WHERE usuario_id = ? AND venta_id IS NULL")->execute([$sid, $usuario_id]);
        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        throw $e;
    }
    $q = $db->prepare("SELECT CONCAT(nombre, ' ', apellido) FROM usuarios WHERE id = ?");
    $q->execute([$usuario_id]);
    crearAlerta('solicitud_descuento', "Precio #$sid: " . trim((string)$q->fetchColumn()) . " pide " . dinero($precio) . "/kg (corral " . dinero($rec)
        . ") por " . count($r) . " animal(es). Motivo: $motivo", 'admin');
    registrarLog($usuario_id, 'precio_solicitar', "#$sid " . count($r) . " cabezas a $precio/kg");
    return $sid;
}

/**
 * El vendedor manda su carrito como venta POR AUTORIZAR, con los datos del cliente y del destino.
 * @return int id de la venta
 */
function enviarVenta($db, $usuario_id, array $d) {
    if (carritoEnviado($db, $usuario_id)) throw new Exception('Ya tienes una venta esperando autorizacion.');
    $r = renglonesCarrito($db, $usuario_id);
    if (!$r) throw new Exception('Tu carrito esta vacio');
    foreach ($r as $x) if ($x['problema']) throw new Exception("{$x['id_siniiga']} {$x['problema']}. Quitalo del carrito.");
    foreach ($r as $x) if ($x['peso'] <= 0 || $x['precio'] <= 0) throw new Exception("{$x['id_siniiga']} no tiene peso o precio");
    if ($m = errorPrecioMinimo($db, $r)) throw new Exception($m);

    $nombre = trim($d['cliente_nombre'] ?? '');
    $compradorId = (int)($d['comprador_id'] ?? 0);
    if (!$compradorId && $nombre === '') throw new Exception('Escribe el nombre del cliente');
    // Datos que van en la hoja de venta y en la guia
    if (trim($d['cliente_rfc'] ?? '') === '' && trim($d['cliente_curp'] ?? '') === '') throw new Exception('Pide al cliente su RFC o su CURP (va en la hoja de venta)');
    foreach (['cliente_telefono' => 'el telefono del cliente', 'cliente_direccion' => 'el domicilio del cliente',
              'destino_municipio' => 'el municipio del rancho del cliente', 'destino_estado' => 'el estado del rancho del cliente'] as $k => $t) {
        if (trim($d[$k] ?? '') === '') throw new Exception("Falta $t");
    }
    $motivo = null;   // no se pregunta para que los quiere el cliente
    $ivaPct = max(0, min(100, (float)configValor('iva', 0)));
    $t = fn($k, $n = 255) => mb_substr(trim((string)($d[$k] ?? '')), 0, $n) ?: null;

    $db->beginTransaction();
    try {
        // El cliente se guarda con sus datos mas recientes: si vuelve a comprar se autollenan
        $datosCliente = [$t('cliente_rfc', 13), $t('cliente_curp', 18), $t('cliente_upp', 30) ?: $t('destino_upp', 30), $t('destino_predio', 150),
                         $t('cliente_telefono', 20), $t('cliente_email', 150), $t('cliente_direccion'), $t('destino_localidad', 100),
                         $t('destino_municipio', 100), $t('destino_estado', 60), $t('cliente_cp', 10)];
        if ($compradorId) {
            $q = $db->prepare("SELECT id FROM compradores WHERE id = ? AND activo = 1");
            $q->execute([$compradorId]);
            if (!$q->fetchColumn()) throw new Exception('Cliente no valido');
            $db->prepare("UPDATE compradores SET rfc = COALESCE(?, rfc), curp = COALESCE(?, curp), upp = COALESCE(?, upp), predio = COALESCE(?, predio),
                          telefono = COALESCE(?, telefono), email = COALESCE(?, email), direccion = COALESCE(?, direccion), localidad = COALESCE(?, localidad),
                          municipio = COALESCE(?, municipio), estado = COALESCE(?, estado), cp = COALESCE(?, cp) WHERE id = ?")
               ->execute(array_merge($datosCliente, [$compradorId]));
        } else {
            $q = $db->prepare("SELECT id FROM compradores WHERE activo = 1 AND (nombre = ? OR (rfc IS NOT NULL AND rfc = ?)) LIMIT 1");
            $q->execute([$nombre, $datosCliente[0]]);
            if ($q->fetchColumn()) throw new Exception('Ese cliente ya esta guardado: eligelo de la lista para que se llenen sus datos');
            $db->prepare("INSERT INTO compradores (nombre, rfc, curp, upp, predio, telefono, email, direccion, localidad, municipio, estado, cp) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
               ->execute(array_merge([mb_substr($nombre, 0, 150)], $datosCliente));
            $compradorId = (int)$db->lastInsertId();
        }
        $subtotal = round(array_sum(array_column($r, 'subtotal')), 2);
        $iva = round($subtotal * $ivaPct / 100, 2);
        $db->prepare("
            INSERT INTO ventas (folio, comprador_id, fecha, hora, subtotal, iva, total, estado, motivo_movilizacion,
                                destino_upp, destino_predio, destino_domicilio, destino_localidad, destino_municipio, destino_estado,
                                transporte_vehiculo, transporte_placas, transporte_chofer, notas_vendedor, enviada_at, usuario_id)
            VALUES (?, ?, CURDATE(), CURRENT_TIME(), ?, ?, ?, 'por_autorizar', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ")->execute(['TMP' . bin2hex(random_bytes(4)), $compradorId, $subtotal, $iva, $subtotal + $iva, $motivo,
                     $t('destino_upp', 30), $t('destino_predio', 150), $t('destino_domicilio'), $t('destino_localidad', 100),
                     $t('destino_municipio', 100), $t('destino_estado', 60), null, null,
                     null, $t('notas', 2000), $usuario_id]);
        $vid = (int)$db->lastInsertId();
        $folio = 'VTA-' . date('Ymd') . '-' . str_pad($vid, 4, '0', STR_PAD_LEFT);
        $db->prepare("UPDATE ventas SET folio = ? WHERE id = ?")->execute([$folio, $vid]);
        // Congela peso y precio de cada renglon tal como se mando
        $upd = $db->prepare("UPDATE carrito_venta SET venta_id = ?, peso_final = ?, precio_kg = ? WHERE bovino_id = ? AND usuario_id = ?");
        foreach ($r as $x) $upd->execute([$vid, $x['peso'], $x['precio'], $x['bovino_id'], $usuario_id]);
        $db->commit();
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $q = $db->prepare("SELECT CONCAT(nombre, ' ', apellido) FROM usuarios WHERE id = ?");
    $q->execute([$usuario_id]);
    crearAlerta('venta_por_autorizar', "Venta $folio de " . trim((string)$q->fetchColumn()) . ": " . count($r) . " cabeza(s), "
        . number_format(array_sum(array_column($r, 'peso')), 0) . " kg, " . dinero($subtotal + $iva) . ". Revisala y autorizala.", 'admin',
        null, null, null, ['venta_id' => $vid]);
    registrarLog($usuario_id, 'venta_enviada', "$folio " . count($r) . " cabezas");
    return $vid;
}

/** No. de factura: prefijo de la ganaderia + fecha y hora (ej. GER-20261112-153045) */
function generarNumeroFactura($db) {
    $prefijo = strtoupper(configValor('empresa_prefijo', 'GER') ?: 'GER');
    $base = $prefijo . '-' . date('Ymd-His');
    $num = $base;
    $stmt = $db->prepare("SELECT COUNT(*) FROM ventas WHERE factura = ?");
    for ($i = 2; $stmt->execute([$num]) && $stmt->fetchColumn(); $i++) $num = "$base-$i";
    return $num;
}

/**
 * El admin autoriza: los animales salen del inventario (vendidos), se registran peso final y movimiento,
 * las dosis apartadas regresan al inventario y la venta queda activa con su guia.
 * $precios: [bovino_id => precio/kg] si el admin cambia alguno.
 */
function autorizarVenta($db, $venta_id, $admin_id, array $precios = [], $nota = '', $guia = '') {
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT * FROM ventas WHERE id = ? FOR UPDATE");
        $st->execute([$venta_id]);
        $v = $st->fetch(PDO::FETCH_ASSOC);
        if (!$v) throw new Exception('Venta no encontrada');
        if ($v['estado'] !== 'por_autorizar') throw new Exception('Esta venta ya fue ' . ($v['estado'] === 'activa' ? 'autorizada' : $v['estado']));
        $r = renglonesCarrito($db, null, $venta_id);
        if (!$r) throw new Exception('La venta no tiene animales');
        foreach ($r as $x) if ($x['problema']) throw new Exception("{$x['id_siniiga']} {$x['problema']}. Rechaza la venta para que el vendedor lo quite.");

        // Nadie puede autorizar abajo del precio minimo establecido (se revisa con los costos de HOY)
        $precios = [];   // el precio ya esta establecido: nadie lo cambia al autorizar
        if ($m = errorPrecioMinimo($db, $r)) throw new Exception($m . ' Lo invertido subio desde que se mando: regresala al vendedor para que salga con el precio de hoy.');
        $subtotal = 0; $dosis = 0;
        $insDet = $db->prepare("INSERT INTO detalle_ventas (venta_id, bovino_id, peso_final, precio_kg, subtotal) VALUES (?, ?, ?, ?, ?)");
        foreach ($r as $x) {
            $precio = isset($precios[$x['bovino_id']]) && (float)$precios[$x['bovino_id']] > 0 ? round((float)$precios[$x['bovino_id']], 2) : $x['precio'];
            $sub = round($x['peso'] * $precio, 2);
            $subtotal += $sub;
            $q = $db->prepare("SELECT corral_id FROM bovinos WHERE id = ? FOR UPDATE");
            $q->execute([$x['bovino_id']]);
            $corral = $q->fetchColumn();
            $dosis += cancelarDosisDeBovino($db, $x['bovino_id'], $admin_id, "Vendido en {$v['folio']}");
            $insDet->execute([$venta_id, $x['bovino_id'], $x['peso'], $precio, $sub]);
            $db->prepare("INSERT INTO pesajes (bovino_id, peso, fecha, hora, usuario_id, observaciones) VALUES (?, ?, CURDATE(), CURRENT_TIME(), ?, ?)")
               ->execute([$x['bovino_id'], $x['peso'], $v['usuario_id'], 'Peso final de venta ' . $v['folio']]);
            // La edad queda fija en la edad de venta (al mes mas proximo)
            $db->prepare("UPDATE bovinos SET estado = 'vendido', corral_id = NULL, fecha_salida = NOW() WHERE id = ?")->execute([$x['bovino_id']]);
            $eq = $db->prepare("SELECT edad_meses, fecha_edad FROM bovinos WHERE id = ?"); $eq->execute([$x['bovino_id']]);
            if (($ev = $eq->fetch(PDO::FETCH_ASSOC)) && $ev['edad_meses'] !== null) {
                $db->prepare("UPDATE bovinos SET edad_meses = ?, fecha_edad = CURDATE() WHERE id = ?")->execute([edadVenta($ev['edad_meses'], $ev['fecha_edad']), $x['bovino_id']]);
            }
            if ($corral) $db->prepare("UPDATE corrales_todos SET ocupacion_actual = GREATEST(ocupacion_actual - 1, 0) WHERE id = ?")->execute([$corral]);
            $db->prepare("INSERT INTO movimientos_bovino (bovino_id, corral_origen_id, corral_destino_id, tipo_movimiento, motivo, usuario_id, fecha)
                          VALUES (?, ?, NULL, 'venta', ?, ?, NOW())")
               ->execute([$x['bovino_id'], $corral ?: null, "Venta {$v['folio']}", $admin_id]);
        }
        $ivaPct = $v['subtotal'] > 0 ? (float)$v['iva'] / (float)$v['subtotal'] : 0;
        $iva = round($subtotal * $ivaPct, 2);
        $db->prepare("UPDATE ventas SET estado = 'activa', subtotal = ?, iva = ?, total = ?, factura = ?, guia_senasica = COALESCE(NULLIF(?, ''), guia_senasica),
                      nota_admin = NULLIF(?, ''), autorizado_por = ?, fecha_autorizacion = NOW(), fecha = CURDATE() WHERE id = ?")
           ->execute([$subtotal, $iva, $subtotal + $iva, generarNumeroFactura($db), trim($guia), trim($nota), $admin_id, $venta_id]);
        // Descuentos usados en esta venta
        $db->prepare("UPDATE solicitudes_descuento s SET s.estado = 'usada', s.venta_id = ?
                      WHERE s.estado = 'aprobada' AND s.id IN (SELECT solicitud_id FROM carrito_venta WHERE venta_id = ? AND solicitud_id IS NOT NULL)")
           ->execute([$venta_id, $venta_id]);
        $db->prepare("DELETE FROM carrito_venta WHERE venta_id = ?")->execute([$venta_id]);
        $db->commit();
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    resolverAlertas(['venta_por_autorizar'], ['venta_id' => $venta_id], $admin_id);
    crearAlerta('venta_respuesta', "Tu venta {$v['folio']} fue AUTORIZADA. Ya puedes imprimir la guia de transito." . (trim($nota) ? " Nota: " . trim($nota) : ''),
        null, null, null, null, ['usuario_id' => (int)$v['usuario_id'], 'venta_id' => $venta_id]);
    registrarLog($admin_id, 'venta_autorizada', "{$v['folio']}: " . count($r) . " cabezas" . ($dosis ? ", $dosis dosis devueltas" : ''));
    return ['folio' => $v['folio'], 'cabezas' => count($r), 'dosis' => $dosis];
}

/** El admin rechaza: la venta queda rechazada con su nota y los animales regresan al carrito del vendedor */
function rechazarVenta($db, $venta_id, $admin_id, $nota) {
    $nota = trim((string)$nota);
    if ($nota === '') throw new Exception('Escribe la razon para el vendedor (ej. "No se puede vender mas barato")');
    $st = $db->prepare("SELECT * FROM ventas WHERE id = ?");
    $st->execute([$venta_id]);
    $v = $st->fetch(PDO::FETCH_ASSOC);
    if (!$v || $v['estado'] !== 'por_autorizar') throw new Exception('Esta venta ya no esta por autorizar');
    $db->beginTransaction();
    $db->prepare("UPDATE ventas SET estado = 'rechazada', nota_admin = ?, autorizado_por = ?, fecha_autorizacion = NOW() WHERE id = ?")
       ->execute([mb_substr($nota, 0, 2000), $admin_id, $venta_id]);
    // Regresan al carrito (con el precio del corral, salvo descuento autorizado) y se renueva el apartado
    $db->prepare("UPDATE carrito_venta cv LEFT JOIN solicitudes_descuento s ON s.id = cv.solicitud_id AND s.estado = 'aprobada'
                  SET cv.venta_id = NULL, cv.precio_kg = NULL, cv.solicitud_id = NULL, cv.agregado_at = NOW() WHERE cv.venta_id = ?")
       ->execute([$venta_id]);
    $db->commit();
    resolverAlertas(['venta_por_autorizar'], ['venta_id' => $venta_id], $admin_id);
    crearAlerta('venta_respuesta', "Tu venta {$v['folio']} NO fue autorizada: $nota. Los animales siguen en tu carrito.",
        null, null, null, null, ['usuario_id' => (int)$v['usuario_id'], 'venta_id' => $venta_id]);
    registrarLog($admin_id, 'venta_rechazada', "{$v['folio']}: $nota");
}

/** El vendedor solo ve sus ventas; el admin todas */
function puedeVerVenta($v) {
    return Permisos::esAdmin() || (int)$v['usuario_id'] === (int)($_SESSION['user_id'] ?? 0);
}

const MOTIVOS_CANCELACION = ['El cliente ya no quiso comprar', 'No llegaron a un acuerdo de precio', 'El cliente consiguio en otro lado', 'El cliente no tuvo el dinero', 'Otro'];

/**
 * El cliente cancela: TODO lo del carrito del vendedor (con o sin precio autorizado, y aunque ya se haya
 * mandado a autorizar) se libera para que otros vendedores lo puedan apartar. No cuenta como venta:
 * solo queda el registro de la cancelacion con su motivo.
 * @return array ['cabezas' => n, 'folio' => venta cancelada o null]
 */
function cancelarCarrito($db, $usuario_id, $motivo, $detalle = '', $cliente = '') {
    $motivo = in_array($motivo, MOTIVOS_CANCELACION, true) ? $motivo : '';
    if ($motivo === '') throw new Exception('Elige el motivo de la cancelacion');
    $detalle = trim((string)$detalle);
    if ($motivo === 'Otro' && mb_strlen($detalle) < 5) throw new Exception('Escribe por que se cancelo');
    $texto = mb_substr($motivo . ($detalle !== '' ? ": $detalle" : ''), 0, 255);

    $enviada = carritoEnviado($db, $usuario_id);
    $r = $enviada ? renglonesCarrito($db, null, $enviada['id']) : renglonesCarrito($db, $usuario_id);
    if (!$r) throw new Exception('No hay nada en el carrito que cancelar');
    $precioAut = null;
    foreach ($r as $x) if ($x['precio'] < $x['precio_corral'] - 0.001) $precioAut = $x['precio'];

    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO cancelaciones_venta (usuario_id, venta_id, comprador_id, cliente, cabezas, kilos, importe, precio_autorizado, aretes, motivo)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$usuario_id, $enviada['id'] ?? null, $enviada['comprador_id'] ?? null, mb_substr(trim((string)$cliente), 0, 150) ?: null,
                      count($r), array_sum(array_column($r, 'peso')), array_sum(array_column($r, 'subtotal')), $precioAut,
                      implode(', ', array_column($r, 'id_siniiga')), $texto]);
        if ($enviada) {
            $db->prepare("UPDATE ventas SET estado = 'cancelada', motivo_cancelacion = ? WHERE id = ? AND estado = 'por_autorizar'")->execute([$texto, $enviada['id']]);
        }
        // Los bovinos regresan a estar libres (siguen en su corral de venta)
        $db->prepare("DELETE FROM carrito_venta WHERE usuario_id = ?" . ($enviada ? " OR venta_id = " . (int)$enviada['id'] : ''))->execute([$usuario_id]);
        // El precio pedido o autorizado ya no se usa
        $db->prepare("UPDATE solicitudes_descuento SET estado = 'cancelada' WHERE usuario_id = ? AND estado IN ('pendiente','aprobada')")->execute([$usuario_id]);
        $db->commit();
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if ($enviada) resolverAlertas(['venta_por_autorizar'], ['venta_id' => $enviada['id']], $usuario_id);
    $q = $db->prepare("SELECT CONCAT(nombre, ' ', apellido) FROM usuarios WHERE id = ?");
    $q->execute([$usuario_id]);
    crearAlerta('otro', trim((string)$q->fetchColumn()) . ' cancelo ' . ($enviada ? "la venta {$enviada['folio']}" : 'su carrito') . ' (' . count($r)
        . " cabezas): $texto. Los bovinos quedaron libres.", 'admin');
    registrarLog($usuario_id, 'venta_cancelada_cliente', count($r) . " cabezas: $texto");
    return ['cabezas' => count($r), 'folio' => $enviada['folio'] ?? null];
}
