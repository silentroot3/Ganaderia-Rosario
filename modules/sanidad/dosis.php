<?php
// ============================================
// MODULO VETERINARIO - Aplicar dosis programada / cancelar las que faltan
// El medicamento ya se desconto al recetar (estaba reservado); aqui solo se marca
// la aplicacion, o se devuelve al stock lo no aplicado.
// La dosis solo se aplica si ya le toca (ver aplicarDosis en includes/tratamientos_lib.php).
// ============================================

require_once __DIR__ . '/../../includes/config.php';
require_once __DIR__ . '/../../includes/tratamientos_lib.php';
require_once __DIR__ . '/../../includes/asignacion_corrales.php';
require_once __DIR__ . '/../../includes/ui.php';

Permisos::protegerPagina('sanidad', 'crear');

// A donde regresar (solo pantallas conocidas)
$destinos = ['agenda' => '/sanidad/agenda', 'sanidad' => '/sanidad', 'historial' => '/sanidad/historial'];
$volverA = $_POST['volver'] ?? 'agenda';
$url = BASE_URL . ($destinos[$volverA] ?? '/sanidad/agenda');
$extra = $volverA === 'historial' ? 'id=' . (int)($_POST['bovino_id'] ?? 0) . '&' : '';
$ancla = '#b' . (int)($_POST['bovino_id'] ?? 0);

try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new Exception('Solicitud no valida');
    exigirCSRF();

    if (($_POST['accion'] ?? '') === 'aplicar') {
        $d = aplicarDosis((int)($_POST['dosis_id'] ?? 0), $_SESSION['user_id'], trim($_POST['observacion'] ?? ''));
        $msg = "Dosis {$d['numero']} aplicada. "
             . ($d['siguiente'] ? 'La siguiente le toca ' . textoCuando($d['siguiente']) . " (quedan {$d['restantes']})." : 'Tratamiento terminado.');
        registrarLog($_SESSION['user_id'], 'dosis_aplicada', "Tratamiento #{$d['tratamiento_id']} dosis {$d['numero']}");
        // Termino su medicamento: si esta en cuarentena y ya no le queda nada, pasa al clasificador (RECEP)
        // salvo que el veterinario decida dejarlo mas tiempo en observacion
        if (!$d['siguiente'] && !empty($_POST['quedarse'])) {
            $msg .= ' Se queda en cuarentena en observacion: cuando este listo usa "Pasar al clasificador".';
        } elseif (!$d['siguiente']) {
            $db = Database::getInstance()->getConnection();
            $st = $db->prepare("SELECT b.id FROM tratamientos t JOIN bovinos b ON b.id = t.bovino_id WHERE t.id = ? AND b.en_hospital = 1
                                  AND NOT EXISTS (SELECT 1 FROM tratamiento_dosis d JOIN tratamientos t2 ON t2.id = d.tratamiento_id
                                                  WHERE t2.bovino_id = b.id AND d.estado = 'pendiente')");
            $st->execute([$d['tratamiento_id']]);
            if ($bid = $st->fetchColumn()) {
                $recep = pasarAlClasificador($db, $bid, $_SESSION['user_id'], 'termino su medicamento');
                $msg .= " Termino su medicamento y paso a $recep con el clasificador para pesarlo y regresarlo a su corral.";
            }
        }
    } elseif (($_POST['accion'] ?? '') === 'alargar') {
        $r = alargarTratamiento((int)($_POST['tratamiento_id'] ?? 0), (int)($_POST['extra'] ?? 0), $_SESSION['user_id'], trim($_POST['motivo'] ?? ''));
        $msg = "Tratamiento alargado: {$r['agregadas']} dosis mas (ahora son {$r['total']}). La ultima le toca " . textoCuando($r['termina']) . '.';
        registrarLog($_SESSION['user_id'], 'tratamiento_alargado', 'Tratamiento #' . (int)$_POST['tratamiento_id'] . " +{$r['agregadas']} dosis");
    } elseif (($_POST['accion'] ?? '') === 'cancelar') {
        [$n, $cant] = cancelarDosisPendientes((int)($_POST['tratamiento_id'] ?? 0), $_SESSION['user_id'], trim($_POST['motivo'] ?? ''));
        $msg = "$n dosis canceladas; " . number_format($cant, 2) . " regresaron al inventario";
    } else {
        throw new Exception('Accion no valida');
    }
    header('Location: ' . $url . '?' . $extra . 'msg=' . urlencode($msg) . $ancla);
} catch (Exception $e) {
    header('Location: ' . $url . '?' . $extra . 'error=' . urlencode($e->getMessage()) . $ancla);
}
exit;
