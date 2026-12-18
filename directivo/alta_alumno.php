<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/fecha_helper.php");
require_once("../includes/validacion_helper.php");
require_once("../includes/permisos_helper.php");

/*
 * Solo Administradores y Directivos pueden dar de alta alumnos.
 */
protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'alta_alumno');

$rolActual = $_SESSION["rol"];
$sidebar = ($rolActual === "Administrador")
    ? "../includes/sidebar_admin.php"
    : "../includes/sidebar_directivo.php";

$mensaje = "";
$tipo_mensaje = "";


/*
 * Obtener el ID de un rol por su nombre.
 *
 * Evitamos escribir IDs como "4", "5" o "6" directamente
 * porque esos valores pueden cambiar en la base de datos.
 */
function obtenerRolId($conn, $nombreRol)
{
    $stmt = mysqli_prepare(
        $conn,
        "SELECT id
         FROM roles
         WHERE nombre = ?
         LIMIT 1"
    );

    mysqli_stmt_bind_param($stmt, "s", $nombreRol);
    mysqli_stmt_execute($stmt);

    $resultado = mysqli_stmt_get_result($stmt);

    if (!$resultado || mysqli_num_rows($resultado) === 0) {
        mysqli_stmt_close($stmt);
        throw new Exception("No se encontró el rol: " . $nombreRol);
    }

    $rol = mysqli_fetch_assoc($resultado);

    mysqli_stmt_close($stmt);

    return (int)$rol["id"];
}


/*
 * Procesar el formulario.
 */
