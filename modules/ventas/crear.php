<?php
// ============================================
// VENTAS - "Nueva venta" ahora es: Corrales en venta -> carrito -> autorizacion del admin
// (se deja esta ruta para los enlaces viejos)
// ============================================
require_once __DIR__ . '/../../includes/config.php';
Permisos::protegerPagina('ventas', 'ver');
header('Location: ' . BASE_URL . '/ventas/catalogo');
exit;
