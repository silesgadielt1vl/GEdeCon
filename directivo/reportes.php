<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");

/*
 * Solamente Administradores y Directivos pueden acceder.
 */
protegerRol(["Administrador", "Directivo"]);

$rolActual = $_SESSION["rol"];

$tipo = $_GET["tipo"] ?? "alumnos";
$curso_id = (int)($_GET["curso_id"] ?? 0);

$mensaje = "";
$tipo_mensaje = "";


/*
 * Obtener cursos activos.
 */
$cursos = mysqli_query(
    $conn,
    "SELECT
        id,
        anio,
        division,
        especialidad,
        ciclo_lectivo
     FROM cursos
     WHERE activo = 1
     ORDER BY anio, division"
);


/*
 * Variables para resultados.
 */
$resultado = null;


/*
 * REPORTE DE ALUMNOS
 *
 * Utilizamos la vista:
 * vw_resumen_asistencia_alumno
 */
if ($tipo === "alumnos") {

    $sql = "
        SELECT
            v.alumno_id,
            v.nombre,
            v.apellido,
            v.legajo,
            v.registros_asistencia,
            v.faltas_acumuladas,
            v.ausencias,
            v.llegadas_tarde,
            v.registros_justificados
        FROM vw_resumen_asistencia_alumno v
    ";

    /*
     * Si se seleccionó un curso,
     * filtramos los alumnos pertenecientes
     * a ese curso actual.
     */
    if ($curso_id > 0) {

        $sql .= "
            INNER JOIN vw_curso_actual_alumno ca
                ON ca.alumno_id = v.alumno_id
            WHERE ca.curso_id = ?
        ";

        $sql .= "
            ORDER BY v.apellido, v.nombre
        ";

        $stmt = mysqli_prepare($conn, $sql);

        if ($stmt) {

            mysqli_stmt_bind_param(
                $stmt,
                "i",
                $curso_id
            );

            mysqli_stmt_execute($stmt);

            $resultado = mysqli_stmt_get_result($stmt);

        }

    } else {

        $sql .= "
            ORDER BY v.apellido, v.nombre
        ";

        $resultado = mysqli_query($conn, $sql);
    }
}


/*
 * REPORTE DE INASISTENCIAS
 */
elseif ($tipo === "inasistencias") {

    $sql = "
        SELECT
            v.alumno_id,
            v.nombre,
            v.apellido,
            v.legajo,
            v.faltas_acumuladas,
            v.ausencias,
            v.llegadas_tarde
        FROM vw_resumen_asistencia_alumno v
        WHERE v.faltas_acumuladas > 0
    ";

    if ($curso_id > 0) {

        $sql .= "
            AND v.alumno_id IN (
                SELECT alumno_id
                FROM vw_curso_actual_alumno
                WHERE curso_id = ?
            )
        ";

        $sql .= "
            ORDER BY v.faltas_acumuladas DESC
        ";

        $stmt = mysqli_prepare($conn, $sql);

        if ($stmt) {

            mysqli_stmt_bind_param(
                $stmt,
                "i",
                $curso_id
            );

            mysqli_stmt_execute($stmt);

            $resultado = mysqli_stmt_get_result($stmt);
        }

    } else {

        $sql .= "
            ORDER BY v.faltas_acumuladas DESC
        ";

        $resultado = mysqli_query($conn, $sql);
    }
}


/*
 * REPORTE DE LLEGADAS TARDE
 */
elseif ($tipo === "tardanzas") {

    $sql = "
        SELECT
            v.alumno_id,
            v.nombre,
            v.apellido,
            v.legajo,
            v.llegadas_tarde,
            v.faltas_acumuladas
        FROM vw_resumen_asistencia_alumno v
        WHERE v.llegadas_tarde > 0
    ";

    if ($curso_id > 0) {

        $sql .= "
            AND v.alumno_id IN (
                SELECT alumno_id
                FROM vw_curso_actual_alumno
                WHERE curso_id = ?
            )
        ";

        $sql .= "
            ORDER BY v.llegadas_tarde DESC
        ";

        $stmt = mysqli_prepare($conn, $sql);

        if ($stmt) {

            mysqli_stmt_bind_param(
                $stmt,
                "i",
                $curso_id
            );

            mysqli_stmt_execute($stmt);

            $resultado = mysqli_stmt_get_result($stmt);
        }

    } else {

        $sql .= "
            ORDER BY v.llegadas_tarde DESC
        ";

        $resultado = mysqli_query($conn, $sql);
    }
}


