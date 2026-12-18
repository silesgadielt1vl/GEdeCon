<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/validacion_helper.php");

protegerRol(["Administrador"]);

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["guardar"])) {
    $username = trim($_POST["username"] ?? "");
    $password = $_POST["password"] ?? "";
    $nombre = trim($_POST["nombre"] ?? "");
    $apellido = trim($_POST["apellido"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $dni = trim($_POST["dni"] ?? "");
    $rol_id = (int)($_POST["rol_id"] ?? 0);

    if ($username === "" || $password === "" || $nombre === "" || $apellido === "" || $email === "" || $dni === "" || $rol_id <= 0) {
        $error = "Complete todos los campos obligatorios.";
    } elseif (!esUsernameValido($username)) {
        $error = "El nombre de usuario debe tener entre 3 y 50 caracteres (solo letras, números, punto, guion o guion bajo, sin espacios).";
    } elseif (!esPasswordNuevaValida($password)) {
        $error = "La contraseña debe tener al menos " . GEDEC_PASSWORD_MIN . " caracteres.";
    } elseif (!esNombrePersonaValido($nombre) || !esNombrePersonaValido($apellido)) {
        $error = "El nombre y el apellido solo pueden contener letras y espacios (no se permiten números).";
    } elseif (!esDniValido($dni)) {
        $error = "El DNI debe contener exactamente " . GEDEC_DNI_DIGITOS . " números (sin puntos ni letras).";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "El correo electrónico no es válido.";
    } else {
        // Validar que el rol corresponda a personal institucional (Alumnos y Tutores tienen sus formularios específicos)
        $stmtRol = mysqli_prepare(
            $conn,
            "SELECT id, nombre FROM roles WHERE id = ? AND nombre IN ('Administrador', 'Directivo', 'Preceptor', 'Profesor') LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtRol, "i", $rol_id);
        mysqli_stmt_execute($stmtRol);
        $resRol = mysqli_stmt_get_result($stmtRol);
        $rolRow = $resRol ? mysqli_fetch_assoc($resRol) : null;
        mysqli_stmt_close($stmtRol);

        if (!$rolRow) {
            $error = "El rol seleccionado no corresponde a este formulario. Para Alumnos usá 'Alta de Alumno' y para Padres / Tutores usá 'Crear Tutor'.";
        } else {
        $stmtDup = mysqli_prepare(
            $conn,
            "SELECT username, email, dni FROM usuarios WHERE username = ? OR email = ? OR dni = ? LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtDup, "sss", $username, $email, $dni);
        mysqli_stmt_execute($stmtDup);
        $resDup = mysqli_stmt_get_result($stmtDup);

        if ($resDup && mysqli_num_rows($resDup) > 0) {
            $dup = mysqli_fetch_assoc($resDup);
            if (strcasecmp((string)$dup['username'], $username) === 0) {
                $error = "El nombre de usuario ya está registrado.";
            } elseif (strcasecmp((string)$dup['email'], $email) === 0) {
                $error = "El correo electrónico ya está registrado.";
            } else {
                $error = "El DNI ya está registrado.";
            }
            mysqli_stmt_close($stmtDup);
        } else {
            mysqli_stmt_close($stmtDup);

            $password_hash = password_hash($password, PASSWORD_DEFAULT);
            $stmtIns = mysqli_prepare(
                $conn,
                "INSERT INTO usuarios (username, password_hash, email, nombre, apellido, dni, rol_id, activo)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 1)"
            );
            mysqli_stmt_bind_param($stmtIns, "ssssssi", $username, $password_hash, $email, $nombre, $apellido, $dni, $rol_id);

            if (mysqli_stmt_execute($stmtIns)) {
                $nuevo_id = mysqli_insert_id($conn);
                mysqli_stmt_close($stmtIns);
                registrarAuditoria($conn, 'CREAR_USUARIO', 'usuarios', $nuevo_id, "Administrador creó usuario $username ({$rolRow['nombre']})");
                header("Location: usuarios.php?ok=1");
                exit;
            } else {
                error_log("Error al crear usuario ($username): " . mysqli_stmt_error($stmtIns));
                $error = "No se pudo crear el usuario. Verificá los datos e intentá nuevamente.";
                mysqli_stmt_close($stmtIns);
            }
        }
        }
    }
}

$roles = mysqli_query(
    $conn,
    "SELECT id, nombre FROM roles WHERE nombre IN ('Administrador', 'Directivo', 'Preceptor', 'Profesor') ORDER BY id ASC"
);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Crear Usuario - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <link rel="stylesheet" href="../css/crear_usuario.css?v=20261218a">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_admin.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Crear Usuario</h1>
            <p>Registrá cuentas de personal institucional (Administrador, Directivo, Preceptor o Profesor). Para Alumnos usá <strong>Alta de Alumno</strong> y para Padres / Tutores usá <strong>Crear Tutor</strong>.</p>
        </div>

        <div class="form-box">
            <?php if ($error !== ""): ?>
                <div class="alert-error">
                    <?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <form method="POST">
    <?php echo csrfField(); ?>
                <div class="form-grid">
                    <div class="form-group">
                        <label for="admin_username">Usuario</label>
                        <input type="text" id="admin_username" name="username" minlength="3" maxlength="50" pattern="[A-Za-z0-9._-]{3,50}" data-username="1" title="3 a 50 caracteres sin espacios" placeholder="Ej: jperez" required value="<?php echo htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="admin_password">Contraseña</label>
                        <input type="password" id="admin_password" name="password" minlength="6" maxlength="100" title="Mínimo 6 caracteres" placeholder="Mínimo 6 caracteres" required>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label for="admin_nombre">Nombre</label>
                        <input type="text" id="admin_nombre" name="nombre" placeholder="Nombre" pattern="[^0-9]+" data-no-digits="1" title="No se permiten números en el nombre" required value="<?php echo htmlspecialchars($_POST['nombre'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="admin_apellido">Apellido</label>
                        <input type="text" id="admin_apellido" name="apellido" placeholder="Apellido" pattern="[^0-9]+" data-no-digits="1" title="No se permiten números en el apellido" required value="<?php echo htmlspecialchars($_POST['apellido'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label for="admin_email">Email</label>
                        <input type="email" id="admin_email" name="email" placeholder="correo@ejemplo.com" required value="<?php echo htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label for="admin_dni">DNI</label>
                        <input type="text" id="admin_dni" name="dni" placeholder="8 dígitos sin puntos" inputmode="numeric" pattern="[0-9]{8}" minlength="8" maxlength="8" data-only-digits="1" title="Ingresá exactamente 8 números sin puntos" required value="<?php echo htmlspecialchars($_POST['dni'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label for="admin_rol_id">Rol</label>
                    <select id="admin_rol_id" name="rol_id" required>
                        <option value="">Seleccionar Rol</option>
                        <?php while ($r = mysqli_fetch_assoc($roles)): ?>
                            <option value="<?php echo (int)$r['id']; ?>" <?php echo ((int)($_POST['rol_id'] ?? 0) === (int)$r['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($r['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                </div>

                <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:8px;">
                    <button class="btn" type="submit" name="guardar">Guardar Usuario</button>
                    <a href="usuarios.php" class="btn-secondary">Cancelar</a>
                </div>
            </form>
        </div>
    </div>
</div>
</body>
</html>
