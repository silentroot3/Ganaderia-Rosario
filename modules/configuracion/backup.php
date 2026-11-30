<?php
// ============================================
// CONFIGURACION - Respaldo / exportacion de la base de datos (HU-018)
// - Solo el administrador entra.
// - Exportar exige una "contraseña de respaldo" que el administrador configura
//   la primera vez (distinta a la de su login). Se guarda cifrada (bcrypt) en
//   la tabla configuracion, clave 'backup_password_hash'.
// - 5 intentos fallidos en 15 min bloquean la exportacion temporalmente.
// - Genera el .sql en PHP puro (no depende de mysqldump).
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/ui.php';

Permisos::protegerPagina('configuracion', 'ver');
if (!Permisos::esAdmin()) { header('Location: ' . BASE_URL . '/403'); exit; }

$db  = Database::getInstance()->getConnection();
$uid = (int)$_SESSION['user_id'];

const BACKUP_CLAVE      = 'backup_password_hash';
const BACKUP_MIN_LARGO  = 8;
const BACKUP_MAX_FALLOS = 5;
// Tablas que solo se exportan con estructura (sus datos son tokens de sesion: no sirven en otro servidor y son sensibles)
const BACKUP_SOLO_ESTRUCTURA = ['sesiones'];

function backupHash(PDO $db) {
    $s = $db->prepare("SELECT valor FROM configuracion WHERE clave = ?");
    $s->execute([BACKUP_CLAVE]);
    $v = $s->fetchColumn();
    return $v ?: null;
}

