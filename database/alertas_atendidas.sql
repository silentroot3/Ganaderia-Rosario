-- ============================================
-- Alertas: "leida" y "atendida" son cosas distintas.
--  leida    = alguien ya la vio (sigue apareciendo hasta que se atienda)
--  atendida = ya se resolvio (se hizo la accion o el sistema detecto que ya no aplica) -> desaparece del buzon
-- Las que ya estaban leidas se consideran atendidas (antes significaban lo mismo).
-- ============================================

ALTER TABLE alertas
    ADD COLUMN IF NOT EXISTS atendida TINYINT(1) NOT NULL DEFAULT 0 AFTER fecha_lectura,
    ADD COLUMN IF NOT EXISTS atendida_por INT NULL AFTER atendida,
    ADD COLUMN IF NOT EXISTS fecha_atendida DATETIME NULL AFTER atendida_por,
    ADD INDEX IF NOT EXISTS idx_alertas_atendida (atendida);

UPDATE alertas SET atendida = 1, atendida_por = leida_por, fecha_atendida = fecha_lectura WHERE leida = 1 AND atendida = 0;
