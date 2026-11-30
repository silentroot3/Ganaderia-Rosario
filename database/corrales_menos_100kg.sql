-- ============================================
-- Corrales para animales chicos (100 kg o menos, ej. becerros de 95 kg y 5 meses)
-- M-0 / H-0: 0 a 100 kg.  M-1 / H-1 pasan a 100.01 a 200 kg.
-- Asi los mas chicos no se juntan con animales de casi 200 kg.
-- ============================================

INSERT INTO corrales (nombre, capacidad_maxima, tipo, sexo_permitido, peso_min, peso_max, estado, es_hospital, es_venta, es_recepcion, ocupacion_actual, activo)
SELECT 'M-0', 30, 'Machos', 'M', 0.00, 100.00, 'Disponible', 0, 0, 0, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM corrales WHERE nombre = 'M-0');

INSERT INTO corrales (nombre, capacidad_maxima, tipo, sexo_permitido, peso_min, peso_max, estado, es_hospital, es_venta, es_recepcion, ocupacion_actual, activo)
SELECT 'H-0', 30, 'Hembras', 'H', 0.00, 100.00, 'Disponible', 0, 0, 0, 0, 1
WHERE NOT EXISTS (SELECT 1 FROM corrales WHERE nombre = 'H-0');

UPDATE corrales SET peso_min = 100.01 WHERE nombre IN ('M-1', 'H-1') AND peso_min = 0;
