-- ============================================================
-- SPRINT 6 - Cuarentena, agenda de dosis,
-- alertas por solicitud y proveedores veterinarios de la region
-- Se puede correr varias veces sin duplicar nada.
-- ============================================================

-- ------------------------------------------------------------
-- 1) Alertas ligadas a su solicitud / medicamento
--    (antes todas las alertas sin leer del mismo tipo y rol se juntaban
--     en una sola y la respuesta del admin sobrescribia el aviso original)
-- ------------------------------------------------------------
ALTER TABLE alertas
    ADD COLUMN IF NOT EXISTS solicitud_id   INT NULL AFTER compra_id,
    ADD COLUMN IF NOT EXISTS medicamento_id INT NULL AFTER solicitud_id;

ALTER TABLE alertas MODIFY tipo ENUM('stock_bajo','animal_enfermo','animal_sin_pesar','corral_lleno','vacuna_proxima','retiro_activo',
    'compra_pendiente','solicitud_compra','solicitud_respuesta','medicamento_bajo','medicamento_caducado',
    'bovinos_por_clasificar','solicitud_descuento','dosis_pendiente','otro') NOT NULL;

CREATE INDEX IF NOT EXISTS idx_alerta_solicitud ON alertas (solicitud_id);

-- Las alertas viejas de "nueva solicitud" que ya se atendieron quedan como leidas
UPDATE alertas a
JOIN solicitudes_compra s ON a.mensaje REGEXP CONCAT(s.folio, '([^0-9]|$)')
SET a.solicitud_id = s.id
WHERE a.tipo = 'solicitud_compra' AND a.solicitud_id IS NULL;

UPDATE alertas a
JOIN solicitudes_compra s ON s.id = a.solicitud_id
SET a.leida = 1, a.fecha_lectura = COALESCE(a.fecha_lectura, s.fecha_resolucion, NOW())
WHERE a.tipo = 'solicitud_compra' AND a.rol_destino = 'admin' AND a.leida = 0
  AND s.estado IN ('recibida', 'rechazada') AND a.mensaje LIKE 'Tu solicitud%' = 0;

-- Las respuestas ("Tu solicitud ... fue ...") pasan a su propio tipo
UPDATE alertas SET tipo = 'solicitud_respuesta' WHERE tipo = 'solicitud_compra' AND mensaje LIKE 'Tu solicitud%';

-- ------------------------------------------------------------
-- 2) Los corrales de veterinaria se llaman CUARENTENA
-- ------------------------------------------------------------
UPDATE corrales_todos
SET nombre = CONCAT('CUARENTENA-', SUBSTRING(nombre, LENGTH('HOSPITAL-') + 1))
WHERE es_hospital = 1 AND nombre LIKE 'HOSPITAL-%';

-- ------------------------------------------------------------
-- 4) Proveedores veterinarios de la region (Cortazar / Celaya / nacionales)
--    Si ya existe uno con el mismo nombre se completa, no se duplica.
-- ------------------------------------------------------------
UPDATE proveedores SET nombre = 'Difarvet' WHERE LOWER(nombre) = 'difarvet';

INSERT INTO proveedores (nombre, tipo, localidad, municipio, estado, notas, activo)
SELECT * FROM (
    SELECT 'Asociación Ganadera Local de Cortazar' n, 'medicamento,otro' t, 'Cortazar' l, 'Cortazar' m, 'Guanajuato' e,
           'Alcance: Local (Cortazar). Vende: farmacia basica, desparasitantes, vitaminas, insumos de manejo y asesoria. Especies: bovinos, ovinos, caprinos.' nt, 1 a
    UNION ALL SELECT 'Farmacia Veterinaria Juárez', 'medicamento,alimento', 'Cortazar', 'Cortazar', 'Guanajuato',
           'Alcance: Local (Cortazar). Vende: medicamentos de uso general, antibioticos, suplementos y alimento. Especies: bovinos, aves, cerdos, equinos.', 1
    UNION ALL SELECT 'Asociación Ganadera Local de Celaya', 'medicamento,alimento', 'Celaya', 'Celaya', 'Guanajuato',
           'Alcance: Regional (Celaya). Vende: vacunas (biologicos), desparasitantes, vitaminas, antibioticos, desinflamatorios y alimento. Especies: bovinos, ovinos, caprinos, equinos.', 1
    UNION ALL SELECT 'AP de México', 'medicamento,otro', 'Celaya', 'Celaya', 'Guanajuato',
           'Alcance: Regional (Celaya). Vende: biologicos, vacunas, farmaceuticos, jeringas, agujas y equipo pecuario. Especies: ganado de produccion.', 1
    UNION ALL SELECT 'Veterinaria Proser', 'medicamento,otro', 'Celaya', 'Celaya', 'Guanajuato',
           'Alcance: Regional (Celaya). Vende: medicamentos veterinarios generales e insumos para animales de produccion. Especies: bovinos, porcinos, ovinos.', 1
    UNION ALL SELECT 'Distribuidora Veterinaria AV', 'medicamento,otro', 'Irapuato', 'Irapuato', 'Guanajuato',
           'Alcance: Regional (Irapuato). Vende: catalogo amplio de medicamentos veterinarios, anestesicos/sedantes y equipo. Especies: bovinos, equinos, otras especies.', 1
    UNION ALL SELECT 'Bimeda México', 'medicamento', 'Querétaro', 'Querétaro', 'Querétaro',
           'Alcance: Nacional (sede Queretaro). Vende: endectocidas, intramamarios, hormonales, antibioticos y nutricionales. Especies: bovinos, ovinos, caprinos, porcinos.', 1
    UNION ALL SELECT 'Comadsa', 'medicamento,alimento', 'Guadalajara', 'Guadalajara', 'Jalisco',
           'Alcance: Nacional (sede Jalisco). Vende: antibioticos, desparasitantes, desinflamatorios, hormonales, vitaminicos y alimento balanceado. Especies: sector pecuario.', 1
    UNION ALL SELECT 'Riverfarma', 'medicamento', 'Ciudad de México', 'Ciudad de México', 'Ciudad de México',
           'Alcance: Nacional (sede CDMX). Vende: farmaceuticos inyectables, orales, hormonales y terapeuticos. Especies: bovinos, ovinos, porcinos, equinos.', 1
    UNION ALL SELECT 'Difarvet', 'medicamento,otro', NULL, NULL, NULL,
           'Alcance: Nacional (envios). Distribuidor multimarca: vacunas, antibioticos, curaciones, instrumental. Especies: ganado mayor y menor.', 1
    UNION ALL SELECT 'Difesa', 'medicamento,otro', NULL, NULL, NULL,
           'Alcance: Nacional (mayoreo). Surtido multimarca al mayoreo para clinicas y ranchos. Especies: ganado en general.', 1
    UNION ALL SELECT 'Zoetis México', 'medicamento', NULL, NULL, NULL,
           'Alcance: Nacional (laboratorio). Vende: biologicos de alta especialidad, antibioticos de larga accion, reproductivos. Especies: bovinos (carne/leche), porcinos.', 1
) nuevos
WHERE NOT EXISTS (SELECT 1 FROM proveedores p WHERE LOWER(p.nombre) = LOWER(nuevos.n));

-- Completar Difarvet (ya existia sin datos)
UPDATE proveedores
SET tipo = 'medicamento,otro',
    notas = COALESCE(NULLIF(notas, ''), 'Alcance: Nacional (envios). Distribuidor multimarca: vacunas, antibioticos, curaciones, instrumental. Especies: ganado mayor y menor.')
WHERE nombre = 'Difarvet';