/*
 * Guardar en la tabla reportes que se generó
 * una consulta.
 */
if ($_SERVER["REQUEST_METHOD"] === "GET" && isset($_GET["generar"])) {

    $tipoBD = "Asistencia Alumno";

    if ($tipo === "inasistencias") {
        $tipoBD = "Inasistencias";
    }

    if ($tipo === "tardanzas") {
        $tipoBD = "Llegadas Tarde";
    }

    $parametros = json_encode([
        "tipo" => $tipo,
        "curso_id" => $curso_id
    ]);

    $usuario_id = (int)$_SESSION["id"];
    $curso_id_nullable = ($curso_id > 0) ? $curso_id : null;

    $stmtReporte = mysqli_prepare(
        $conn,
        "INSERT INTO reportes
        (
            tipo,
            generado_por_usuario_id,
            curso_id,
            parametros
        )
        VALUES (?, ?, ?, ?)"
    );

    if ($stmtReporte) {

        mysqli_stmt_bind_param(
            $stmtReporte,
            "siis",
            $tipoBD,
            $usuario_id,
            $curso_id_nullable,
            $parametros
        );

        if (mysqli_stmt_execute($stmtReporte)) {
            $repId = mysqli_insert_id($conn);
            registrarAuditoria($conn, 'GENERAR_REPORTE', 'reportes', $repId, "Reporte $tipoBD (curso_id=" . ($curso_id_nullable ?? 'Todos') . ")");
            $mensaje = "Reporte generado correctamente.";
            $tipo_mensaje = "success";
        } else {
            $mensaje = "Error al registrar el reporte: " . mysqli_stmt_error($stmtReporte);
            $tipo_mensaje = "error";
        }

        mysqli_stmt_close($stmtReporte);
    }
}


/*
 * Exportación CSV compatible con Excel (UTF-8 con BOM)
 */
if (isset($_GET["export"]) && $_GET["export"] === "csv" && $resultado) {
    $fname = "reporte_" . preg_replace('/[^a-zA-Z0-9_-]/', '_', $tipo) . "_" . date("Ymd") . ".csv";
    header("Content-Type: text/csv; charset=utf-8");
    header("Content-Disposition: attachment; filename=\"" . $fname . "\"");
    echo "\xEF\xBB\xBF";
    $out = fopen("php://output", "w");
    $primera = true;
    while ($fila = mysqli_fetch_assoc($resultado)) {
        if ($primera) {
            fputcsv($out, array_keys($fila), ";");
            $primera = false;
        }
        fputcsv($out, array_values($fila), ";");
    }
    fclose($out);
    exit;
}

/*
 * Sidebar según el rol.
 */
