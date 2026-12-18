<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/validacion_helper.php");
require_once("../includes/permisos_helper.php");

/*
 * Los tres roles pueden crear tutores.
 */
protegerRol(["Administrador", "Directivo", "Preceptor"]);
requerirPermiso($conn, 'crear_tutor');

$rolActual = $_SESSION["rol"];
$usuarioActualId = (int)($_SESSION["usuario_id"] ?? 0);
$cursoIdsPreceptor = [];
if ($rolActual === "Preceptor") {
    $cursosPrec = obtenerCursosDePreceptor($conn, $usuarioActualId);
    $cursoIdsPreceptor = array_map(fn($c) => (int)$c['id'], $cursosPrec);
}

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
    $autorizado_retiro = 1;


    /*
     * Validaciones básicas: todos los campos son obligatorios.
     */
    if (
        $username === "" ||
        $password === "" ||
        $email === "" ||
        $nombre === "" ||
        $apellido === "" ||
        $dni === "" ||
        $telefono === "" ||
        $direccion === "" ||
        $alumno_id <= 0 ||
        $parentesco === ""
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

    } elseif (!esTelefonoValido($telefono)) {

        $mensaje = "El teléfono debe contener solo números (entre 8 y 15 dígitos).";
        $tipo_mensaje = "error";

    } elseif (mb_strlen($direccion, 'UTF-8') > 200) {

        $mensaje = "La dirección no puede superar los 200 caracteres.";
        $tipo_mensaje = "error";

    } elseif (!esParentescoValido($parentesco)) {

        $mensaje = "El parentesco seleccionado no es válido.";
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
             * Comprobar que el alumno exista, esté activo y (si es Preceptor) pertenezca a sus cursos a cargo.
             */
            if ($alumno_id > 0) {
                if ($rolActual === "Preceptor") {
                    if (count($cursoIdsPreceptor) === 0) {
                        throw new Exception("No tenés cursos asignados para vincular tutores.");
                    }
                    $phPrec = implode(',', array_fill(0, count($cursoIdsPreceptor), '?'));
                    $typesPrec = 'i' . str_repeat('i', count($cursoIdsPreceptor));
                    $paramsPrec = array_merge([$alumno_id], $cursoIdsPreceptor);
                    $stmt = mysqli_prepare(
                        $conn,
                        "SELECT a.id
                         FROM alumnos a
                         INNER JOIN usuarios u ON u.id = a.usuario_id
                         INNER JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
                         WHERE a.id = ? AND a.estado = 'Activo' AND u.activo = 1 AND ac.curso_id IN ($phPrec)
                         LIMIT 1"
                    );
                    mysqli_stmt_bind_param($stmt, $typesPrec, ...$paramsPrec);
                } else {
                    $stmt = mysqli_prepare(
                        $conn,
                        "SELECT a.id
                         FROM alumnos a
                         INNER JOIN usuarios u ON u.id = a.usuario_id
                         WHERE a.id = ? AND a.estado = 'Activo' AND u.activo = 1
                         LIMIT 1"
                    );
                    mysqli_stmt_bind_param($stmt, "i", $alumno_id);
                }

                mysqli_stmt_execute($stmt);
                $resultadoAlumno = mysqli_stmt_get_result($stmt);

                if (!$resultadoAlumno || mysqli_num_rows($resultadoAlumno) === 0) {
                    mysqli_stmt_close($stmt);
                    throw new Exception(
                        $rolActual === "Preceptor"
                            ? "El alumno seleccionado no está activo o no pertenece a tus cursos a cargo."
                            : "El alumno seleccionado no existe o no está activo."
                    );
                }

                mysqli_stmt_close($stmt);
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
if ($_SERVER["REQUEST_METHOD"] !== "POST" && $mensaje === "" && isset($_GET["ok"]) && $_GET["ok"] == "1") {

    $mensaje = "Tutor creado exitosamente.";
    $tipo_mensaje = "success";
}


/*
 * Obtener solo el listado liviano de cursos con conteo de alumnos activos (sin volcar todos los alumnos al HTML).
 */
$cursosFiltroTutor = [];
if ($rolActual === "Preceptor") {
    if (count($cursoIdsPreceptor) > 0) {
        $phList = implode(',', array_fill(0, count($cursoIdsPreceptor), '?'));
        $tList = str_repeat('i', count($cursoIdsPreceptor));
        $stmtCurList = mysqli_prepare(
            $conn,
            "SELECT c.id AS curso_id, c.anio, c.division, c.especialidad, c.ciclo_lectivo,
                    COUNT(DISTINCT a.id) AS cantidad
             FROM alumnos a
             INNER JOIN usuarios u ON u.id = a.usuario_id
             INNER JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
             INNER JOIN cursos c ON c.id = ac.curso_id
             WHERE a.estado = 'Activo' AND u.activo = 1 AND ac.curso_id IN ($phList)
             GROUP BY c.id, c.anio, c.division, c.especialidad, c.ciclo_lectivo
             ORDER BY c.anio, c.division"
        );
        if ($stmtCurList) {
            mysqli_stmt_bind_param($stmtCurList, $tList, ...$cursoIdsPreceptor);
            mysqli_stmt_execute($stmtCurList);
            $cursosRes = mysqli_stmt_get_result($stmtCurList);
            while ($cursosRes && ($row = mysqli_fetch_assoc($cursosRes))) {
                $cid = (int)$row['curso_id'];
                $cursosFiltroTutor[$cid] = [
                    'id' => $cid,
                    'label' => formatearCurso($row['anio'], $row['division']) . ' - ' . $row['especialidad'] . ' (' . (int)$row['ciclo_lectivo'] . ')',
                    'cantidad' => (int)$row['cantidad'],
                ];
            }
            mysqli_stmt_close($stmtCurList);
        }
    }
} else {
    $cursosRes = mysqli_query(
        $conn,
        "SELECT
            COALESCE(c.id, 0) AS curso_id,
            c.anio,
            c.division,
            c.especialidad,
            c.ciclo_lectivo,
            COUNT(DISTINCT a.id) AS cantidad
         FROM alumnos a
         INNER JOIN usuarios u ON u.id = a.usuario_id
         LEFT JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
         LEFT JOIN cursos c ON c.id = ac.curso_id
         WHERE a.estado = 'Activo'
           AND u.activo = 1
         GROUP BY COALESCE(c.id, 0), c.anio, c.division, c.especialidad, c.ciclo_lectivo
         ORDER BY c.anio, c.division"
    );
    while ($cursosRes && ($row = mysqli_fetch_assoc($cursosRes))) {
        $cid = (int)$row['curso_id'];
        $cursosFiltroTutor[$cid] = [
            'id' => $cid,
            'label' => $cid > 0
                ? (formatearCurso($row['anio'], $row['division']) . ' - ' . $row['especialidad'] . ' (' . (int)$row['ciclo_lectivo'] . ')')
                : 'Sin curso asignado',
            'cantidad' => (int)$row['cantidad'],
        ];
    }
}

$alumnoSeleccionadoPost = (int)($_POST["alumno_id"] ?? 0);
$cursoSeleccionadoInicial = (isset($_POST["curso_filtro"]) && $_POST["curso_filtro"] !== "")
    ? (int)$_POST["curso_filtro"]
    : -1;
if ($cursoSeleccionadoInicial === -1 && count($cursosFiltroTutor) === 1) {
    $primero = reset($cursosFiltroTutor);
    $cursoSeleccionadoInicial = (int)$primero['id'];
}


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
        href="../css/style.css?v=20261218a"
    >

    <link
        rel="stylesheet"
        href="../css/crear_tutor.css?v=20261218a"
    >

</head>

<body>

<div class="container">

    <?php include($sidebar); ?>


    <div class="main">

        <div class="page-header">
            <h1>Crear Tutor</h1>
            <p>Registrá un padre o tutor responsable y vinculalo a un alumno existente. Todos los campos son obligatorios.</p>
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
                            minlength="3"
                            maxlength="50"
                            pattern="[A-Za-z0-9._-]{3,50}"
                            data-username="1"
                            title="3 a 50 caracteres sin espacios"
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
                            minlength="6"
                            maxlength="100"
                            title="Mínimo 6 caracteres"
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
                            pattern="[^0-9]+"
                            data-no-digits="1"
                            title="No se permiten números en el nombre"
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
                            pattern="[^0-9]+"
                            data-no-digits="1"
                            title="No se permiten números en el apellido"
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
                            placeholder="8 dígitos sin puntos"
                            inputmode="numeric"
                            pattern="[0-9]{8}"
                            minlength="8"
                            maxlength="8"
                            data-only-digits="1"
                            title="Ingresá exactamente 8 números sin puntos"
                            required
                            value="<?php echo htmlspecialchars(
                                $_POST["dni"] ?? "",
                                ENT_QUOTES,
                                "UTF-8"
                            ); ?>"
                        >

                    </div>


                    <div class="form-group">

                        <label>
                            Teléfono
                            <span class="req">*</span>
                        </label>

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
                            required
                            value="<?php echo htmlspecialchars(
                                $_POST["telefono"] ?? "",
                                ENT_QUOTES,
                                "UTF-8"
                            ); ?>"
                        >

                    </div>

                </div>


                <div class="form-group">

                    <label>
                        Dirección
                        <span class="req">*</span>
                    </label>

                    <input
                        type="text"
                        name="direccion"
                        maxlength="200"
                        required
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
                </h3>

                <div class="form-grid">
                    <div class="form-group">
                        <label for="filtro_curso_tutor">
                            1. Curso del alumno
                            <span class="req">*</span>
                        </label>
                        <select id="filtro_curso_tutor" name="curso_filtro" required>
                            <option value="">Seleccionar curso primero...</option>
                            <?php foreach ($cursosFiltroTutor as $cf): ?>
                                <option
                                    value="<?php echo (int)$cf['id']; ?>"
                                    <?php echo ($cursoSeleccionadoInicial >= 0 && $cursoSeleccionadoInicial === (int)$cf['id']) ? 'selected' : ''; ?>
                                >
                                    <?php echo htmlspecialchars($cf['label'] . ' (' . $cf['cantidad'] . ')', ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="alumno_id_tutor">
                            2. Alumno
                            <span class="req">*</span>
                        </label>
                        <select id="alumno_id_tutor" name="alumno_id" required <?php echo $cursoSeleccionadoInicial < 0 ? 'disabled' : ''; ?>>
                            <option value="">
                                <?php echo $cursoSeleccionadoInicial < 0 ? 'Primero seleccioná un curso...' : 'Cargando alumnos...'; ?>
                            </option>
                        </select>
                    </div>
                </div>


                <div class="form-grid">


                    <div class="form-group">

                        <label>
                            Parentesco
                            <span class="req">*</span>
                        </label>

                        <select name="parentesco" required>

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

<script>
(function () {
    const cursoSel = document.getElementById('filtro_curso_tutor');
    const alumnoSel = document.getElementById('alumno_id_tutor');
    const alumnoInicial = <?php echo (int)$alumnoSeleccionadoPost; ?>;
    const cachePorCurso = {};

    function pintarSelectAlumnos(items, preseleccionId) {
        alumnoSel.innerHTML = '';
        if (!items || items.length === 0) {
            alumnoSel.disabled = true;
            alumnoSel.add(new Option('No hay alumnos activos en este curso', ''));
            return;
        }
        alumnoSel.disabled = false;
        alumnoSel.add(new Option('Seleccionar alumno...', ''));
        items.forEach(a => {
            const opt = new Option(a.label, String(a.id));
            if (preseleccionId && Number(a.id) === Number(preseleccionId)) {
                opt.selected = true;
            }
            alumnoSel.add(opt);
        });
    }

    function poblarAlumnosPorCurso(preseleccionId) {
        if (!cursoSel || !alumnoSel) return;
        const cid = cursoSel.value;
        alumnoSel.innerHTML = '';

        if (cid === '') {
            alumnoSel.disabled = true;
            alumnoSel.add(new Option('Primero seleccioná un curso...', ''));
            return;
        }

        if (cachePorCurso[cid]) {
            pintarSelectAlumnos(cachePorCurso[cid], preseleccionId);
            return;
        }

        alumnoSel.disabled = true;
        alumnoSel.add(new Option('Cargando alumnos...', ''));
        const qs = cid === '0' ? 'sin_curso=1&limit=120' : ('curso_id=' + encodeURIComponent(cid) + '&limit=120');
        fetch('../api/buscar_alumnos.php?' + qs, { credentials: 'same-origin' })
            .then(r => r.ok ? r.json() : { items: [] })
            .then(data => {
                const items = Array.isArray(data.items) ? data.items : [];
                cachePorCurso[cid] = items;
                if (cursoSel.value === cid) {
                    pintarSelectAlumnos(items, preseleccionId);
                }
            })
            .catch(() => {
                alumnoSel.innerHTML = '';
                alumnoSel.disabled = true;
                alumnoSel.add(new Option('Error al cargar alumnos. Reintentá.', ''));
            });
    }

    if (cursoSel) {
        cursoSel.addEventListener('change', function () {
            poblarAlumnosPorCurso(0);
        });
        if (cursoSel.value !== '') {
            poblarAlumnosPorCurso(alumnoInicial);
        }
    }
})();
</script>
</body>

</html>