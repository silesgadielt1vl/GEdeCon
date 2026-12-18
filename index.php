<?php
require_once("auth.php");
require_once("conexion.php");
require_once("includes/auditoria_helper.php");

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["login"])) {
    $ahora = time();
    $bloqueoHasta = (int)($_SESSION['login_lock_until'] ?? 0);

    if (!verificarCsrf()) {
        $error = "Sesión de formulario expirada. Volvé a intentarlo.";
    } elseif ($bloqueoHasta > $ahora) {
        $restantes = $bloqueoHasta - $ahora;
        $error = "Demasiados intentos fallidos. Esperá {$restantes} segundos antes de volver a intentar.";
    } else {
        $username = trim($_POST["username"] ?? "");
        $password = $_POST["password"] ?? "";

        if ($username === "" || $password === "") {
            $error = "Complete todos los campos.";
        } else {
            $sql = "SELECT
                        u.id,
                        u.username,
                        u.password_hash,
                        u.nombre,
                        u.apellido,
                        u.email,
                        u.rol_id,
                        u.activo,
                        u.estado_cuenta,
                        r.nombre AS rol
                    FROM usuarios u
                    INNER JOIN roles r ON u.rol_id = r.id
                    WHERE u.username = ?
                    LIMIT 1";

            $stmt = mysqli_prepare($conn, $sql);

            if ($stmt) {
                mysqli_stmt_bind_param($stmt, "s", $username);
                mysqli_stmt_execute($stmt);
                $resultado = mysqli_stmt_get_result($stmt);

                if ($resultado && mysqli_num_rows($resultado) === 1) {
                    $usuario = mysqli_fetch_assoc($resultado);

                    if (password_verify($password, $usuario["password_hash"])) {
                        $estadoCuenta = $usuario["estado_cuenta"] ?? ((int)$usuario["activo"] ? 'activo' : 'baja');

                        if ($estadoCuenta === 'bloqueado') {
                            $error = "Cuenta bloqueada. No puede realizar ninguna acción. Comuníquese con Preceptoría o Dirección.";
                            registrarAuditoria($conn, 'LOGIN_BLOQUEADO', 'usuarios', (int)$usuario['id'], 'Intento de ingreso con cuenta bloqueada', null, null, (int)$usuario['id']);
                        } elseif (!(int)$usuario["activo"] || $estadoCuenta === 'baja') {
                            $error = "Esta cuenta se encuentra desactivada o dada de baja.";
                        } else {
                            unset($_SESSION['login_fail_count'], $_SESSION['login_lock_until']);
                            session_regenerate_id(true);

                            $_SESSION["usuario_id"] = (int)$usuario["id"];
                            $_SESSION["id"] = (int)$usuario["id"];
                            $_SESSION["username"] = $usuario["username"];
                            $_SESSION["nombre"] = $usuario["nombre"];
                            $_SESSION["apellido"] = $usuario["apellido"];
                            $_SESSION["email"] = $usuario["email"];
                            $_SESSION["rol_id"] = (int)$usuario["rol_id"];
                            $_SESSION["rol"] = $usuario["rol"];

                            registrarAuditoria(
                                $conn,
                                'LOGIN',
                                'usuarios',
                                (int)$usuario['id'],
                                'Inicio de sesión exitoso (' . $usuario['rol'] . ')',
                                null,
                                null,
                                (int)$usuario['id']
                            );

                            mysqli_stmt_close($stmt);

                            switch ($usuario["rol"]) {
                                case "Administrador":
                                    header("Location: admin/dashboard.php");
                                    exit;
                                case "Directivo":
                                    header("Location: directivo/dashboard.php");
                                    exit;
                                case "Preceptor":
                                    header("Location: preceptor/dashboard.php");
                                    exit;
                                case "Profesor":
                                    header("Location: profesor/dashboard.php");
                                    exit;
                                case "Alumno":
                                    header("Location: alumno/dashboard.php");
                                    exit;
                                case "Tutor":
                                    header("Location: tutor/dashboard.php");
                                    exit;
                                default:
                                    session_unset();
                                    session_destroy();
                                    $error = "El rol de este usuario no tiene un panel configurado.";
                                    break;
                            }
                        }
                    } else {
                        $fails = ((int)($_SESSION['login_fail_count'] ?? 0)) + 1;
                        $_SESSION['login_fail_count'] = $fails;
                        if ($fails >= 5) {
                            $_SESSION['login_lock_until'] = $ahora + 60;
                            $_SESSION['login_fail_count'] = 0;
                        }
                        $error = "Credenciales incorrectas.";
                    }
                } else {
                    $fails = ((int)($_SESSION['login_fail_count'] ?? 0)) + 1;
                    $_SESSION['login_fail_count'] = $fails;
                    if ($fails >= 5) {
                        $_SESSION['login_lock_until'] = $ahora + 60;
                        $_SESSION['login_fail_count'] = 0;
                    }
                    $error = "Credenciales incorrectas.";
                }

                if ($stmt) {
                    @mysqli_stmt_close($stmt);
                }
            } else {
                $error = "Error interno al procesar el inicio de sesión.";
            }
        }
    }
}

