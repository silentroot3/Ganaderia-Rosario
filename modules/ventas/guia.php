<?php
// ============================================
// VENTAS - Guia de transito (para el cliente, imprimible)
// Mismo formato que la guia que nos dan al comprar: ORIGEN (nuestro rancho) y VENDEDOR, y la lista de bovinos.
// Sin precios ni notas internas. Solo para ventas autorizadas.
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
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Guia de transito <?= h($v['folio']) ?></title>
<?php estilosDocumento(); ?>
</head>
<body>
<div class="acciones">
    <a class="sec2" href="<?= BASE_URL ?>/ventas/detalle?id=<?= $id ?>">Volver a la venta</a>
    <button type="button" onclick="window.print()">Imprimir / Guardar PDF</button>
    <span class="tip">Si no se abre la impresión, presiona <kbd>Ctrl</kbd> + <kbd>P</kbd></span>
    <a href="<?= BASE_URL ?>/ventas/hoja?id=<?= $id ?>">Hoja de venta</a>
</div>
<div class="hoja">
    <div class="top">
        <div><strong><?= h($r['nombre']) ?></strong><br>Venta <?= h($v['folio']) ?></div>
        <div class="folio">No. REEMO / Guía: <?= h($v['guia_senasica'] ?: '-') ?></div>
    </div>

    <h1>GUIA DE TRANSITO</h1>
    <div>Fecha: <?= fechaCorta($v['fecha']) ?></div>

    <h2>DATOS DE LOS INTERESADOS</h2>
    <div class="cols">
        <div class="sec">ORIGEN</div>
        <div class="sec">VENDEDOR</div>
        <div><strong>UPP: <?= h($r['upp'] ?: '-') ?></strong></div>
        <div><strong><?= $U($r['propietario'] ?: $r['nombre']) ?></strong></div>
        <div>Nombre: <?= $U($r['nombre']) ?></div>
        <div>RFC: <?= h($r['rfc'] ?: '-') ?></div>
        <div>Domicilio: <?= $U($r['direccion']) ?></div>
        <div>Domicilio: <?= $U($r['direccion']) ?></div>
        <div>Localidad: <?= $U($r['localidad']) ?></div>
        <div>Teléfono: <?= h($r['telefono'] ?: '-') ?></div>
        <div>Municipio: <?= $U($r['municipio']) ?></div>
        <div>Correo: <?= h($r['email'] ?: '-') ?></div>
        <div>Estado: <?= $U($r['estado']) ?><?= $r['cp'] ? ' · C.P. ' . h($r['cp']) : '' ?></div>
        <div></div>
    </div>

    <h2>DATOS DE LOS BOVINOS</h2>
    <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;">
        <span>Especie: <strong>BOVINO</strong></span>
        <span>Cantidad: <strong><?= count($det) ?></strong> (<?= $machos ?> machos, <?= count($det) - $machos ?> hembras)</span>
    </div>
    <div class="tabla-wrap">
    <table>
        <thead><tr><th>#</th><th>Num. arete</th><th>Sexo</th><th>Meses</th><th>Raza</th><th class="num">Peso</th></tr></thead>
        <tbody>
        <?php foreach ($det as $i => $d): ?>
            <tr><td><?= $i + 1 ?></td><td class="arete"><?= h($d['id_siniiga']) ?></td><td><?= $d['sexo'] === 'M' ? 'MACHO' : 'HEMBRA' ?></td>
                <td><?= $d['edad'] !== null ? (int)$d['edad'] : '-' ?></td><td><?= $U($d['raza']) ?></td><td class="num"><?= number_format($d['peso_final'], 0) ?> kg</td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="5">Total: <?= count($det) ?> cabeza(s)</td><td class="num"><?= number_format($kilos, 0) ?> kg</td></tr></tfoot>
    </table>
    </div>

    <div class="firmas dos">
        <div>Entrega (origen)</div>
        <div>Recibe</div>
    </div>
</div>
</body>
</html>
