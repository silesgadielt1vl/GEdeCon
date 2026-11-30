<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");

/*
 * Administradores y Directivos pueden editar usuarios.
 */
protegerRol(["Administrador", "Directivo"]);

$rolActual = $_SESSION["rol"];
$destinoUsuarios = ($rolActual === "Administrador") ? "../admin/usuarios.php" : "usuarios.php";


/*
 * Obtener ID del usuario que queremos editar.
 */
$id = isset($_GET["id"]) ? (int)$_GET["id"] : 0;

if ($id <= 0) {
    header("Location: " . $destinoUsuarios);
    exit;
}


/*
 * Buscar el usuario.
 */
$stmt = mysqli_prepare(
    $conn,
    "SELECT
        u.id,
        u.username,
        u.email,
        u.nombre,
        u.apellido,
        u.dni,
        u.rol_id,
        u.activo,
        r.nombre AS rol
     FROM usuarios u
     INNER JOIN roles r ON u.rol_id = r.id
     WHERE u.id = ?
     LIMIT 1"
);

mysqli_stmt_bind_param($stmt, "i", $id);
mysqli_stmt_execute($stmt);

$resultado = mysqli_stmt_get_result($stmt);

if (mysqli_num_rows($resultado) === 0) {

    mysqli_stmt_close($stmt);

    header("Location: usuarios.php");
    exit;
}

$usuario = mysqli_fetch_assoc($resultado);

mysqli_stmt_close($stmt);

/*
 * Un Directivo NO puede editar cuentas de Administrador.
 */
if ($rolActual === "Directivo" && $usuario["rol"] === "Administrador") {
    header("Location: usuarios.php");
    exit;
}


/*
 * Procesar formulario.
 */
