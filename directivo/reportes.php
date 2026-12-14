<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/permisos_helper.php");
require_once("../includes/reporte_alumno_helper.php");

/*
 * Solamente Administradores y Directivos pueden acceder.
 */
protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'reportes');

$rolActual = $_SESSION["rol"];
$cfgInst = obtenerConfigInstitucional($conn);

$tiposPermitidosDir = ["alumnos", "inasistencias", "tardanzas", "alumno_individual"];
$tipo = $_GET["tipo"] ?? "alumnos";
if (!in_array($tipo, $tiposPermitidosDir, true)) {
    $tipo = "alumnos";
}
$curso_id = (int)($_GET["curso_id"] ?? 0);
$alumno_id = (int)($_GET["alumno_id"] ?? 0);

$minFechaReporte = date('Y-01-01');
$maxFechaReporte = date('Y-m-d');
$defaultDesde = $minFechaReporte;
$defaultHasta = $maxFechaReporte;

$fechaDesdeRaw = trim((string)($_GET['fecha_desde'] ?? ''));
$fechaHastaRaw = trim((string)($_GET['fecha_hasta'] ?? ''));
$fecha_desde = $fechaDesdeRaw !== '' ? $fechaDesdeRaw : $defaultDesde;
$fecha_hasta = $fechaHastaRaw !== '' ? $fechaHastaRaw : $defaultHasta;

$mensaje = "";
$tipo_mensaje = "";
$fechasValidas = true;

$esVerGuardado = (isset($_GET["ver"]) && $_GET["ver"] === "1" && !isset($_GET["generar"]));
$consultarReporte = isset($_GET["generar"])
    || $esVerGuardado
    || (isset($_GET["export"]) && $_GET["export"] === "csv")
    || ($tipo === "alumno_individual" && $alumno_id > 0);

if ($consultarReporte && ($fechaDesdeRaw !== '' || $fechaHastaRaw !== '')) {
    if (!esFechaValida($fecha_desde) || !esFechaValida($fecha_hasta)) {
        $fechasValidas = false;
        $mensaje = "Ingresá fechas válidas en formato AAAA-MM-DD.";
        $tipo_mensaje = "error";
    } elseif (!$esVerGuardado && ($fecha_desde < $minFechaReporte || $fecha_hasta < $minFechaReporte)) {
        $fechasValidas = false;
        $mensaje = "No se pueden generar reportes de años pasados. Solo se permiten fechas del ciclo lectivo actual (desde el 01/01/" . date('Y') . " hasta hoy).";
        $tipo_mensaje = "error";
    } elseif ($fecha_desde > $maxFechaReporte || $fecha_hasta > $maxFechaReporte) {
        $fechasValidas = false;
        $mensaje = "No se pueden generar reportes con fechas futuras.";
        $tipo_mensaje = "error";
    } elseif ($fecha_desde > $fecha_hasta) {
        $fechasValidas = false;
        $mensaje = "Rango de fechas inválido: la fecha 'Desde' no puede ser posterior a la fecha 'Hasta'.";
        $tipo_mensaje = "error";
    }
}
if (!$fechasValidas) {
    $fecha_desde = esFechaValida($fecha_desde) ? $fecha_desde : $defaultDesde;
    $fecha_hasta = esFechaValida($fecha_hasta) ? $fecha_hasta : $defaultHasta;
}

$listaAlumnosReporte = obtenerListaAlumnosParaReporte($conn);
$reporteIndividual = null;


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
 * REPORTE DE ALUMNOS (solo bajo demanda al pulsar Generar Reporte / Exportar)
 *
 * Utilizamos la vista:
 * vw_resumen_asistencia_alumno
 */
