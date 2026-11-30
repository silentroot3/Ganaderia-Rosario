<?php
// ============================================
// MODULO VETERINARIO - Agenda de aplicacion de medicamento
// Cada bovino en cuarentena (y cualquiera con dosis pendientes) con sus tratamientos,
// la siguiente toma y su historial medico. El boton "Aplicar" solo se habilita
// cuando ya le toca (cada X horas desde la ultima aplicacion).
// ============================================

$titulo = 'Agenda de medicamento';
$modulo = 'sanidad';
$accion = 'ver';

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/tratamientos_lib.php';
require_once __DIR__ . '/../../includes/ui.php';

$db = Database::getInstance()->getConnection();
$puedeAplicar = Permisos::puedeCrear('sanidad');
$ahora = time();

// En cuarentena, o con dosis pendientes aunque este en su corral
$bovinos = $db->query("
    SELECT b.id, b.id_siniiga, b.sexo, b.raza, b.en_hospital, b.motivo_hospital, b.fecha_entrada_hospital,
           c.nombre AS corral,
           COALESCE((SELECT pz.peso FROM pesajes pz WHERE pz.bovino_id = b.id ORDER BY pz.fecha DESC, pz.id DESC LIMIT 1), b.peso_entrada) AS peso
    FROM bovinos b
    LEFT JOIN corrales c ON c.id = b.corral_id
    WHERE b.estado NOT IN ('vendido','muerto','devuelto')
      AND (b.en_hospital = 1 OR EXISTS (
            SELECT 1 FROM tratamiento_dosis d JOIN tratamientos t ON t.id = d.tratamiento_id
            WHERE t.bovino_id = b.id AND d.estado = 'pendiente'))
    ORDER BY b.en_hospital DESC, b.fecha_entrada_hospital, b.id_siniiga
")->fetchAll(PDO::FETCH_ASSOC);

$qHist = $db->prepare("
    SELECT * FROM (
        SELECT t.fecha_aplicacion AS fecha, 'tratamiento' AS tipo, m.nombre AS titulo, t.diagnostico AS detalle, t.estado,
               CONCAT(t.num_dosis, ' dosis de ', TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM t.dosis))) AS extra
        FROM tratamientos t JOIN medicamentos m ON m.id = t.medicamento_id WHERE t.bovino_id = ?
        UNION ALL
        SELECT r.fecha, 'revision', CONCAT('Revision: ', r.estado), r.diagnostico_preliminar, NULL,
               CONCAT_WS(' · ', IF(r.temperatura IS NULL, NULL, CONCAT(r.temperatura, ' °C')), IF(r.peso IS NULL, NULL, CONCAT(ROUND(r.peso), ' kg')))
        FROM revisiones r WHERE r.bovino_id = ?
    ) h ORDER BY fecha DESC LIMIT 5
");

$fichas = [];
$cuenta = ['ahora' => 0, 'atrasadas' => 0, 'hoy' => 0, 'tratamientos' => 0];
foreach ($bovinos as $b) {
    $b['tratamientos'] = tratamientosActivos($b['id']);
    $qHist->execute([$b['id'], $b['id']]);
    $b['historial'] = $qHist->fetchAll(PDO::FETCH_ASSOC);
    $b['urgencia'] = 3;   // 0 atrasada, 1 ya toca, 2 hoy, 3 despues / sin dosis
    foreach ($b['tratamientos'] as $t) {
        $cuenta['tratamientos']++;
        $s = $t['siguiente'];
        if (!$s) continue;
        if ($s['puede']) { $cuenta['ahora']++; if ($s['atrasada']) $cuenta['atrasadas']++; }
        elseif (date('Y-m-d', $s['toca']) === date('Y-m-d', $ahora)) $cuenta['hoy']++;
        $u = $s['atrasada'] ? 0 : ($s['puede'] ? 1 : (date('Y-m-d', $s['toca']) === date('Y-m-d', $ahora) ? 2 : 3));
        $b['urgencia'] = min($b['urgencia'], $u);
    }
    $fichas[] = $b;
}
// Primero los que ya les toca
usort($fichas, fn($a, $b) => [$a['urgencia'], -$a['en_hospital'], $a['id_siniiga']] <=> [$b['urgencia'], -$b['en_hospital'], $b['id_siniiga']]);

