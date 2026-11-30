<?php
// ============================================
// MODULO CONFIGURACION
// - Datos del rancho (salen en guias de transito, hojas de venta y de recepcion) y parametros
// - Respaldo de la base de datos (exportar a .sql con contraseña de respaldo)
// ============================================

$titulo = 'Configuracion';
$modulo = 'configuracion';
$accion = 'ver';

require_once __DIR__ . '/../../includes/header.php';
?>

<h2 style="margin-bottom: 25px;">Configuración</h2>

<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 420px)); gap: 20px;">
    <a href="<?= BASE_URL ?>/configuracion/empresa"
       style="display: flex; align-items: center; gap: 14px; padding: 24px; background: var(--superficie); border: 1px solid var(--linea); border-radius: 10px; text-decoration: none; color: var(--texto);" data-hover>
        <div class="accion-ico"><?= icono('ajustes', 26) ?></div>
        <div>
            <div style="font-weight: 600; font-size: 1.05rem; margin-bottom: 4px;">Datos del rancho</div>
            <div style="font-size: 0.88rem; color: var(--tenue);">Nombre, propietario, RFC, UPP, dirección y teléfono. Salen en las guías de tránsito, hojas de venta y hojas de recepción. También los parámetros del sistema.</div>
        </div>
    </a>
    <a href="<?= BASE_URL ?>/configuracion/backup"
       style="display: flex; align-items: center; gap: 14px; padding: 24px; background: var(--superficie); border: 1px solid var(--linea); border-radius: 10px; text-decoration: none; color: var(--texto);" data-hover>
        <div class="accion-ico"><?= icono('ajustes', 26) ?></div>
        <div>
            <div style="font-weight: 600; font-size: 1.05rem; margin-bottom: 4px;">Respaldo de la base de datos</div>
            <div style="font-size: 0.88rem; color: var(--tenue);">Exportar todos los datos a un archivo .sql para tenerlos seguros o migrar el sistema. Pide la contraseña de respaldo del administrador.</div>
        </div>
    </a>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
