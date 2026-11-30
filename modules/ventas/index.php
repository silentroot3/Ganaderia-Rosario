<?php
// ============================================
// VENTAS - Inicio
//  - Admin: ventas por autorizar, todas las ventas y totales del mes
//  - Vendedor: su carrito y SUS ventas (no ve las de otros ni totales del rancho)
// ============================================

$titulo = 'Ventas';
$modulo = 'ventas';
$accion = 'ver';

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/ventas_lib.php';
require_once __DIR__ . '/../../includes/ui.php';

$db = Database::getInstance()->getConnection();
$esAdmin = Permisos::esAdmin();
$uid = (int)$_SESSION['user_id'];
limpiarCarritos($db);

$filtro = in_array($_GET['estado'] ?? '', ['por_autorizar', 'activa', 'rechazada', 'cancelada'], true) ? $_GET['estado'] : '';
$where = [];
$params = [];
if (!$esAdmin) { $where[] = 'v.usuario_id = ?'; $params[] = $uid; }
if ($filtro) { $where[] = 'v.estado = ?'; $params[] = $filtro; }
$st = $db->prepare("
    SELECT v.*, c.nombre AS comprador, u.nombre AS vendedor, u.apellido AS vendedor_ap,
           COALESCE((SELECT COUNT(*) FROM detalle_ventas dv WHERE dv.venta_id = v.id), 0)
             + COALESCE((SELECT COUNT(*) FROM carrito_venta cv WHERE cv.venta_id = v.id), 0) AS cabezas,
           COALESCE((SELECT SUM(dv.peso_final) FROM detalle_ventas dv WHERE dv.venta_id = v.id), 0)
             + COALESCE((SELECT SUM(cv.peso_final) FROM carrito_venta cv WHERE cv.venta_id = v.id), 0) AS kilos
    FROM ventas v
    JOIN compradores c ON c.id = v.comprador_id
    LEFT JOIN usuarios u ON u.id = v.usuario_id
    " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
    ORDER BY v.estado = 'por_autorizar' DESC, v.id DESC LIMIT 200
");
$st->execute($params);
$ventas = $st->fetchAll(PDO::FETCH_ASSOC);
$porAutorizar = array_values(array_filter($ventas, fn($v) => $v['estado'] === 'por_autorizar'));

$enCarrito = (int)$db->query("SELECT COUNT(*) FROM carrito_venta WHERE usuario_id = $uid AND venta_id IS NULL")->fetchColumn();
$enVenta = (int)$db->query("SELECT COUNT(*) FROM bovinos b JOIN corrales c ON c.id = b.corral_id LEFT JOIN carrito_venta cv ON cv.bovino_id = b.id
                            WHERE " . sqlVendible() . " AND cv.bovino_id IS NULL")->fetchColumn();
$solPend = (int)$db->query("SELECT COUNT(*) FROM solicitudes_descuento WHERE estado = 'pendiente'" . ($esAdmin ? '' : " AND usuario_id = $uid"))->fetchColumn();
if ($esAdmin) {
    $mes = $db->query("SELECT COUNT(*), COALESCE(SUM(total),0) FROM ventas WHERE estado = 'activa' AND YEAR(fecha) = YEAR(CURDATE()) AND MONTH(fecha) = MONTH(CURDATE())")->fetch(PDO::FETCH_NUM);
    $apartados = (int)$db->query("SELECT COUNT(*) FROM carrito_venta WHERE venta_id IS NULL")->fetchColumn();
} else {
    $q = $db->prepare("SELECT COUNT(*) FROM ventas WHERE usuario_id = ? AND estado = 'activa' AND YEAR(fecha) = YEAR(CURDATE()) AND MONTH(fecha) = MONTH(CURDATE())");
    $q->execute([$uid]);
    $misMes = (int)$q->fetchColumn();
}
$estados = ['por_autorizar' => ['Por autorizar', 'var(--f-amarillo)', 'var(--t-amarillo)'], 'activa' => ['Autorizada', 'var(--f-verde)', 'var(--t-verde)'],
            'rechazada' => ['No autorizada', 'var(--f-rojo)', 'var(--t-rojo)'], 'cancelada' => ['Cancelada', 'var(--f-gris)', 'var(--texto-2)']];
?>

<div class="stats-grid" style="margin-bottom:22px;">
    <?php if ($esAdmin): ?>
    <div class="stat-card" style="border-left-color:#d97706;"><div class="stat-label">Por autorizar</div><div class="stat-value"><?= count($porAutorizar) ?></div><div class="stat-desc">ventas que mandaron los vendedores</div></div>
    <div class="stat-card green"><div class="stat-label">Ventas del mes</div><div class="stat-value"><?= (int)$mes[0] ?></div><div class="stat-desc"><?= dinero($mes[1]) ?></div></div>
    <div class="stat-card blue"><div class="stat-label">Disponibles en venta</div><div class="stat-value"><?= $enVenta ?></div><div class="stat-desc"><?= $apartados ?> apartados en carritos</div></div>
    <?php else: ?>
    <div class="stat-card blue"><div class="stat-label">Disponibles en venta</div><div class="stat-value"><?= $enVenta ?></div><div class="stat-desc"><a href="<?= BASE_URL ?>/ventas/catalogo">ver corrales y precios</a></div></div>
    <div class="stat-card green"><div class="stat-label">Mi carrito</div><div class="stat-value"><?= $enCarrito ?></div><div class="stat-desc"><a href="<?= BASE_URL ?>/ventas/carrito">abrir carrito</a></div></div>
    <div class="stat-card yellow"><div class="stat-label">Mis ventas del mes</div><div class="stat-value"><?= $misMes ?></div><div class="stat-desc">autorizadas</div></div>
    <?php endif; ?>
</div>

<div style="margin-bottom:20px;display:flex;gap:10px;flex-wrap:wrap;">
    <?php if (Permisos::puedeCrear('ventas')): ?>
        <a href="<?= BASE_URL ?>/ventas/catalogo" class="btn btn-primary">Corrales en venta</a>
        <a href="<?= BASE_URL ?>/ventas/carrito" class="btn btn-secondary">Mi carrito (<?= $enCarrito ?>)</a>
    <?php endif; ?>
    <?php if ($esAdmin): ?><a href="<?= BASE_URL ?>/ventas/precios" class="btn btn-secondary">Precios por corral</a><?php endif; ?>
    <?php if ($esAdmin): ?><a href="<?= BASE_URL ?>/configuracion/empresa?de=ventas" class="btn btn-secondary">Datos del rancho (guías)</a><?php endif; ?>
</div>

<?php if ($esAdmin && $porAutorizar): ?>
<div class="table-container" style="margin-bottom:22px;border-left:5px solid #d97706;">
    <div class="table-header"><h2>Esperando tu autorizacion (<?= count($porAutorizar) ?>)</h2></div>
    <table>
        <thead><tr><th>Folio</th><th>Vendedor</th><th>Cliente</th><th>Cabezas</th><th>Kilos</th><th>Total</th><th>Enviada</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($porAutorizar as $v): ?>
            <tr>
                <td><strong><?= h($v['folio']) ?></strong></td>
                <td><?= h(trim($v['vendedor'] . ' ' . $v['vendedor_ap'])) ?></td>
                <td><?= h($v['comprador']) ?></td>
                <td><?= (int)$v['cabezas'] ?></td>
                <td><?= number_format($v['kilos'], 1) ?></td>
                <td><strong><?= dinero($v['total']) ?></strong></td>
                <td><?= fechaHora($v['enviada_at']) ?></td>
                <td><a href="<?= BASE_URL ?>/ventas/autorizar?id=<?= $v['id'] ?>" class="btn btn-primary btn-sm">Revisar y autorizar</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<div class="table-container">
    <div class="table-header">
        <h2><?= $esAdmin ? 'Ventas' : 'Mis ventas' ?></h2>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <a href="?" class="btn btn-sm <?= $filtro === '' ? 'btn-primary' : 'btn-secondary' ?>">Todas</a>
            <?php foreach ($estados as $k => $e): ?><a href="?estado=<?= $k ?>" class="btn btn-sm <?= $filtro === $k ? 'btn-primary' : 'btn-secondary' ?>"><?= $e[0] ?></a><?php endforeach; ?>
        </div>
    </div>
    <?php if ($ventas): ?>
    <div style="overflow-x:auto;">
    <table>
        <thead><tr><th>Folio</th><th>Fecha</th><?php if ($esAdmin): ?><th>Vendedor</th><?php endif; ?><th>Cliente</th><th>Cabezas</th><th>Kilos</th><th>Total</th><th>Estado</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($ventas as $v): $e = $estados[$v['estado']] ?? [$v['estado'], 'var(--f-gris)', 'var(--texto-2)']; ?>
            <tr>
                <td><strong><?= h($v['folio']) ?></strong></td>
                <td><?= fechaCorta($v['fecha']) ?></td>
                <?php if ($esAdmin): ?><td><?= h(trim($v['vendedor'] . ' ' . $v['vendedor_ap'])) ?></td><?php endif; ?>
                <td><?= h($v['comprador']) ?></td>
                <td><?= (int)$v['cabezas'] ?></td>
                <td><?= number_format($v['kilos'], 1) ?></td>
                <td><strong><?= dinero($v['total']) ?></strong></td>
                <td><?= pill($e[0], $e[1], $e[2]) ?><?php if ($v['estado'] === 'rechazada' && $v['nota_admin']): ?><br><small class="muted"><?= h(mb_strimwidth($v['nota_admin'], 0, 60, '…')) ?></small><?php endif; ?></td>
                <td style="white-space:nowrap;">
                    <a href="<?= BASE_URL ?>/ventas/detalle?id=<?= $v['id'] ?>" class="btn btn-secondary btn-sm">Ver</a>
                    <?php if ($v["estado"] === "activa"): ?><a href="<?= BASE_URL ?>/ventas/hoja?id=<?= $v["id"] ?>" target="_blank" class="btn btn-secondary btn-sm">Hoja</a> <a href="<?= BASE_URL ?>/ventas/guia?id=<?= $v["id"] ?>" target="_blank" class="btn btn-secondary btn-sm">Guia</a><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php else: ?><div style="padding:40px;text-align:center;color:var(--tenue);"><?= $filtro ? 'No hay ventas con ese estado.' : 'Aun no hay ventas.' ?></div><?php endif; ?>
</div>

<?php
// Lo que los clientes cancelaron: no cuenta como venta, solo queda el motivo
$st = $db->prepare("SELECT cv.*, u.nombre AS vendedor, u.apellido AS vendedor_ap, c.nombre AS comprador, v.folio
                    FROM cancelaciones_venta cv LEFT JOIN usuarios u ON u.id = cv.usuario_id
                    LEFT JOIN compradores c ON c.id = cv.comprador_id LEFT JOIN ventas v ON v.id = cv.venta_id
                    " . ($esAdmin ? '' : 'WHERE cv.usuario_id = ' . (int)$uid) . " ORDER BY cv.id DESC LIMIT 30");
$st->execute();
$cancelaciones = $st->fetchAll(PDO::FETCH_ASSOC);
?>
<?php if ($cancelaciones): ?>
<div class="table-container" style="margin-top:22px;">
    <div class="table-header"><div><h2>Canceladas por el cliente (<?= count($cancelaciones) ?>)</h2><small class="muted">No cuentan como venta: los bovinos regresaron a estar disponibles.</small></div></div>
    <div style="overflow-x:auto;">
    <table>
        <thead><tr><th>Fecha</th><?php if ($esAdmin): ?><th>Vendedor</th><?php endif; ?><th>Cliente</th><th>Cabezas</th><th>Kilos</th><th>Importe que era</th><th>Motivo</th></tr></thead>
        <tbody>
        <?php foreach ($cancelaciones as $c): ?>
            <tr>
                <td><?= fechaHora($c['created_at']) ?><?= $c['folio'] ? '<br><small class="muted">' . h($c['folio']) . '</small>' : '' ?></td>
                <?php if ($esAdmin): ?><td><?= h(trim($c['vendedor'] . ' ' . $c['vendedor_ap'])) ?></td><?php endif; ?>
                <td><?= h($c['comprador'] ?: ($c['cliente'] ?: '—')) ?></td>
                <td><?= (int)$c['cabezas'] ?></td>
                <td><?= number_format($c['kilos'], 0) ?> kg</td>
                <td><?= dinero($c['importe']) ?><?= $c['precio_autorizado'] ? '<br><small class="muted">con precio autorizado ' . dinero($c['precio_autorizado']) . '/kg</small>' : '' ?></td>
                <td><?= h($c['motivo']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>
<?php endif; ?>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
