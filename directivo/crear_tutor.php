<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");

/*
 * Los tres roles pueden crear tutores.
 */
protegerRol(["Administrador", "Directivo", "Preceptor"]);

$rolActual = $_SESSION["rol"];

$mensaje = "";
$tipo_mensaje = "";


/*
 * Procesar formulario.
 */
if (isset($_POST["guardar"])) {

    $username  = trim($_POST["username"] ?? "");
    $password  = $_POST["password"] ?? "";
    $email     = trim($_POST["email"] ?? "");
    $nombre    = trim($_POST["nombre"] ?? "");
    $apellido  = trim($_POST["apellido"] ?? "");
    $dni       = trim($_POST["dni"] ?? "");
    $telefono  = trim($_POST["telefono"] ?? "");
    $direccion = trim($_POST["direccion"] ?? "");

    $alumno_id  = (int)($_POST["alumno_id"] ?? 0);
    $parentesco = trim($_POST["parentesco"] ?? "");

    $autorizado_retiro = isset($_POST["autorizado_retiro"]) ? 1 : 0;


    /*
     * Validaciones básicas.
     */
    if (
        $username === "" ||
        $password === "" ||
        $email === "" ||
        $nombre === "" ||
        $apellido === "" ||
        $dni === ""
    ) {

        $mensaje = "Complete todos los campos obligatorios.";
        $tipo_mensaje = "error";

    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

        $mensaje = "El correo electrónico no es válido.";
        $tipo_mensaje = "error";

    } else {

        /*
         * Comenzamos una transacción porque podemos realizar
         * varias operaciones relacionadas.
         */
        mysqli_begin_transaction($conn);

        try {

            /*
             * Buscar el ID del rol Tutor.
             *
             * No usamos directamente "5".
             */
            $stmt = mysqli_prepare(
                $conn,
                "SELECT id
                 FROM roles
                 WHERE nombre = 'Tutor'
                 LIMIT 1"
            );

            if (!$stmt) {
                throw new Exception("Error al buscar el rol Tutor.");
            }

            mysqli_stmt_execute($stmt);

            $resultadoRol = mysqli_stmt_get_result($stmt);

            if (mysqli_num_rows($resultadoRol) === 0) {

                mysqli_stmt_close($stmt);

                throw new Exception(
                    "El rol Tutor no existe en la base de datos."
                );
            }

            $rolTutor = mysqli_fetch_assoc($resultadoRol);

            $rolTutorId = (int)$rolTutor["id"];

            mysqli_stmt_close($stmt);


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

                throw new Exception(
                    "El nombre de usuario ya está registrado."
                );
            }

            mysqli_stmt_close($stmt);


            /*
             * Comprobar que el DNI no exista.
             */
            $stmt = mysqli_prepare(
                $conn,
                "SELECT id
                 FROM usuarios
                 WHERE dni = ?
                 LIMIT 1"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "s",
                $dni
            );

            mysqli_stmt_execute($stmt);

            $resultado = mysqli_stmt_get_result($stmt);

            if (mysqli_num_rows($resultado) > 0) {

                mysqli_stmt_close($stmt);

                throw new Exception(
                    "El DNI ya está registrado."
                );
            }

            mysqli_stmt_close($stmt);


            /*
             * Comprobar que el email no exista.
             */
            $stmt = mysqli_prepare(
                $conn,
                "SELECT id
                 FROM usuarios
                 WHERE email = ?
                 LIMIT 1"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "s",
                $email
            );

            mysqli_stmt_execute($stmt);

            $resultado = mysqli_stmt_get_result($stmt);

            if (mysqli_num_rows($resultado) > 0) {

                mysqli_stmt_close($stmt);

                throw new Exception(
                    "El correo electrónico ya está registrado."
                );
            }

            mysqli_stmt_close($stmt);


            /*
             * Si se seleccionó un alumno, comprobar que exista.
             */
            if ($alumno_id > 0) {

                $stmt = mysqli_prepare(
                    $conn,
                    "SELECT id
                     FROM alumnos
                     WHERE id = ?
                     LIMIT 1"
                );

                mysqli_stmt_bind_param(
                    $stmt,
                    "i",
                    $alumno_id
                );

                mysqli_stmt_execute($stmt);

                $resultadoAlumno = mysqli_stmt_get_result($stmt);

                if (mysqli_num_rows($resultadoAlumno) === 0) {

                    mysqli_stmt_close($stmt);

                    throw new Exception(
                        "El alumno seleccionado no existe."
                    );
                }

                mysqli_stmt_close($stmt);


                /*
                 * Si se seleccionó un alumno, el parentesco
                 * también es obligatorio.
                 */
                if ($parentesco === "") {

                    throw new Exception(
                        "Debe seleccionar el parentesco del tutor."
                    );
                }
            }


            /*
             * Generar contraseña segura.
             */
            $password_hash = password_hash(
                $password,
                PASSWORD_DEFAULT
            );


            /*
             * Crear usuario con rol Tutor.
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
                $rolTutorId
            );

            if (!mysqli_stmt_execute($stmt)) {

                $error = mysqli_stmt_error($stmt);

                mysqli_stmt_close($stmt);

                throw new Exception(
                    "Error al crear el usuario: " . $error
                );
            }

            $usuario_id = mysqli_insert_id($conn);

            mysqli_stmt_close($stmt);


            /*
             * Crear registro específico del tutor.
             */
            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO tutores
                (
                    usuario_id,
                    telefono,
                    direccion
                )
                VALUES (?, ?, ?)"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "iss",
                $usuario_id,
                $telefono,
                $direccion
            );

            if (!mysqli_stmt_execute($stmt)) {

                $error = mysqli_stmt_error($stmt);

                mysqli_stmt_close($stmt);

                throw new Exception(
                    "Error al crear el registro del tutor: " . $error
                );
            }

            $tutor_id = mysqli_insert_id($conn);

            mysqli_stmt_close($stmt);


            /*
             * Vincular tutor con alumno si se seleccionó uno.
             */
            if ($alumno_id > 0) {

                $stmt = mysqli_prepare(
                    $conn,
                    "INSERT INTO alumno_tutor
                    (
                        alumno_id,
                        tutor_id,
                        parentesco,
                        autorizado_retiro
                    )
                    VALUES (?, ?, ?, ?)"
                );

                mysqli_stmt_bind_param(
                    $stmt,
                    "iisi",
                    $alumno_id,
                    $tutor_id,
                    $parentesco,
                    $autorizado_retiro
                );

                if (!mysqli_stmt_execute($stmt)) {

                    $error = mysqli_stmt_error($stmt);

                    mysqli_stmt_close($stmt);

                    throw new Exception(
                        "Error al vincular el tutor con el alumno: " . $error
                    );
                }

                mysqli_stmt_close($stmt);
            }


            /*
             * Todas las operaciones fueron exitosas.
             */
            registrarAuditoria($conn, 'CREAR_TUTOR', 'tutores', $tutor_id, "Tutor creado: $apellido, $nombre ($username)");
            mysqli_commit($conn);

            header("Location: " . basename($_SERVER["PHP_SELF"]) . "?ok=1");
            exit;


        } catch (Exception $e) {

            /*
             * Si algo falla, se deshacen todas las operaciones
             * realizadas durante esta creación.
             */
            mysqli_rollback($conn);

            $mensaje = $e->getMessage();
            $tipo_mensaje = "error";
        }
    }
}


