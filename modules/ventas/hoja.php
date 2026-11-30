<?php
// ============================================
// VENTAS - Hoja de venta para el cliente (imprimible)
// Datos del rancho (vendedor) y del cliente, cada bovino con su peso, precio por kilo e importe, y totales.
// Sin notas internas. Solo para ventas autorizadas.
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/documentos_venta.php';
require_once __DIR__ . '/../../includes/ui.php';

Permisos::protegerPagina('ventas', 'ver');
$db = Database::getInstance()->getConnection();
$id = (int)($_GET['id'] ?? 0);
[$v, $det, $r] = cargarDocumentoVenta($db, $id);
$machos = count(array_filter($det, fn($d) => $d['sexo'] === 'M'));
$kilos = array_sum(array_column($det, 'peso_final'));
$U = fn($x) => h(mb_strtoupper(trim((string)$x)) ?: '-');
$ivaPct = (float)$v['subtotal'] > 0 ? round((float)$v['iva'] / (float)$v['subtotal'] * 100, 2) : 0;
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Hoja de venta <?= h($v['folio']) ?></title>
<?php estilosDocumento(); ?>
</head>
<body>
<div class="acciones">
    <a class="sec2" href="<?= BASE_URL ?>/ventas/detalle?id=<?= $id ?>">Volver a la venta</a>
    <button type="button" onclick="window.print()">Imprimir / Guardar PDF</button>
    <span class="tip">Si no se abre la impresión, presiona <kbd>Ctrl</kbd> + <kbd>P</kbd></span>
    <a href="<?= BASE_URL ?>/ventas/guia?id=<?= $id ?>">Guía de tránsito</a>
</div>
<div class="hoja">
    <div class="top">
        <div>
            <strong style="font-size:15px;"><?= h($r['nombre']) ?></strong><br>
            <?= h($r['propietario']) ?><br>
            <?= h(implode(', ', array_filter([$r['direccion'], $r['localidad'], $r['municipio'], $r['estado'], $r['cp'] ? 'C.P. ' . $r['cp'] : '']))) ?><br>
            <?= h(implode(' · ', array_filter([$r['telefono'] ? 'Tel. ' . $r['telefono'] : '', $r['rfc'] ? 'RFC ' . $r['rfc'] : '', $r['upp'] ? 'UPP ' . $r['upp'] : '']))) ?>
        </div>
        <div class="folio">
            HOJA DE VENTA<br><?= h($v['folio']) ?><br>
            <span style="font-weight:normal;">Fecha: <?= fechaCorta($v['fecha']) ?></span>
            <?php if ($v['factura']): ?><br><span style="font-weight:normal;">Factura: <?= h($v['factura']) ?></span><?php endif; ?>
        </div>
    </div>

    <h2>DATOS DEL CLIENTE</h2>
    <div class="cols">
        <div><strong><?= $U($v['cliente']) ?></strong></div>
        <div>RFC: <?= h($v['rfc'] ?: '-') ?><?= $v['curp'] ? ' · CURP: ' . h($v['curp']) : '' ?></div>
        <div>Rancho: <?= $U($v['destino_predio'] ?: $v['cliente_predio']) ?></div>
        <div>UPP: <?= h(($v['destino_upp'] ?: $v['cliente_upp']) ?: '-') ?></div>
        <div>Domicilio: <?= $U($v['cliente_dir']) ?></div>
        <div>Teléfono: <?= h($v['cliente_tel'] ?: '-') ?><?= $v['cliente_email'] ? ' · ' . h($v['cliente_email']) : '' ?></div>
        <div>Localidad: <?= $U($v['destino_localidad'] ?: $v['cliente_loc']) ?></div>
        <div>Municipio: <?= $U($v['destino_municipio'] ?: $v['cliente_mun']) ?>, <?= $U($v['destino_estado'] ?: $v['cliente_edo']) ?><?= $v['cliente_cp'] ? ' · C.P. ' . h($v['cliente_cp']) : '' ?></div>
    </div>

    <h2>BOVINOS VENDIDOS</h2>
    <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;">
        <span>Cantidad: <strong><?= count($det) ?></strong> (<?= $machos ?> machos, <?= count($det) - $machos ?> hembras)</span>
        <span>Peso total: <strong><?= number_format($kilos, 1) ?> kg</strong></span>
    </div>
    <div class="tabla-wrap">
    <table>
        <thead><tr><th>#</th><th>Arete</th><th>Sexo</th><th>Categoría</th><th>Meses</th><th class="num">Peso</th><th class="num">Precio/kg</th><th class="num">Importe</th></tr></thead>
        <tbody>
        <?php foreach ($det as $i => $d): ?>
            <tr><td><?= $i + 1 ?></td><td class="arete"><?= h($d['id_siniiga']) ?></td><td><?= $d['sexo'] === 'M' ? 'Macho' : 'Hembra' ?></td>
                <td><?= h($d['categoria']) ?></td><td><?= $d['edad'] !== null ? (int)$d['edad'] : '-' ?></td>
                <td class="num"><?= number_format($d['peso_final'], 1) ?> kg</td><td class="num"><?= dinero($d['precio_kg']) ?></td><td class="num"><?= dinero($d['subtotal']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="5"><?= count($det) ?> cabeza(s)</td><td class="num"><?= number_format($kilos, 1) ?> kg</td>
            <td class="num"><?= dinero($kilos > 0 ? $v['subtotal'] / $kilos : 0) ?></td><td class="num"><?= dinero($v['subtotal']) ?></td></tr></tfoot>
    </table>
    </div>
    <div class="totales">
        <div><span>Subtotal</span><span><?= dinero($v['subtotal']) ?></span></div>
        <div><span>IVA<?= $ivaPct > 0 ? ' (' . rtrim(rtrim(number_format($ivaPct, 2), '0'), '.') . '%)' : '' ?></span><span><?= dinero($v['iva']) ?></span></div>
        <div class="total"><span>TOTAL</span><span><?= dinero($v['total']) ?></span></div>
    </div>

    <div class="firmas dos">
        <div>Vendedor<br><?= h(trim(($v['vendedor'] ?? '') . ' ' . ($v['vendedor_ap'] ?? '')) ?: $r['nombre']) ?></div>
        <div>Cliente<br><?= h($v['cliente']) ?></div>
    </div>
</div>
</body>
</html>
