<?php
// ============================================
// ALIMENTACION - Servir un solo corral (ya no se usa)
// Ahora todo se sirve desde el itinerario: cada corral recibe exactamente lo calculado
// de la mezcla de su dieta, para que no sobre comida.
// ============================================
require_once __DIR__ . '/../../includes/config.php';
header('Location: ' . BASE_URL . '/alimentacion/repartir' . (isset($_GET['corral']) ? '?msg=' . urlencode('Los corrales se sirven desde el itinerario del dia') : ''));
exit;
