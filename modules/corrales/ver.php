<?php
// ============================================
// CORRALES - Ver bovinos en un corral
// ============================================

$titulo = 'Ver Corral';
$modulo = 'corrales';
$accion = 'ver';

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/asignacion_corrales.php';
require_once __DIR__ . '/../../includes/costos.php';
require_once __DIR__ . '/../../includes/ui.php';   // csrfField()

$db = Database::getInstance()->getConnection();

$corral_id = (int)($_GET['id'] ?? 0);
if (!$corral_id) {
    header('Location: ' . BASE_URL . '/corrales');
    exit;
}

$stmt = $db->prepare("SELECT * FROM corrales WHERE id = ?");
$stmt->execute([$corral_id]);
$corral = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$corral) {
    header('Location: ' . BASE_URL . '/corrales');
    exit;
}

// Bovinos en este corral
$stmt = $db->prepare("
    SELECT b.*, r.folio AS folio_recepcion, p.nombre AS proveedor, " . sqlPesoActual('b') . " AS peso_actual
    FROM bovinos b
    LEFT JOIN recepciones r ON b.recepcion_id = r.id
    LEFT JOIN compras c ON r.compra_id = c.id
    LEFT JOIN proveedores p ON r.proveedor_id = p.id
    WHERE b.corral_id = ? AND b.estado NOT IN ('vendido', 'muerto', 'devuelto')
    ORDER BY b.peso_entrada DESC
");
$stmt->execute([$corral_id]);
$bovinos = $stmt->fetchAll(PDO::FETCH_ASSOC);
// Admin: costo por kilo de cada animal = lo invertido / su peso actual (precio minimo de venta)
$verCostos = puedeVerPrecios();
$costos = $verCostos && $bovinos ? costosBovinos(array_map(fn($x) => (int)$x['id'], $bovinos)) : [];

$porcentaje = $corral['capacidad_maxima'] > 0 ? (count($bovinos) / $corral['capacidad_maxima']) * 100 : 0;

// Marcar bovinos y moverlos: cuarentena solo a otra cuarentena, los demas a corrales normales o de venta.
// Machos solo con machos y hembras solo con hembras (se valida otra vez al mover).
$puedeMover = Permisos::puedeEditar('corrales') && !$corral['es_recepcion'] && count($bovinos) > 0;
$destinos = [];
if ($puedeMover) {
    $stmt = $db->prepare("SELECT * FROM corrales WHERE id != ? AND estado != 'Mantenimiento' AND es_hospital = ? AND es_recepcion = 0
                          ORDER BY es_venta, sexo_permitido, peso_min, nombre");
    $stmt->execute([$corral_id, (int)$corral['es_hospital']]);
    $destinos = $stmt->fetchAll(PDO::FETCH_ASSOC);
}
?>
<?php if (!empty($_GET['error'])): ?>
    <div class="alert alert-error" style="margin-bottom: 20px;">ERROR: <?= htmlspecialchars($_GET['error']) ?></div>
<?php endif; ?>

<?php if (!empty($_GET['msg'])): ?>
    <div class="alert alert-success" style="margin-bottom: 20px;"><?= htmlspecialchars($_GET['msg']) ?></div>
<?php endif; ?>

<div class="table-container" style="margin-bottom: 25px;">
    <div class="table-header">
        <div>
            <h2>Corral: <?= htmlspecialchars($corral['nombre']) ?></h2>
            <p style="color: var(--tenue); font-size: 0.9rem; margin-top: 5px;">
                Tipo: <strong><?= htmlspecialchars($corral['tipo']) ?></strong> |
                Sexo: <strong><?= htmlspecialchars($corral['sexo_permitido']) ?></strong> |
                <?php if ($corral['peso_min'] && $corral['peso_max']): ?>
                    Rango: <strong><?= number_format($corral['peso_min'], 0) ?> - <?= number_format($corral['peso_max'], 0) ?> kg</strong> |
                <?php endif; ?>
                Estado: <strong><?= htmlspecialchars($corral['estado']) ?></strong>
            </p>
        </div>
        <div style="display: flex; gap: 8px; flex-wrap: wrap;">
            <?php if (Permisos::puedeEditar('clasificacion') && !$corral['es_recepcion'] && !$corral['es_hospital'] && count($bovinos) > 0): ?>
                <a href="<?= BASE_URL ?>/clasificacion/pesar?corral=<?= $corral_id ?>" class="btn btn-primary">Volver a pesar</a>
            <?php endif; ?>
            <?php if (Permisos::puedeEditar('corrales') && !$corral['es_recepcion'] && count($bovinos) > 0): ?>
                <a href="<?= BASE_URL ?>/corrales/migrar?id=<?= $corral_id ?>" class="btn btn-primary">Migrar bovinos</a>
            <?php endif; ?>
            <a href="<?= BASE_URL ?>/corrales" class="btn btn-secondary">Volver</a>
        </div>
    </div>

    <div style="padding: 20px;">
        <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px;">
            <div style="text-align: center; padding: 15px; background: var(--suave); border-radius: 8px;">
                <div style="font-size: 2rem; font-weight: bold; color: #0b4f86;"><?= count($bovinos) ?></div>
                <div style="color: var(--tenue); font-size: 0.85rem;">Bovinos actuales</div>
            </div>
            <div style="text-align: center; padding: 15px; background: var(--suave); border-radius: 8px;">
                <div style="font-size: 2rem; font-weight: bold; color: #1e88e5;"><?= $corral['capacidad_maxima'] ?></div>
                <div style="color: var(--tenue); font-size: 0.85rem;">Capacidad maxima</div>
            </div>
            <div style="text-align: center; padding: 15px; background: var(--suave); border-radius: 8px;">
                <div style="font-size: 2rem; font-weight: bold; color: <?= $porcentaje >= 90 ? '#dc3545' : '#28a745' ?>;">
                    <?= number_format($porcentaje, 0) ?>%
                </div>
                <div style="color: var(--tenue); font-size: 0.85rem;">Ocupacion</div>
            </div>
        </div>
    </div>
</div>

<div class="table-container">
    <div class="table-header">
        <h2>Bovinos en este corral (<?= count($bovinos) ?>)</h2>
    </div>

    <?php if (count($bovinos) > 0): ?>
    <?php if ($puedeMover): ?>
    <form method="POST" action="<?= BASE_URL ?>/corrales/migrar?id=<?= $corral_id ?>" id="formMover">
        <?= csrfField() ?><input type="hidden" name="volver" value="ver">
        <div class="barra-mover">
            <span><strong id="nMarcados">0</strong> marcados <span id="sexoMarcados" style="color:var(--tenue);"></span></span>
            <select name="destino_id" id="destinoMover" required style="padding:8px;border:1px solid var(--linea);border-radius:6px;min-width:240px;">
                <option value="">-- Mover a --</option>
                <?php foreach ($destinos as $d): $libres = $d['capacidad_maxima'] - $d['ocupacion_actual']; ?>
                    <option value="<?= $d['id'] ?>" data-sexo="<?= htmlspecialchars($d['sexo_permitido']) ?>" data-libres="<?= $libres ?>" <?= $libres <= 0 ? 'disabled' : '' ?>>
                        <?= htmlspecialchars($d['nombre']) ?> · <?= $d['sexo_permitido'] === 'M' ? 'Machos' : ($d['sexo_permitido'] === 'H' ? 'Hembras' : 'Mixto') ?><?= $d['es_venta'] ? ' (venta)' : '' ?><?= $d['peso_min'] !== null && $d['peso_max'] !== null && !$d['es_venta'] ? ' · ' . number_format($d['peso_min'], 0) . '-' . ($d['peso_max'] >= 9999 ? 'más' : number_format($d['peso_max'], 0)) . ' kg' : '' ?> · <?= $libres ?> libres
                    </option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary" id="btnMover" disabled>Mover marcados</button>
            <small id="avisoMover" style="color:#dc3545;font-weight:600;"></small>
        </div>
    </form>
    <style>.barra-mover { display:flex; gap:10px; align-items:center; flex-wrap:wrap; padding:12px 20px; background:var(--suave); border-bottom:1px solid var(--linea); }</style>
    <?php endif; ?>
    <div style="overflow-x:auto;">
    <table>
        <thead>
            <tr>
                <?php if ($puedeMover): ?><th style="width:36px;"><input type="checkbox" id="marcarTodos" title="Marcar todos"></th><?php endif; ?>
                <th>SINIIGA</th>
                <th>Sexo</th>
                <th>Raza</th>
                <th>Categoria</th>
                <th>Peso entrada</th>
                <th>Peso actual</th>
                <?php if ($verCostos): ?><th title="Lo invertido en el animal entre su peso actual: precio por kilo del que no conviene bajar">Costo por kg</th><?php endif; ?>
                <th>Edad</th>
                <th>Recepcion</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($bovinos as $b): ?>
            <tr>
                <?php if ($puedeMover): ?><td><input type="checkbox" class="chk-mover" name="bovinos[]" form="formMover" value="<?= $b['id'] ?>" data-sexo="<?= $b['sexo'] ?>"></td><?php endif; ?>
                <td><strong><?= htmlspecialchars($b['id_siniiga']) ?></strong></td>
                <td><?= $b['sexo'] === 'M' ? 'Macho' : 'Hembra' ?></td>
                <td><?= htmlspecialchars($b['raza'] ?? '-') ?></td>
                <td><?= ($b['categoria'] ?? 'Sin clasificar') === 'Sin clasificar' ? '<span style="color:#b26a00;font-weight:600;">Sin clasificar</span>' : htmlspecialchars($b['categoria']) ?></td>
                <td><?= number_format($b['peso_entrada'], 1) ?> kg</td>
                <td><strong><?= number_format($b['peso_actual'], 1) ?> kg</strong></td>
                <?php if ($verCostos): ?><td><strong><?= $b['peso_actual'] > 0 ? dinero(($costos[(int)$b['id']]['total'] ?? 0) / $b['peso_actual']) : '-' ?></strong></td><?php endif; ?>
                <td><?= textoEdad($b['edad_meses'], $b['fecha_edad'] ?? null) ?></td>
                <td><?= htmlspecialchars($b['folio_recepcion'] ?? '-') ?></td>
                <td>
                    <?php if (Permisos::puedeCrear('clasificacion')): ?>
                        <a href="<?= BASE_URL ?>/clasificacion/asignar?id=<?= $b['id'] ?>&volver=corral" class="btn-icon"><?= $corral['es_recepcion'] ? 'Clasificar' : 'Editar / mover' ?></a>
                    <?php endif; ?>
                    <?php if (Permisos::puedeCrear('sanidad')): ?><a href="<?= BASE_URL ?>/sanidad/atender?id=<?= $b['id'] ?>" class="btn-icon" style="color:#43a047;">Medicar</a><?php endif; ?>
                    <?php if (Permisos::puedeCrear('clasificacion') && !$b['en_hospital'] && !$corral['es_hospital'] && ($b['categoria'] ?? 'Sin clasificar') !== 'Sin clasificar'): ?><a href="<?= BASE_URL ?>/clasificacion/enviar-vet?id=<?= $b['id'] ?>" class="btn-icon" style="color:#e67e22;">A veterinaria</a><?php endif; ?>
                    <?php if (Permisos::puedeCrear('sanidad') || Permisos::puedeCrear('clasificacion')): ?><a href="<?= BASE_URL ?>/bovinos/muerte?id=<?= $b['id'] ?>" class="btn-icon" style="color:#dc3545;">Registrar muerte</a><?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php if ($puedeMover): ?>
    <script>
    (function () {
        var chks = document.querySelectorAll('.chk-mover'), todos = document.getElementById('marcarTodos');
        var dest = document.getElementById('destinoMover'), btn = document.getElementById('btnMover');
        var nTxt = document.getElementById('nMarcados'), sTxt = document.getElementById('sexoMarcados'), aviso = document.getElementById('avisoMover');
        function revisar() {
            var marc = Array.prototype.filter.call(chks, function (c) { return c.checked; });
            var sexos = {}; marc.forEach(function (c) { sexos[c.dataset.sexo] = (sexos[c.dataset.sexo] || 0) + 1; });
            var lista = Object.keys(sexos);
            nTxt.textContent = marc.length;
            sTxt.textContent = marc.length ? '(' + lista.map(function (s) { return sexos[s] + (s === 'M' ? ' macho(s)' : ' hembra(s)'); }).join(', ') + ')' : '';
            // Solo corrales del mismo sexo que los marcados; Mixto (venta) acepta ambos
            Array.prototype.forEach.call(dest.options, function (o) {
                if (!o.value) return;
                var ok = o.dataset.sexo === 'Mixto' || lista.every(function (s) { return s === o.dataset.sexo; });
                o.hidden = !ok;
                if (!ok && o.selected) dest.value = '';
            });
            var op = dest.options[dest.selectedIndex];
            var msg = '';
            if (lista.length > 1 && op && op.value && op.dataset.sexo !== 'Mixto') msg = 'Marcaste machos y hembras: no se pueden mover juntos al mismo corral.';
            else if (op && op.value && marc.length > +op.dataset.libres) msg = 'Ese corral solo tiene ' + op.dataset.libres + ' lugares libres.';
            aviso.textContent = msg;
            btn.disabled = !marc.length || !dest.value || !!msg;
            if (todos) todos.checked = marc.length === chks.length;
        }
        chks.forEach(function (c) { c.addEventListener('change', revisar); });
        if (todos) todos.addEventListener('change', function () { chks.forEach(function (c) { c.checked = todos.checked; }); revisar(); });
        dest.addEventListener('change', revisar);
        revisar();
    })();
    </script>
    <?php endif; ?>
    <?php else: ?>
    <div style="padding: 60px 40px; text-align: center; color: var(--tenue);">
        <h3>Corral vacio</h3>
        <p>No hay bovinos en este corral.</p>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