if ($consultarReporte && $fechasValidas && $tipo === "alumnos") {

    $sql = "
        SELECT
            v.alumno_id,
            v.nombre,
            v.apellido,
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
elseif ($consultarReporte && $fechasValidas && $tipo === "inasistencias") {

    $sql = "
        SELECT
            v.alumno_id,
            v.nombre,
            v.apellido,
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
elseif ($consultarReporte && $fechasValidas && $tipo === "tardanzas") {

    $sql = "
        SELECT
            v.alumno_id,
            v.nombre,
            v.apellido,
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
} elseif ($consultarReporte && $fechasValidas && $tipo === "alumno_individual") {
    if ($alumno_id > 0) {
        $reporteIndividual = obtenerReporteIndividualAlumno($conn, $alumno_id, $fecha_desde, $fecha_hasta, null);
        if (!$reporteIndividual) {
            $mensaje = "No se encontró el alumno seleccionado.";
            $tipo_mensaje = "error";
        }
    } elseif (isset($_GET["generar"])) {
        $mensaje = "Seleccioná un alumno para generar su reporte individual.";
        $tipo_mensaje = "error";
    }
}


/*
 * Guardar en la tabla reportes que se generó
 * una consulta.
 */
if ($_SERVER["REQUEST_METHOD"] === "GET" && isset($_GET["generar"]) && $tipo_mensaje !== "error") {

    $tipoBD = "Asistencia Alumno";

    if ($tipo === "inasistencias") {
        $tipoBD = "Inasistencias";
    } elseif ($tipo === "tardanzas") {
        $tipoBD = "Llegadas Tarde";
    } elseif ($consultarReporte && $fechasValidas && $tipo === "alumno_individual") {
        $tipoBD = "Reporte Individual";
    }

    $paramArr = [
        "tipo" => $tipo,
        "curso_id" => $curso_id,
    ];
    if ($tipo === "alumno_individual" && $reporteIndividual) {
        $paramArr["alumno_id"] = $alumno_id;
        $paramArr["alumno_nombre"] = $reporteIndividual["alumno"]["apellido"] . ", " . $reporteIndividual["alumno"]["nombre"];
        $paramArr["fecha_desde"] = $fecha_desde;
        $paramArr["fecha_hasta"] = $fecha_hasta;
        if ($curso_id <= 0 && !empty($reporteIndividual["alumno"]["curso_id"])) {
            $curso_id = (int)$reporteIndividual["alumno"]["curso_id"];
            $paramArr["curso_id"] = $curso_id;
        }
    }
    $parametros = json_encode($paramArr, JSON_UNESCAPED_UNICODE);

    $usuario_id = (int)($_SESSION["usuario_id"] ?? $_SESSION["id"] ?? 0);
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
            $extraLog = ($tipo === "alumno_individual" && $reporteIndividual)
                ? " — Alumno #{$alumno_id} (" . $paramArr["alumno_nombre"] . ", {$fecha_desde} a {$fecha_hasta})"
                : " (curso_id=" . ($curso_id_nullable ?? 'Todos') . ")";
            $tituloAuditoria = (stripos($tipoBD, 'Reporte') === 0) ? $tipoBD : "Reporte $tipoBD";
            registrarAuditoria($conn, 'GENERAR_REPORTE', 'reportes', $repId, $tituloAuditoria . $extraLog);
            $mensaje = "Reporte generado correctamente.";
            $tipo_mensaje = "success";
        } else {
            error_log("Error al registrar reporte en directivo/reportes.php: " . mysqli_stmt_error($stmtReporte));
            $mensaje = "No se pudo registrar el reporte. Intentá nuevamente.";
            $tipo_mensaje = "error";
        }

        mysqli_stmt_close($stmtReporte);
    }
}


/*
 * Exportación CSV compatible con Excel (UTF-8 con BOM)
 */
