<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/permisos_helper.php");
require_once("../includes/reporte_alumno_helper.php");
require_once("../includes/excel_helper.php");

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

$minFechaReporte = fechaInicioCicloLectivoReporte();
$maxFechaReporte = fechaHoy();
$defaultDesde = fechaDefaultDesdeReporte();
$defaultHasta = $maxFechaReporte;

$fechaDesdeRaw = trim((string)($_GET['fecha_desde'] ?? ''));
$fechaHastaRaw = trim((string)($_GET['fecha_hasta'] ?? ''));
$fecha_desde = $fechaDesdeRaw !== '' ? $fechaDesdeRaw : $defaultDesde;
$fecha_hasta = $fechaHastaRaw !== '' ? $fechaHastaRaw : $defaultHasta;

$mensaje = "";
$tipo_mensaje = "";
$fechasValidas = true;

$exportFmt = strtolower(trim((string)($_GET["export"] ?? "")));
$esExport = in_array($exportFmt, ["xlsx", "csv"], true);
$esVerGuardado = (isset($_GET["ver"]) && $_GET["ver"] === "1" && !isset($_GET["generar"]));
$consultarReporte = isset($_GET["generar"])
    || $esVerGuardado
    || $esExport
    || ($tipo === "alumno_individual" && $alumno_id > 0);

