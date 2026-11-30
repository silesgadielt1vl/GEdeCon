<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");

/*
 * Solo Administradores y Directivos pueden crear cursos.
 */
protegerRol(["Administrador", "Directivo"]);

$rol = $_SESSION["rol"];

$base = ($rol === "Administrador")
    ? "../admin/"
    : "../directivo/";

$mensaje = "";
$tipo_mensaje = "";


/*
 * Procesar creación del curso.
 */
if (isset($_POST["guardar"])) {

    $anio = (int)($_POST["anio"] ?? 0);
    $division = (int)($_POST["division"] ?? 0);
    $especialidad = trim($_POST["especialidad"] ?? "");
    $ciclo_lectivo = (int)($_POST["ciclo_lectivo"] ?? 0);
    $preceptor_id = (int)($_POST["preceptor_titular_id"] ?? 0);

    /*
     * Validaciones básicas.
     */
    if (
        $anio <= 0 ||
        $division <= 0 ||
        $especialidad === "" ||
        $ciclo_lectivo <= 0 ||
        $preceptor_id <= 0
    ) {

        $mensaje = "Complete todos los campos obligatorios.";
        $tipo_mensaje = "error";

    } else {

        /*
         * Verificamos que el usuario seleccionado realmente
         * sea un preceptor activo.
         */
        $stmtPreceptor = mysqli_prepare(
            $conn,
            "SELECT u.id
             FROM usuarios u
             INNER JOIN roles r ON u.rol_id = r.id
             WHERE u.id = ?
               AND r.nombre = 'Preceptor'
               AND u.activo = 1
             LIMIT 1"
        );

        mysqli_stmt_bind_param(
            $stmtPreceptor,
            "i",
            $preceptor_id
        );

        mysqli_stmt_execute($stmtPreceptor);

        $resultadoPreceptor = mysqli_stmt_get_result($stmtPreceptor);

        if (mysqli_num_rows($resultadoPreceptor) === 0) {

            $mensaje = "El preceptor seleccionado no es válido o está inactivo.";
            $tipo_mensaje = "error";

        } else {

            mysqli_stmt_close($stmtPreceptor);

            /*
             * Comprobar si ya existe el curso.
             */
            $stmtCheck = mysqli_prepare(
                $conn,
                "SELECT id
                 FROM cursos
                 WHERE anio = ?
                   AND division = ?
                   AND especialidad = ?
                   AND ciclo_lectivo = ?
                 LIMIT 1"
            );

            mysqli_stmt_bind_param(
                $stmtCheck,
                "iisi",
                $anio,
                $division,
                $especialidad,
                $ciclo_lectivo
            );

            mysqli_stmt_execute($stmtCheck);

            $resultadoCheck = mysqli_stmt_get_result($stmtCheck);

            if (mysqli_num_rows($resultadoCheck) > 0) {

                $mensaje = "Ya existe un curso con ese año, división y especialidad en el ciclo lectivo $ciclo_lectivo.";
                $tipo_mensaje = "error";

                mysqli_stmt_close($stmtCheck);

            } else {

                mysqli_stmt_close($stmtCheck);

                /*
                 * La creación del curso y la asignación del
                 * preceptor forman una sola operación.
                 *
                 * Si una de las dos falla, hacemos rollback.
                 */
                mysqli_begin_transaction($conn);

                try {

                    /*
                     * 1. Crear el curso.
                     *
                     * preceptor_titular_id ya NO existe en cursos.
                     */
                    $stmtCurso = mysqli_prepare(
                        $conn,
                        "INSERT INTO cursos
                            (anio, division, especialidad, ciclo_lectivo, activo)
                         VALUES (?, ?, ?, ?, TRUE)"
                    );

                    mysqli_stmt_bind_param(
                        $stmtCurso,
                        "iisi",
                        $anio,
                        $division,
                        $especialidad,
                        $ciclo_lectivo
                    );

                    if (!mysqli_stmt_execute($stmtCurso)) {
                        throw new Exception(
                            "Error al crear el curso: " .
                            mysqli_stmt_error($stmtCurso)
                        );
                    }

                    /*
                     * ID del curso recién creado.
                     */
                    $curso_id = mysqli_insert_id($conn);

                    mysqli_stmt_close($stmtCurso);


                    /*
                     * 2. Asignar el preceptor al curso.
                     */
                    $usuarioAsignador = $_SESSION["usuario_id"];

                    $stmtAsignacion = mysqli_prepare(
                        $conn,
                        "INSERT INTO asignaciones_preceptores
                            (
                                curso_id,
                                preceptor_id,
                                tipo,
                                fecha_inicio,
                                fecha_fin,
                                activo,
                                asignado_por_usuario_id
                            )
                         VALUES
                            (?, ?, 'Titular', CURDATE(), NULL, TRUE, ?)"
                    );

                    mysqli_stmt_bind_param(
                        $stmtAsignacion,
                        "iii",
                        $curso_id,
                        $preceptor_id,
                        $usuarioAsignador
                    );

                    if (!mysqli_stmt_execute($stmtAsignacion)) {
                        throw new Exception(
                            "Error al asignar el preceptor: " .
                            mysqli_stmt_error($stmtAsignacion)
                        );
                    }

                    mysqli_stmt_close($stmtAsignacion);


                    /*
                     * Si llegamos hasta acá, ambas operaciones
                     * fueron exitosas.
                     */
                    registrarAuditoria($conn, 'CREAR_CURSO', 'cursos', $curso_id, "Curso {$anio}° {$division}ª $especialidad ($ciclo_lectivo) asignado a preceptor #$preceptor_id");
                    mysqli_commit($conn);

                    header("Location: " . basename($_SERVER["PHP_SELF"]) . "?ok=1");
                    exit;

                } catch (Exception $e) {

                    /*
                     * Si algo falló, deshacemos todas las
                     * operaciones realizadas durante la transacción.
                     */
                    mysqli_rollback($conn);

                    $mensaje = $e->getMessage();
                    $tipo_mensaje = "error";
                }
            }
        }
    }
}