function backupFallosRecientes(PDO $db, $uid) {
    $s = $db->prepare("SELECT COUNT(*) FROM logs_actividad WHERE accion = 'respaldo_fallido' AND usuario_id = ?
                       AND fecha > DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
    $s->execute([$uid]);
    return (int)$s->fetchColumn();
}

function validarNuevaClave($nueva, $confirma) {
    if (strlen($nueva) < BACKUP_MIN_LARGO) throw new Exception('La contraseña de respaldo debe tener al menos ' . BACKUP_MIN_LARGO . ' caracteres.');
    if (!preg_match('/[A-Za-z]/', $nueva) || !preg_match('/\d/', $nueva)) throw new Exception('La contraseña de respaldo debe combinar letras y números.');
    if ($nueva !== $confirma) throw new Exception('La confirmación no coincide.');
}

function guardarClave(PDO $db, $nueva) {
    $db->prepare("INSERT INTO configuracion (clave, valor, descripcion, tipo) VALUES (?, ?, 'Contraseña (cifrada) para exportar respaldos', 'texto')
                  ON DUPLICATE KEY UPDATE valor = VALUES(valor)")
       ->execute([BACKUP_CLAVE, password_hash($nueva, PASSWORD_DEFAULT)]);
}

/** Contraseña de login del admin actual (para confirmar identidad al configurar) */
function verificarLoginAdmin(PDO $db, $uid, $pass) {
    $s = $db->prepare("SELECT password FROM usuarios WHERE id = ?");
    $s->execute([$uid]);
    $h = $s->fetchColumn();
    return $h && password_verify($pass, $h);
}

$tablas = []; $vistas = [];
foreach ($db->query("SHOW FULL TABLES")->fetchAll(PDO::FETCH_NUM) as $r) {
    if ($r[1] === 'VIEW') $vistas[] = $r[0]; else $tablas[] = $r[0];
}

$hash  = backupHash($db);
$error = '';
$ok    = $_GET['ok'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $op = $_POST['op'] ?? '';
    try {
        exigirCSRF();

        if ($op === 'configurar') {
            // Primera vez: confirma con su contraseña de login y define la de respaldo
            if ($hash) throw new Exception('La contraseña de respaldo ya está configurada. Usa "Cambiar contraseña".');
            if (!verificarLoginAdmin($db, $uid, $_POST['login_pass'] ?? '')) {
                registrarLog($uid, 'respaldo_fallido', 'Contraseña de login incorrecta al configurar respaldo');
                throw new Exception('Tu contraseña de inicio de sesión es incorrecta.');
            }
            validarNuevaClave($_POST['nueva'] ?? '', $_POST['confirma'] ?? '');
            guardarClave($db, $_POST['nueva']);
            registrarLog($uid, 'respaldo_clave', 'Contraseña de respaldo configurada');
            header('Location: ' . BASE_URL . '/configuracion/backup?ok=' . urlencode('Contraseña de respaldo configurada. Guárdala en un lugar seguro.'));
            exit;
        }

        if ($op === 'cambiar') {
            if (!$hash) throw new Exception('Primero configura la contraseña de respaldo.');
            if (backupFallosRecientes($db, $uid) >= BACKUP_MAX_FALLOS) throw new Exception('Demasiados intentos fallidos. Espera 15 minutos.');
            if (!password_verify($_POST['actual'] ?? '', $hash)) {
                registrarLog($uid, 'respaldo_fallido', 'Contraseña de respaldo incorrecta al cambiarla');
                throw new Exception('La contraseña de respaldo actual es incorrecta.');
            }
            validarNuevaClave($_POST['nueva'] ?? '', $_POST['confirma'] ?? '');
            guardarClave($db, $_POST['nueva']);
            registrarLog($uid, 'respaldo_clave', 'Contraseña de respaldo cambiada');
            header('Location: ' . BASE_URL . '/configuracion/backup?ok=' . urlencode('Contraseña de respaldo actualizada.'));
            exit;
        }

        if ($op === 'exportar') {
            if (!$hash) throw new Exception('Primero configura la contraseña de respaldo.');
            if (backupFallosRecientes($db, $uid) >= BACKUP_MAX_FALLOS) throw new Exception('Demasiados intentos fallidos. La exportación queda bloqueada 15 minutos.');
            if (!password_verify($_POST['clave'] ?? '', $hash)) {
                registrarLog($uid, 'respaldo_fallido', 'Contraseña de respaldo incorrecta al exportar');
                $quedan = BACKUP_MAX_FALLOS - backupFallosRecientes($db, $uid);
                throw new Exception('Contraseña de respaldo incorrecta.' . ($quedan > 0 ? " Te quedan $quedan intentos." : ' Exportación bloqueada 15 minutos.'));
            }

            $contenido = $_POST['contenido'] ?? 'todo';   // todo | datos | estructura
            if (!in_array($contenido, ['todo', 'datos', 'estructura'], true)) $contenido = 'todo';
            $elegidas = ($_POST['alcance'] ?? 'todas') === 'seleccion'
                ? array_values(array_intersect($tablas, (array)($_POST['tablas'] ?? [])))   // solo nombres reales
                : $tablas;
            if (!$elegidas) throw new Exception('Selecciona al menos una tabla.');

            exportarSQL($db, $elegidas, $contenido === 'datos' ? [] : $vistas, $contenido);
            registrarLog($uid, 'respaldo_bd', 'Exportación ' . $contenido . ' (' . count($elegidas) . ' tablas)');
            exit;
        }

        throw new Exception('Acción no válida.');
    } catch (Exception $e) {
        $error = $e->getMessage();
        $hash  = backupHash($db);
    }
}

/** Escribe el .sql directo a la descarga, tabla por tabla, sin cargar todo en memoria */
function exportarSQL(PDO $db, array $tablas, array $vistas, $contenido) {
    @set_time_limit(0);
    $estructura = $contenido !== 'datos';
    $datos      = $contenido !== 'estructura';
    $sufijo     = ['todo' => 'completo', 'datos' => 'datos', 'estructura' => 'estructura'][$contenido];
    $archivo    = 'respaldo_' . DB_NAME . '_' . $sufijo . '_' . date('Ymd_His') . '.sql';

    while (ob_get_level() > 0) ob_end_clean();   // descarta el bufer del config.php (no debe ir HTML al .sql)
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $archivo . '"');
    header('Cache-Control: no-store');

    echo "-- ============================================\n";
    echo "-- Respaldo Ganaderia El Rosario\n";
    echo "-- Fecha: " . date('Y-m-d H:i:s') . "\n";
    echo "-- Base de origen: " . DB_NAME . "\n";
    echo "-- Contenido: $sufijo | Tablas: " . count($tablas) . "\n";
    echo "-- Para importar en otro servidor:\n";
    echo "--   mysql -u USUARIO -p NOMBRE_BASE < $archivo\n";
    echo "-- ============================================\n\n";
    echo "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET UNIQUE_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\nSET time_zone='+00:00';\n\n";

    // Con time_zone UTC los TIMESTAMP salen igual que se guardaron, sin importar la zona del servidor destino
    $tzAnterior = $db->query("SELECT @@session.time_zone")->fetchColumn();
    $db->exec("SET time_zone = '+00:00'");

    foreach ($tablas as $t) {
        if ($estructura) {
            $create = $db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
            echo "-- --------------------------------------------\n-- Tabla `$t`\n-- --------------------------------------------\n";
            echo "DROP TABLE IF EXISTS `$t`;\n$create;\n\n";
        }
        if (!$datos || in_array($t, BACKUP_SOLO_ESTRUCTURA, true)) continue;

        $stmt = $db->query("SELECT * FROM `$t`", PDO::FETCH_NUM);
        $cols = [];
        for ($i = 0; $i < $stmt->columnCount(); $i++) $cols[] = '`' . $stmt->getColumnMeta($i)['name'] . '`';
        $columnas = implode(', ', $cols);
        $verbo = $estructura ? 'INSERT INTO' : 'REPLACE INTO';   // solo datos: sobrescribe filas existentes en el destino
        $lote = [];
        while ($fila = $stmt->fetch(PDO::FETCH_NUM)) {
            $lote[] = '(' . implode(', ', array_map(fn($v) => $v === null ? 'NULL' : $db->quote((string)$v), $fila)) . ')';
            if (count($lote) >= 200) {
                echo "$verbo `$t` ($columnas) VALUES\n" . implode(",\n", $lote) . ";\n";
                $lote = [];
            }
        }
        if ($lote) echo "$verbo `$t` ($columnas) VALUES\n" . implode(",\n", $lote) . ";\n";
        echo "\n";
        flush();
    }

    foreach ($vistas as $v) {
        $create = $db->query("SHOW CREATE VIEW `$v`")->fetch(PDO::FETCH_NUM)[1];
        $create = preg_replace('/DEFINER=`[^`]*`@`[^`]*`\s*/', '', $create);   // el usuario de este servidor no existe en el destino
        echo "-- Vista `$v`\nDROP VIEW IF EXISTS `$v`;\n$create;\n\n";
    }

    echo "SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- Fin del respaldo\n";
    $db->prepare("SET time_zone = ?")->execute([$tzAnterior]);
}

// ---------- Pantalla ----------
$conteos = [];
foreach ($db->query("SELECT TABLE_NAME, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'") as $r) {
    $conteos[$r['TABLE_NAME']] = (int)$r['TABLE_ROWS'];
}
$ultimos = $db->prepare("SELECT l.fecha, l.accion, l.descripcion, l.ip, CONCAT(u.nombre, ' ', COALESCE(u.apellido, '')) AS usuario
                         FROM logs_actividad l LEFT JOIN usuarios u ON u.id = l.usuario_id
                         WHERE l.accion IN ('respaldo_bd', 'respaldo_fallido', 'respaldo_clave')
                         ORDER BY l.fecha DESC LIMIT 10");
$ultimos->execute();
$ultimos = $ultimos->fetchAll();
$bloqueado = $hash && backupFallosRecientes($db, $uid) >= BACKUP_MAX_FALLOS;

$titulo = 'Respaldo de base de datos';
$modulo = 'configuracion';
$accion = 'ver';
require_once __DIR__ . '/../../includes/header.php';
?>
<style>
    .bk-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(320px,1fr)); gap:20px; max-width:1100px; margin:0 auto; }
    .bk-form { padding:22px; }
    .bk-form .fila { margin-bottom:14px; }
    .bk-op { display:flex; gap:8px; align-items:flex-start; margin-bottom:8px; cursor:pointer; }
    .bk-tablas { display:grid; grid-template-columns:repeat(auto-fill,minmax(190px,1fr)); gap:4px 12px; max-height:260px; overflow:auto;
                 padding:10px; background:var(--suave); border-radius:8px; margin-top:8px; font-size:0.85rem; }
    .bk-tablas[hidden] { display:none; }
    .bk-tablas label { display:flex; gap:6px; align-items:center; }
    .bk-tablas small { color:var(--tenue); }
    .bk-nota { font-size:0.82rem; color:var(--tenue); margin-top:6px; }
