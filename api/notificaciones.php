<?php

/**
 * Endpoint JSON de notificaciones en tiempo real (mensajes no leídos + campanita interna).
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isset($_SESSION['usuario_id']) && !isset($_SESSION['id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'No autenticado', 'mensajes_no_leidos' => 0, 'notificaciones_no_leidas' => 0, 'notificaciones' => []]);
    exit;
}

require_once __DIR__ . '/../conexion.php';
require_once __DIR__ . '/../includes/notificaciones_helper.php';
require_once __DIR__ . '/../includes/permisos_helper.php';

$usuarioId = (int) ($_SESSION['usuario_id'] ?? $_SESSION['id']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['accion'] ?? '') === 'marcar_leidas') {
    $sessionCsrf = (string)($_SESSION['csrf_token'] ?? '');
    $postCsrf = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if ($sessionCsrf !== '' && ($postCsrf === '' || !hash_equals($sessionCsrf, $postCsrf))) {
        http_response_code(403);
        echo json_encode(['error' => 'Token de seguridad inválido']);
        exit;
    }
    marcarNotificacionesLeidas($conn, $usuarioId);
    echo json_encode([
        'ok' => true,
        'notificaciones_no_leidas' => 0,
        'timestamp' => time(),
    ]);
    exit;
}

$rolActual = isset($_SESSION['rol']) ? (string) $_SESSION['rol'] : null;
$tienePermisoMensajeria = usuarioTienePermiso($conn, 'mensajeria');
$noLeidos = (($rolActual !== null && !rolTieneMensajeria($rolActual)) || !$tienePermisoMensajeria)
    ? 0
    : contarMensajesNoLeidos($conn, $usuarioId);
$notifNoLeidas = contarNotificacionesNoLeidas($conn, $usuarioId);
$notificaciones = obtenerNotificacionesRecientes($conn, $usuarioId, 8);

echo json_encode([
    'mensajes_no_leidos' => $noLeidos,
    'notificaciones_no_leidas' => $notifNoLeidas,
    'notificaciones' => $notificaciones,
    'timestamp' => time(),
]);