$pwaBase = "";
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("includes/pwa-meta.php"); ?>
    <title>GEdeCon - Gestor de Asistencias</title>
    <link rel="stylesheet" href="css/style.css?v=20261218a">
</head>
<body>
<div class="login-container">
    <div class="login-card">
        <div class="login-card-head">
            <div>
                <h1>GEdeCon</h1>
                <p>Gestor de Asistencias Escolares — Iniciar Sesión</p>
            </div>
            <button type="button" class="theme-toggle-btn" aria-label="Cambiar modo claro u oscuro" title="Cambiar modo claro u oscuro">
                <svg class="icon-moon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path>
                </svg>
                <svg class="icon-sun" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="5"></circle>
                    <line x1="12" y1="1" x2="12" y2="3"></line>
                    <line x1="12" y1="21" x2="12" y2="23"></line>
                    <line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line>
                    <line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line>
                    <line x1="1" y1="12" x2="3" y2="12"></line>
                    <line x1="21" y1="12" x2="23" y2="12"></line>
                    <line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line>
                    <line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line>
                </svg>
            </button>
        </div>

        <?php if ($error !== ""): ?>
            <div class="alert-error">
                <?= htmlspecialchars($error, ENT_QUOTES, "UTF-8") ?>
            </div>
        <?php endif; ?>

        <form method="POST">
            <?= csrfField() ?>
            <label for="loginUsername" class="sr-only">Usuario</label>
            <input
                type="text"
                id="loginUsername"
                name="username"
                placeholder="Usuario"
                autocomplete="username"
                required
                value="<?= htmlspecialchars($_POST["username"] ?? "", ENT_QUOTES, "UTF-8") ?>"
            >
            <label for="loginPassword" class="sr-only">Contraseña</label>
            <div class="password-field-wrap">
                <input
                    type="password"
                    name="password"
                    id="loginPassword"
                    placeholder="Contraseña"
                    autocomplete="current-password"
                    required
                >
                <button
                    type="button"
                    class="password-toggle-btn"
                    aria-label="Mostrar contraseña"
                    title="Mostrar contraseña"
                    aria-pressed="false"
                >
                    <svg class="icon-eye" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                        <circle cx="12" cy="12" r="3"></circle>
                    </svg>
                    <svg class="icon-eye-off" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                        <line x1="1" y1="1" x2="23" y2="23"></line>
                    </svg>
                </button>
            </div>
            <button type="submit" name="login">Ingresar</button>
        </form>

        <button
            type="button"
            id="pwa-install-button"
            class="btn-secondary"
            style="display:none; width:100%; margin-top: 12px;"
        >
            Instalar aplicación (PWA)
        </button>
    </div>
</div>
</body>
</html>