/*
 * Mensaje después de crear correctamente.
 */
if (isset($_GET["ok"]) && $_GET["ok"] == "1") {

    $mensaje = "Tutor creado exitosamente.";
    $tipo_mensaje = "success";
}


/*
 * Obtener alumnos disponibles para vincular.
 */
$alumnos = mysqli_query(
    $conn,
    "SELECT
        a.id,
        u.nombre,
        u.apellido,
        u.dni
     FROM alumnos a
     INNER JOIN usuarios u
        ON u.id = a.usuario_id
     WHERE u.activo = 1
     ORDER BY u.apellido, u.nombre"
);


/*
 * Seleccionar el sidebar correspondiente.
 */
if ($rolActual === "Administrador") {

    $sidebar = "../includes/sidebar_admin.php";

} elseif ($rolActual === "Directivo") {

    $sidebar = "../includes/sidebar_directivo.php";

} else {

    $sidebar = "../includes/sidebar_preceptor.php";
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

    <title>Crear Tutor</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261130b"
    >

    <link
        rel="stylesheet"
        href="../css/crear_tutor.css"
    >

</head>

<body>

<div class="container">

    <?php include($sidebar); ?>


    <div class="main">

        <div class="page-header">
            <h1>Crear Tutor</h1>
            <p>Registrá un padre o tutor responsable y vinculalo opcionalmente a un alumno existente.</p>
        </div>


        <?php if ($mensaje): ?>

            <div class="alert-<?php echo htmlspecialchars(
                $tipo_mensaje,
                ENT_QUOTES,
                "UTF-8"
            ); ?>">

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


            <!-- DATOS DE ACCESO -->

            <div class="form-section">

                <h3>Datos de acceso</h3>


                <div class="form-grid">

                    <div class="form-group">

                        <label>
                            Usuario
                            <span class="req">*</span>
                        </label>

                        <input
                            type="text"
                            name="username"
                            required
                            value="<?php echo htmlspecialchars(
                                $_POST["username"] ?? "",
                                ENT_QUOTES,
                                "UTF-8"
                            ); ?>"
                        >

                    </div>


                    <div class="form-group">

                        <label>
                            Contraseña
                            <span class="req">*</span>
                        </label>

                        <input
                            type="password"
                            name="password"
                            required
                        >

                    </div>

                </div>


                <div class="form-group">

                    <label>
                        Email
                        <span class="req">*</span>
                    </label>

                    <input
                        type="email"
                        name="email"
                        required
                        value="<?php echo htmlspecialchars(
                            $_POST["email"] ?? "",
                            ENT_QUOTES,
                            "UTF-8"
                        ); ?>"
                    >

                </div>

            </div>


            <!-- DATOS PERSONALES -->

            <div class="form-section">

                <h3>Datos personales</h3>


                <div class="form-grid">

                    <div class="form-group">

                        <label>
                            Nombre
                            <span class="req">*</span>
                        </label>

                        <input
                            type="text"
                            name="nombre"
                            required
                            value="<?php echo htmlspecialchars(
                                $_POST["nombre"] ?? "",
                                ENT_QUOTES,
                                "UTF-8"
                            ); ?>"
                        >

                    </div>


                    <div class="form-group">

                        <label>
                            Apellido
                            <span class="req">*</span>
                        </label>

                        <input
                            type="text"
                            name="apellido"
                            required
                            value="<?php echo htmlspecialchars(
                                $_POST["apellido"] ?? "",
                                ENT_QUOTES,
                                "UTF-8"
                            ); ?>"
                        >

                    </div>

                </div>


                <div class="form-grid">

                    <div class="form-group">

                        <label>
                            DNI
                            <span class="req">*</span>
                        </label>

                        <input
                            type="text"
                            name="dni"
                            required
                            value="<?php echo htmlspecialchars(
                                $_POST["dni"] ?? "",
                                ENT_QUOTES,
                                "UTF-8"
                            ); ?>"
                        >

                    </div>


                    <div class="form-group">

                        <label>Teléfono</label>

                        <input
                            type="text"
                            name="telefono"
                            value="<?php echo htmlspecialchars(
                                $_POST["telefono"] ?? "",
                                ENT_QUOTES,
                                "UTF-8"
                            ); ?>"
                        >

                    </div>

                </div>


                <div class="form-group">

                    <label>Dirección</label>

                    <input
                        type="text"
                        name="direccion"
                        value="<?php echo htmlspecialchars(
                            $_POST["direccion"] ?? "",
                            ENT_QUOTES,
                            "UTF-8"
                        ); ?>"
                    >

                </div>

            </div>


            <!-- VINCULAR CON ALUMNO -->

            <div class="form-section">

                <h3>
                    Vincular a alumno

                    <span
                        style="font-weight:normal; font-size:13px; color:#888;"
                    >
                        (opcional)
                    </span>
                </h3>


                <div class="form-group">

                    <label>Alumno</label>

                    <select name="alumno_id">

                        <option value="">
                            Sin vincular por ahora
                        </option>


                        <?php while (
                            $alumno = mysqli_fetch_assoc($alumnos)
                        ): ?>

                            <option
                                value="<?php echo (int)$alumno["id"]; ?>"
                                <?php
                                if (
                                    isset($_POST["alumno_id"]) &&
                                    (int)$_POST["alumno_id"] ===
                                    (int)$alumno["id"]
                                ) {
                                    echo "selected";
                                }
                                ?>
                            >

                                <?php