/*
 * Mensaje después de crear correctamente el curso.
 */
if (isset($_GET["ok"]) && $_GET["ok"] == 1) {

    $mensaje = "Curso creado exitosamente.";
    $tipo_mensaje = "success";
}


/*
 * Obtener preceptores activos.
 */
$preceptores = mysqli_query(
    $conn,
    "SELECT
        u.id,
        u.nombre,
        u.apellido
     FROM usuarios u
     INNER JOIN roles r ON u.rol_id = r.id
     WHERE r.nombre = 'Preceptor'
       AND u.activo = 1
     ORDER BY u.apellido, u.nombre"
);

if (!$preceptores) {
    $mensaje = "No se pudieron cargar los preceptores.";
    $tipo_mensaje = "error";
}


$sidebar = ($rol === "Administrador")
    ? "../includes/sidebar_admin.php"
    : "../includes/sidebar_directivo.php";

?>

<!DOCTYPE html>
<html lang="es">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Crear Curso</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261130b"
    >

    <link
        rel="stylesheet"
        href="../css/crear_curso.css"
    >

</head>

<body>

<div class="container">

    <?php include($sidebar); ?>

    <div class="main">

        <div class="page-header">
            <h1>Crear Curso</h1>
            <p>Registrá un nuevo curso, su especialidad, ciclo lectivo y preceptor titular a cargo.</p>
        </div>

        <?php if ($mensaje): ?>

            <div class="alert-<?php echo htmlspecialchars($tipo_mensaje); ?>">
                <?php echo htmlspecialchars($mensaje); ?>
            </div>

        <?php endif; ?>


        <div class="form-card">

            <form method="POST">
    <?php echo csrfField(); ?>

                <div class="form-grid">

                    <div class="form-group">

                        <label>Año</label>

                        <select name="anio" required>

                            <option value="">
                                Seleccionar
                            </option>

                            <?php for ($i = 1; $i <= 7; $i++): ?>

                                <option value="<?php echo $i; ?>">

                                    <?php echo $i; ?>°

                                </option>

                            <?php endfor; ?>

                        </select>

                    </div>


                    <div class="form-group">

                        <label>División</label>

                        <select name="division" required>

                            <option value="">
                                Seleccionar
                            </option>

                            <?php for ($i = 1; $i <= 5; $i++): ?>

                                <option value="<?php echo $i; ?>">

                                    <?php echo $i; ?>

                                </option>

                            <?php endfor; ?>

                        </select>

                    </div>

                </div>


                <div class="form-group">

                    <label>Especialidad</label>

                    <select name="especialidad" required>

                        <option value="">
                            Seleccionar
                        </option>

                        <option value="Programación">
                            Programación
                        </option>

                        <option value="Electrónica">
                            Electrónica
                        </option>

                        <option value="Ciclo Básico">
                            Ciclo Básico
                        </option>

                    </select>

                </div>


                <div class="form-group">

                    <label>Ciclo Lectivo</label>

                    <select name="ciclo_lectivo" required>

                        <option value="">
                            Seleccionar
                        </option>

                        <?php

                        $anio_actual = (int)date("Y");

                        for (
                            $y = $anio_actual - 1;
                            $y <= $anio_actual + 1;
                            $y++
                        ):

                        ?>

                            <option
                                value="<?php echo $y; ?>"
                                <?php
                                if ($y == $anio_actual) {
                                    echo "selected";
                                }
                                ?>
                            >

                                <?php echo $y; ?>

                            </option>

                        <?php endfor; ?>

                    </select>

                </div>


                <div class="form-group">

                    <label>Preceptor Titular</label>

                    <select
                        name="preceptor_titular_id"
                        required
                    >

                        <option value="">
                            Seleccionar preceptor
                        </option>

                        <?php while ($p = mysqli_fetch_assoc($preceptores)): ?>

                            <option value="<?php echo $p["id"]; ?>">

                                <?php
                                echo htmlspecialchars(
                                    $p["apellido"] . ", " . $p["nombre"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>

                            </option>

                        <?php endwhile; ?>

                    </select>

                </div>


                <button
                    type="submit"
                    name="guardar"
                    class="btn"
                >
                    Guardar Curso
                </button>

            </form>

        </div>

    </div>

</div>

</body>
</html>