if (isset($_POST["guardar"])) {

    mysqli_begin_transaction($conn);

    try {

        /*
         * ==========================
         * DATOS DEL ALUMNO
         * ==========================
         */

        $username = trim($_POST["username"] ?? "");
        $password = $_POST["password"] ?? "";
        $email = trim($_POST["email"] ?? "");
        $nombre = trim($_POST["nombre"] ?? "");
        $apellido = trim($_POST["apellido"] ?? "");
        $dni = trim($_POST["dni"] ?? "");
        $fecha_nacimiento = $_POST["fecha_nacimiento"] ?? "";
        $curso_id = (int)($_POST["curso_id"] ?? 0);


        /*
         * Validaciones básicas del alumno.
         */
        if (
            $username === "" ||
            $password === "" ||
            $email === "" ||
            $nombre === "" ||
            $apellido === "" ||
            $dni === "" ||
            $fecha_nacimiento === "" ||
            $curso_id <= 0
        ) {
            throw new Exception(
                "Complete todos los campos obligatorios del alumno."
            );
        }

        if (!esUsernameValido($username)) {
            throw new Exception(
                "El nombre de usuario del alumno debe tener entre 3 y 50 caracteres (solo letras, números, punto, guion o guion bajo, sin espacios)."
            );
        }

        if (!esPasswordNuevaValida($password)) {
            throw new Exception(
                "La contraseña del alumno debe tener al menos " . GEDEC_PASSWORD_MIN . " caracteres."
            );
        }

        if (!esNombrePersonaValido($nombre) || !esNombrePersonaValido($apellido)) {
            throw new Exception(
                "El nombre y el apellido del alumno solo pueden contener letras y espacios (no se permiten números)."
            );
        }

        if (!esDniValido($dni)) {
            throw new Exception(
                "El DNI del alumno debe contener exactamente " . GEDEC_DNI_DIGITOS . " números (sin puntos ni letras)."
            );
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception(
                "El correo electrónico del alumno no es válido."
            );
        }

        if (!esFechaNacimientoAlumnoValida($fecha_nacimiento)) {
            throw new Exception(
                "La fecha de nacimiento del alumno no es coherente con la edad escolar (debe tener entre " . GEDEC_ALUMNO_EDAD_MIN . " y " . GEDEC_ALUMNO_EDAD_MAX . " años)."
            );
        }

        $dtNacAlumno = new DateTime($fecha_nacimiento);
        $edadAlumno = (int)$dtNacAlumno->diff(new DateTime('today'))->y;
        $esMenorDeEdad = ($edadAlumno < 18);

        // Generar identificador interno único para columna `legajo` (sin solicitarlo en pantalla)
        $legajo = $dni;
        $stmtLeg = mysqli_prepare($conn, "SELECT id FROM alumnos WHERE legajo = ? LIMIT 1");
        if ($stmtLeg) {
            mysqli_stmt_bind_param($stmtLeg, "s", $legajo);
            mysqli_stmt_execute($stmtLeg);
            $rLeg = mysqli_stmt_get_result($stmtLeg);
            if ($rLeg && mysqli_num_rows($rLeg) > 0) {
                $legajo = "ALU-" . $dni . "-" . substr((string)time(), -4);
            }
            mysqli_stmt_close($stmtLeg);
        }


        /*
         * Comprobar que el curso seleccionado exista y esté activo.
         */
        $stmtCurso = mysqli_prepare(
            $conn,
            "SELECT id
             FROM cursos
             WHERE id = ?
               AND activo = 1
             LIMIT 1"
        );

        mysqli_stmt_bind_param(
            $stmtCurso,
            "i",
            $curso_id
        );

        mysqli_stmt_execute($stmtCurso);

        $resultadoCurso = mysqli_stmt_get_result($stmtCurso);

        if (
            !$resultadoCurso ||
            mysqli_num_rows($resultadoCurso) === 0
        ) {
            mysqli_stmt_close($stmtCurso);

            throw new Exception(
                "El curso seleccionado no existe o está inactivo."
            );
        }

        mysqli_stmt_close($stmtCurso);


        /*
         * Comprobar que username, email y DNI del alumno no estén ocupados.
         */
        $stmtUsuario = mysqli_prepare(
            $conn,
            "SELECT username, email, dni
             FROM usuarios
             WHERE username = ? OR email = ? OR dni = ?
             LIMIT 1"
        );

        mysqli_stmt_bind_param(
            $stmtUsuario,
            "sss",
            $username,
            $email,
            $dni
        );

        mysqli_stmt_execute($stmtUsuario);

        $resultadoUsuario = mysqli_stmt_get_result($stmtUsuario);

        if (
            $resultadoUsuario &&
            mysqli_num_rows($resultadoUsuario) > 0
        ) {
            $dupAl = mysqli_fetch_assoc($resultadoUsuario);
            mysqli_stmt_close($stmtUsuario);

            if (strcasecmp((string)$dupAl["username"], $username) === 0) {
                throw new Exception("El nombre de usuario del alumno ya está registrado.");
            }
            if (strcasecmp((string)$dupAl["email"], $email) === 0) {
                throw new Exception("El correo electrónico del alumno ya está registrado.");
            }
            throw new Exception("El DNI del alumno ya está registrado.");
        }

        mysqli_stmt_close($stmtUsuario);


        /*
         * Obtener el rol correcto desde la BD.
         */
        $rolAlumnoId = obtenerRolId($conn, "Alumno");


        /*
         * Generar hash seguro de la contraseña.
         */
        $password_hash = password_hash(
            $password,
            PASSWORD_DEFAULT
        );


        /*
         * Crear usuario del alumno.
         */
        $stmtUsuarioAlumno = mysqli_prepare(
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
            $stmtUsuarioAlumno,
            "ssssssi",
            $username,
            $password_hash,
            $email,
            $nombre,
            $apellido,
            $dni,
            $rolAlumnoId
        );

        if (!mysqli_stmt_execute($stmtUsuarioAlumno)) {

            $error = mysqli_stmt_error($stmtUsuarioAlumno);

            mysqli_stmt_close($stmtUsuarioAlumno);

            throw new Exception(
                "Error al crear el usuario del alumno: " . $error
            );
        }

        $usuario_alumno_id = mysqli_insert_id($conn);

        mysqli_stmt_close($stmtUsuarioAlumno);


        /*
         * Crear registro específico del alumno.
         *
         * IMPORTANTE:
         * curso_id ya NO se guarda en alumnos.
         */
        $estadoAlumno = "Activo";

        $stmtAlumno = mysqli_prepare(
            $conn,
            "INSERT INTO alumnos
                (
                    usuario_id,
                    legajo,
                    fecha_nacimiento,
                    estado
                )
             VALUES (?, ?, ?, ?)"
        );

        mysqli_stmt_bind_param(
            $stmtAlumno,
            "isss",
            $usuario_alumno_id,
            $legajo,
            $fecha_nacimiento,
            $estadoAlumno
        );

        if (!mysqli_stmt_execute($stmtAlumno)) {

            $error = mysqli_stmt_error($stmtAlumno);

            mysqli_stmt_close($stmtAlumno);

            throw new Exception(
                "Error al crear el registro del alumno: " . $error
            );
        }

        $alumno_id = mysqli_insert_id($conn);

        mysqli_stmt_close($stmtAlumno);


        /*
         * Crear la relación entre alumno y curso.
         *
         * Esta tabla permite conservar el historial de cursos
         * del alumno durante los distintos ciclos lectivos.
         */
        $esActual = 1;

        $stmtAlumnoCurso = mysqli_prepare(
            $conn,
            "INSERT INTO alumno_curso
                (
                    alumno_id,
                    curso_id,
                    fecha_inicio,
                    es_actual
                )
             VALUES (?, ?, CURDATE(), ?)"
        );

        mysqli_stmt_bind_param(
            $stmtAlumnoCurso,
            "iii",
            $alumno_id,
            $curso_id,
            $esActual
        );

        if (!mysqli_stmt_execute($stmtAlumnoCurso)) {

            $error = mysqli_stmt_error($stmtAlumnoCurso);

            mysqli_stmt_close($stmtAlumnoCurso);

            throw new Exception(
                "Error al asignar el alumno al curso: " . $error
            );
        }

        mysqli_stmt_close($stmtAlumnoCurso);


        /*
         * ==========================
         * TUTOR
         * ==========================
         *
         * Obligatorio automáticamente si el alumno es menor de 18 años;
         * opcional si tiene 18 años o más.
         */
        $debeAgregarTutor = $esMenorDeEdad || (
            isset($_POST["agregar_tutor"]) &&
            $_POST["agregar_tutor"] == "1"
        );
        if ($debeAgregarTutor) {

            $username_tutor = trim(
                $_POST["username_tutor"] ?? ""
            );

            $password_tutor = $_POST["password_tutor"] ?? "";

            $email_tutor = trim(
                $_POST["email_tutor"] ?? ""
            );

            $nombre_tutor = trim(
                $_POST["nombre_tutor"] ?? ""
            );

            $apellido_tutor = trim(
                $_POST["apellido_tutor"] ?? ""
            );

            $dni_tutor = trim(
                $_POST["dni_tutor"] ?? ""
            );

            $telefono = trim(
                $_POST["telefono"] ?? ""
            );

            $direccion = trim(
                $_POST["direccion"] ?? ""
            );

            $parentesco = trim(
                $_POST["parentesco"] ?? ""
            );

            $autorizado_retiro = 1;


            /*
             * Validar datos obligatorios del tutor.
             */
            if (
                $username_tutor === "" ||
                $password_tutor === "" ||
                $email_tutor === "" ||
                $nombre_tutor === "" ||
                $apellido_tutor === "" ||
                $dni_tutor === "" ||
                $telefono === "" ||
                $direccion === "" ||
                $parentesco === ""
            ) {
                if ($esMenorDeEdad) {
                    throw new Exception(
                        "El alumno tiene {$edadAlumno} años (menor de 18): es obligatorio completar todos los datos del Padre / Tutor responsable."
                    );
                }
                throw new Exception(
                    "Complete todos los campos obligatorios del tutor."
                );
            }

            if (!esUsernameValido($username_tutor)) {
                throw new Exception(
                    "El nombre de usuario del tutor debe tener entre 3 y 50 caracteres (solo letras, números, punto, guion o guion bajo, sin espacios)."
                );
            }

            if (!esPasswordNuevaValida($password_tutor)) {
                throw new Exception(
                    "La contraseña del tutor debe tener al menos " . GEDEC_PASSWORD_MIN . " caracteres."
                );
            }

            if (!esNombrePersonaValido($nombre_tutor) || !esNombrePersonaValido($apellido_tutor)) {
                throw new Exception(
                    "El nombre y el apellido del tutor solo pueden contener letras y espacios (no se permiten números)."
                );
            }

            if (!esDniValido($dni_tutor)) {
                throw new Exception(
                    "El DNI del tutor debe contener exactamente " . GEDEC_DNI_DIGITOS . " números (sin puntos ni letras)."
                );
            }

            if ($dni_tutor === $dni) {
                throw new Exception(
                    "El DNI del tutor no puede ser igual al DNI del alumno."
                );
            }

            if (mb_strtolower($username_tutor, 'UTF-8') === mb_strtolower($username, 'UTF-8')) {
                throw new Exception(
                    "El nombre de usuario del tutor debe ser distinto al del alumno."
                );
            }

            if (mb_strtolower($email_tutor, 'UTF-8') === mb_strtolower($email, 'UTF-8')) {
                throw new Exception(
                    "El correo electrónico del tutor debe ser distinto al del alumno."
                );
            }

            if (!esTelefonoValido($telefono)) {
                throw new Exception(
                    "El teléfono del tutor debe contener solo números (entre 8 y 15 dígitos)."
                );
            }

            if (mb_strlen($direccion, 'UTF-8') > 200) {
                throw new Exception(
                    "La dirección del tutor no puede superar los 200 caracteres."
                );
            }

            if (!esParentescoValido($parentesco)) {
                throw new Exception(
                    "El parentesco seleccionado para el tutor no es válido."
                );
            }

            if (!filter_var($email_tutor, FILTER_VALIDATE_EMAIL)) {
                throw new Exception(
                    "El correo electrónico del tutor no es válido."
                );
            }


            /*
             * Comprobar que username, email y DNI del tutor no existan.
             */
            $stmtCheckTutor = mysqli_prepare(
                $conn,
                "SELECT username, email, dni
                 FROM usuarios
                 WHERE username = ? OR email = ? OR dni = ?
                 LIMIT 1"
            );

            mysqli_stmt_bind_param(
                $stmtCheckTutor,
                "sss",
                $username_tutor,
                $email_tutor,
                $dni_tutor
            );

            mysqli_stmt_execute($stmtCheckTutor);

            $resultadoTutor = mysqli_stmt_get_result(
                $stmtCheckTutor
            );

            if (
                $resultadoTutor &&
                mysqli_num_rows($resultadoTutor) > 0
            ) {
                $dupTut = mysqli_fetch_assoc($resultadoTutor);
                mysqli_stmt_close($stmtCheckTutor);

                if (strcasecmp((string)$dupTut["username"], $username_tutor) === 0) {
                    throw new Exception("El nombre de usuario del tutor ya está registrado.");
                }
                if (strcasecmp((string)$dupTut["email"], $email_tutor) === 0) {
                    throw new Exception("El correo electrónico del tutor ya está registrado.");
                }
                throw new Exception("El DNI del tutor ya está registrado.");
            }

            mysqli_stmt_close($stmtCheckTutor);


            /*
             * Obtener el rol Tutor desde la BD.
             */
            $rolTutorId = obtenerRolId(
                $conn,
                "Tutor"
            );


            /*
             * Generar hash de la contraseña del tutor.
             */
            $password_hash_tutor = password_hash(
                $password_tutor,
                PASSWORD_DEFAULT
            );


            /*
             * Crear usuario del tutor.
             */
            $stmtUsuarioTutor = mysqli_prepare(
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
                $stmtUsuarioTutor,
                "ssssssi",
                $username_tutor,
                $password_hash_tutor,
                $email_tutor,
                $nombre_tutor,
                $apellido_tutor,
                $dni_tutor,
                $rolTutorId
            );

            if (!mysqli_stmt_execute($stmtUsuarioTutor)) {

                $error = mysqli_stmt_error(
                    $stmtUsuarioTutor
                );

                mysqli_stmt_close($stmtUsuarioTutor);

                throw new Exception(
                    "Error al crear el usuario del tutor: " . $error
                );
            }

            $usuario_tutor_id = mysqli_insert_id($conn);

            mysqli_stmt_close($stmtUsuarioTutor);


            /*
             * Crear registro específico del tutor.
             */
            $stmtTutor = mysqli_prepare(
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
                $stmtTutor,
                "iss",
                $usuario_tutor_id,
                $telefono,
                $direccion
            );

            if (!mysqli_stmt_execute($stmtTutor)) {

                $error = mysqli_stmt_error($stmtTutor);

                mysqli_stmt_close($stmtTutor);

                throw new Exception(
                    "Error al crear el registro del tutor: " . $error
                );
            }

            $tutor_id = mysqli_insert_id($conn);

            mysqli_stmt_close($stmtTutor);


            /*
             * Vincular tutor y alumno.
             */
            $stmtAlumnoTutor = mysqli_prepare(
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
                $stmtAlumnoTutor,
                "iisi",
                $alumno_id,
                $tutor_id,
                $parentesco,
                $autorizado_retiro
            );

            if (!mysqli_stmt_execute($stmtAlumnoTutor)) {

                $error = mysqli_stmt_error(
                    $stmtAlumnoTutor
                );

                mysqli_stmt_close($stmtAlumnoTutor);

                throw new Exception(
                    "Error al vincular el alumno con el tutor: " . $error
                );
            }

            mysqli_stmt_close($stmtAlumnoTutor);
        }


        /*
         * Todas las operaciones fueron exitosas.
         */
        registrarAuditoria($conn, 'ALTA_ALUMNO', 'alumnos', $alumno_id, "Alta de alumno $apellido, $nombre (DNI $dni) en curso #$curso_id");
        mysqli_commit($conn);

        $redirectSelf = basename($_SERVER["PHP_SELF"]);
        header("Location: " . $redirectSelf . "?ok=1");
        exit;


    } catch (Exception $e) {

        /*
         * Si cualquier operación falló, se deshace
         * todo lo realizado durante esta alta.
         */
        mysqli_rollback($conn);

        $mensaje = $e->getMessage();
        $tipo_mensaje = "error";
    }
}