if (isset($_POST["guardar"])) {

    $nombre = trim($_POST["nombre"] ?? "");
    $apellido = trim($_POST["apellido"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $dni = trim($_POST["dni"] ?? "");
    $rol_id = (int)($_POST["rol_id"] ?? 0);


    if (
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
         * Comprobar que el DNI no pertenezca a otro usuario.
         */
        $stmt = mysqli_prepare(
            $conn,
            "SELECT id
             FROM usuarios
             WHERE (dni = ? OR email = ?)
             AND id != ?
             LIMIT 1"
        );

        mysqli_stmt_bind_param(
            $stmt,
            "ssi",
            $dni,
            $email,
            $id
        );

        mysqli_stmt_execute($stmt);

        $resultadoDni = mysqli_stmt_get_result($stmt);

        if (mysqli_num_rows($resultadoDni) > 0) {

            mysqli_stmt_close($stmt);

            $mensaje = "El DNI o correo electrónico ya pertenece a otro usuario.";
            $tipo_mensaje = "error";

        } else {

            mysqli_stmt_close($stmt);


            /*
             * Comprobar que el rol exista.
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

            $resultadoRol = mysqli_stmt_get_result($stmt);

            if (mysqli_num_rows($resultadoRol) === 0) {

                mysqli_stmt_close($stmt);

                $mensaje = "El rol seleccionado no es válido.";
                $tipo_mensaje = "error";

            } else {

                $rolSeleccionado = mysqli_fetch_assoc($resultadoRol);

                mysqli_stmt_close($stmt);


                /*
                 * Un Directivo no puede convertir un usuario
                 * en Administrador.
                 */
                if (
                    $rolActual === "Directivo" &&
                    $rolSeleccionado["nombre"] === "Administrador"
                ) {

                    $mensaje = "No tiene permisos para asignar el rol Administrador.";
                    $tipo_mensaje = "error";

                } else {

                    /*
                     * Actualizar datos.
                     */
                    $stmt = mysqli_prepare(
                        $conn,
                        "UPDATE usuarios
                         SET
                            email = ?,
                            nombre = ?,
                            apellido = ?,
                            dni = ?,
                            rol_id = ?
                         WHERE id = ?"
                    );

                    mysqli_stmt_bind_param(
                        $stmt,
                        "ssssii",
                        $email,
                        $nombre,
                        $apellido,
                        $dni,
                        $rol_id,
                        $id
                    );


                    if (mysqli_stmt_execute($stmt)) {

                        mysqli_stmt_close($stmt);

                        registrarAuditoria($conn, 'EDITAR_USUARIO', 'usuarios', $id, "Usuario #$id actualizado ($nombre $apellido)");

                        $destino = ($rolActual === "Administrador") ? "../admin/usuarios.php?ok=2" : "usuarios.php?ok=2";
                        header("Location: " . $destino);
                        exit;

                    } else {

                        $mensaje =
                            "Error al actualizar usuario: " .
                            mysqli_stmt_error($stmt);

                        $tipo_mensaje = "error";

                        mysqli_stmt_close($stmt);
                    }
                }
            }
        }
    }


    /*
     * Si hubo un error, conservar los valores enviados
     * para que el formulario no vuelva a los datos anteriores.
     */
    $usuario["nombre"] = $nombre;
    $usuario["apellido"] = $apellido;
    $usuario["email"] = $email;
    $usuario["dni"] = $dni;
    $usuario["rol_id"] = $rol_id;
}


/*
 * Obtener roles disponibles.
 */
if ($rolActual === "Administrador") {

    $roles = mysqli_query(
        $conn,
        "SELECT id, nombre
         FROM roles
         ORDER BY nombre"
    );

} else {

    /*
     * Los Directivos no pueden asignar Administrador.
     */
    $roles = mysqli_query(
        $conn,
        "SELECT id, nombre
         FROM roles
         WHERE nombre != 'Administrador'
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

    <title>Editar Usuario</title>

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

        <h1>Editar Usuario</h1>

        <br>


        <div class="form-box">

            <?php if (isset($mensaje)): ?>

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
                    value="<?php echo htmlspecialchars(
                        $usuario["username"],
                        ENT_QUOTES,
                        "UTF-8"
                    ); ?>"
                    disabled
                >


                <label>Nombre</label>

                <input
                    type="text"
                    name="nombre"
                    value="<?php echo htmlspecialchars(
                        $usuario["nombre"],
                        ENT_QUOTES,
                        "UTF-8"
                    ); ?>"
                    required
                >


                <label>Apellido</label>

                <input
                    type="text"
                    name="apellido"
                    value="<?php echo htmlspecialchars(
                        $usuario["apellido"],
                        ENT_QUOTES,
                        "UTF-8"
                    ); ?>"
                    required
                >


                <label>Email</label>

                <input
                    type="email"
                    name="email"
                    value="<?php echo htmlspecialchars(
                        $usuario["email"],
                        ENT_QUOTES,
                        "UTF-8"
                    ); ?>"
                    required
                >


                <label>DNI</label>

                <input
                    type="text"
                    name="dni"
                    value="<?php echo htmlspecialchars(
                        $usuario["dni"],
                        ENT_QUOTES,
                        "UTF-8"
                    ); ?>"
                    required
                >


                <label>Rol</label>

                <select
                    name="rol_id"
                    required
                >

                    <?php while (
                        $rol = mysqli_fetch_assoc($roles)
                    ): ?>

                        <option
                            value="<?php echo (int)$rol["id"]; ?>"
                            <?php
                            if (
                                (int)$usuario["rol_id"] ===
                                (int)$rol["id"]
                            ) {
                                echo "selected";
                            }
                            ?>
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


                <br>


                <button
                    type="submit"
                    name="guardar"
                    class="btn"
                >
                    Guardar Cambios
                </button>


                <a
                    href="<?php echo $destinoUsuarios; ?>"
                    class="btn-secondary"
                >
                    Cancelar
                </a>


            </form>

        </div>

    </div>

</div>

</body>

</html>