</style>

<div class="bk-grid">
    <?php if ($error): ?><div class="alert alert-error" style="grid-column:1/-1;"><?= h($error) ?></div><?php endif; ?>
    <?php if ($ok): ?><div class="alert alert-success" style="grid-column:1/-1;"><?= h($ok) ?></div><?php endif; ?>

<?php if (!$hash): ?>
    <!-- Primera vez: configurar contraseña de respaldo -->
    <div class="table-container" style="grid-column:1/-1;max-width:600px;margin:0 auto;width:100%;">
        <div class="table-header"><h2>Configurar contraseña de respaldo</h2><a href="<?= BASE_URL ?>/configuracion" class="btn btn-secondary">Volver</a></div>
        <form method="POST" class="bk-form" autocomplete="off">
            <?= csrfField() ?><input type="hidden" name="op" value="configurar">
            <p style="margin-bottom:16px;color:var(--texto-2);">Antes de exportar, define una <strong>contraseña de respaldo</strong>. Se pedirá
               cada vez que alguien quiera descargar los datos del sistema. Debe ser distinta a tu contraseña de inicio de sesión y solo
               la debe conocer el administrador.</p>
            <div class="fila"><label style="<?= ESTILO_LABEL ?>">Tu contraseña de inicio de sesión (para confirmar que eres tú)</label>
                <input type="password" name="login_pass" required style="<?= ESTILO_INPUT ?>" autocomplete="current-password"></div>
            <div class="fila"><label style="<?= ESTILO_LABEL ?>">Nueva contraseña de respaldo (mín. <?= BACKUP_MIN_LARGO ?>, letras y números)</label>
                <input type="password" name="nueva" required minlength="<?= BACKUP_MIN_LARGO ?>" style="<?= ESTILO_INPUT ?>" autocomplete="new-password"></div>
            <div class="fila"><label style="<?= ESTILO_LABEL ?>">Confirmar contraseña de respaldo</label>
                <input type="password" name="confirma" required minlength="<?= BACKUP_MIN_LARGO ?>" style="<?= ESTILO_INPUT ?>" autocomplete="new-password"></div>
            <div style="text-align:right;"><button class="btn btn-primary" type="submit">Guardar contraseña</button></div>
        </form>
    </div>