echo htmlspecialchars(
    $alumno["apellido"] . ", " . $alumno["nombre"],
    ENT_QUOTES,
    "UTF-8"
);
?>

—

DNI
<?php
echo htmlspecialchars(
    $alumno["dni"],
    ENT_QUOTES,
    "UTF-8"
);
?>

                            </option>

                        <?php endwhile; ?>

                    </select>

                </div>


                <div class="form-grid">


                    <div class="form-group">

                        <label>Parentesco</label>

                        <select name="parentesco">

                            <option value="">
                                Seleccionar
                            </option>

                            <option
                                value="Madre"
                                <?php
                                if (
                                    ($_POST["parentesco"] ?? "") ===
                                    "Madre"
                                ) {
                                    echo "selected";
                                }
                                ?>
                            >
                                Madre
                            </option>

                            <option
                                value="Padre"
                                <?php
                                if (
                                    ($_POST["parentesco"] ?? "") ===
                                    "Padre"
                                ) {
                                    echo "selected";
                                }
                                ?>
                            >
                                Padre
                            </option>

                            <option
                                value="Tutor Legal"
                                <?php
                                if (
                                    ($_POST["parentesco"] ?? "") ===
                                    "Tutor Legal"
                                ) {
                                    echo "selected";
                                }
                                ?>
                            >
                                Tutor Legal
                            </option>

                            <option
                                value="Otro"
                                <?php
                                if (
                                    ($_POST["parentesco"] ?? "") ===
                                    "Otro"
                                ) {
                                    echo "selected";
                                }
                                ?>
                            >
                                Otro
                            </option>

                        </select>

                    </div>


                    <div
                        class="form-group"
                        style="display:flex; align-items:center; gap:8px; padding-top:28px;"
                    >

                        <input
                            type="checkbox"
                            id="autorizado_retiro"
                            name="autorizado_retiro"
                            value="1"
                            <?php
                            if (
                                !isset($_POST["guardar"]) ||
                                isset($_POST["autorizado_retiro"])
                            ) {
                                echo "checked";
                            }
                            ?>
                        >

                        <label for="autorizado_retiro">
                            Autorizado para retiro
                        </label>

                    </div>

                </div>

            </div>


            <button
                type="submit"
                name="guardar"
                class="btn-guardar"
            >
                Guardar Tutor
            </button>


        </form>

    </div>

</div>

</body>

</html>