/*
 * Mensaje después de guardar correctamente.
 */
if (
    $_SERVER["REQUEST_METHOD"] !== "POST" &&
    $mensaje === "" &&
    isset($_GET["ok"]) &&
    $_GET["ok"] == 1
) {

    $mensaje = "Alumno guardado exitosamente.";
    $tipo_mensaje = "success";
}


/*
 * Obtener cursos activos para el formulario.
 */
$sql_cursos = "
    SELECT
        id,
        anio,
        division,
        especialidad,
        ciclo_lectivo
    FROM cursos
    WHERE activo = 1
    ORDER BY
        anio,
        division,
        especialidad
";

$resultado_cursos = mysqli_query(
    $conn,
    $sql_cursos
);

?>

<!DOCTYPE html>
<html lang="es">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Alta de Alumno</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261218a"
    >

    <link
        rel="stylesheet"
        href="../css/alta_alumno.css?v=20261218a"
    >

</head>

<body>

<div class="container">

    <?php include($sidebar); ?>

    <div class="main">

        <div class="page-header">
            <h1>Alta de Alumno</h1>
            <p>Registrá un nuevo alumno y asignalo a su curso actual. Si es menor de 18 años, se solicitará automáticamente el registro de su tutor responsable.</p>
        </div>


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

            <div class="form-section">

                <h3>Datos de acceso del alumno</h3>

                <div class="form-grid">

                    <div class="form-group">

                        <label>Usuario</label>

                        <input
                            type="text"
                            name="username"
                            minlength="3"
                            maxlength="50"
                            pattern="[A-Za-z0-9._-]{3,50}"
                            data-username="1"
                            title="3 a 50 caracteres: letras, números, punto, guion o guion bajo (sin espacios)"
                            value="<?php echo htmlspecialchars($_POST['username'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            required
                        >

                    </div>


                    <div class="form-group">

                        <label>Contraseña</label>

                        <input
                            type="password"
                            name="password"
                            minlength="6"
                            maxlength="100"
                            title="Mínimo 6 caracteres"
                            required
                        >

                    </div>

                </div>


                <div class="form-group">

                    <label>Email</label>

                    <input
                        type="email"
                        name="email"
                        value="<?php echo htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                        required
                    >

                </div>

            </div>


            <div class="form-section">

                <h3>Datos personales del alumno</h3>

                <div class="form-grid">

                    <div class="form-group">

                        <label>Nombre</label>

                        <input
                            type="text"
                            name="nombre"
                            pattern="[^0-9]+"
                            data-no-digits="1"
                            title="No se permiten números en el nombre"
                            value="<?php echo htmlspecialchars($_POST['nombre'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            required
                        >

                    </div>


                    <div class="form-group">

                        <label>Apellido</label>

                        <input
                            type="text"
                            name="apellido"
                            pattern="[^0-9]+"
                            data-no-digits="1"
                            title="No se permiten números en el apellido"
                            value="<?php echo htmlspecialchars($_POST['apellido'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            required
                        >

                    </div>

                </div>


                <div class="form-grid">

                    <div class="form-group">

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
                            value="<?php echo htmlspecialchars($_POST['dni'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            required
                        >

                    </div>


                    <div class="form-group">

                        <label for="fecha_nacimiento_alumno">Fecha de Nacimiento (edad entre <?php echo GEDEC_ALUMNO_EDAD_MIN; ?> y <?php echo GEDEC_ALUMNO_EDAD_MAX; ?> años)</label>

                        <input
                            type="date"
                            id="fecha_nacimiento_alumno"
                            name="fecha_nacimiento"
                            min="<?php echo htmlspecialchars(fechaMinNacimientoAlumno(), ENT_QUOTES, 'UTF-8'); ?>"
                            max="<?php echo htmlspecialchars(fechaMaxNacimientoAlumno(), ENT_QUOTES, 'UTF-8'); ?>"
                            value="<?php echo htmlspecialchars($_POST['fecha_nacimiento'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                            required
                        >

                    </div>

                </div>

            </div>


            <div class="form-section">

                <h3>Curso</h3>

                <div class="form-group">

                    <label>Curso</label>

                    <select
                        name="curso_id"
                        required
                    >

                        <option value="">
                            Seleccionar curso
                        </option>

                        <?php
                        $cursoPostSel = (int)($_POST["curso_id"] ?? 0);
                        while (
                            $curso = mysqli_fetch_assoc(
                                $resultado_cursos
                            )
                        ): ?>

                            <option
                                value="<?php echo (int)$curso["id"]; ?>"
                                <?php echo $cursoPostSel === (int)$curso["id"] ? "selected" : ""; ?>
                            >

                                <?php
                                echo htmlspecialchars(
                                    formatearCurso($curso["anio"], $curso["division"]) .
                                    " - " .
                                    $curso["especialidad"] .
                                    " (" .
                                    $curso["ciclo_lectivo"] .
                                    ")",
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>

                            </option>

                        <?php endwhile; ?>

                    </select>

                </div>

            </div>


            <div id="aviso_edad_tutor" style="display:none; margin-bottom:12px;"></div>

            <div class="checkbox-row">

                <input
                    type="checkbox"
                    id="agregar_tutor_check"
                    name="agregar_tutor"
                    value="1"
                    <?php echo (isset($_POST["agregar_tutor"]) && $_POST["agregar_tutor"] == "1") ? 'checked' : ''; ?>
                >
                <input type="hidden" id="agregar_tutor_forzado" name="agregar_tutor" value="1" disabled>

                <label for="agregar_tutor_check" id="agregar_tutor_label">
                    Agregar tutor (obligatorio si el alumno es menor de 18 años)
                </label>

            </div>


            <div
                class="tutor-section"
                id="tutor_section"
            >

                <h3>Datos del tutor</h3>


                <div class="form-grid">

                    <div class="form-group">

                        <label>Usuario del tutor</label>

                        <input
                            type="text"
                            name="username_tutor"
                            minlength="3"
                            maxlength="50"
                            pattern="[A-Za-z0-9._-]{3,50}"
                            data-username="1"
                            title="3 a 50 caracteres sin espacios"
                            value="<?php echo htmlspecialchars($_POST['username_tutor'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                        >

                    </div>


                    <div class="form-group">

                        <label>Contraseña del tutor</label>

                        <input
                            type="password"
                            name="password_tutor"
                            minlength="6"
                            maxlength="100"
                            title="Mínimo 6 caracteres"
                        >

                    </div>

                </div>


                <div class="form-group">

                    <label>Email del tutor</label>

                    <input
                        type="email"
                        name="email_tutor"
                        value="<?php echo htmlspecialchars($_POST['email_tutor'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                    >

                </div>


                <div class="form-grid">

                    <div class="form-group">

                        <label>Nombre del tutor</label>

                        <input
                            type="text"
                            name="nombre_tutor"
                            pattern="[^0-9]+"
                            data-no-digits="1"
                            title="No se permiten números en el nombre"
                            value="<?php echo htmlspecialchars($_POST['nombre_tutor'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                        >

                    </div>


                    <div class="form-group">

                        <label>Apellido del tutor</label>

                        <input
                            type="text"
                            name="apellido_tutor"
                            pattern="[^0-9]+"
                            data-no-digits="1"
                            title="No se permiten números en el apellido"
                            value="<?php echo htmlspecialchars($_POST['apellido_tutor'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                        >

                    </div>

                </div>


                <div class="form-grid">

                    <div class="form-group">

                        <label>DNI del tutor</label>

                        <input
                            type="text"
                            name="dni_tutor"
                            placeholder="8 dígitos sin puntos"
                            inputmode="numeric"
                            pattern="[0-9]{8}"
                            minlength="8"
                            maxlength="8"
                            data-only-digits="1"
                            title="Ingresá exactamente 8 números sin puntos"
                            value="<?php echo htmlspecialchars($_POST['dni_tutor'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                        >

                    </div>


                    <div class="form-group">

                        <label>Teléfono</label>

                        <input
                            type="tel"
                            name="telefono"
                            placeholder="Ej: 11 4567-8910 o +54 11 45678910"
                            inputmode="tel"
                            pattern="[0-9+\-\s()]{8,25}"
                            minlength="8"
                            maxlength="25"
                            data-phone="1"
                            title="Ingresá entre 8 y 15 dígitos (se permiten +, -, espacios y paréntesis)"
                            value="<?php echo htmlspecialchars($_POST['telefono'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                        >

                    </div>

                </div>


                <div class="form-group">

                    <label>Dirección</label>

                    <input
                        type="text"
                        name="direccion"
                        maxlength="200"
                        value="<?php echo htmlspecialchars($_POST['direccion'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                    >

                </div>


                <div class="form-group">

                    <label>Parentesco</label>

                    <?php $parentescoPostSel = trim((string)($_POST['parentesco'] ?? 'Madre')); ?>
                    <select name="parentesco">

                        <option value="Madre" <?php echo $parentescoPostSel === 'Madre' ? 'selected' : ''; ?>>
                            Madre
                        </option>

                        <option value="Padre" <?php echo $parentescoPostSel === 'Padre' ? 'selected' : ''; ?>>
                            Padre
                        </option>

                        <option value="Tutor Legal" <?php echo $parentescoPostSel === 'Tutor Legal' ? 'selected' : ''; ?>>
                            Tutor Legal
                        </option>

                        <option value="Otro" <?php echo $parentescoPostSel === 'Otro' ? 'selected' : ''; ?>>
                            Otro
                        </option>

                    </select>

                </div>

            </div>


            <button
                type="submit"
                name="guardar"
                class="btn-guardar"
            >
                Guardar Alumno
            </button>

        </form>

    </div>

</div>


<script>
(function () {
    const fechaNacInput = document.getElementById("fecha_nacimiento_alumno");
    const checkTutor = document.getElementById("agregar_tutor_check");
    const hiddenTutor = document.getElementById("agregar_tutor_forzado");
    const labelTutor = document.getElementById("agregar_tutor_label");
    const avisoEdad = document.getElementById("aviso_edad_tutor");
    const tutorSection = document.getElementById("tutor_section");

    function calcularEdad(fechaStr) {
        if (!fechaStr || !/^\d{4}-\d{2}-\d{2}$/.test(fechaStr)) return null;
        const partes = fechaStr.split("-").map(Number);
        const hoy = new Date();
        let edad = hoy.getFullYear() - partes[0];
        const m = (hoy.getMonth() + 1) - partes[1];
        if (m < 0 || (m === 0 && hoy.getDate() < partes[2])) {
            edad--;
        }
        return edad;
    }

    function aplicarVisibilidadTutor(mostrar) {
        const inputs = tutorSection.querySelectorAll("input, select");
        if (mostrar) {
            tutorSection.classList.add("visible");
            inputs.forEach(function (el) { el.required = true; });
        } else {
            tutorSection.classList.remove("visible");
            inputs.forEach(function (el) { el.required = false; });
        }
    }

    function evaluarEdadAlumno() {
        const edad = calcularEdad(fechaNacInput ? fechaNacInput.value : "");
        if (edad === null || isNaN(edad)) {
            avisoEdad.style.display = "none";
            checkTutor.disabled = false;
            hiddenTutor.disabled = true;
            labelTutor.textContent = "Agregar tutor (obligatorio si el alumno es menor de 18 años)";
            aplicarVisibilidadTutor(checkTutor.checked);
            return;
        }

        if (edad < 18) {
            checkTutor.checked = true;
            checkTutor.disabled = true;
            hiddenTutor.disabled = false;
            labelTutor.textContent = "Agregar tutor (obligatorio: alumno menor de 18 años)";
            avisoEdad.className = "alert-info";
            avisoEdad.textContent = "Alumno menor de 18 años (" + edad + " años): es obligatorio registrar un Padre / Tutor responsable.";
            avisoEdad.style.display = "block";
            aplicarVisibilidadTutor(true);
        } else {
            checkTutor.disabled = false;
            hiddenTutor.disabled = true;
            labelTutor.textContent = "Agregar tutor (opcional para alumnos mayores de 18 años)";
            avisoEdad.className = "alert-info";
            avisoEdad.textContent = "Alumno mayor de 18 años (" + edad + " años): podés darlo de alta con o sin tutor.";
            avisoEdad.style.display = "block";
            aplicarVisibilidadTutor(checkTutor.checked);
        }
    }

    if (checkTutor) {
        checkTutor.addEventListener("change", function () {
            aplicarVisibilidadTutor(this.checked);
        });
    }

    if (fechaNacInput) {
        fechaNacInput.addEventListener("change", evaluarEdadAlumno);
        fechaNacInput.addEventListener("input", evaluarEdadAlumno);
    }

    document.addEventListener("DOMContentLoaded", evaluarEdadAlumno);
    evaluarEdadAlumno();
})();
</script>

</body>

</html>