<?php else: ?>
    <!-- Exportar -->
    <div class="table-container" style="grid-column:1/-1;">
        <div class="table-header"><h2>Exportar datos (.sql)</h2><a href="<?= BASE_URL ?>/configuracion" class="btn btn-secondary">Volver</a></div>
        <form method="POST" class="bk-form" autocomplete="off">
            <?= csrfField() ?><input type="hidden" name="op" value="exportar">
            <p style="margin-bottom:16px;color:var(--texto-2);">El archivo sirve como copia de seguridad y para <strong>migrar</strong> el sistema a otro
               servidor. Contiene información sensible (ventas, usuarios, costos): guárdalo en un lugar seguro.</p>

            <div class="fila"><label style="<?= ESTILO_LABEL ?>">¿Qué exportar?</label>
                <label class="bk-op"><input type="radio" name="contenido" value="todo" checked>
                    <span><strong>Respaldo completo</strong> — estructura + datos. Para migrar o restaurar en una base vacía.</span></label>
                <label class="bk-op"><input type="radio" name="contenido" value="datos">
                    <span><strong>Solo datos</strong> — para cargar en una base que ya tiene las tablas (sobrescribe registros con el mismo id).</span></label>
                <label class="bk-op"><input type="radio" name="contenido" value="estructura">
                    <span><strong>Solo estructura</strong> — tablas vacías, para instalar el sistema desde cero.</span></label>
            </div>

            <div class="fila"><label style="<?= ESTILO_LABEL ?>">Tablas</label>
                <label class="bk-op"><input type="radio" name="alcance" value="todas" checked data-alcance> <span>Todas (<?= count($tablas) ?> tablas)</span></label>
                <label class="bk-op"><input type="radio" name="alcance" value="seleccion" data-alcance> <span>Elegir tablas</span></label>
                <div class="bk-tablas" id="bkTablas" hidden>
                    <div style="grid-column:1/-1;display:flex;gap:10px;">
                        <button type="button" class="btn btn-secondary btn-sm" data-marcar="1">Marcar todas</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-marcar="0">Quitar todas</button>
                    </div>
                    <?php foreach ($tablas as $t): ?>
                        <label><input type="checkbox" name="tablas[]" value="<?= h($t) ?>" checked> <?= h($t) ?> <small>~<?= number_format($conteos[$t] ?? 0) ?></small></label>
                    <?php endforeach; ?>
                </div>
                <div class="bk-nota">Los datos de <em>sesiones</em> no se exportan (son tokens de acceso); solo su estructura.</div>
            </div>

            <div class="fila" style="max-width:380px;"><label style="<?= ESTILO_LABEL ?>">Contraseña de respaldo</label>
                <input type="password" name="clave" required style="<?= ESTILO_INPUT ?>" autocomplete="off" <?= $bloqueado ? 'disabled' : '' ?>></div>
            <div style="text-align:right;">
                <button class="btn btn-primary" type="submit" <?= $bloqueado ? 'disabled' : '' ?>>Descargar .sql</button>
            </div>
        </form>
    </div>

    <!-- Cambiar contraseña -->
    <div class="table-container">
        <div class="table-header"><h2>Cambiar contraseña de respaldo</h2></div>
        <form method="POST" class="bk-form" autocomplete="off">
            <?= csrfField() ?><input type="hidden" name="op" value="cambiar">
            <div class="fila"><label style="<?= ESTILO_LABEL ?>">Contraseña de respaldo actual</label>
                <input type="password" name="actual" required style="<?= ESTILO_INPUT ?>" autocomplete="off"></div>
            <div class="fila"><label style="<?= ESTILO_LABEL ?>">Nueva (mín. <?= BACKUP_MIN_LARGO ?>, letras y números)</label>
                <input type="password" name="nueva" required minlength="<?= BACKUP_MIN_LARGO ?>" style="<?= ESTILO_INPUT ?>" autocomplete="new-password"></div>
            <div class="fila"><label style="<?= ESTILO_LABEL ?>">Confirmar nueva</label>
                <input type="password" name="confirma" required minlength="<?= BACKUP_MIN_LARGO ?>" style="<?= ESTILO_INPUT ?>" autocomplete="new-password"></div>
            <div style="text-align:right;"><button class="btn btn-primary" type="submit">Cambiar</button></div>
        </form>
    </div>
