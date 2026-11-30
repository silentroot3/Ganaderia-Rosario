-- ============================================
-- Sprint 9
--  * Edad que avanza sola: edad_meses es la edad que tenia el bovino en fecha_edad
--  * Recepcion pendiente de reposicion (se reabre la misma recepcion)
--  * Itinerario de comidas: una mezcla por dieta y comida, con su lista exacta de corrales
--  * Cambio de dieta con conversion de la comida diaria
--  * Pedidos con costo total, fecha de llegada y quien confirma que llego
-- ============================================

SET NAMES utf8mb4;

-- Edad: la fecha a la que corresponde edad_meses (al llegar, o cuando el clasificador la corrige)
ALTER TABLE bovinos ADD COLUMN IF NOT EXISTS fecha_edad DATE NULL AFTER edad_meses;
ALTER TABLE bovinos MODIFY fecha_edad DATE NULL DEFAULT (CURDATE());
UPDATE bovinos b
LEFT JOIN recepciones r ON r.id = b.recepcion_id
SET b.fecha_edad = COALESCE(DATE(r.fecha_recepcion), DATE(b.created_at))
WHERE b.fecha_edad IS NULL;

-- Recepcion que espera reposicion
ALTER TABLE recepciones MODIFY estado ENUM('borrador','reposicion','completado','cancelado') DEFAULT 'borrador';
ALTER TABLE compras ADD COLUMN IF NOT EXISTS reposicion_nota VARCHAR(255) NULL AFTER observaciones,
                    ADD COLUMN IF NOT EXISTS reposicion_fecha_estimada DATE NULL AFTER reposicion_nota,
                    ADD COLUMN IF NOT EXISTS fecha_finalizada DATETIME NULL AFTER reposicion_fecha_estimada;
UPDATE recepciones r JOIN compras c ON c.id = r.compra_id
SET r.estado = 'reposicion' WHERE c.estado = 'reposicion' AND r.estado = 'completado';

-- Itinerario: cada mezcla es para un dia, una comida y una lista fija de corrales
ALTER TABLE mezclas ADD COLUMN IF NOT EXISTS fecha_comida DATE NULL AFTER dieta_id,
                    ADD COLUMN IF NOT EXISTS horario ENUM('mañana','tarde') NULL AFTER fecha_comida;
CREATE TABLE IF NOT EXISTS mezcla_corrales (
    id INT AUTO_INCREMENT PRIMARY KEY,
    mezcla_id INT NOT NULL,
    corral_id INT NOT NULL,
    bovinos INT NOT NULL DEFAULT 0,
    peso_corral DECIMAL(10,2) NOT NULL DEFAULT 0,
    kg DECIMAL(10,2) NOT NULL,
    servido TINYINT(1) NOT NULL DEFAULT 0,
    alimentacion_id INT NULL,
    a_tiempo TINYINT(1) NULL,
    servido_en DATETIME NULL,
    servido_por INT NULL,
    UNIQUE KEY uq_mezcla_corral (mezcla_id, corral_id),
    KEY idx_corral (corral_id),
    CONSTRAINT fk_mc_mezcla FOREIGN KEY (mezcla_id) REFERENCES mezclas(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Cambio de dieta: cuanto comia antes y cuanto despues
ALTER TABLE corral_dietas ADD COLUMN IF NOT EXISTS dieta_anterior_id INT NULL AFTER dieta_id,
                          ADD COLUMN IF NOT EXISTS kg_dia_antes DECIMAL(10,2) NULL,
                          ADD COLUMN IF NOT EXISTS kg_dia_despues DECIMAL(10,2) NULL,
                          ADD COLUMN IF NOT EXISTS fecha_fin DATETIME NULL;

-- Pedidos: costo total, fecha en que llega y quien confirma la llegada
ALTER TABLE solicitudes_compra ADD COLUMN IF NOT EXISTS costo_total DECIMAL(12,2) NULL AFTER precio_unitario,
                               ADD COLUMN IF NOT EXISTS fecha_llegada_estimada DATE NULL AFTER costo_total,
                               ADD COLUMN IF NOT EXISTS rol_recibe VARCHAR(30) NULL AFTER fecha_llegada_estimada,
                               ADD COLUMN IF NOT EXISTS recibido_por INT NULL AFTER fecha_recibida;
UPDATE solicitudes_compra SET rol_recibe = IF(tipo = 'alimento', 'alimentador', 'veterinario') WHERE rol_recibe IS NULL;

-- Tipos de alerta nuevos
ALTER TABLE alertas MODIFY tipo ENUM('stock_bajo','animal_enfermo','animal_sin_pesar','corral_lleno','vacuna_proxima','retiro_activo',
    'compra_pendiente','solicitud_compra','solicitud_respuesta','medicamento_bajo','medicamento_caducado','bovinos_por_clasificar',
    'solicitud_descuento','dosis_pendiente','venta_por_autorizar','venta_respuesta','baja_recepcion','pedido_en_camino',
    'bajo_rendimiento','otro') NOT NULL;

-- Novillos (castrados) y toretes (enteros) comen lo mismo: etapa de desarrollo
UPDATE dietas SET categorias = 'Torete,Novillo,Vaquilla' WHERE nombre = 'Desarrollo';
UPDATE dietas SET categorias = 'Toro,Vaca' WHERE nombre = 'Engorda';

-- Corral para novillos: castrados y enteros no se juntan
INSERT INTO corrales_todos (nombre, capacidad_maxima, tipo, sexo_permitido, peso_min, peso_max, estado)
SELECT 'N-1', 50, 'Castrados', 'M', 120, 9999.99, 'Disponible' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM corrales_todos WHERE nombre = 'N-1');

-- Parametros nuevos
INSERT IGNORE INTO configuracion (clave, valor, descripcion, tipo) VALUES
 ('ganancia_minima_kg', '0.40', 'Ganancia diaria de peso minima (kg/dia); abajo de esto el bovino es candidato a venta rapida o sacrificio', 'numero'),
 ('dias_redondeo_edad', '10', 'Al vender: si al bovino le faltan estos dias o menos para cumplir el siguiente mes, se vende con ese mes', 'numero'),
 ('meses_diferencia_corral', '3', 'Avisar si un bovino tiene estos meses menos que los del corral al que se mueve', 'numero');

-- Datos del rancho de ejemplo para las guias de transito
UPDATE configuracion SET valor = CASE clave
    WHEN 'empresa_nombre' THEN 'Ganadería El Rosario'
    WHEN 'empresa_propietario' THEN 'Agropecuaria El Rosario S.P.R. de R.L.'
    WHEN 'empresa_rfc' THEN 'AER150310KQ4'
    WHEN 'empresa_upp' THEN '30-118-0457-001'
    WHEN 'empresa_direccion' THEN 'Carretera Federal 180 Km 42.5, S/N'
    WHEN 'empresa_localidad' THEN 'El Rosario'
    WHEN 'empresa_municipio' THEN 'Tierra Blanca'
    WHEN 'empresa_estado' THEN 'Veracruz'
    WHEN 'empresa_cp' THEN '95100'
    WHEN 'empresa_telefono' THEN '274 743 1520'
    WHEN 'empresa_email' THEN 'contacto@ganaderiaelrosario.com'
    ELSE valor END
WHERE clave IN ('empresa_nombre','empresa_propietario','empresa_rfc','empresa_upp','empresa_direccion','empresa_localidad',
                'empresa_municipio','empresa_estado','empresa_cp','empresa_telefono','empresa_email');
