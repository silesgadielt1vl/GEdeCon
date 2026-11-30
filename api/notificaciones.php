<?php
/**
 * Endpoint JSON de notificaciones en tiempo real (mensajes no leídos).
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isset($_SESSION['usuario_id']) && !isset($_SESSION['id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'No autenticado', 'mensajes_no_leidos' => 0]);
    exit;
}

require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/../includes/notificaciones_helper.php';

$usuarioId = (int)($_SESSION['usuario_id'] ?? $_SESSION['id']);
$noLeidos = contarMensajesNoLeidos($conn, $usuarioId);

echo json_encode([
    'mensajes_no_leidos' => $noLeidos,
    'timestamp' => time(),
]);