if (isset($_GET["export"]) && $_GET["export"] === "csv") {
    if ($tipo === "alumno_individual" && $reporteIndividual) {
        exportarCsvReporteIndividualAlumno($reporteIndividual);
    } elseif ($resultado) {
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
}

/*
 * Historial reciente de reportes generados: carga bajo demanda
 */
$buscarHistDir = trim($_GET["buscar_hist"] ?? "");
$verHistorialDir = ($buscarHistDir !== "" || (isset($_GET["ver_historial"]) && $_GET["ver_historial"] === "1"));
$historialReportes = [];
if ($verHistorialDir) {
    $whereHD = "";
    $typesHD = "";
    $paramsHD = [];
    if ($buscarHistDir !== "") {
        $whereHD = " WHERE (r.tipo LIKE ? OR r.parametros LIKE ? OR u.nombre LIKE ? OR u.apellido LIKE ? OR c.especialidad LIKE ?) ";
        $likeHD = "%" . $buscarHistDir . "%";
        array_push($paramsHD, $likeHD, $likeHD, $likeHD, $likeHD, $likeHD);
        $typesHD = "sssss";
    }
    $stmtHistDir = mysqli_prepare(
        $conn,
        "SELECT r.id, r.tipo, r.curso_id, r.parametros, r.fecha_generacion,
                u.nombre, u.apellido, ro.nombre AS rol,
                c.anio, c.division, c.especialidad
         FROM reportes r
         INNER JOIN usuarios u ON u.id = r.generado_por_usuario_id
         INNER JOIN roles ro ON ro.id = u.rol_id
         LEFT JOIN cursos c ON c.id = r.curso_id
         $whereHD
         ORDER BY r.fecha_generacion DESC, r.id DESC
         LIMIT 25"
    );
    if ($stmtHistDir) {
        if ($typesHD !== "") {
            mysqli_stmt_bind_param($stmtHistDir, $typesHD, ...$paramsHD);
        }
        mysqli_stmt_execute($stmtHistDir);
        $rHist = mysqli_stmt_get_result($stmtHistDir);
        while ($rHist && ($rowH = mysqli_fetch_assoc($rHist))) {
            $historialReportes[] = $rowH;
        }
        mysqli_stmt_close($stmtHistDir);
    }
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
        href="../css/style.css?v=20261214i"
    >

</head>

<body>

<div class="container">

    <?php include($sidebar); ?>


    <div class="main">

        <div class="page-header">
            <h1>Reportes</h1>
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


        <div class="info-box hide-on-print">

            <h2>Generar reporte</h2>


            <form method="GET" id="formReportesDir">

                <div class="form-grid">

                    <div class="form-group">

                        <label for="tipoReporteDir">
                            Tipo de reporte
                        </label>

                        <select name="tipo" id="tipoReporteDir">

                            <option value="alumnos" <?php echo $tipo === "alumnos" ? "selected" : ""; ?>>
                                Resumen de asistencia por curso
                            </option>

                            <option value="inasistencias" <?php echo $tipo === "inasistencias" ? "selected" : ""; ?>>
                                Inasistencias por curso
                            </option>

                            <option value="tardanzas" <?php echo $tipo === "tardanzas" ? "selected" : ""; ?>>
                                Llegadas tarde por curso
                            </option>

                            <option value="alumno_individual" <?php echo $tipo === "alumno_individual" ? "selected" : ""; ?>>
                                Reporte individual de un alumno
                            </option>

                        </select>

                    </div>


                    <div class="form-group">

                        <label for="cursoReporteDir">
                            Curso (opcional / filtro)
                        </label>

                        <select name="curso_id" id="cursoReporteDir">

                            <option value="0">
                                Todos los cursos
                            </option>


                            <?php while (
                                $curso = mysqli_fetch_assoc($cursos)
                            ): ?>

                                <option
                                    value="<?php echo (int)$curso["id"]; ?>"
                                    <?php echo $curso_id === (int)$curso["id"] ? "selected" : ""; ?>
                                >
                                    <?php echo (int)$curso["anio"]; ?>°
                                    <?php echo (int)$curso["division"]; ?>ª -
                                    <?php echo htmlspecialchars($curso["especialidad"] ?? "", ENT_QUOTES, "UTF-8"); ?> -
                                    <?php echo (int)$curso["ciclo_lectivo"]; ?>
                                </option>

                            <?php endwhile; ?>

                        </select>

                    </div>

                </div>

                <!-- Controles del reporte individual -->
                <?php
                $alumnoDirLabelInicial = '';
                $alumnosDirJson = [];
                foreach ($listaAlumnosReporte as $alOpt) {
                    $cursoLabelOpt = $alOpt['anio'] !== null
                        ? ((int)$alOpt['anio'] . '° ' . (int)$alOpt['division'] . 'ª')
                        : 'Sin curso';
                    $labelOpt = $alOpt['apellido'] . ', ' . $alOpt['nombre'] . ' — DNI ' . $alOpt['dni'] . ' (' . $cursoLabelOpt . ')';
                    $searchOpt = mb_strtolower($alOpt['apellido'] . ' ' . $alOpt['nombre'] . ' ' . $alOpt['dni'] . ' ' . $cursoLabelOpt, 'UTF-8');
                    if ($alumno_id === (int)$alOpt['alumno_id']) {
                        $alumnoDirLabelInicial = $labelOpt;
                    }
                    $alumnosDirJson[] = [
                        'id' => (int)$alOpt['alumno_id'],
                        'curso_id' => (int)($alOpt['curso_id'] ?? 0),
                        'label' => $labelOpt,
                        'search' => $searchOpt,
                    ];
                }
                ?>
                <div id="bloqueAlumnoIndividual" style="display:<?php echo $tipo === 'alumno_individual' ? 'block' : 'none'; ?>; padding:16px; border-radius:var(--radius-sm); background:var(--surface-alt); border:1px solid var(--border); margin-bottom:16px;">
                    <div class="form-group" style="margin-bottom:12px;">
                        <label for="buscarAlumnoSelect">Alumno (escribí para buscar o tocá para elegir) *</label>
                        <div class="ged-combobox" id="comboboxAlumnoDir">
                            <input type="hidden" name="alumno_id" id="alumnoIdDir" value="<?php echo (int)$alumno_id; ?>">
                            <div class="ged-combobox-input-wrap">
                                <input
                                    type="text"
                                    id="buscarAlumnoSelect"
                                    class="ged-combobox-input"
                                    placeholder="Buscá por apellido, nombre o DNI..."
                                    value="<?php echo htmlspecialchars($alumnoDirLabelInicial, ENT_QUOTES, 'UTF-8'); ?>"
                                    autocomplete="off"
                                >
                                <button type="button" id="limpiarAlumnoDir" class="ged-combobox-clear" title="Limpiar alumno" aria-label="Limpiar alumno">×</button>
                            </div>
                            <div id="listaAlumnosDir" class="ged-combobox-list" role="listbox"></div>
                        </div>
                    </div>

                    <div class="form-grid" style="margin-bottom:0;">
                        <div class="form-group" style="margin-bottom:0;">
                            <label for="fechaDesdeDir">Desde (año <?php echo date('Y'); ?>)</label>
                            <input type="date" id="fechaDesdeDir" name="fecha_desde" value="<?php echo htmlspecialchars($fecha_desde, ENT_QUOTES, 'UTF-8'); ?>" min="<?php echo htmlspecialchars($minFechaReporte, ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars($maxFechaReporte, ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label for="fechaHastaDir">Hasta (máx. hoy)</label>
                            <input type="date" id="fechaHastaDir" name="fecha_hasta" value="<?php echo htmlspecialchars($fecha_hasta, ENT_QUOTES, 'UTF-8'); ?>" min="<?php echo htmlspecialchars($minFechaReporte, ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars($maxFechaReporte, ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                    </div>
                </div>


                <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:6px;">
                    <button type="submit" name="generar" value="1" class="btn">Generar Reporte</button>
                    <?php if ($consultarReporte && $fechasValidas && ($reporteIndividual || $resultado)): ?>
                        <?php
                        $csvQueryDir = http_build_query(array_filter([
                            'tipo' => $tipo,
                            'curso_id' => $curso_id,
                            'alumno_id' => $tipo === 'alumno_individual' ? $alumno_id : null,
                            'fecha_desde' => $tipo === 'alumno_individual' ? $fecha_desde : null,
                            'fecha_hasta' => $tipo === 'alumno_individual' ? $fecha_hasta : null,
                            'export' => 'csv',
                        ], static fn($v) => $v !== null));
                        ?>
                        <a href="?<?php echo htmlspecialchars($csvQueryDir, ENT_QUOTES, 'UTF-8'); ?>" class="btn-secondary">Exportar CSV</a>
                    <?php endif; ?>
                </div>

            </form>

        </div>


        <?php if (!$consultarReporte): ?>
            <div class="card" style="text-align:center; padding:32px 20px;">
                <p style="margin:0; color:var(--muted); font-size:0.95rem;">
                    Elegí el tipo de reporte, el curso o alumno y hacé clic en <strong>«Generar Reporte»</strong> para cargar los resultados.
                </p>
            </div>
        <?php elseif ($tipo === "alumno_individual" && $reporteIndividual):
            $csvIndUrl = '?' . http_build_query([
                'tipo' => 'alumno_individual',
                'alumno_id' => $alumno_id,
                'fecha_desde' => $fecha_desde,
                'fecha_hasta' => $fecha_hasta,
                'export' => 'csv',
            ]);
            renderizarReporteIndividualAlumno($reporteIndividual, $cfgInst, $csvIndUrl);
        elseif ($resultado): ?>

            <div class="card">
                <h2>Resultados del reporte</h2>
                <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>

                            <th>Alumno</th>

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

                            <th class="hide-on-print">Ficha</th>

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

                                <td class="hide-on-print">
                                    <a href="?tipo=alumno_individual&alumno_id=<?php echo (int)$fila['alumno_id']; ?>&curso_id=<?php echo (int)$curso_id; ?>" class="btn-small">
                                        Ver reporte
                                    </a>
                                </td>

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

        <div class="card hide-on-print" id="historial-reportes">
            <h2 style="margin-bottom:14px;">Historial de reportes generados</h2>
            <form method="GET" action="reportes.php#historial-reportes" style="display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; margin-bottom:14px;">
                <div style="flex:1 1 220px;">
                    <label for="buscarHistDir">Buscar en el historial</label>
                    <input type="text" id="buscarHistDir" name="buscar_hist" placeholder="Tipo, alumno, curso o usuario..." value="<?php echo htmlspecialchars($buscarHistDir, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap;">
                    <button type="submit" class="btn">Buscar</button>
                    <a href="reportes.php?ver_historial=1#historial-reportes" class="btn-secondary">Ver recientes</a>
                    <?php if ($verHistorialDir): ?>
                        <a href="reportes.php" class="btn-secondary">Ocultar</a>
                    <?php endif; ?>
                </div>
            </form>
            <?php if (!$verHistorialDir): ?>
                <p style="margin:6px 0 0; color:var(--muted); font-size:0.9rem;">
                    Buscá en el historial o tocá <strong>Ver recientes</strong> para consultar reportes anteriores.
                </p>
            <?php else: ?>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Fecha</th>
                            <th>Tipo</th>
                            <th>Detalle / Curso</th>
                            <th>Generado por</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($historialReportes) > 0): ?>
                            <?php foreach ($historialReportes as $hr):
                                $p = json_decode((string)($hr['parametros'] ?? '{}'), true);
                                if (!is_array($p)) $p = [];
                                $pTipo = in_array($p['tipo'] ?? '', ['alumnos', 'inasistencias', 'tardanzas', 'alumno_individual'], true)
                                    ? $p['tipo']
                                    : 'alumnos';
                                $pCurso = (int)($hr['curso_id'] ?? 0);
                                $pAlId = (int)($p['alumno_id'] ?? 0);
                                $pAlNom = (string)($p['alumno_nombre'] ?? '');
                                $linkHist = '?tipo=' . urlencode($pTipo) . '&curso_id=' . $pCurso . '&ver=1';
                                if ($pTipo === 'alumno_individual' && $pAlId > 0) {
                                    $linkHist .= '&alumno_id=' . $pAlId;
                                    if (!empty($p['fecha_desde'])) $linkHist .= '&fecha_desde=' . urlencode((string)$p['fecha_desde']);
                                    if (!empty($p['fecha_hasta'])) $linkHist .= '&fecha_hasta=' . urlencode((string)$p['fecha_hasta']);
                                }
                            ?>
                                <tr>
                                    <td><?php echo date("d/m/Y H:i", strtotime($hr["fecha_generacion"])); ?></td>
                                    <td><strong><?php echo htmlspecialchars($hr["tipo"], ENT_QUOTES, "UTF-8"); ?></strong></td>
                                    <td>
                                        <?php if ($pAlNom !== ''): ?>
                                            <strong><?php echo htmlspecialchars($pAlNom, ENT_QUOTES, "UTF-8"); ?></strong>
                                            <?php if ($hr["anio"] !== null): ?>
                                                <small>(<?php echo (int)$hr["anio"] . "° " . (int)$hr["division"] . "ª"; ?>)</small>
                                            <?php endif; ?>
                                        <?php elseif ($hr["anio"] !== null): ?>
                                            <?php echo (int)$hr["anio"] . "° " . (int)$hr["division"] . "ª — " . htmlspecialchars($hr["especialidad"] ?? "", ENT_QUOTES, "UTF-8"); ?>
                                        <?php else: ?>
                                            Todos los cursos
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php echo htmlspecialchars($hr["apellido"] . ", " . $hr["nombre"], ENT_QUOTES, "UTF-8"); ?>
                                        <small>(<?php echo htmlspecialchars($hr["rol"], ENT_QUOTES, "UTF-8"); ?>)</small>
                                    </td>
                                    <td>
                                        <a href="<?php echo htmlspecialchars($linkHist, ENT_QUOTES, "UTF-8"); ?>" class="btn-small">Consultar</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="5" style="text-align:center;">No se encontraron reportes con esa búsqueda.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>


    </div>

</div>

<script>
(function () {
    var selTipo = document.getElementById('tipoReporteDir');
    var bloqueInd = document.getElementById('bloqueAlumnoIndividual');
    var selCurso = document.getElementById('cursoReporteDir');
    var inpBuscar = document.getElementById('buscarAlumnoSelect');
    var hidAlumno = document.getElementById('alumnoIdDir');
    var listaDir = document.getElementById('listaAlumnosDir');
    var btnClear = document.getElementById('limpiarAlumnoDir');
    var formDir = document.getElementById('formReportesDir');
    var alumnosDir = <?php echo json_encode($alumnosDirJson, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?>;

    function updateClearBtn() {
        if (btnClear && inpBuscar) {
            btnClear.style.display = inpBuscar.value.trim() !== '' ? 'inline-flex' : 'none';
        }
    }

    function renderListaDir(abrir) {
        if (!listaDir || !inpBuscar) return;
        var q = inpBuscar.value.trim().toLowerCase();
        var cid = selCurso ? parseInt(selCurso.value, 10) || 0 : 0;
        var selectedId = hidAlumno ? parseInt(hidAlumno.value, 10) || 0 : 0;
        var matches = alumnosDir.filter(function (a) {
            var matchCurso = (cid === 0 || a.curso_id === cid);
            var matchTxt = (q === '' || a.search.indexOf(q) !== -1 || a.label.toLowerCase().indexOf(q) !== -1);
            return matchCurso && matchTxt;
        });

        listaDir.innerHTML = '';
        if (matches.length === 0) {
            var empty = document.createElement('div');
            empty.className = 'ged-combobox-empty';
            empty.textContent = 'No se encontraron alumnos con ese filtro.';
            listaDir.appendChild(empty);
        } else {
            matches.slice(0, 80).forEach(function (a) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'ged-combobox-item' + (a.id === selectedId ? ' selected' : '');
                btn.textContent = a.label;
                btn.addEventListener('mousedown', function (ev) {
                    ev.preventDefault();
                    if (hidAlumno) hidAlumno.value = String(a.id);
                    inpBuscar.value = a.label;
                    inpBuscar.setCustomValidity('');
                    listaDir.classList.remove('open');
                    updateClearBtn();
                });
                listaDir.appendChild(btn);
            });
        }
        if (abrir) listaDir.classList.add('open');
    }

    function sincronizarTipo() {
        var esInd = selTipo && selTipo.value === 'alumno_individual';
        if (bloqueInd) bloqueInd.style.display = esInd ? 'block' : 'none';
        if (inpBuscar) {
            inpBuscar.required = esInd;
            if (!esInd) inpBuscar.setCustomValidity('');
        }
    }

    if (selTipo) selTipo.addEventListener('change', sincronizarTipo);
    if (selCurso) {
        selCurso.addEventListener('change', function () {
            var cid = parseInt(selCurso.value, 10) || 0;
            var curId = hidAlumno ? parseInt(hidAlumno.value, 10) || 0 : 0;
            if (cid > 0 && curId > 0) {
                var found = alumnosDir.find(function (a) { return a.id === curId; });
                if (found && found.curso_id !== cid) {
                    hidAlumno.value = '0';
                    if (inpBuscar) inpBuscar.value = '';
                    updateClearBtn();
                }
            }
        });
    }
    if (inpBuscar) {
        inpBuscar.addEventListener('focus', function () { renderListaDir(true); });
        inpBuscar.addEventListener('click', function () { renderListaDir(true); });
        inpBuscar.addEventListener('input', function () {
            if (hidAlumno) hidAlumno.value = '0';
            inpBuscar.setCustomValidity('');
            updateClearBtn();
            renderListaDir(true);
        });
        inpBuscar.addEventListener('blur', function () {
            setTimeout(function () { if (listaDir) listaDir.classList.remove('open'); }, 150);
        });
    }
    if (btnClear) {
        btnClear.addEventListener('click', function () {
            if (hidAlumno) hidAlumno.value = '0';
            if (inpBuscar) {
                inpBuscar.value = '';
                inpBuscar.setCustomValidity('');
                inpBuscar.focus();
            }
            updateClearBtn();
            renderListaDir(true);
        });
    }
    var inpDesdeDir = document.getElementById('fechaDesdeDir');
    var inpHastaDir = document.getElementById('fechaHastaDir');
    var minAnioDir = '<?php echo $minFechaReporte; ?>';
    var maxHoyDir = '<?php echo $maxFechaReporte; ?>';

    function syncRangoFechasDir() {
        if (!inpDesdeDir || !inpHastaDir) return;
        inpDesdeDir.setCustomValidity('');
        inpHastaDir.setCustomValidity('');
        inpHastaDir.min = (inpDesdeDir.value && inpDesdeDir.value >= minAnioDir) ? inpDesdeDir.value : minAnioDir;
        inpDesdeDir.max = (inpHastaDir.value && inpHastaDir.value <= maxHoyDir) ? inpHastaDir.value : maxHoyDir;
    }
    if (inpDesdeDir) inpDesdeDir.addEventListener('change', syncRangoFechasDir);
    if (inpHastaDir) inpHastaDir.addEventListener('change', syncRangoFechasDir);
    syncRangoFechasDir();

    if (formDir) {
        formDir.addEventListener('submit', function (ev) {
            var esInd = selTipo && selTipo.value === 'alumno_individual';
            if (!esInd) return;
            if (inpDesdeDir && inpHastaDir) {
                var d1 = inpDesdeDir.value || '';
                var d2 = inpHastaDir.value || '';
                if (d1 < minAnioDir || d2 < minAnioDir) {
                    ev.preventDefault();
                    inpDesdeDir.setCustomValidity('Solo se permiten fechas del año actual (no años pasados).');
                    inpDesdeDir.reportValidity();
                    return;
                }
                if (d1 > maxHoyDir || d2 > maxHoyDir) {
                    ev.preventDefault();
                    inpHastaDir.setCustomValidity('No se permiten fechas futuras.');
                    inpHastaDir.reportValidity();
                    return;
                }
                if (d1 > d2) {
                    ev.preventDefault();
                    inpHastaDir.setCustomValidity('La fecha Hasta no puede ser anterior a la fecha Desde.');
                    inpHastaDir.reportValidity();
                    return;
                }
            }
            var selId = hidAlumno ? parseInt(hidAlumno.value, 10) || 0 : 0;
            if (selId <= 0 && inpBuscar) {
                var q = inpBuscar.value.trim().toLowerCase();
                var cid = selCurso ? parseInt(selCurso.value, 10) || 0 : 0;
                var exact = alumnosDir.filter(function (a) {
                    return (cid === 0 || a.curso_id === cid) && (a.search.indexOf(q) !== -1 || a.label.toLowerCase().indexOf(q) !== -1);
                });
                if (q !== '' && exact.length === 1) {
                    hidAlumno.value = String(exact[0].id);
                    inpBuscar.value = exact[0].label;
                } else {
                    ev.preventDefault();
                    inpBuscar.setCustomValidity('Elegí un alumno de la lista.');
                    inpBuscar.reportValidity();
                    renderListaDir(true);
                }
            }
        });
    }
    sincronizarTipo();
    updateClearBtn();
})();
</script>

</body>

</html>