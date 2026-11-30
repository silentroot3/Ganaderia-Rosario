-- ============================================================
-- SPRINT 7 - Ventas con carrito por vendedor, autorizacion del admin,
-- guia de transito, datos del rancho, alertas por usuario.
-- Tambien quita los insumos veterinarios (se regreso a solo medicamentos).
-- Se puede correr varias veces.
-- ============================================================

-- ------------------------------------------------------------
-- 1) Fuera insumos veterinarios
-- ------------------------------------------------------------
DROP TABLE IF EXISTS movimientos_insumo;
DROP TABLE IF EXISTS insumos;
ALTER TABLE alertas DROP COLUMN IF EXISTS insumo_id;
ALTER TABLE solicitudes_compra DROP COLUMN IF EXISTS insumo_id;
DELETE FROM solicitudes_compra WHERE tipo = 'insumo';
ALTER TABLE solicitudes_compra MODIFY tipo ENUM('medicamento','alimento') NOT NULL;
DELETE FROM alertas WHERE tipo = 'insumo_bajo';

-- ------------------------------------------------------------
-- 2) Alertas para UN usuario (ej. la respuesta del admin a un vendedor:
--    los demas vendedores no deben verla)
-- ------------------------------------------------------------
ALTER TABLE alertas ADD COLUMN IF NOT EXISTS usuario_destino INT NULL AFTER rol_destino;
ALTER TABLE alertas ADD COLUMN IF NOT EXISTS venta_id INT NULL AFTER solicitud_id;
CREATE INDEX IF NOT EXISTS idx_alerta_usuario ON alertas (usuario_destino);
ALTER TABLE alertas MODIFY tipo ENUM('stock_bajo','animal_enfermo','animal_sin_pesar','corral_lleno','vacuna_proxima','retiro_activo',
    'compra_pendiente','solicitud_compra','solicitud_respuesta','medicamento_bajo','medicamento_caducado',
    'bovinos_por_clasificar','solicitud_descuento','dosis_pendiente','venta_por_autorizar','venta_respuesta','otro') NOT NULL;

-- Las respuestas de descuento viejas eran para todos los vendedores: se ligan a quien las pidio
UPDATE alertas a
JOIN solicitudes_descuento s ON a.mensaje LIKE CONCAT('Descuento #', s.id, ' %')
SET a.usuario_destino = s.usuario_id
WHERE a.tipo = 'solicitud_descuento' AND a.rol_destino <> 'admin' AND a.usuario_destino IS NULL;

-- ------------------------------------------------------------
-- 3) Ventas: el vendedor la manda, el admin la autoriza (o la rechaza con nota)
-- ------------------------------------------------------------
ALTER TABLE ventas MODIFY estado ENUM('por_autorizar','activa','rechazada','cancelada') NOT NULL DEFAULT 'activa';
ALTER TABLE ventas
    ADD COLUMN IF NOT EXISTS motivo_movilizacion VARCHAR(40)  NULL AFTER guia_senasica,
    ADD COLUMN IF NOT EXISTS destino_upp         VARCHAR(30)  NULL AFTER motivo_movilizacion,
    ADD COLUMN IF NOT EXISTS destino_predio      VARCHAR(150) NULL AFTER destino_upp,
    ADD COLUMN IF NOT EXISTS destino_domicilio   VARCHAR(255) NULL AFTER destino_predio,
    ADD COLUMN IF NOT EXISTS destino_localidad   VARCHAR(100) NULL AFTER destino_domicilio,
    ADD COLUMN IF NOT EXISTS destino_municipio   VARCHAR(100) NULL AFTER destino_localidad,
    ADD COLUMN IF NOT EXISTS destino_estado      VARCHAR(60)  NULL AFTER destino_municipio,
    ADD COLUMN IF NOT EXISTS transporte_vehiculo VARCHAR(100) NULL AFTER destino_estado,
    ADD COLUMN IF NOT EXISTS transporte_placas   VARCHAR(20)  NULL AFTER transporte_vehiculo,
    ADD COLUMN IF NOT EXISTS transporte_chofer   VARCHAR(120) NULL AFTER transporte_placas,
    ADD COLUMN IF NOT EXISTS notas_vendedor      TEXT         NULL AFTER transporte_chofer,
    ADD COLUMN IF NOT EXISTS nota_admin          TEXT         NULL AFTER notas_vendedor,
    ADD COLUMN IF NOT EXISTS enviada_at          DATETIME     NULL AFTER nota_admin,
    ADD COLUMN IF NOT EXISTS autorizado_por      INT          NULL AFTER enviada_at,
    ADD COLUMN IF NOT EXISTS fecha_autorizacion  DATETIME     NULL AFTER autorizado_por;

