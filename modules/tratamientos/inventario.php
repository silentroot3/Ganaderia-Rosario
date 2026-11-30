<?php
// ============================================
// TRATAMIENTOS - Inventario de medicamentos del veterinario
// Entradas, catalogo y solicitud de compra al administrador
// ============================================

$titulo = 'Inventario de medicamentos';
$modulo = 'tratamientos';
$accion = 'ver';

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/inventario_lib.php';
require_once __DIR__ . '/../../includes/ui.php';

$db = Database::getInstance()->getConnection();
$error = '';
$puedeCrear = Permisos::puedeCrear('tratamientos');
// El veterinario agrega medicamentos al catalogo, pero las COMPRAS solo las registra el administrador
// (el veterinario las pide en Solicitudes y cuando llegan marca "Ya llegó")
$puedeComprar = Permisos::esAdmin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!$puedeCrear) throw new Exception('Sin permiso para modificar el inventario');
        exigirCSRF();
        $accionPost = $_POST['accion'] ?? '';

        if ($accionPost === 'entrada') {
            if (!$puedeComprar) throw new Exception('Solo el administrador registra compras de medicamento. Pídela en Solicitudes de compra.');
            entradaMedicamento(
                // Se captura lo comprado y cuanto costo EN TOTAL; el precio por unidad se calcula solo
                (int)($_POST['medicamento_id'] ?? 0), $_POST['cantidad'] ?? 0,
                puedeVerPrecios() && (float)($_POST['cantidad'] ?? 0) > 0 ? (float)($_POST['costo_total'] ?? 0) / (float)$_POST['cantidad'] : 0,
                trim($_POST['lote'] ?? ''), null, trim($_POST['proveedor'] ?? ''),
                $_POST['stock_minimo'] ?? null, $_SESSION['user_id']
            );
            header('Location: ' . BASE_URL . '/tratamientos/inventario?msg=' . urlencode('Entrada registrada'));
            exit;
        }

        if ($accionPost === 'minimos') {
            $n = 0;
            $upd = $db->prepare("UPDATE inventario_medicamentos SET stock_minimo = ? WHERE medicamento_id = ?");
            $ins = $db->prepare("INSERT INTO inventario_medicamentos (medicamento_id, stock_actual, stock_minimo, unidad, precio_unitario) VALUES (?, 0, ?, 'ml', 0)");
            $hay = $db->prepare("SELECT COUNT(*) FROM inventario_medicamentos WHERE medicamento_id = ?");
            foreach ((array)($_POST['minimo'] ?? []) as $mid => $min) {
                if ($min === '' || !is_numeric($min) || $min < 0) continue;
                $hay->execute([(int)$mid]);
                if ($hay->fetchColumn()) $upd->execute([round((float)$min, 2), (int)$mid]); else $ins->execute([(int)$mid, round((float)$min, 2)]);
                $n++;
            }
            registrarLog($_SESSION['user_id'], 'stock_minimo_medicamento', "$n medicamentos");
            header('Location: ' . BASE_URL . '/tratamientos/inventario?msg=' . urlencode('Stock minimo guardado'));
            exit;
        }

        if ($accionPost === 'nuevo') {
            $nombre = trim($_POST['nombre'] ?? '');
            $tipo = $_POST['tipo'] ?? 'otro';
            if ($nombre === '') throw new Exception('El nombre es obligatorio');
            if (!in_array($tipo, ['vacuna','antibiotico','vitamina','desparasitante','otro'], true)) $tipo = 'otro';
            $stmt = $db->prepare("SELECT id FROM medicamentos WHERE nombre = ? AND activo = 1");
            $stmt->execute([$nombre]);
            if ($stmt->fetchColumn()) throw new Exception('Ese medicamento ya existe en el catalogo');
            $ml = (float)($_POST['dosis_ml'] ?? 0); $kg = (float)($_POST['dosis_cada_kg'] ?? 0);
            if ($ml <= 0) throw new Exception('Escribe la dosis estimada (cuanto se aplica)');
            $num = fn($x) => rtrim(rtrim(number_format($x, 2, '.', ''), '0'), '.');
            $txt = $num($ml) . ' ml ' . ($kg > 0 ? 'por cada ' . $num($kg) . ' kg' : 'por animal');
            // Si existia y se habia quitado, se vuelve a activar
            $stmt = $db->prepare("SELECT id FROM medicamentos WHERE nombre = ? AND activo = 0");
            $stmt->execute([$nombre]);
            if ($rid = $stmt->fetchColumn()) {
                $db->prepare("UPDATE medicamentos SET activo = 1, tipo = ?, dosis_ml = ?, dosis_cada_kg = ?, dosis_recomendada = ? WHERE id = ?")
                   ->execute([$tipo, $ml, $kg ?: null, $txt, $rid]);
            } else {
                $db->prepare("INSERT INTO medicamentos (nombre, tipo, dosis_recomendada, dosis_ml, dosis_cada_kg, dias_retiro, activo)
                              VALUES (?, ?, ?, ?, ?, ?, 1)")
                   ->execute([$nombre, $tipo, $txt, $ml, $kg ?: null, max(0, (int)($_POST['dias_retiro'] ?? 0))]);
            }
            registrarLog($_SESSION['user_id'], 'medicamento_nuevo', $nombre);
            header('Location: ' . BASE_URL . '/tratamientos/inventario?msg=' . urlencode('Medicamento agregado al catalogo'));
            exit;
        }
        if ($accionPost === 'quitar') {
            $mid = (int)($_POST['medicamento_id'] ?? 0);
            $st = $db->prepare("SELECT COUNT(*) FROM tratamiento_dosis d JOIN tratamientos t ON t.id = d.tratamiento_id WHERE t.medicamento_id = ? AND d.estado = 'pendiente'");
            $st->execute([$mid]);
            if ($st->fetchColumn() > 0) throw new Exception('No se puede quitar: hay bovinos con dosis pendientes de este medicamento');
            // Se desactiva (no se borra) para conservar el historial de tratamientos
            $db->prepare("UPDATE medicamentos SET activo = 0 WHERE id = ?")->execute([$mid]);
            registrarLog($_SESSION['user_id'], 'medicamento_quitado', "Medicamento #$mid");
            header('Location: ' . BASE_URL . '/tratamientos/inventario?msg=' . urlencode('Medicamento quitado del catalogo'));
            exit;
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$inventario = $db->query("
    SELECT m.id, m.nombre, m.tipo, m.dias_retiro, m.dosis_recomendada,
           COALESCE(i.stock_actual, 0) AS stock, COALESCE(i.stock_minimo, 0) AS minimo,
           COALESCE(i.unidad, 'ml') AS unidad, i.fecha_caducidad, i.lote, i.proveedor,
           COALESCE(i.precio_unitario, 0) AS precio
    FROM medicamentos m
    LEFT JOIN inventario_medicamentos i ON i.medicamento_id = m.id
    WHERE m.activo = 1 ORDER BY m.nombre
")->fetchAll();

$bajos = 0;
foreach ($inventario as $i) if ($i['stock'] <= $i['minimo']) $bajos++;
$verPrecios = puedeVerPrecios();
?>

<div class="stats-grid" style="margin-bottom:25px;">
    <div class="stat-card blue"><div class="stat-label">Medicamentos</div><div class="stat-value"><?= count($inventario) ?></div></div>
    <div class="stat-card" style="border-left-color:#dc3545;"><div class="stat-label">Bajo minimo</div><div class="stat-value"><?= $bajos ?></div><div class="stat-desc">Pedir al administrador</div></div>
</div>

<div style="margin-bottom:20px;display:flex;gap:10px;">
    <a href="<?= BASE_URL ?>/tratamientos" class="btn btn-secondary">Volver</a>
    <a href="<?= BASE_URL ?>/solicitudes" class="btn btn-secondary">Mis solicitudes de compra</a>
</div>

<?php if ($error): ?><div class="alert alert-error"><?= h($error) ?></div><?php endif; ?>

<?php if ($puedeCrear): ?>
<div class="table-container" style="margin-bottom:25px;border-left:5px solid #43a047;">
    <div class="table-header"><div><h2>+ Agregar medicamento nuevo</h2><small class="muted">Solo el nombre, el tipo y la dosis estimada.<?= $puedeComprar ? ' Después registra la compra para tener existencias.' : ' Para tener existencias, pide la compra en Solicitudes.' ?></small></div></div>
    <form method="POST" style="padding:20px;">
        <?= csrfField() ?><input type="hidden" name="accion" value="nuevo">
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;align-items:end;">
            <div style="grid-column:span 2;"><label style="<?= ESTILO_LABEL ?>">Nombre del medicamento *</label><input type="text" name="nombre" required placeholder="Ej: Oxitetraciclina 200" style="<?= ESTILO_INPUT ?>"></div>
            <div><label style="<?= ESTILO_LABEL ?>">Tipo *</label>
                <select name="tipo" style="<?= ESTILO_INPUT ?>">
                    <?php foreach (['antibiotico' => 'Antibiótico', 'vacuna' => 'Vacuna', 'vitamina' => 'Vitamina', 'desparasitante' => 'Desparasitante', 'otro' => 'Otro'] as $t => $tl): ?><option value="<?= $t ?>"><?= $tl ?></option><?php endforeach; ?>
                </select></div>
            <div><label style="<?= ESTILO_LABEL ?>">Dosis estimada (ml) *</label><input type="number" name="dosis_ml" step="0.01" min="0.01" required placeholder="Ej: 5" style="<?= ESTILO_INPUT ?>"></div>
            <div><label style="<?= ESTILO_LABEL ?>">Por cada (kg)</label><input type="number" name="dosis_cada_kg" step="0.01" min="0" placeholder="Ej: 100 (vacío = por animal)" style="<?= ESTILO_INPUT ?>"></div>
            <div><label style="<?= ESTILO_LABEL ?>">Días de retiro</label><input type="number" name="dias_retiro" min="0" value="0" style="<?= ESTILO_INPUT ?>"></div>
            <button class="btn btn-primary" type="submit">Agregar medicamento</button>
        </div>
    </form>
</div>
<?php endif; ?>

<?php if ($puedeCrear): ?>
<?php require_once __DIR__ . '/../../includes/pedidos_lib.php'; $enCamino = pedidosEnCamino($db, 'medicamento'); ?>
<?php if ($enCamino): ?>
<div class="table-container" style="margin-bottom:25px;">
    <div class="table-header"><div><h2>Medicamento en camino</h2><small class="muted">Cuando llegue, solo marca "Ya llegó": se suma solo al inventario.</small></div></div>
    <table>
        <thead><tr><th>Medicamento</th><th>Cantidad</th><th>Llega</th><th>Proveedor</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($enCamino as $e): ?>
            <tr><td><strong><?= h($e['item']) ?></strong></td><td><?= number_format($e['cantidad'], 0) ?> <?= h($e['unidad']) ?></td>
                <td><?= $e['fecha_llegada_estimada'] ? fechaCorta($e['fecha_llegada_estimada']) : '—' ?></td><td><?= h($e['proveedor_destino'] ?: '—') ?></td>
                <td><?php if ($puedeCrear || Permisos::esAdmin()): ?>
                    <form method="POST" action="<?= BASE_URL ?>/solicitudes" onsubmit="return confirm('¿Ya llegó <?= h($e['item']) ?>?');">
                        <?= csrfField() ?><input type="hidden" name="id" value="<?= $e['id'] ?>"><input type="hidden" name="accion" value="llego"><input type="hidden" name="volver" value="medicamentos">
                        <button class="btn btn-primary btn-sm">Ya llegó</button>
                    </form><?php endif; ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>

<?php if (!$puedeComprar): ?>
<div class="alert alert-info" style="margin-bottom:25px;display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
    <span>¿Hace falta medicamento? Las compras las registra el administrador: pídeselo con una solicitud.</span>
    <a href="<?= BASE_URL ?>/solicitudes/crear?tipo=medicamento" class="btn btn-primary btn-sm">Solicitar medicamento</a>
</div>
<?php else: ?>
<div class="table-container" style="margin-bottom:25px;">
    <div class="table-header"><h2>Registrar compra de medicamento</h2></div>
    <form method="POST" style="padding:20px;">
        <?= csrfField() ?><input type="hidden" name="accion" value="entrada">
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;align-items:end;">
            <div><label style="<?= ESTILO_LABEL ?>">Medicamento</label>
                <select name="medicamento_id" required style="<?= ESTILO_INPUT ?>">
                    <option value="">-- Seleccionar --</option>
                    <?php foreach ($inventario as $i): ?><option value="<?= $i['id'] ?>"><?= h($i['nombre']) ?></option><?php endforeach; ?>
                </select></div>
            <div><label style="<?= ESTILO_LABEL ?>">Cantidad</label><input type="number" name="cantidad" step="0.01" min="0.01" required style="<?= ESTILO_INPUT ?>"></div>
            <?php if ($verPrecios): ?><div><label style="<?= ESTILO_LABEL ?>">Costo total de la compra</label><input type="number" name="costo_total" step="0.01" min="0" placeholder="$ lo que pagaste" style="<?= ESTILO_INPUT ?>"></div><?php endif; ?>
            <div><label style="<?= ESTILO_LABEL ?>">Stock minimo</label><input type="number" name="stock_minimo" step="0.01" min="0" style="<?= ESTILO_INPUT ?>"></div>
        </div>
        <div style="display:grid;grid-template-columns:1fr 1fr auto;gap:10px;align-items:end;margin-top:10px;">
            <div><label style="<?= ESTILO_LABEL ?>">Lote</label><input type="text" name="lote" style="<?= ESTILO_INPUT ?>"></div>
            <div><label style="<?= ESTILO_LABEL ?>">Proveedor</label><input type="text" name="proveedor" list="dl-prov-medicamento" autocomplete="off" placeholder="Escribe o elige" style="<?= ESTILO_INPUT ?>"></div>
            <button class="btn btn-primary" type="submit">Registrar entrada</button>
        </div>
    </form>
</div>
<?php endif; ?>
<?php endif; ?>

<div class="table-container" style="margin-bottom:25px;">
    <div class="table-header"><h2>Existencias</h2><?php if ($puedeCrear): ?><button type="submit" form="formMinimos" class="btn btn-primary btn-sm">Guardar stock mínimo</button><?php endif; ?></div>
    <form method="POST" id="formMinimos"><?= csrfField() ?><input type="hidden" name="accion" value="minimos"></form>
    <table>
        <thead><tr><th>Medicamento</th><th>Tipo</th><th>Stock</th><th>Minimo</th><th>Dosis estimada</th><th>Retiro</th><th>Lote</th>
            <?php if ($verPrecios): ?><th>Precio/u</th><?php endif; ?><th></th></tr></thead>
        <tbody>
        <?php foreach ($inventario as $i):
            $bajo = $i['stock'] <= $i['minimo']; ?>
            <tr style="<?= $bajo ? 'background:var(--f-rojo);' : '' ?>">
                <td><strong style="<?= $bajo ? 'color:#dc3545;' : '' ?>"><?= h($i['nombre']) ?></strong>
                    <?php if ($bajo): ?><br><span style="background:#dc3545;color:#fff;padding:1px 8px;border-radius:10px;font-size:.72rem;font-weight:700;">STOCK BAJO</span><?php endif; ?></td>
                <td><?= h($i['tipo']) ?></td>
                <td style="<?= $bajo ? 'color:#dc3545;font-weight:700;' : '' ?>"><?= number_format($i['stock'], 1) . ' ' . h($i['unidad']) ?></td>
                <td><?php if ($puedeCrear): ?><input type="number" form="formMinimos" name="minimo[<?= $i['id'] ?>]" value="<?= h(rtrim(rtrim(number_format((float)$i['minimo'], 2, '.', ''), '0'), '.')) ?>" min="0" step="1" style="width:95px;"> <?= h($i['unidad']) ?>
                    <?php else: ?><?= number_format($i['minimo'], 1) ?><?php endif; ?></td>
                <td><?= h($i['dosis_recomendada'] ?: '-') ?></td>
                <td><?= (int)$i['dias_retiro'] ?> d</td>
                <td><?= h($i['lote']) ?></td>
                <?php if ($verPrecios): ?><td><?= dinero($i['precio']) ?></td><?php endif; ?>
                <td style="white-space:nowrap;"><a class="btn <?= $bajo ? 'btn-primary' : 'btn-secondary' ?> btn-sm" href="<?= BASE_URL ?>/solicitudes/crear?tipo=medicamento&id=<?= $i['id'] ?>">Solicitar compra</a>
                    <?php if ($puedeCrear): ?><form method="POST" style="display:inline;" onsubmit="return confirm('¿Quitar <?= h(addslashes($i['nombre'])) ?> del catálogo? El historial de tratamientos se conserva.');">
                        <?= csrfField() ?><input type="hidden" name="accion" value="quitar"><input type="hidden" name="medicamento_id" value="<?= $i['id'] ?>">
                        <button class="btn btn-sm" style="background:#dc3545;color:#fff;" type="submit">Quitar</button></form><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?= datalistProveedores($db, 'medicamento') ?>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
