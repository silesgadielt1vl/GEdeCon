<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");

/*
 * Administradores y Directivos pueden crear usuarios.
 */
protegerRol(["Administrador", "Directivo"]);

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

                            $mensaje =
                                "Error al crear usuario: " .
                                mysqli_stmt_error($stmt);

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
        href="../css/style.css?v=20261130b"
    >

    <link
        rel="stylesheet"
        href="../css/crear_usuario.css"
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
                    placeholder="Usuario"
                    required
                >


                <label>Contraseña</label>

                <input
                    type="password"
                    name="password"
                    placeholder="Contraseña"
                    required
                >


                <label>Nombre</label>

                <input
                    type="text"
                    name="nombre"
                    placeholder="Nombre"
                    required
                >


                <label>Apellido</label>

                <input
                    type="text"
                    name="apellido"
                    placeholder="Apellido"
                    required
                >


                <label>Email</label>

                <input
                    type="email"
                    name="email"
                    placeholder="Email"
                    required
                >


                <label>DNI</label>

                <input
                    type="text"
                    name="dni"
                    placeholder="DNI"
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

                    <?php while ($rol = mysqli_fetch_assoc($roles)): ?>

                        <option
                            value="<?php echo $rol["id"]; ?>"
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


                <button
                    class="btn"
                    type="submit"
                    name="guardar"
                >
                    Guardar Usuario
                </button>

            </form>

        </div>

    </div>

</div>

</body>

</html>