<?php
/**
 * Autenticación, control de acceso por rol (RBAC), headers de seguridad y protección CSRF.
 */

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443);

    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function verificarSesion(): void
{
    if (!isset($_SESSION['usuario_id'])) {
        header('Location: ../index.php');
        exit;
    }

    // Protección CSRF automática para toda petición POST autenticada
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !verificarCsrf()) {
        http_response_code(403);
        echo 'Solicitud rechazada: token de seguridad CSRF inválido o expirado. Volvé atrás y recargá la página.';
        exit;
    }
}

function protegerRol(array $rolesPermitidos): void
{
    verificarSesion();

    if (!isset($_SESSION['rol'])) {
        cerrarSesion();
    }

    $rolUsuario = $_SESSION['rol'];

    if (!in_array($rolUsuario, $rolesPermitidos, true)) {
        http_response_code(403);
        echo 'Acceso denegado.';
        exit;
    }
}

function tieneRol(array $roles): bool
{
    if (!isset($_SESSION['rol'])) {
        return false;
    }

    return in_array($_SESSION['rol'], $roles, true);
}

function cerrarSesion(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    session_destroy();

    header('Location: ../index.php');
    exit;
}

function usuarioActual(): int
{
    verificarSesion();
    return (int)$_SESSION['usuario_id'];
}

function rolActual(): string
{
    verificarSesion();
    return (string)$_SESSION['rol'];
}

function nombreUsuario(): string
{
    verificarSesion();
    return trim(($_SESSION['nombre'] ?? '') . ' ' . ($_SESSION['apellido'] ?? ''));
}

function csrfToken(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verificarCsrf(?string $token = null): bool
{
    $recibido = $token ?? ($_POST['csrf_token'] ?? '');
    if (!is_string($recibido) || $recibido === '' || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $recibido);
}