<?php endif; ?>

    <!-- Bitacora -->
    <div class="table-container" <?= $hash ? '' : 'style="grid-column:1/-1;"' ?>>
        <div class="table-header"><h2>Últimos movimientos</h2></div>
        <div style="overflow-x:auto;">
        <table>
            <thead><tr><th>Fecha</th><th>Usuario</th><th>Acción</th><th>IP</th></tr></thead>
            <tbody>
            <?php if (!$ultimos): ?><tr><td colspan="4" style="text-align:center;color:var(--tenue);">Sin movimientos</td></tr><?php endif; ?>
            <?php foreach ($ultimos as $l): ?>
                <tr>
                    <td><?= fechaHora($l['fecha']) ?></td>
                    <td><?= h($l['usuario']) ?></td>
                    <td><?= $l['accion'] === 'respaldo_fallido' ? pill('Intento fallido', 'var(--f-rojo)', 'var(--t-rojo)')
                          : ($l['accion'] === 'respaldo_bd' ? pill('Exportó', 'var(--f-verde)', 'var(--t-verde)') : pill('Contraseña', 'var(--f-azul)', 'var(--t-azul)')) ?>
                        <div style="font-size:0.75rem;color:var(--tenue);"><?= h($l['descripcion']) ?></div></td>
                    <td><?= h($l['ip']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>
</div>

<script>
(function () {
    var caja = document.getElementById('bkTablas');
    if (!caja) return;
    document.querySelectorAll('[data-alcance]').forEach(function (r) {
        r.addEventListener('change', function () { caja.hidden = this.value !== 'seleccion'; });
    });
    caja.querySelectorAll('[data-marcar]').forEach(function (b) {
        b.addEventListener('click', function () {
            var v = this.dataset.marcar === '1';
            caja.querySelectorAll('input[type=checkbox]').forEach(function (c) { c.checked = v; });
        });
    });
})();
</script>
<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