if ($consultarReporte) {
    $errFechas = validarRangoFechasReporte($fecha_desde, $fecha_hasta, $esVerGuardado);
    if ($errFechas !== null) {
        $fechasValidas = false;
        $mensaje = $errFechas;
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
 * Obtener cursos activos (en arreglo para reutilizar en select y exportación).
 */
$cursosListaDir = [];
$cursosPorIdDir = [];
$rCursosDir = mysqli_query(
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
while ($rCursosDir && ($cRow = mysqli_fetch_assoc($rCursosDir))) {
    $cursosListaDir[] = $cRow;
    $cursosPorIdDir[(int)$cRow['id']] = $cRow;
}


/*
 * Variables para resultados.
 */
$resultado = null;
$filasReporteDir = [];


/*
 * REPORTES POR CURSO / GENERALES (filtrados por rango de fechas del ciclo lectivo)
 */
if ($consultarReporte && $fechasValidas && in_array($tipo, ["alumnos", "inasistencias", "tardanzas"], true)) {
    $joinCursoSql = ($curso_id > 0)
        ? " INNER JOIN alumno_curso ac ON ac.alumno_id = al.id AND ac.es_actual = 1 AND ac.curso_id = ? "
        : " LEFT JOIN alumno_curso ac ON ac.alumno_id = al.id AND ac.es_actual = 1 ";

    $havingSql = "";
    $orderSql = " ORDER BY u.apellido ASC, u.nombre ASC ";
    if ($tipo === "inasistencias") {
        $havingSql = " HAVING faltas_acumuladas > 0 ";
        $orderSql = " ORDER BY faltas_acumuladas DESC, u.apellido ASC, u.nombre ASC ";
    } elseif ($tipo === "tardanzas") {
        $havingSql = " HAVING llegadas_tarde > 0 ";
        $orderSql = " ORDER BY llegadas_tarde DESC, faltas_acumuladas DESC, u.apellido ASC, u.nombre ASC ";
    }

    $sqlRepDir = "
        SELECT
            al.id AS alumno_id,
            u.nombre,
            u.apellido,
            c.anio,
            c.division,
            c.especialidad,
            COUNT(asist.id) AS registros_asistencia,
            COALESCE(SUM(CASE WHEN asist.justificada = 0 THEN asist.valor_falta ELSE 0.00 END), 0.00) AS faltas_acumuladas,
            COALESCE(SUM(CASE WHEN asist.estado IN ('Ausente', 'Ausente con Presente') AND asist.justificada = 0 THEN 1 ELSE 0 END), 0) AS ausencias,
            COALESCE(SUM(CASE WHEN asist.estado = 'Llegada Tarde' AND asist.justificada = 0 THEN 1 ELSE 0 END), 0) AS llegadas_tarde,
            COALESCE(SUM(CASE WHEN asist.justificada = 1 THEN 1 ELSE 0 END), 0) AS registros_justificados
        FROM alumnos al
        INNER JOIN usuarios u ON u.id = al.usuario_id AND u.activo = 1
        {$joinCursoSql}
        LEFT JOIN cursos c ON c.id = ac.curso_id
        LEFT JOIN asistencias asist
            ON asist.alumno_id = al.id
           AND asist.fecha BETWEEN ? AND ?
        WHERE al.estado = 'Activo'
        GROUP BY al.id, u.nombre, u.apellido, c.anio, c.division, c.especialidad
        {$havingSql}
        {$orderSql}
    ";

    $stmt = mysqli_prepare($conn, $sqlRepDir);
    if ($stmt) {
        if ($curso_id > 0) {
            mysqli_stmt_bind_param($stmt, "iss", $curso_id, $fecha_desde, $fecha_hasta);
        } else {
            mysqli_stmt_bind_param($stmt, "ss", $fecha_desde, $fecha_hasta);
        }
        mysqli_stmt_execute($stmt);
        $resDir = mysqli_stmt_get_result($stmt);
        while ($resDir && ($rowD = mysqli_fetch_assoc($resDir))) {
            $filasReporteDir[] = $rowD;
        }
        mysqli_stmt_close($stmt);
        $resultado = true;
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
        "fecha_desde" => $fecha_desde,
        "fecha_hasta" => $fecha_hasta,
    ];
    if ($tipo === "alumno_individual" && $reporteIndividual) {
        $paramArr["alumno_id"] = $alumno_id;
        $paramArr["alumno_nombre"] = $reporteIndividual["alumno"]["apellido"] . ", " . $reporteIndividual["alumno"]["nombre"];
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
                : " (curso_id=" . ($curso_id_nullable ?? 'Todos') . ", {$fecha_desde} a {$fecha_hasta})";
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
 * Exportación Excel (.xlsx nativo) o CSV limpio (fallback)
 */
if ($fechasValidas && $esExport) {
    if ($tipo === "alumno_individual" && $reporteIndividual) {
        if ($exportFmt === "xlsx") {
            exportarExcelReporteIndividualAlumno($reporteIndividual, $cfgInst);
        } else {
            exportarCsvReporteIndividualAlumno($reporteIndividual);
        }
    } elseif ($resultado) {
        $cursoTitDir = ($curso_id > 0 && isset($cursosPorIdDir[$curso_id]))
            ? (formatearCurso($cursosPorIdDir[$curso_id]['anio'], $cursosPorIdDir[$curso_id]['division']) . ' — ' . $cursosPorIdDir[$curso_id]['especialidad'])
            : 'Todos los cursos';
        $periodoTitDir = date('d/m/Y', strtotime($fecha_desde)) . ' al ' . date('d/m/Y', strtotime($fecha_hasta));
        $titulosTipoDir = [
            'alumnos' => 'Resumen de Asistencia por Curso',
            'inasistencias' => 'Reporte de Inasistencias',
            'tardanzas' => 'Reporte de Llegadas Tarde',
        ];
        $tituloHojaDir = $titulosTipoDir[$tipo] ?? 'Reporte de Asistencia';

        if ($tipo === 'alumnos') {
            $headersExp = ['Alumno', 'Curso', 'Clases Registradas', 'Faltas Injustificadas', 'Ausencias', 'Llegadas Tarde', 'Justificadas'];
        } elseif ($tipo === 'inasistencias') {
            $headersExp = ['Alumno', 'Curso', 'Faltas Acumuladas', 'Ausencias', 'Llegadas Tarde'];
        } else {
            $headersExp = ['Alumno', 'Curso', 'Llegadas Tarde', 'Faltas Acumuladas'];
        }

        if ($exportFmt === "xlsx") {
            $rowsXlsx = [];
            foreach ($filasReporteDir as $fila) {
                $cursoAl = $fila['anio'] !== null ? formatearCurso($fila['anio'], $fila['division']) : 'Sin curso';
                $nomAl = $fila['apellido'] . ', ' . $fila['nombre'];
                if ($tipo === 'alumnos') {
                    $rowsXlsx[] = [
                        $nomAl,
                        ['v' => $cursoAl, 't' => 'center'],
                        ['v' => (int)$fila['registros_asistencia'], 't' => 'int'],
                        ['v' => (float)$fila['faltas_acumuladas'], 't' => 'dec'],
                        ['v' => (int)$fila['ausencias'], 't' => 'int'],
                        ['v' => (int)$fila['llegadas_tarde'], 't' => 'int'],
                        ['v' => (int)$fila['registros_justificados'], 't' => 'int'],
                    ];
                } elseif ($tipo === 'inasistencias') {
                    $rowsXlsx[] = [
                        $nomAl,
                        ['v' => $cursoAl, 't' => 'center'],
                        ['v' => (float)$fila['faltas_acumuladas'], 't' => 'dec'],
                        ['v' => (int)$fila['ausencias'], 't' => 'int'],
                        ['v' => (int)$fila['llegadas_tarde'], 't' => 'int'],
                    ];
                } else {
                    $rowsXlsx[] = [
                        $nomAl,
                        ['v' => $cursoAl, 't' => 'center'],
                        ['v' => (int)$fila['llegadas_tarde'], 't' => 'int'],
                        ['v' => (float)$fila['faltas_acumuladas'], 't' => 'dec'],
                    ];
                }
            }
            $fname = "reporte_" . preg_replace('/[^a-zA-Z0-9_-]/', '_', $tipo) . "_" . date("Ymd") . ".xlsx";
            gedeconDescargarXlsx($fname, [[
                'name' => 'Reporte',
                'title' => (string)($cfgInst['nombre_escuela'] ?? 'GEdeCon') . ' — ' . $tituloHojaDir,
                'subtitle' => 'Curso: ' . $cursoTitDir . ' · Período: ' . $periodoTitDir . ' · Generado el ' . date('d/m/Y H:i'),
                'headers' => $headersExp,
                'rows' => $rowsXlsx,
                'empty_message' => 'No hay datos registrados para los filtros seleccionados.',
            ]]);
        } else {
            $fname = "reporte_" . preg_replace('/[^a-zA-Z0-9_-]/', '_', $tipo) . "_" . date("Ymd") . ".csv";
            header("Content-Type: text/csv; charset=utf-8");
            header("Content-Disposition: attachment; filename=\"" . $fname . "\"");
            echo "\xEF\xBB\xBF";
            $out = fopen("php://output", "w");
            fputcsv($out, $headersExp, ";");
            foreach ($filasReporteDir as $fila) {
                $cursoAl = $fila['anio'] !== null ? formatearCurso($fila['anio'], $fila['division']) : 'Sin curso';
                $nomAl = $fila['apellido'] . ', ' . $fila['nombre'];
                if ($tipo === 'alumnos') {
                    fputcsv($out, [$nomAl, $cursoAl, (int)$fila['registros_asistencia'], number_format((float)$fila['faltas_acumuladas'], 2, ',', ''), (int)$fila['ausencias'], (int)$fila['llegadas_tarde'], (int)$fila['registros_justificados']], ";");
                } elseif ($tipo === 'inasistencias') {
                    fputcsv($out, [$nomAl, $cursoAl, number_format((float)$fila['faltas_acumuladas'], 2, ',', ''), (int)$fila['ausencias'], (int)$fila['llegadas_tarde']], ";");
                } else {
                    fputcsv($out, [$nomAl, $cursoAl, (int)$fila['llegadas_tarde'], number_format((float)$fila['faltas_acumuladas'], 2, ',', '')], ";");
                }
            }
            fclose($out);
            exit;
        }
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
        href="../css/style.css?v=20261216a"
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


                            <?php foreach ($cursosListaDir as $curso): ?>

                                <option
                                    value="<?php echo (int)$curso["id"]; ?>"
                                    <?php echo $curso_id === (int)$curso["id"] ? "selected" : ""; ?>
                                >
                                    <?php echo formatearCursoHtml($curso["anio"], $curso["division"]); ?> -
                                    <?php echo htmlspecialchars($curso["especialidad"] ?? "", ENT_QUOTES, "UTF-8"); ?> -
                                    <?php echo (int)$curso["ciclo_lectivo"]; ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                </div>

                <!-- Período aplicable a todos los reportes -->
                <div class="form-grid" style="margin-bottom:10px;">
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="fechaDesdeDir">Desde (ciclo lectivo <?php echo date('Y'); ?>)</label>
                        <input type="date" id="fechaDesdeDir" name="fecha_desde" value="<?php echo htmlspecialchars($fecha_desde, ENT_QUOTES, 'UTF-8'); ?>" min="<?php echo htmlspecialchars($minFechaReporte, ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars($maxFechaReporte, ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="fechaHastaDir">Hasta (máx. hoy)</label>
                        <input type="date" id="fechaHastaDir" name="fecha_hasta" value="<?php echo htmlspecialchars($fecha_hasta, ENT_QUOTES, 'UTF-8'); ?>" min="<?php echo htmlspecialchars($minFechaReporte, ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars($maxFechaReporte, ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                </div>
                <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom:16px;">
                    <button type="button" class="btn-small btn-secondary" data-preset-rango="7d">Últimos 7 días</button>
                    <button type="button" class="btn-small btn-secondary" data-preset-rango="30d">Últimos 30 días</button>
                    <button type="button" class="btn-small btn-secondary" data-preset-rango="mes">Este mes</button>
                    <button type="button" class="btn-small btn-secondary" data-preset-rango="ciclo">Todo el ciclo <?php echo date('Y'); ?></button>
                </div>

                <!-- Controles del reporte individual -->
                <?php
                $alumnoDirLabelInicial = '';
                $alumnosDirJson = [];
                foreach ($listaAlumnosReporte as $alOpt) {
                    $cursoLabelOpt = $alOpt['anio'] !== null
                        ? formatearCurso($alOpt['anio'], $alOpt['division'])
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
                    <div class="form-group" style="margin-bottom:0;">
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
                </div>


                <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:6px;">
                    <button type="submit" name="generar" value="1" class="btn">Generar Reporte</button>
                    <?php if ($consultarReporte && $fechasValidas && ($reporteIndividual || $resultado)): ?>
                        <?php
                        $xlsxQueryDir = http_build_query(array_filter([
                            'tipo' => $tipo,
                            'curso_id' => $curso_id,
                            'alumno_id' => $tipo === 'alumno_individual' ? $alumno_id : null,
                            'fecha_desde' => $fecha_desde,
                            'fecha_hasta' => $fecha_hasta,
                            'export' => 'xlsx',
                        ], static fn($v) => $v !== null));
                        ?>
                        <a href="?<?php echo htmlspecialchars($xlsxQueryDir, ENT_QUOTES, 'UTF-8'); ?>" class="btn-secondary">Exportar Excel (.xlsx)</a>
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
            $xlsxIndUrl = '?' . http_build_query([
                'tipo' => 'alumno_individual',
                'alumno_id' => $alumno_id,
                'fecha_desde' => $fecha_desde,
                'fecha_hasta' => $fecha_hasta,
                'export' => 'xlsx',
            ]);
            renderizarReporteIndividualAlumno($reporteIndividual, $cfgInst, $xlsxIndUrl);
        elseif ($resultado): ?>

            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h2 style="margin:0;">Resultados del reporte</h2>
                        <div style="font-size:0.86rem; color:var(--muted); margin-top:3px;">
                            Período: <strong><?php echo date('d/m/Y', strtotime($fecha_desde)); ?></strong> al <strong><?php echo date('d/m/Y', strtotime($fecha_hasta)); ?></strong>
                        </div>
                    </div>
                </div>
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

                    <?php if (count($filasReporteDir) > 0): ?>


                        <?php foreach ($filasReporteDir as $fila): ?>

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
                                    <a href="?tipo=alumno_individual&alumno_id=<?php echo (int)$fila['alumno_id']; ?>&curso_id=<?php echo (int)$curso_id; ?>&fecha_desde=<?php echo urlencode($fecha_desde); ?>&fecha_hasta=<?php echo urlencode($fecha_hasta); ?>" class="btn-small">
                                        Ver reporte
                                    </a>
                                </td>

                            </tr>

                        <?php endforeach; ?>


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
                                }
                                if (!empty($p['fecha_desde'])) $linkHist .= '&fecha_desde=' . urlencode((string)$p['fecha_desde']);
                                if (!empty($p['fecha_hasta'])) $linkHist .= '&fecha_hasta=' . urlencode((string)$p['fecha_hasta']);
                            ?>
                                <tr>
                                    <td><?php echo date("d/m/Y H:i", strtotime($hr["fecha_generacion"])); ?></td>
                                    <td><strong><?php echo htmlspecialchars($hr["tipo"], ENT_QUOTES, "UTF-8"); ?></strong></td>
                                    <td>
                                        <?php if ($pAlNom !== ''): ?>
                                            <strong><?php echo htmlspecialchars($pAlNom, ENT_QUOTES, "UTF-8"); ?></strong>
                                            <?php if ($hr["anio"] !== null): ?>
                                                <small>(<?php echo formatearCursoHtml($hr["anio"], $hr["division"]); ?>)</small>
                                            <?php endif; ?>
                                        <?php elseif ($hr["anio"] !== null): ?>
                                            <?php echo formatearCursoHtml($hr["anio"], $hr["division"]) . " — " . htmlspecialchars($hr["especialidad"] ?? "", ENT_QUOTES, "UTF-8"); ?>
                                        <?php else: ?>
                                            Todos los cursos
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php echo htmlspecialchars($hr["apellido"] . ", " . $hr["nombre"], ENT_QUOTES, "UTF-8"); ?>
                                        <small>(<?php echo htmlspecialchars($hr["rol"], ENT_QUOTES, "UTF-8"); ?>)</small>
                                    </td>
                                    <td>
                                        <div class="acciones-wrap">
                                            <a href="<?php echo htmlspecialchars($linkHist, ENT_QUOTES, "UTF-8"); ?>" class="btn-small">Consultar</a>
                                            <a href="<?php echo htmlspecialchars($linkHist . '&export=xlsx', ENT_QUOTES, "UTF-8"); ?>" class="btn-small btn-secondary">Excel</a>
                                        </div>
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

    document.querySelectorAll('[data-preset-rango]').forEach(function (btnP) {
        btnP.addEventListener('click', function () {
            if (!inpDesdeDir || !inpHastaDir) return;
            var modo = btnP.getAttribute('data-preset-rango');
            var hoy = new Date(maxHoyDir + 'T12:00:00');
            var dDesde = minAnioDir;
            if (modo === '7d') {
                var f7 = new Date(hoy.getTime() - 6 * 86400000);
                dDesde = f7.toISOString().slice(0, 10);
            } else if (modo === '30d') {
                var f30 = new Date(hoy.getTime() - 29 * 86400000);
                dDesde = f30.toISOString().slice(0, 10);
            } else if (modo === 'mes') {
                dDesde = maxHoyDir.slice(0, 8) + '01';
            }
            if (dDesde < minAnioDir) dDesde = minAnioDir;
            inpDesdeDir.value = dDesde;
            inpHastaDir.value = maxHoyDir;
            syncRangoFechasDir();
        });
    });

    if (formDir) {
        formDir.addEventListener('submit', function (ev) {
            if (inpDesdeDir && inpHastaDir) {
                var d1 = inpDesdeDir.value || '';
                var d2 = inpHastaDir.value || '';
                if (d1 < minAnioDir || d2 < minAnioDir) {
                    ev.preventDefault();
                    inpDesdeDir.setCustomValidity('Solo se permiten fechas dentro del ciclo lectivo actual (desde el ' + minAnioDir.split('-').reverse().join('/') + ').');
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
            var esInd = selTipo && selTipo.value === 'alumno_individual';
            if (!esInd) return;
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