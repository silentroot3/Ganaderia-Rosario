-- ============================================================
-- SPRINT 8 - Bajas de recepcion a cargo del proveedor
-- Los bovinos que llegan muertos o no coinciden NO son perdida del rancho:
-- se regresan al proveedor (acta de devolucion) y la compra queda pendiente
-- hasta que el proveedor los reponga o se descuenten del pago.
-- Se puede correr varias veces.
-- ============================================================

ALTER TABLE bajas_recepcion
    ADD COLUMN IF NOT EXISTS estado ENUM('pendiente','en_reposicion','repuesto','cambiada','descontado') NOT NULL DEFAULT 'pendiente' AFTER motivo,
    ADD COLUMN IF NOT EXISTS valor DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'valor al precio acordado de la compra' AFTER estado,
    ADD COLUMN IF NOT EXISTS reposicion_compra_bovino_id INT NULL COMMENT 'linea de la compra que lo repone' AFTER valor,
    ADD COLUMN IF NOT EXISTS resuelto_por INT NULL AFTER reposicion_compra_bovino_id,
    ADD COLUMN IF NOT EXISTS fecha_resolucion DATETIME NULL AFTER resuelto_por,
    ADD COLUMN IF NOT EXISTS nota_resolucion VARCHAR(255) NULL AFTER fecha_resolucion;

ALTER TABLE compra_bovinos ADD COLUMN IF NOT EXISTS repone_baja_id INT NULL COMMENT 'baja de recepcion que esta linea repone' AFTER observaciones;

ALTER TABLE compras MODIFY estado ENUM('pendiente','en_transito','recibida','reposicion','cancelada') NOT NULL DEFAULT 'pendiente';
ALTER TABLE compras
    ADD COLUMN IF NOT EXISTS descuento_bajas DECIMAL(12,2) NOT NULL DEFAULT 0 COMMENT 'bajas no repuestas, descontadas al proveedor' AFTER precio_total,
    ADD COLUMN IF NOT EXISTS total_pagar     DECIMAL(12,2) NULL COMMENT 'precio_total - descuento_bajas' AFTER descuento_bajas;

ALTER TABLE alertas MODIFY tipo ENUM('stock_bajo','animal_enfermo','animal_sin_pesar','corral_lleno','vacuna_proxima','retiro_activo',
    'compra_pendiente','solicitud_compra','solicitud_respuesta','medicamento_bajo','medicamento_caducado',
    'bovinos_por_clasificar','solicitud_descuento','dosis_pendiente','venta_por_autorizar','venta_respuesta',
    'baja_recepcion','otro') NOT NULL;

-- Valor de cada baja al precio acordado (precio/kg * peso de la guia; sin precio/kg o sin peso: precio promedio por cabeza)
UPDATE bajas_recepcion br
JOIN recepciones r ON r.id = br.recepcion_id
JOIN compras c ON c.id = r.compra_id
LEFT JOIN compra_bovinos cb ON cb.id = br.compra_bovino_id
SET br.valor = ROUND(CASE WHEN c.precio_por_kg > 0 AND cb.peso_estimado > 0 THEN cb.peso_estimado * c.precio_por_kg
                          WHEN c.cantidad_total > 0 THEN c.precio_total / c.cantidad_total ELSE 0 END, 2)
WHERE br.valor = 0;

UPDATE compras SET total_pagar = precio_total - descuento_bajas WHERE total_pagar IS NULL;

-- Las compras que ya tenian bajas sin resolver quedan pendientes de reposicion
UPDATE compras c SET c.estado = 'reposicion'
WHERE c.estado = 'recibida' AND EXISTS (
    SELECT 1 FROM bajas_recepcion br JOIN recepciones r ON r.id = br.recepcion_id
    WHERE r.compra_id = c.id AND br.estado IN ('pendiente','en_reposicion'));