if ($rolActual === "Administrador") {

    $sidebar = "../includes/sidebar_admin.php";

} else {

    $sidebar = "../includes/sidebar_directivo.php";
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

    <title>Reportes</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261130b"
    >

</head>

<body>

<div class="container">

    <?php include($sidebar); ?>


    <div class="main">

        <div class="page-header">
            <h1>Reportes</h1>
            <p>Consulte el resumen institucional de asistencias, inasistencias y llegadas tarde por curso.</p>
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


        <div class="info-box">

            <h2>Generar reporte</h2>

            <p>
                Seleccione el tipo de información y el curso que desea consultar.
            </p>


            <form method="GET">

                <div class="form-grid">

                    <div class="form-group">

                        <label>
                            Tipo de reporte
                        </label>

                        <select name="tipo">

                            <option
                                value="alumnos"
                                <?php
                                if ($tipo === "alumnos") {
                                    echo "selected";
                                }
                                ?>
                            >
                                Resumen de asistencia
                            </option>

                            <option
                                value="inasistencias"
                                <?php
                                if ($tipo === "inasistencias") {
                                    echo "selected";
                                }
                                ?>
                            >
                                Inasistencias
                            </option>

                            <option
                                value="tardanzas"
                                <?php
                                if ($tipo === "tardanzas") {
                                    echo "selected";
                                }
                                ?>
                            >
                                Llegadas tarde
                            </option>

                        </select>

                    </div>


                    <div class="form-group">

                        <label>
                            Curso
                        </label>

                        <select name="curso_id">

                            <option value="0">
                                Todos los cursos
                            </option>


                            <?php while (
                                $curso = mysqli_fetch_assoc($cursos)
                            ): ?>

                                <option
                                    value="<?php echo (int)$curso["id"]; ?>"
                                    <?php
                                    if (
                                        $curso_id ===
                                        (int)$curso["id"]
                                    ) {
                                        echo "selected";
                                    }
                                    ?>
                                >

                                    <?php
                                    echo (int)$curso["anio"];
                                    ?>°

                                    <?php
                                    echo (int)$curso["division"];
                                    ?>ª

                                    -

                                    <?php
                                    echo htmlspecialchars(
                                        $curso["especialidad"] ?? "",
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                    -

                                    <?php
                                    echo (int)$curso["ciclo_lectivo"];
                                    ?>

                                </option>

                            <?php endwhile; ?>

                        </select>

                    </div>

                </div>


                <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:6px;">
                    <button type="submit" name="generar" value="1" class="btn">Generar Reporte</button>
                    <a href="?tipo=<?php echo urlencode($tipo); ?>&curso_id=<?php echo (int)$curso_id; ?>&export=csv" class="btn-secondary">Exportar CSV</a>
                </div>

            </form>

        </div>


        <?php if ($resultado): ?>

            <div class="card">
                <h2>Resultados del reporte</h2>
                <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>Alumno</th>

                            <th>Legajo</th>

                            <?php if ($tipo === "alumnos"): ?>

                                <th>Registros</th>
                                <th>Faltas</th>
                                <th>Ausencias</th>
                                <th>Llegadas tarde</th>
                                <th>Justificadas</th>

                            <?php elseif ($tipo === "inasistencias"): ?>

                                <th>Faltas acumuladas</th>
                                <th>Ausencias</th>
                                <th>Llegadas tarde</th>

                            <?php elseif ($tipo === "tardanzas"): ?>

                                <th>Llegadas tarde</th>
                                <th>Faltas acumuladas</th>

                            <?php endif; ?>

                        </tr>

                    </thead>


                    <tbody>

                    <?php if (mysqli_num_rows($resultado) > 0): ?>


                        <?php while (
                            $fila = mysqli_fetch_assoc($resultado)
                        ): ?>

                            <tr>

                                <td>

                                    <?php
                                    echo htmlspecialchars(
                                        $fila["apellido"] .
                                        ", " .
                                        $fila["nombre"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </td>


                                <td>

                                    <?php
                                    echo htmlspecialchars(
                                        $fila["legajo"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </td>


                                <?php if ($tipo === "alumnos"): ?>

                                    <td>
                                        <?php
                                        echo (int)$fila[
                                            "registros_asistencia"
                                        ];
                                        ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo $fila[
                                            "faltas_acumuladas"
                                        ];
                                        ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo $fila[
                                            "ausencias"
                                        ];
                                        ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo $fila[
                                            "llegadas_tarde"
                                        ];
                                        ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo $fila[
                                            "registros_justificados"
                                        ];
                                        ?>
                                    </td>


                                <?php elseif ($tipo === "inasistencias"): ?>

                                    <td>
                                        <?php
                                        echo $fila[
                                            "faltas_acumuladas"
                                        ];
                                        ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo $fila[
                                            "ausencias"
                                        ];
                                        ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo $fila[
                                            "llegadas_tarde"
                                        ];
                                        ?>
                                    </td>


                                <?php elseif ($tipo === "tardanzas"): ?>

                                    <td>
                                        <?php
                                        echo $fila[
                                            "llegadas_tarde"
                                        ];
                                        ?>
                                    </td>

                                    <td>
                                        <?php
                                        echo $fila[
                                            "faltas_acumuladas"
                                        ];
                                        ?>
                                    </td>

                                <?php endif; ?>

                            </tr>

                        <?php endwhile; ?>


                    <?php else: ?>

                        <tr>

                            <td
                                colspan="7"
                                style="text-align:center;"
                            >
                                No hay datos para el reporte seleccionado.
                            </td>

                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>
            </div>


        <?php endif; ?>


    </div>

</div>

</body>

</html>