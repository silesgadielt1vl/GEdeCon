<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/validacion_helper.php");
require_once("../includes/permisos_helper.php");

/*
 * Administradores y Directivos pueden editar usuarios.
 */
protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'usuarios');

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

    header("Location: " . $destinoUsuarios);
    exit;
}

$usuario = mysqli_fetch_assoc($resultado);
$rolIdOriginal = (int)$usuario["rol_id"];

mysqli_stmt_close($stmt);

/*
 * Un Directivo NO puede editar cuentas de Administrador.
 */
if ($rolActual === "Directivo" && $usuario["rol"] === "Administrador") {
    header("Location: " . $destinoUsuarios);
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
                 * Coherencia de roles:
                 * - Un Alumno o Tutor tiene tablas/vínculos propios y no puede cambiar de rol.
                 * - El personal institucional no puede convertirse en Alumno o Tutor desde aquí.
                 * - Un Directivo no puede asignar el rol Administrador.
                 */
                $esRolEspecialActual = in_array($usuario["rol"], ["Alumno", "Tutor"], true);
                $esRolEspecialNuevo = in_array($rolSeleccionado["nombre"], ["Alumno", "Tutor"], true);

                if ($esRolEspecialActual && $rolSeleccionado["nombre"] !== $usuario["rol"]) {

                    $mensaje = "No se puede cambiar el rol de una cuenta de tipo {$usuario['rol']} porque posee registros académicos/familiares asociados.";
                    $tipo_mensaje = "error";

                } elseif (!$esRolEspecialActual && $esRolEspecialNuevo) {

                    $mensaje = "No se puede cambiar un usuario de personal institucional a {$rolSeleccionado['nombre']} desde este formulario.";
                    $tipo_mensaje = "error";

                } elseif (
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
                        error_log("Error al actualizar usuario #$id: " . mysqli_stmt_error($stmt));
                        $mensaje = "No se pudo actualizar el usuario. Intentá nuevamente.";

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
 * Obtener roles disponibles manteniendo coherencia de perfil:
 * - Si el usuario es Alumno o Tutor, solo se muestra su rol actual.
 * - Si es personal institucional, solo se muestran roles de personal permitidos.
 */
$esRolEspecialUsuario = in_array($usuario["rol"], ["Alumno", "Tutor"], true);
if ($esRolEspecialUsuario) {
    $stmtRolesDisp = mysqli_prepare($conn, "SELECT id, nombre FROM roles WHERE id = ? LIMIT 1");
    mysqli_stmt_bind_param($stmtRolesDisp, "i", $rolIdOriginal);
    mysqli_stmt_execute($stmtRolesDisp);
    $roles = mysqli_stmt_get_result($stmtRolesDisp);
} elseif ($rolActual === "Administrador") {
    $roles = mysqli_query(
        $conn,
        "SELECT id, nombre
         FROM roles
         WHERE nombre IN ('Administrador', 'Directivo', 'Preceptor', 'Profesor')
         ORDER BY nombre"
    );
} else {
    $roles = mysqli_query(
        $conn,
        "SELECT id, nombre
         FROM roles
         WHERE nombre IN ('Directivo', 'Preceptor', 'Profesor')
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

        <div class="page-header">
            <h1>Editar Usuario</h1>
            <p>
                Cuenta: <strong>@<?php echo htmlspecialchars($usuario["username"], ENT_QUOTES, "UTF-8"); ?></strong>
                · Rol: <strong><?php echo htmlspecialchars($usuario["rol"], ENT_QUOTES, "UTF-8"); ?></strong>
            </p>
        </div>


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


                <label for="edit_username">Usuario</label>

                <input
                    id="edit_username"
                    type="text"
                    value="<?php echo htmlspecialchars(
                        $usuario["username"],
                        ENT_QUOTES,
                        "UTF-8"
                    ); ?>"
                    disabled
                >


                <label for="edit_nombre">Nombre</label>

                <input
                    id="edit_nombre"
                    type="text"
                    name="nombre"
                    pattern="[^0-9]+"
                    data-no-digits="1"
                    title="No se permiten números en el nombre"
                    value="<?php echo htmlspecialchars(
                        $usuario["nombre"],
                        ENT_QUOTES,
                        "UTF-8"
                    ); ?>"
                    required
                >


                <label for="edit_apellido">Apellido</label>

                <input
                    id="edit_apellido"
                    type="text"
                    name="apellido"
                    pattern="[^0-9]+"
                    data-no-digits="1"
                    title="No se permiten números en el apellido"
                    value="<?php echo htmlspecialchars(
                        $usuario["apellido"],
                        ENT_QUOTES,
                        "UTF-8"
                    ); ?>"
                    required
                >


                <label for="edit_email">Email</label>

                <input
                    id="edit_email"
                    type="email"
                    name="email"
                    value="<?php echo htmlspecialchars(
                        $usuario["email"],
                        ENT_QUOTES,
                        "UTF-8"
                    ); ?>"
                    required
                >


                <label for="edit_dni">DNI</label>

                <input
                    id="edit_dni"
                    type="text"
                    name="dni"
                    inputmode="numeric"
                    pattern="[0-9]{8}"
                    minlength="8"
                    maxlength="8"
                    data-only-digits="1"
                    title="Ingresá exactamente 8 números sin puntos"
                    value="<?php echo htmlspecialchars(
                        $usuario["dni"],
                        ENT_QUOTES,
                        "UTF-8"
                    ); ?>"
                    required
                >


                <label for="edit_rol_id">Rol</label>

                <select
                    id="edit_rol_id"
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


                <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:14px;">
                    <button
                        type="submit"
                        name="guardar"
                        class="btn"
                    >
                        Guardar Cambios
                    </button>
                    <a href="<?php echo htmlspecialchars($destinoUsuarios, ENT_QUOTES, "UTF-8"); ?>" class="btn-secondary">
                        Cancelar
                    </a>
                </div>


            </form>

        </div>

    </div>

</div>

</body>

</html>