ALTER TABLE compradores
    ADD COLUMN IF NOT EXISTS curp      VARCHAR(18)  NULL AFTER rfc,
    ADD COLUMN IF NOT EXISTS upp       VARCHAR(30)  NULL AFTER curp,
    ADD COLUMN IF NOT EXISTS localidad VARCHAR(100) NULL AFTER direccion,
    ADD COLUMN IF NOT EXISTS municipio VARCHAR(100) NULL AFTER localidad,
    ADD COLUMN IF NOT EXISTS estado    VARCHAR(60)  NULL AFTER municipio;

-- Carrito personal: un bovino solo puede estar en UN carrito (llave primaria = bovino).
-- Mientras la venta espera autorizacion, sus renglones siguen aqui con venta_id.
CREATE TABLE IF NOT EXISTS carrito_venta (
    bovino_id    INT NOT NULL PRIMARY KEY,
    usuario_id   INT NOT NULL,
    precio_kg    DECIMAL(8,2) NULL COMMENT 'precio especial autorizado; NULL = precio del corral',
    peso_final   DECIMAL(6,2) NULL COMMENT 'peso de bascula al cargar; NULL = ultimo pesaje',
    venta_id     INT NULL,
    solicitud_id INT NULL,
    agregado_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_carrito_usuario (usuario_id),
    KEY idx_carrito_venta (venta_id),
    CONSTRAINT carrito_bovino_fk FOREIGN KEY (bovino_id) REFERENCES bovinos (id) ON DELETE CASCADE,
    CONSTRAINT carrito_usuario_fk FOREIGN KEY (usuario_id) REFERENCES usuarios (id) ON DELETE CASCADE,
    CONSTRAINT carrito_venta_fk FOREIGN KEY (venta_id) REFERENCES ventas (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;

-- ------------------------------------------------------------
-- 4) Datos del rancho para la guia de transito (el admin los captura en Configuracion)
-- ------------------------------------------------------------
INSERT INTO configuracion (clave, valor, descripcion, tipo) VALUES
 ('empresa_propietario', '', 'Nombre del propietario / razon social para la guia', 'texto'),
 ('empresa_upp',         '', 'Clave UPP / PSG del rancho', 'texto'),
 ('empresa_localidad',   '', 'Localidad del rancho', 'texto'),
 ('empresa_municipio',   '', 'Municipio del rancho', 'texto'),
 ('empresa_estado',      '', 'Estado del rancho', 'texto'),
 ('empresa_cp',          '', 'Codigo postal del rancho', 'texto'),
 ('carrito_horas',       '48', 'Horas que un vendedor puede tener apartado un bovino en su carrito', 'numero')
ON DUPLICATE KEY UPDATE clave = clave;

-- ------------------------------------------------------------
-- 5) Proveedor de alimento
-- ------------------------------------------------------------
INSERT INTO proveedores (nombre, tipo, telefono, direccion, localidad, municipio, estado, notas, activo)
SELECT 'Alimentos Balanceados San José', 'alimento', '4613429028', 'Camino a San José de Guanajuato 437, C.P. 38024',
       'Celaya', 'Celaya', 'Guanajuato', 'Tienda de alimentos para animales. Horario: Lun-Vie 10:00-18:00, Sab 10:00-14:00. 4.6 estrellas (53 resenas).', 1
WHERE NOT EXISTS (SELECT 1 FROM proveedores WHERE LOWER(nombre) = LOWER('Alimentos Balanceados San José'));
