-- Sprint 10: datos completos del cliente para la hoja de venta y la guia (se guardan y se autollenan si vuelve a comprar)
ALTER TABLE compradores ADD COLUMN IF NOT EXISTS predio VARCHAR(150) NULL AFTER upp,
                        ADD COLUMN IF NOT EXISTS cp VARCHAR(10) NULL AFTER estado;

-- El cliente cancela lo de su carrito: los bovinos se liberan y queda solo el registro con el motivo (no cuenta como venta)
CREATE TABLE IF NOT EXISTS cancelaciones_venta (
    id INT AUTO_INCREMENT PRIMARY KEY,
    usuario_id INT NOT NULL,
    venta_id INT NULL,
    comprador_id INT NULL,
    cliente VARCHAR(150) NULL,
    cabezas INT NOT NULL DEFAULT 0,
    kilos DECIMAL(10,2) NOT NULL DEFAULT 0,
    importe DECIMAL(12,2) NOT NULL DEFAULT 0,
    precio_autorizado DECIMAL(8,2) NULL,
    aretes TEXT NULL,
    motivo VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cv_usuario (usuario_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE solicitudes_descuento MODIFY estado ENUM('pendiente','aprobada','rechazada','usada','cancelada') NOT NULL DEFAULT 'pendiente';
