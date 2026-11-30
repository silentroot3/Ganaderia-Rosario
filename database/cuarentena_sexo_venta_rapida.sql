-- ============================================
-- 1) Cuarentena separada por sexo: CUARENTENA-1 y 2 machos, CUARENTENA-3 y 4 hembras
-- 2) Corral de VENTA RAPIDA: animales que llevan mas de 30 dias sin ganar peso
--    se pasan a venderse pronto para no perder dinero en comida.
-- (los animales que ya estaban se reacomodan desde Clasificacion -> Reacomodar corrales)
-- ============================================

UPDATE corrales SET sexo_permitido = 'M' WHERE es_hospital = 1 AND nombre IN ('CUARENTENA-1', 'CUARENTENA-2');
UPDATE corrales SET sexo_permitido = 'H' WHERE es_hospital = 1 AND nombre IN ('CUARENTENA-3', 'CUARENTENA-4');

-- "corrales" es una vista de corrales_todos (solo los activos): la columna va en la tabla y se rehace la vista
ALTER TABLE corrales_todos ADD COLUMN IF NOT EXISTS es_venta_rapida TINYINT(1) NOT NULL DEFAULT 0 AFTER es_venta;
CREATE OR REPLACE SQL SECURITY DEFINER VIEW corrales AS
SELECT id, nombre, capacidad_maxima, tipo, sexo_permitido, peso_min, peso_max, dimensiones_m2, estado,
       es_hospital, es_venta, es_venta_rapida, es_recepcion, precio_venta_kg, precio_fecha, ocupacion_actual,
       activo, fecha_eliminado, created_at, updated_at
FROM corrales_todos WHERE activo = 1;

INSERT INTO corrales (nombre, capacidad_maxima, tipo, sexo_permitido, peso_min, peso_max, estado, es_hospital, es_venta, es_venta_rapida, es_recepcion, ocupacion_actual, activo)
SELECT 'VENTA-RAPIDA', 50, 'Mixto', 'Mixto', NULL, NULL, 'Disponible', 0, 1, 1, 0, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM corrales WHERE nombre = 'VENTA-RAPIDA');

INSERT INTO configuracion (clave, valor, descripcion, tipo)
SELECT 'dias_sin_ganar_venta_rapida', '30', 'Dias sin ganar peso para pasar a venta rapida', 'numero'
WHERE NOT EXISTS (SELECT 1 FROM configuracion WHERE clave = 'dias_sin_ganar_venta_rapida');
