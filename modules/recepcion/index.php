<?php
// ============================================
// MÓDULO DE RECEPCIÓN
// Solo accesible para: admin, recepcionista
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/ui.php';
Permisos::protegerPagina('recepcion', 'ver');

$db = Database::getInstance()->getConnection();
$recepciones = $db->query("
    SELECT r.*,
           COALESCE(p.nombre, c.origen_nombre) AS proveedor_nombre,
           u.nombre AS usuario_nombre
    FROM recepciones r
    LEFT JOIN proveedores p ON r.proveedor_id = p.id
    LEFT JOIN compras c ON r.compra_id = c.id
    LEFT JOIN usuarios u ON r.usuario_id = u.id
    ORDER BY r.fecha_recepcion DESC
    LIMIT 20
")->fetchAll();

$titulo = 'Recepción';
$modulo = 'recepcion';
$accion = 'ver';
require_once __DIR__ . '/../../includes/header.php';

$estados = [
    'completado' => ['Completada', 'var(--f-verde)', 'var(--t-verde)'],
    'borrador'   => ['Borrador', 'var(--f-gris)', 'var(--texto-2)'],
    'cancelado'  => ['Cancelada', 'var(--f-rojo)', 'var(--t-rojo)'],
];
?>


<div class="table-container">
    <div class="table-header">
        <h2>Recepciones recientes</h2>
        <a href="<?= BASE_URL ?>/recepcion/compras" class="btn btn-primary">Compras por recibir</a>
    </div>

    <?php if (empty($recepciones)): ?>
        <div style="padding: 60px 40px; text-align: center; color: var(--tenue);">
            <h3 style="margin-bottom: 10px;">No hay recepciones registradas aún</h3>
            <p style="margin-bottom: 25px;">Las recepciones se generan al recibir una compra capturada por el administrador.</p>
            <a href="<?= BASE_URL ?>/recepcion/compras" class="btn btn-primary">Ver compras por recibir</a>
        </div>
    <?php else: ?>
        <div style="overflow-x:auto;">
        <table>
            <thead>
                <tr><th>Folio</th><th>Proveedor</th><th>Fecha</th><th>Llegaron</th><th>Recibidos</th><th>Bajas</th><th>Estado</th><th>Registró</th><th></th></tr>
            </thead>
            <tbody>
                <?php foreach ($recepciones as $r): $e = $estados[$r['estado']] ?? $estados['borrador']; ?>
                    <tr>
                        <td><strong><?= h($r['folio']) ?></strong></td>
                        <td><?= h($r['proveedor_nombre'] ?? 'Sin proveedor') ?></td>
                        <td><?= fechaHora($r['fecha_recepcion']) ?></td>
                        <td><?= (int)$r['cantidad_animales'] ?></td>
                        <td><?= (int)$r['cantidad_recibida'] ?></td>
                        <td><?= (int)$r['cantidad_bajas'] ? '<strong style="color:#dc3545;">' . (int)$r['cantidad_bajas'] . '</strong>' : '0' ?></td>
                        <td><?= pill($e[0], $e[1], $e[2]) ?></td>
                        <td><?= h($r['usuario_nombre'] ?? 'N/A') ?></td>
                        <td><a href="<?= BASE_URL ?>/recepcion/detalle?id=<?= $r['id'] ?>" class="btn btn-secondary btn-sm">Ver</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
