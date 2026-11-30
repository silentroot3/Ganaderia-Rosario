<?php
// ============================================
// RECEPCION - Hoja de recepcion (imprimible)
// Bovinos que llegaron vivos y se recibieron, y los que se regresan (muertos o que no coinciden)
// con el motivo, para que el transportista se los lleve con su antecedente.
// Si el rancho los repone, se capturan como una compra / recepcion nueva.
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/alertas_lib.php';
require_once __DIR__ . '/../../includes/documentos_estilos.php';
require_once __DIR__ . '/../../includes/ui.php';

Permisos::protegerPagina('recepcion', 'ver');
$db = Database::getInstance()->getConnection();
$id = (int)($_GET['id'] ?? 0);

$st = $db->prepare("SELECT r.*, c.folio AS compra_folio, c.numero_reemo, c.origen_upp, c.origen_nombre, c.origen_localidad, c.origen_municipio, c.origen_estado,
                           c.cantidad_total, p.telefono AS prov_tel, u.nombre AS recibio, u.apellido AS recibio_ap
                    FROM recepciones r LEFT JOIN compras c ON c.id = r.compra_id LEFT JOIN proveedores p ON p.id = COALESCE(r.proveedor_id, c.proveedor_id)
                    LEFT JOIN usuarios u ON u.id = r.usuario_id WHERE r.id = ?");
$st->execute([$id]);
$r = $st->fetch(PDO::FETCH_ASSOC);
if (!$r) { header('Location: ' . BASE_URL . '/recepcion'); exit; }

$st = $db->prepare("SELECT b.id_siniiga, b.sexo, b.raza, b.peso_entrada, b.llego_enfermo, b.motivo_llegada, cb.meses
                    FROM bovinos b LEFT JOIN compra_bovinos cb ON cb.bovino_id = b.id WHERE b.recepcion_id = ? ORDER BY b.id_siniiga");
$st->execute([$id]);
$vivos = $st->fetchAll(PDO::FETCH_ASSOC);
$st = $db->prepare("SELECT br.numero_arete, br.tipo, br.motivo, cb.sexo, cb.meses, cb.peso_estimado
                    FROM bajas_recepcion br LEFT JOIN compra_bovinos cb ON cb.id = br.compra_bovino_id WHERE br.recepcion_id = ? ORDER BY br.tipo, br.numero_arete");
$st->execute([$id]);
$regresan = $st->fetchAll(PDO::FETCH_ASSOC);

$e = [];
foreach (['nombre', 'propietario', 'rfc', 'upp', 'direccion', 'municipio', 'estado', 'telefono'] as $k) $e[$k] = configValor("empresa_$k", '');
$U = fn($x) => h(mb_strtoupper(trim((string)$x)) ?: '-');
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Hoja de recepcion <?= h($r['folio']) ?></title>
<?php estilosDocumento(); ?>
<style>.motivo { font-weight: bold; } .sub { color: #555; font-size: 11px; } h2.rojo { color: #b00; }</style>
</head>
<body>
<div class="acciones">
    <a class="sec2" href="<?= BASE_URL ?>/recepcion/detalle?id=<?= $id ?>">Volver a la recepción</a>
    <button type="button" onclick="window.print()">Imprimir / Guardar PDF</button>
    <span class="tip">Si no se abre la impresión, presiona <kbd>Ctrl</kbd> + <kbd>P</kbd></span>
</div>
<div class="hoja">
    <div class="top">
        <div><strong style="font-size:15px;"><?= h($e['nombre']) ?></strong><br><?= h($e['propietario']) ?><br>
            <?= h(implode(', ', array_filter([$e['direccion'], $e['municipio'], $e['estado']]))) ?><br>
            <?= h(implode(' · ', array_filter([$e['telefono'] ? 'Tel. ' . $e['telefono'] : '', $e['upp'] ? 'UPP ' . $e['upp'] : '']))) ?></div>
        <div class="folio">HOJA DE RECEPCIÓN<br><?= h($r['folio']) ?><br>
            <span style="font-weight:normal;">Fecha: <?= fechaHora($r['fecha_recepcion']) ?></span>
            <?php if ($r['compra_folio']): ?><br><span style="font-weight:normal;">Compra: <?= h($r['compra_folio']) ?></span><?php endif; ?>
            <?php if ($r['numero_reemo']): ?><br><span style="font-weight:normal;">REEMO: <?= h($r['numero_reemo']) ?></span><?php endif; ?></div>
    </div>

    <h2>DATOS DEL ENVÍO</h2>
    <div class="cols">
        <div><strong>Rancho de origen: <?= $U($r['origen_nombre']) ?></strong></div>
        <div>UPP: <?= h($r['origen_upp'] ?: '-') ?></div>
        <div>Municipio: <?= $U(trim(($r['origen_municipio'] ?? '') . ($r['origen_estado'] ? ', ' . $r['origen_estado'] : ''), ', ')) ?></div>
        <div>Teléfono: <?= h($r['prov_tel'] ?: '-') ?></div>
        <div>Chofer: <?= $U($r['chofer']) ?></div>
        <div>Placas: <?= $U($r['placas']) ?></div>
        <div>Cabezas que venían: <strong><?= count($vivos) + count($regresan) ?></strong></div>
        <div>Recibidas: <strong><?= count($vivos) ?></strong> · Se regresan: <strong><?= count($regresan) ?></strong></div>
    </div>

    <h2>BOVINOS RECIBIDOS (<?= count($vivos) ?>)</h2>
    <?php if ($vivos): ?>
    <div class="tabla-wrap">
    <table>
        <thead><tr><th>#</th><th>Arete</th><th>Sexo</th><th>Meses</th><th>Raza</th><th class="num">Peso</th><th>Observación</th></tr></thead>
        <tbody>
        <?php foreach ($vivos as $i => $b): ?>
            <tr><td><?= $i + 1 ?></td><td class="arete"><?= h($b['id_siniiga']) ?></td><td><?= $b['sexo'] === 'M' ? 'MACHO' : 'HEMBRA' ?></td>
                <td><?= $b['meses'] ? (int)$b['meses'] : '-' ?></td><td><?= $U($b['raza']) ?></td><td class="num"><?= number_format($b['peso_entrada'], 0) ?> kg</td>
                <td><?= $b['llego_enfermo'] ? 'Llegó enfermo/herido: ' . h($b['motivo_llegada']) : 'Sano' ?></td></tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="5"><?= count($vivos) ?> cabeza(s)</td><td class="num"><?= number_format(array_sum(array_column($vivos, 'peso_entrada')), 0) ?> kg</td><td></td></tr></tfoot>
    </table>
    </div>
    <?php else: ?><p>No se recibió ningún bovino.</p><?php endif; ?>

    <h2 class="rojo">BOVINOS QUE SE REGRESAN (<?= count($regresan) ?>)</h2>
    <?php if ($regresan): ?>
    <div class="tabla-wrap">
    <table>
        <thead><tr><th>#</th><th>Arete</th><th>Sexo</th><th>Meses</th><th class="num">Peso guía</th><th>Situación</th><th>Motivo</th></tr></thead>
        <tbody>
        <?php foreach ($regresan as $i => $b): ?>
            <tr><td><?= $i + 1 ?></td><td class="arete"><?= h($b['numero_arete'] ?: '(sin arete)') ?></td><td><?= h($b['sexo'] ?: '-') ?></td>
                <td><?= $b['meses'] ? (int)$b['meses'] : '-' ?></td><td class="num"><?= $b['peso_estimado'] ? number_format($b['peso_estimado'], 0) . ' kg' : '-' ?></td>
                <td class="motivo"><?= $b['tipo'] === 'muerte' ? 'LLEGÓ MUERTO' : 'NO COINCIDE' ?></td><td><?= h($b['motivo']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php else: ?><p>Todos los bovinos se recibieron; no se regresa ninguno.</p><?php endif; ?>

    <div class="firmas">
        <div>Entrega (chofer)<br><?= h($r['chofer'] ?: '') ?></div>
        <div>Recibe (rancho)<br><?= h(trim(($r['recibio'] ?? '') . ' ' . ($r['recibio_ap'] ?? ''))) ?></div>
        <div>Se lleva los regresados<br>&nbsp;</div>
    </div>
</div>
</body>
</html>
