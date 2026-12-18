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

function gedeconDashboardUrlPorRol(): string
{
    $rol = (string)($_SESSION['rol'] ?? '');
    switch ($rol) {
        case 'Administrador':
            return '../admin/dashboard.php';
        case 'Directivo':
            return '../directivo/dashboard.php';
        case 'Preceptor':
            return '../preceptor/dashboard.php';
        case 'Profesor':
            return '../profesor/dashboard.php';
        case 'Alumno':
            return '../alumno/dashboard.php';
        case 'Tutor':
            return '../tutor/dashboard.php';
        default:
            return '../index.php';
    }
}

function gedeconMostrarError(string $titulo, string $mensaje, int $codigoHttp = 403, ?string $volverUrl = null, string $volverTexto = 'Volver al inicio'): void
{
    if (!headers_sent()) {
        http_response_code($codigoHttp);
        header('Content-Type: text/html; charset=UTF-8');
    }
    $destino = $volverUrl ?? gedeconDashboardUrlPorRol();
    $tEsc = htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8');
    $mEsc = htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8');
    $dEsc = htmlspecialchars($destino, ENT_QUOTES, 'UTF-8');
    $bEsc = htmlspecialchars($volverTexto, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<title>' . $tEsc . ' - GEdeCon</title>'
        . '<script>(function(){try{var t=localStorage.getItem("gedecon_theme");if(!t&&window.matchMedia&&window.matchMedia("(prefers-color-scheme: dark)").matches){t="dark";}if(t==="dark"){document.documentElement.setAttribute("data-theme","dark");}}catch(e){}})();</script>'
        . '<link rel="stylesheet" href="../css/style.css?v=20261218a">'
        . '</head><body><div class="login-container"><div class="login-card" style="max-width:480px;text-align:center;">'
        . '<div style="font-size:2.2rem;font-weight:800;color:var(--danger);margin-bottom:6px;">' . (int)$codigoHttp . '</div>'
        . '<h1 style="font-size:1.35rem;margin-bottom:10px;color:var(--text);">' . $tEsc . '</h1>'
        . '<p style="margin-bottom:22px;color:var(--muted);line-height:1.5;">' . $mEsc . '</p>'
        . '<div style="display:flex;justify-content:center;gap:10px;flex-wrap:wrap;">'
        . '<a href="' . $dEsc . '" class="btn">' . $bEsc . '</a>'
        . '</div></div></div></body></html>';
    exit;
}

function verificarSesion(): void
{
    if (!isset($_SESSION['usuario_id'])) {
        header('Location: ../index.php');
        exit;
    }

    // Protección CSRF automática para toda petición POST autenticada
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !verificarCsrf()) {
        gedeconMostrarError(
            'Sesión de formulario expirada',
            'Solicitud rechazada: el token de seguridad CSRF es inválido o expiró. Volvé atrás, recargá la página e intentá nuevamente.',
            403
        );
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
        gedeconMostrarError(
            'Acceso denegado',
            'No tenés permisos para ingresar a esta sección con tu perfil actual.',
            403
        );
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
