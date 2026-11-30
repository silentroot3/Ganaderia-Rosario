-- ============================================
-- Historial de repesajes: cada pesaje guarda lo que cambio
-- (peso anterior, corral donde se peso, corral al que se movio y cambio de categoria)
-- para que el clasificador vea los movimientos en Clasificacion -> Repesajes.
-- ============================================

ALTER TABLE pesajes
    ADD COLUMN IF NOT EXISTS peso_anterior DECIMAL(6,2) NULL AFTER peso,
    ADD COLUMN IF NOT EXISTS corral_id INT NULL AFTER observaciones,
    ADD COLUMN IF NOT EXISTS corral_destino_id INT NULL AFTER corral_id,
    ADD COLUMN IF NOT EXISTS categoria_anterior VARCHAR(30) NULL AFTER corral_destino_id,
    ADD COLUMN IF NOT EXISTS categoria_nueva VARCHAR(30) NULL AFTER categoria_anterior,
    ADD INDEX IF NOT EXISTS idx_pes_corral (corral_id);

-- Peso anterior de los pesajes que ya existian (el pesaje previo, o el peso de entrada si fue el primero)
UPDATE pesajes p
JOIN (
    SELECT p2.id,
           COALESCE(LAG(p2.peso) OVER (PARTITION BY p2.bovino_id ORDER BY p2.fecha, p2.id), b.peso_entrada) AS ant
    FROM pesajes p2 JOIN bovinos b ON b.id = p2.bovino_id
) x ON x.id = p.id
SET p.peso_anterior = x.ant
WHERE p.peso_anterior IS NULL;

-- Repesajes anteriores que movieron al animal de corral (se registro como traslado ese mismo dia)
UPDATE pesajes p
JOIN movimientos_bovino m ON m.bovino_id = p.bovino_id AND DATE(m.fecha) = p.fecha AND m.motivo LIKE 'Repesaje%'
SET p.corral_id = m.corral_origen_id, p.corral_destino_id = m.corral_destino_id
WHERE p.observaciones = 'Repesaje en corral' AND p.corral_id IS NULL;

-- Repesajes anteriores sin cambio de corral: el corral donde estaba ese dia (su ultimo movimiento hasta esa fecha)
UPDATE pesajes p
SET p.corral_id = (SELECT m.corral_destino_id FROM movimientos_bovino m
                   WHERE m.bovino_id = p.bovino_id AND DATE(m.fecha) <= p.fecha
                   ORDER BY m.fecha DESC, m.id DESC LIMIT 1)
WHERE p.observaciones = 'Repesaje en corral' AND p.corral_id IS NULL;
