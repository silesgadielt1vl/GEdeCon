<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/validacion_helper.php");
require_once("../includes/permisos_helper.php");

/*
 * Administradores y Directivos pueden crear usuarios.
 */
protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'usuarios');

$rolActual = $_SESSION["rol"];

$mensaje = "";
$tipo_mensaje = "";


/*
 * Procesar formulario.
 */
if (isset($_POST["guardar"])) {

    $username = trim($_POST["username"] ?? "");
    $password = $_POST["password"] ?? "";
    $nombre = trim($_POST["nombre"] ?? "");
    $apellido = trim($_POST["apellido"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $dni = trim($_POST["dni"] ?? "");
    $rol_id = (int)($_POST["rol_id"] ?? 0);


    /*
     * Validaciones básicas.
     */
    if (
        $username === "" ||
        $password === "" ||
        $nombre === "" ||
        $apellido === "" ||
        $email === "" ||
        $dni === "" ||
        $rol_id <= 0
    ) {

        $mensaje = "Complete todos los campos obligatorios.";
        $tipo_mensaje = "error";

    } elseif (!esUsernameValido($username)) {

        $mensaje = "El nombre de usuario debe tener entre 3 y 50 caracteres (solo letras, números, punto, guion o guion bajo, sin espacios).";
        $tipo_mensaje = "error";

    } elseif (!esPasswordNuevaValida($password)) {

        $mensaje = "La contraseña debe tener al menos " . GEDEC_PASSWORD_MIN . " caracteres.";
        $tipo_mensaje = "error";

    } elseif (!esNombrePersonaValido($nombre) || !esNombrePersonaValido($apellido)) {

        $mensaje = "El nombre y el apellido solo pueden contener letras y espacios (no se permiten números).";
        $tipo_mensaje = "error";

    } elseif (!esDniValido($dni)) {

        $mensaje = "El DNI debe contener exactamente " . GEDEC_DNI_DIGITOS . " números (sin puntos ni letras).";
        $tipo_mensaje = "error";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $mensaje = "El correo electrónico no es válido.";
        $tipo_mensaje = "error";

    } else {

        /*
         * Comprobar que el nombre de usuario no exista.
         */
        $stmt = mysqli_prepare(
            $conn,
            "SELECT id
             FROM usuarios
             WHERE username = ?
             LIMIT 1"
        );

        mysqli_stmt_bind_param(
            $stmt,
            "s",
            $username
        );

        mysqli_stmt_execute($stmt);

        $resultado = mysqli_stmt_get_result($stmt);

        if (mysqli_num_rows($resultado) > 0) {

            mysqli_stmt_close($stmt);

            $mensaje = "El nombre de usuario ya está registrado.";
            $tipo_mensaje = "error";

        } else {

            mysqli_stmt_close($stmt);


            /*
             * Comprobar que el DNI no esté registrado.
             */
            $stmt = mysqli_prepare(
                $conn,
                "SELECT id
                 FROM usuarios
                 WHERE dni = ? OR email = ?
                 LIMIT 1"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "ss",
                $dni,
                $email
            );

            mysqli_stmt_execute($stmt);

            $resultado = mysqli_stmt_get_result($stmt);

            if (mysqli_num_rows($resultado) > 0) {

                mysqli_stmt_close($stmt);

                $mensaje = "El DNI o correo electrónico ya está registrado.";
                $tipo_mensaje = "error";

            } else {

                mysqli_stmt_close($stmt);


                /*
                 * Verificar que el rol exista.
                 */
                $stmt = mysqli_prepare(
                    $conn,
                    "SELECT id, nombre
                     FROM roles
                     WHERE id = ?
                     LIMIT 1"
                );

                mysqli_stmt_bind_param(
                    $stmt,
                    "i",
                    $rol_id
                );

                mysqli_stmt_execute($stmt);

                $resultado = mysqli_stmt_get_result($stmt);

                if (mysqli_num_rows($resultado) === 0) {

                    mysqli_stmt_close($stmt);

                    $mensaje = "El rol seleccionado no es válido.";
                    $tipo_mensaje = "error";

                } else {

                    $rolSeleccionado = mysqli_fetch_assoc($resultado);

                    mysqli_stmt_close($stmt);


                    /*
                     * El Directivo no debería poder crear otro
                     * Administrador desde este formulario.
                     *
                     * El Administrador sí puede crear usuarios
                     * de cualquier rol permitido.
                     */
                    if (
                        !in_array($rolSeleccionado["nombre"], ["Administrador", "Directivo", "Preceptor", "Profesor"], true)
                    ) {

                        $mensaje = "Para registrar Alumnos usá 'Alta de Alumno' y para Padres / Tutores usá 'Crear Tutor'.";
                        $tipo_mensaje = "error";

                    } elseif (
                        $rolActual === "Directivo" &&
                        $rolSeleccionado["nombre"] === "Administrador"
                    ) {

                        $mensaje = "No tiene permisos para crear un Administrador.";
                        $tipo_mensaje = "error";

                    } else {

                        /*
                         * Generar hash seguro de la contraseña.
                         */
                        $password_hash = password_hash(
                            $password,
                            PASSWORD_DEFAULT
                        );


                        /*
                         * Crear usuario.
                         */
                        $stmt = mysqli_prepare(
                            $conn,
                            "INSERT INTO usuarios
                                (
                                    username,
                                    password_hash,
                                    email,
                                    nombre,
                                    apellido,
                                    dni,
                                    rol_id,
                                    activo
                                )
                             VALUES (?, ?, ?, ?, ?, ?, ?, 1)"
                        );

                        mysqli_stmt_bind_param(
                            $stmt,
                            "ssssssi",
                            $username,
                            $password_hash,
                            $email,
                            $nombre,
                            $apellido,
                            $dni,
                            $rol_id
                        );


                        if (mysqli_stmt_execute($stmt)) {

                            $nuevo_id = mysqli_insert_id($conn);
                            mysqli_stmt_close($stmt);

                            registrarAuditoria($conn, 'CREAR_USUARIO', 'usuarios', $nuevo_id, "Usuario creado: $username ({$rolSeleccionado['nombre']})");

                            header("Location: usuarios.php?ok=1");
                            exit;

                        } else {
                            error_log("Error al crear usuario ($username): " . mysqli_stmt_error($stmt));
                            $mensaje = "No se pudo crear el usuario. Verificá los datos e intentá nuevamente.";

                            $tipo_mensaje = "error";

                            mysqli_stmt_close($stmt);
                        }
                    }
                }
            }
        }
    }
}


/*
 * Obtener roles disponibles.
 *
 * No escribimos los IDs manualmente porque los obtenemos
 * directamente de la tabla roles.
 */
$roles = mysqli_query(
    $conn,
    "SELECT id, nombre
     FROM roles
     WHERE nombre IN (
         'Directivo',
         'Preceptor',
         'Profesor'
     )
     ORDER BY nombre"
);


/*
 * Si el usuario actual es Administrador,
 * también podrá crear Administradores.
 */
if ($rolActual === "Administrador") {

    $roles = mysqli_query(
        $conn,
        "SELECT id, nombre
         FROM roles
         WHERE nombre IN (
             'Administrador',
             'Directivo',
             'Preceptor',
             'Profesor'
         )
         ORDER BY nombre"
    );
}

?>

<!DOCTYPE html>
<html lang="es">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Crear Usuario</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261218a"
    >

    <link
        rel="stylesheet"
        href="../css/crear_usuario.css?v=20261218a"
    >

</head>

<body>

<div class="container">

    <?php

    if ($rolActual === "Administrador") {

        include("../includes/sidebar_admin.php");

    } else {

        include("../includes/sidebar_directivo.php");

    }

    ?>


    <div class="main">

        <h1>Crear Usuario</h1>

        <br>


        <div class="form-box">

            <?php if ($mensaje): ?>

                <div class="alert-<?php echo htmlspecialchars($tipo_mensaje); ?>">

                    <?php
                    echo htmlspecialchars(
                        $mensaje,
                        ENT_QUOTES,
                        "UTF-8"
                    );
                    ?>

                </div>

            <?php endif; ?>


            <form method="POST">
    <?php echo csrfField(); ?>

                <label>Usuario</label>

                <input
                    type="text"
                    name="username"
                    minlength="3"
                    maxlength="50"
                    pattern="[A-Za-z0-9._-]{3,50}"
                    data-username="1"
                    title="3 a 50 caracteres sin espacios"
                    placeholder="Usuario"
                    value="<?php echo htmlspecialchars($_POST["username"] ?? "", ENT_QUOTES, "UTF-8"); ?>"
                    required
                >


                <label>Contraseña</label>

                <input
                    type="password"
                    name="password"
                    minlength="6"
                    maxlength="100"
                    title="Mínimo 6 caracteres"
                    placeholder="Mínimo 6 caracteres"
                    required
                >


                <label>Nombre</label>

                <input
                    type="text"
                    name="nombre"
                    placeholder="Nombre"
                    pattern="[^0-9]+"
                    data-no-digits="1"
                    title="No se permiten números en el nombre"
                    value="<?php echo htmlspecialchars($_POST["nombre"] ?? "", ENT_QUOTES, "UTF-8"); ?>"
                    required
                >


                <label>Apellido</label>

                <input
                    type="text"
                    name="apellido"
                    placeholder="Apellido"
                    pattern="[^0-9]+"
                    data-no-digits="1"
                    title="No se permiten números en el apellido"
                    value="<?php echo htmlspecialchars($_POST["apellido"] ?? "", ENT_QUOTES, "UTF-8"); ?>"
                    required
                >


                <label>Email</label>

                <input
                    type="email"
                    name="email"
                    placeholder="Email"
                    value="<?php echo htmlspecialchars($_POST["email"] ?? "", ENT_QUOTES, "UTF-8"); ?>"
                    required
                >


                <label>DNI</label>

                <input
                    type="text"
                    name="dni"
                    placeholder="8 dígitos sin puntos"
                    inputmode="numeric"
                    pattern="[0-9]{8}"
                    minlength="8"
                    maxlength="8"
                    data-only-digits="1"
                    title="Ingresá exactamente 8 números sin puntos"
                    value="<?php echo htmlspecialchars($_POST["dni"] ?? "", ENT_QUOTES, "UTF-8"); ?>"
                    required
                >


                <label>Rol</label>

                <select
                    name="rol_id"
                    required
                >

                    <option value="">
                        Seleccionar Rol
                    </option>

                    <?php
                    $rolPostSel = (int)($_POST["rol_id"] ?? 0);
                    while ($rol = mysqli_fetch_assoc($roles)): ?>

                        <option
                            value="<?php echo (int)$rol["id"]; ?>"
                            <?php echo $rolPostSel === (int)$rol["id"] ? "selected" : ""; ?>
                        >

                            <?php
                            echo htmlspecialchars(
                                $rol["nombre"],
                                ENT_QUOTES,
                                "UTF-8"
                            );
                            ?>

                        </option>

                    <?php endwhile; ?>

                </select>


                <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:6px;">
                    <button
                        class="btn"
                        type="submit"
                        name="guardar"
                    >
                        Guardar Usuario
                    </button>
                    <a href="<?php echo $rolActual === 'Administrador' ? '../admin/usuarios.php' : 'usuarios.php'; ?>" class="btn-secondary">
                        Cancelar
                    </a>
                </div>

            </form>

        </div>

    </div>

</div>

</body>

</html>