$filtro = $_GET['ver'] ?? 'todos';
if ($filtro === 'toca') $fichas = array_values(array_filter($fichas, fn($b) => $b['urgencia'] <= 1));
elseif ($filtro === 'hoy') $fichas = array_values(array_filter($fichas, fn($b) => $b['urgencia'] <= 2));
?>

<style>
.ag-barra { display:flex; gap:10px; flex-wrap:wrap; align-items:center; margin-bottom:18px; }
.ag-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(min(100%, 430px), 1fr)); gap:18px; }
.ag-card { background:var(--superficie); border-radius:12px; box-shadow:0 1px 3px rgba(0,0,0,.08); border-left:5px solid var(--linea); overflow:hidden; }
.ag-card.u0 { border-left-color:var(--rojo); } .ag-card.u1 { border-left-color:#d97706; } .ag-card.u2 { border-left-color:var(--azul, #1e88e5); }
.ag-head { padding:14px 16px 10px; display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; }
.ag-arete { font-family:monospace; font-size:1.1rem; font-weight:700; }
.ag-sub { color:var(--tenue); font-size:.85rem; margin-top:2px; }
.ag-motivo { color:var(--t-rojo); font-weight:600; font-size:.88rem; margin-top:4px; }
.ag-links { display:flex; gap:6px; flex-wrap:wrap; align-items:flex-start; }
.ag-trat { border-top:1px solid var(--linea); padding:12px 16px; }
.ag-trat-top { display:flex; justify-content:space-between; gap:8px; flex-wrap:wrap; }
.ag-med { font-weight:700; }
.ag-dots { display:flex; gap:5px; flex-wrap:wrap; margin:9px 0; }
.ag-dot { min-width:26px; height:26px; padding:0 6px; border-radius:13px; display:inline-flex; align-items:center; justify-content:center;
          font-size:.75rem; font-weight:700; background:var(--suave); color:var(--tenue); border:2px solid transparent; }
.ag-dot.hecha { background:var(--f-verde); color:var(--t-verde); }
.ag-dot.sig { border-color:#d97706; color:var(--texto); background:var(--superficie); }
.ag-dot.sig.ya { background:#d97706; color:#fff; }
.ag-dot.cancel { text-decoration:line-through; opacity:.6; }
.ag-next { display:flex; gap:10px; align-items:center; flex-wrap:wrap; background:var(--suave); border-radius:8px; padding:9px 11px; }
.ag-next form { margin:0; }
.ag-msg { font-size:.83rem; flex:1; min-width:160px; }
.ag-msg.espera { color:var(--tenue); } .ag-msg.ya { color:#b45309; font-weight:600; } .ag-msg.tarde { color:var(--t-rojo); font-weight:700; }
.ag-hist { border-top:1px solid var(--linea); padding:10px 16px 14px; }
.ag-hist summary { cursor:pointer; font-weight:600; font-size:.85rem; color:var(--texto-2); }
.ag-hist ul { list-style:none; margin:8px 0 0; padding:0; }
.ag-hist li { font-size:.82rem; padding:5px 0; border-bottom:1px dashed var(--linea); }
.ag-hist li:last-child { border-bottom:0; }
.ag-vacio { padding:12px 16px; color:var(--tenue); font-size:.88rem; border-top:1px solid var(--linea); }
.ag-faltan { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-top:6px; font-size:.85rem; }
.ag-quedarse { display:flex; gap:5px; align-items:center; font-size:.78rem; margin-top:5px; color:var(--texto-2); cursor:pointer; }
.ag-alargar { margin-top:8px; font-size:.85rem; }
.ag-alargar summary { cursor:pointer; color:#1e88e5; font-weight:600; }
.ag-alargar form { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin:8px 0 4px; }
.ag-alargar input { padding:6px; border:1px solid var(--linea); border-radius:6px; }
</style>

<?php if (!empty($_GET['error'])): ?><div class="alert alert-error" style="margin-bottom:16px;"><?= h($_GET['error']) ?></div><?php endif; ?>
<?php if (!empty($_GET['msg'])): ?><div class="alert alert-success" style="margin-bottom:16px;"><?= h($_GET['msg']) ?></div><?php endif; ?>

<div class="stats-grid" style="margin-bottom:20px;">
    <div class="stat-card" style="border-left-color:#d97706;"><div class="stat-label">Ya les toca</div><div class="stat-value"><?= $cuenta['ahora'] ?></div><div class="stat-desc"><?= $cuenta['atrasadas'] ? $cuenta['atrasadas'] . ' atrasada(s)' : 'dosis para aplicar ahora' ?></div></div>
    <div class="stat-card blue"><div class="stat-label">Mas tarde hoy</div><div class="stat-value"><?= $cuenta['hoy'] ?></div><div class="stat-desc">dosis programadas</div></div>
    <div class="stat-card yellow"><div class="stat-label">Tratamientos en curso</div><div class="stat-value"><?= $cuenta['tratamientos'] ?></div><div class="stat-desc">en <?= count($bovinos) ?> bovino(s)</div></div>
</div>

<?php if ($puedeAplicar):
    $aretesActivos = $db->query("SELECT id_siniiga FROM bovinos WHERE estado NOT IN ('vendido','muerto','devuelto') ORDER BY id_siniiga")->fetchAll(PDO::FETCH_COLUMN); ?>
<form method="GET" action="<?= BASE_URL ?>/sanidad/atender" class="barra-medicar">
    <strong>Recetar a un bovino</strong> <span style="color:var(--tenue);">escribe o escanea su arete</span>
    <input type="text" name="arete" list="aretes-activos" required placeholder="Arete" autocomplete="off">
    <datalist id="aretes-activos"><?php foreach ($aretesActivos as $a): ?><option value="<?= h($a) ?>"><?php endforeach; ?></datalist>
    <button type="submit" class="btn btn-primary">Recetar</button>
    <span style="flex-basis:100%;font-size:.8rem;color:var(--tenue);">Antibióticos y otros curativos pasan al bovino a cuarentena. Vacunas, vitaminas y desparasitantes se aplican en su corral.</span>
</form>
<style>
.barra-medicar { display:flex; gap:10px; align-items:center; flex-wrap:wrap; background:var(--superficie); padding:14px 18px; border-radius:10px;
                 box-shadow:0 1px 3px rgba(0,0,0,.08); margin-bottom:20px; border-left:5px solid #43a047; }
.barra-medicar input { flex:1; min-width:180px; padding:10px; border:1px solid var(--linea); border-radius:6px; font-size:1rem; }
</style>
<?php endif; ?>

<div class="ag-barra">
    <a href="<?= BASE_URL ?>/sanidad" class="btn btn-secondary">Volver al modulo</a>
    <?php foreach (['todos' => 'Todos', 'toca' => 'Ya les toca', 'hoy' => 'Hoy'] as $k => $l): ?>
        <a href="<?= BASE_URL ?>/sanidad/agenda?ver=<?= $k ?>" class="btn btn-sm <?= $filtro === $k ? 'btn-primary' : 'btn-secondary' ?>"><?= $l ?></a>
    <?php endforeach; ?>
    <span class="muted" style="font-size:.82rem;">El boton se habilita poco antes de la hora (cada 24 h: 2 h antes) y la pagina se actualiza sola.</span>
</div>

<?php if (!$fichas): ?>
    <div class="table-container"><div style="padding:50px;text-align:center;color:var(--tenue);">
        <h3><?= $filtro === 'todos' ? 'No hay bovinos en cuarentena ni dosis pendientes' : 'Nada por aplicar en este filtro' ?></h3>
        <?php if ($filtro !== 'todos'): ?><p><a href="<?= BASE_URL ?>/sanidad/agenda">Ver todos</a></p><?php endif; ?>
    </div></div>
<?php endif; ?>

<div class="ag-grid">
<?php foreach ($fichas as $b):
    $dias = $b['fecha_entrada_hospital'] ? (int)floor(($ahora - strtotime($b['fecha_entrada_hospital'])) / 86400) : null; ?>
    <div class="ag-card u<?= $b['urgencia'] ?>" id="b<?= $b['id'] ?>">
        <div class="ag-head">
            <div>
                <div class="ag-arete"><?= h($b['id_siniiga']) ?></div>
                <div class="ag-sub"><?= $b['sexo'] === 'M' ? 'Macho' : 'Hembra' ?> · <?= number_format($b['peso'], 0) ?> kg · <?= h($b['corral'] ?? 'Sin corral') ?>
                    <?php if ($b['en_hospital']): ?> · <?= $dias !== null ? ($dias === 0 ? 'entro hoy' : "$dias dia(s) en cuarentena") : 'en cuarentena' ?><?php endif; ?></div>
                <?php if ($b['en_hospital']): ?><div class="ag-motivo"><?= h($b['motivo_hospital'] ?: 'Sin motivo registrado') ?></div>
                <?php else: ?><div class="ag-sub"><span class="chip chip-azul">En su corral</span></div><?php endif; ?>
            </div>
            <div class="ag-links">
                <a href="<?= BASE_URL ?>/sanidad/historial?id=<?= $b['id'] ?>" class="btn btn-secondary btn-sm">Historial</a>
                <?php if ($puedeAplicar): ?><a href="<?= BASE_URL ?>/sanidad/atender?id=<?= $b['id'] ?>" class="btn btn-primary btn-sm">Recetar</a><?php endif; ?>
                <?php if ($puedeAplicar && $b['en_hospital']): ?><a href="<?= BASE_URL ?>/sanidad/alta?id=<?= $b['id'] ?>" class="btn btn-sm" style="background:#28a745;color:#fff;">Pasar al clasificador</a><?php endif; ?>
            </div>
        </div>

        <?php if (!$b['tratamientos']): ?>
            <div class="ag-vacio">Sin tratamiento en curso. <?php if ($puedeAplicar): ?><a href="<?= BASE_URL ?>/sanidad/atender?id=<?= $b['id'] ?>">Recetar medicamento</a><?php endif; ?></div>
        <?php endif; ?>

        <?php foreach ($b['tratamientos'] as $t):
            $s = $t['siguiente'];
            $aplicadas = count(array_filter($t['dosis_lista'], fn($d) => $d['estado'] === 'aplicada'));
            $pend = array_values(array_filter($t['dosis_lista'], fn($d) => $d['estado'] === 'pendiente'));
            $faltan = count($pend);
            // Fecha aproximada de la ultima dosis: la siguiente que toca + (las que faltan - 1) intervalos
            $terminaTs = $s ? $s['toca'] + max(0, $faltan - 1) * (int)$t['intervalo_horas'] * 3600 : null;
            // Es la ultima dosis de todo lo que tiene pendiente el bovino
            $pendBovino = array_sum(array_map(fn($x) => count(array_filter($x['dosis_lista'], fn($d) => $d['estado'] === 'pendiente')), $b['tratamientos']));
            $esUltima = $faltan === 1 && $pendBovino === 1;
            $cada = (int)$t['intervalo_horas'];
            $cadaTxt = $cada % 24 === 0 ? ($cada === 24 ? 'cada 24 h (1 al dia)' : 'cada ' . ($cada / 24) . ' dias') : "cada $cada h"; ?>
            <div class="ag-trat">
                <div class="ag-trat-top">
                    <div><span class="ag-med"><?= h($t['medicamento']) ?></span>
                        <span class="muted"> · <?= rtrim(rtrim(number_format($t['dosis'], 2), '0'), '.') . ' ' . h($t['unidad']) ?> <?= h($t['via_administracion'] ?? '') ?> · <?= $cadaTxt ?></span></div>
                    <strong><?= $aplicadas ?> de <?= (int)$t['num_dosis'] ?> aplicadas</strong>
                </div>
                <div class="ag-faltan">
                    <?php if ($faltan): ?>
                        <span class="chip <?= $faltan === 1 ? 'chip-verde' : 'chip-azul' ?>"><?= $faltan === 1 ? 'Falta 1 dosis' : "Faltan $faltan dosis" ?></span>
                        <span class="muted">termina <?= $terminaTs ? textoCuando($terminaTs) : '—' ?></span>
                    <?php endif; ?>
                </div>
                <div class="muted" style="font-size:.82rem;margin-top:2px;"><?= h(mb_strimwidth($t['diagnostico'], 0, 90, '…')) ?></div>
                <div class="ag-dots" aria-label="Dosis">
                    <?php foreach ($t['dosis_lista'] as $d):
                        $esSig = $s && (int)$s['dosis']['id'] === (int)$d['id'];
                        $cls = $d['estado'] === 'aplicada' ? 'hecha' : ($d['estado'] === 'cancelada' ? 'cancel' : ($esSig ? 'sig' . ($s['puede'] ? ' ya' : '') : ''));
                        $tit = $d['estado'] === 'aplicada' ? 'Aplicada ' . date('d/m H:i', strtotime($d['fecha_aplicada'])) : ($d['estado'] === 'cancelada' ? 'Cancelada' : 'Programada ' . date('d/m H:i', strtotime($d['fecha_programada']))); ?>
                        <span class="ag-dot <?= $cls ?>" title="Dosis <?= $d['numero'] ?>: <?= $tit ?>"><?= $d['estado'] === 'aplicada' ? '✓' : $d['numero'] ?></span>
                    <?php endforeach; ?>
                </div>
                <?php if ($s): $msgCls = $s['atrasada'] ? 'tarde' : ($s['puede'] ? 'ya' : 'espera'); ?>
                <div class="ag-next">
                    <?php if ($puedeAplicar): ?>
                    <form method="POST" action="<?= BASE_URL ?>/sanidad/dosis" class="form-dosis">
                        <?= csrfField() ?>
                        <input type="hidden" name="accion" value="aplicar"><input type="hidden" name="volver" value="agenda">
                        <input type="hidden" name="dosis_id" value="<?= $s['dosis']['id'] ?>"><input type="hidden" name="bovino_id" value="<?= $b['id'] ?>">
                        <button type="submit" class="btn btn-sm <?= $s['puede'] ? 'btn-primary' : 'btn-secondary' ?>" <?= $s['puede'] ? '' : 'disabled' ?>
                                data-desde="<?= $s['desde'] ?>">Aplicar <?= $esUltima || $faltan === 1 ? 'última dosis' : 'dosis ' . $s['dosis']['numero'] ?></button>
                        <?php if ($esUltima && $b['en_hospital']): ?>
                        <label class="ag-quedarse" title="Si no lo marcas, al aplicar la ultima pasa solo al clasificador">
                            <input type="checkbox" name="quedarse" value="1"> Dejarlo más tiempo en cuarentena
                        </label>
                        <?php endif; ?>
                    </form>
                    <?php endif; ?>
                    <span class="ag-msg <?= $msgCls ?>"><?= h($s['mensaje']) ?> · <?= rtrim(rtrim(number_format($s['dosis']['cantidad'], 2), '0'), '.') . ' ' . h($t['unidad']) ?></span>
                    <?php if ($puedeAplicar): ?>
                    <form method="POST" action="<?= BASE_URL ?>/sanidad/dosis" onsubmit="return confirm('¿Cancelar las dosis que faltan? El medicamento apartado regresa al inventario.');">
                        <?= csrfField() ?><input type="hidden" name="accion" value="cancelar"><input type="hidden" name="volver" value="agenda">
                        <input type="hidden" name="tratamiento_id" value="<?= $t['id'] ?>"><input type="hidden" name="bovino_id" value="<?= $b['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-secondary" title="Se recupero antes / cambio de medicamento">Cancelar restantes</button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php if ($puedeAplicar): ?>
                <details class="ag-alargar">
                    <summary>Dejarlo más tiempo con este medicamento</summary>
                    <form method="POST" action="<?= BASE_URL ?>/sanidad/dosis">
                        <?= csrfField() ?><input type="hidden" name="accion" value="alargar"><input type="hidden" name="volver" value="agenda">
                        <input type="hidden" name="tratamiento_id" value="<?= $t['id'] ?>"><input type="hidden" name="bovino_id" value="<?= $b['id'] ?>">
                        <label>Agregar <input type="number" name="extra" min="1" max="30" value="1" required style="width:64px;"> dosis más</label>
                        <span class="muted">(<?= rtrim(rtrim(number_format($t['dosis'], 2), '0'), '.') . ' ' . h($t['unidad']) ?> <?= $cadaTxt ?>)</span>
                        <input type="text" name="motivo" placeholder="Motivo (opcional)" maxlength="120" style="flex:1;min-width:140px;">
                        <button type="submit" class="btn btn-sm btn-primary">Alargar</button>
                    </form>
                    <small class="muted">Se aparta del inventario y se recorre el fin del retiro.</small>
                </details>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>

        <details class="ag-hist">
            <summary>Historial medico reciente (<?= count($b['historial']) ?>)</summary>
            <?php if ($b['historial']): ?>
            <ul>
                <?php foreach ($b['historial'] as $hh): ?>
                <li><strong><?= fechaHora($hh['fecha']) ?></strong> · <?= h($hh['titulo']) ?><?= $hh['extra'] ? ' <span class="muted">(' . h($hh['extra']) . ')</span>' : '' ?>
                    <?php if ($hh['estado'] === 'cancelado'): ?><span class="chip chip-gris">cancelado</span><?php elseif ($hh['estado'] === 'en_curso'): ?><span class="chip chip-azul">en curso</span><?php endif; ?>
                    <?php if ($hh['detalle']): ?><br><span class="muted"><?= h(mb_strimwidth($hh['detalle'], 0, 110, '…')) ?></span><?php endif; ?></li>
                <?php endforeach; ?>
            </ul>
            <a href="<?= BASE_URL ?>/sanidad/historial?id=<?= $b['id'] ?>" style="font-size:.82rem;">Ver historial completo</a>
            <?php else: ?><p class="muted" style="font-size:.85rem;margin:8px 0 0;">Sin registros todavia.</p><?php endif; ?>
        </details>
    </div>
<?php endforeach; ?>
</div>

<script>
(function () {
    // Evita doble clic: el boton se desactiva al enviar
    document.querySelectorAll('.form-dosis').forEach(function (f) {
        f.addEventListener('submit', function () { var b = f.querySelector('button'); b.disabled = true; b.textContent = 'Aplicando...'; });
    });
    // Cuando a algun boton bloqueado ya le toca, se recarga para habilitarlo (el servidor vuelve a validar)
    var pendientes = Array.prototype.map.call(document.querySelectorAll('button[data-desde][disabled]'), function (b) { return +b.dataset.desde; });
    if (pendientes.length) {
        var proxima = Math.min.apply(null, pendientes), desfase = Date.now() / 1000 - <?= $ahora ?>;
        setInterval(function () { if (Date.now() / 1000 - desfase >= proxima) location.reload(); }, 30000);
    }
})();
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
