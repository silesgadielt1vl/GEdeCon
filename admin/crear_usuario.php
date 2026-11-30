<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");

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
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "El correo electrónico no es válido.";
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
            if ($dup['username'] === $username) {
                $error = "El nombre de usuario ya está registrado.";
            } elseif ($dup['email'] === $email) {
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
                registrarAuditoria($conn, 'CREAR_USUARIO', 'usuarios', $nuevo_id, "Administrador creó usuario $username (rol_id=$rol_id)");
                header("Location: usuarios.php?ok=1");
                exit;
            } else {
                $error = "Error al crear usuario: " . mysqli_stmt_error($stmtIns);
                mysqli_stmt_close($stmtIns);
            }
        }
    }
}

$roles = mysqli_query($conn, "SELECT id, nombre FROM roles ORDER BY id ASC");
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Crear Usuario - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261130b">
    <link rel="stylesheet" href="../css/crear_usuario.css">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_admin.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Crear Usuario</h1>
            <p>Registrá una nueva cuenta de cualquier rol habilitado en el sistema.</p>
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
                        <label>Usuario</label>
                        <input type="text" name="username" placeholder="Ej: jperez" required value="<?php echo htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label>Contraseña</label>
                        <input type="password" name="password" placeholder="Contraseña" required>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label>Nombre</label>
                        <input type="text" name="nombre" placeholder="Nombre" required value="<?php echo htmlspecialchars($_POST['nombre'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label>Apellido</label>
                        <input type="text" name="apellido" placeholder="Apellido" required value="<?php echo htmlspecialchars($_POST['apellido'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label>Email</label>
                        <input type="email" name="email" placeholder="correo@ejemplo.com" required value="<?php echo htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div class="form-group">
                        <label>DNI</label>
                        <input type="text" name="dni" placeholder="DNI sin puntos" required value="<?php echo htmlspecialchars($_POST['dni'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label>Rol</label>
                    <select name="rol_id" required>
                        <option value="">Seleccionar Rol</option>
                        <?php while ($r = mysqli_fetch_assoc($roles)): ?>
                            <option value="<?php echo (int)$r['id']; ?>" <?php echo ((int)($_POST['rol_id'] ?? 0) === (int)$r['id']) ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($r['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endwhile; ?>
                    </select>
                </div>

                <div style="display:flex; gap:10px; margin-top:8px;">
                    <button class="btn" type="submit" name="guardar">Guardar Usuario</button>
                    <a href="usuarios.php" class="btn-secondary">Cancelar</a>
                </div>
            </form>
        </div>
    </div>
</div>
</body>
</html>
