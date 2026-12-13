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

$defaultDesde = date('Y-01-01');
$defaultHasta = date('Y-m-d');
$fecha_desde = normalizarFechaHastaHoy($_GET['fecha_desde'] ?? null, $defaultDesde);
$fecha_hasta = normalizarFechaHastaHoy($_GET['fecha_hasta'] ?? null, $defaultHasta);
if ($fecha_desde > $fecha_hasta) {
    [$fecha_desde, $fecha_hasta] = [$fecha_hasta, $fecha_desde];
}

$mensaje = "";
$tipo_mensaje = "";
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
} elseif ($tipo === "alumno_individual") {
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
    } elseif ($tipo === "alumno_individual") {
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
            registrarAuditoria($conn, 'GENERAR_REPORTE', 'reportes', $repId, "Reporte $tipoBD" . $extraLog);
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
 * Historial reciente de reportes generados (incluye los de directivos, admin y preceptores)
 */
$historialReportes = [];
$rHist = mysqli_query(
    $conn,
    "SELECT r.id, r.tipo, r.curso_id, r.parametros, r.fecha_generacion,
            u.nombre, u.apellido, ro.nombre AS rol,
            c.anio, c.division, c.especialidad
     FROM reportes r
     INNER JOIN usuarios u ON u.id = r.generado_por_usuario_id
     INNER JOIN roles ro ON ro.id = u.rol_id
     LEFT JOIN cursos c ON c.id = r.curso_id
     ORDER BY r.fecha_generacion DESC, r.id DESC
     LIMIT 20"
);
while ($rHist && ($rowH = mysqli_fetch_assoc($rHist))) {
    $historialReportes[] = $rowH;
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
        href="../css/style.css?v=20261213d"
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


        <div class="info-box hide-on-print">

            <h2>Generar reporte</h2>

            <p>
                Elegí un reporte general por curso o seleccioná <strong>Reporte individual de un alumno</strong> para ver su ficha completa, materias, historial, alertas y retiros.
            </p>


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
                <div id="bloqueAlumnoIndividual" style="display:<?php echo $tipo === 'alumno_individual' ? 'block' : 'none'; ?>; padding:16px; border-radius:var(--radius-sm); background:var(--surface-alt); border:1px solid var(--border); margin-bottom:16px;">
                    <div class="form-grid" style="margin-bottom:12px;">
                        <div class="form-group" style="margin-bottom:0;">
                            <label for="buscarAlumnoSelect">Buscar alumno rápido (apellido, nombre o DNI)</label>
                            <input type="text" id="buscarAlumnoSelect" placeholder="Ej: Romero, Díaz o 45123456..." autocomplete="off">
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label for="selectAlumnoIndividual">Alumno concreto *</label>
                            <select name="alumno_id" id="selectAlumnoIndividual">
                                <option value="0">Seleccionar alumno...</option>
                                <?php foreach ($listaAlumnosReporte as $alOpt):
                                    $cursoLabelOpt = $alOpt['anio'] !== null
                                        ? ((int)$alOpt['anio'] . '° ' . (int)$alOpt['division'] . 'ª')
                                        : 'Sin curso';
                                    $labelOpt = $alOpt['apellido'] . ', ' . $alOpt['nombre'] . ' — DNI ' . $alOpt['dni'] . ' (' . $cursoLabelOpt . ')';
                                    $searchOpt = mb_strtolower($alOpt['apellido'] . ' ' . $alOpt['nombre'] . ' ' . $alOpt['dni'] . ' ' . $cursoLabelOpt, 'UTF-8');
                                ?>
                                    <option value="<?php echo (int)$alOpt['alumno_id']; ?>"
                                            data-curso-id="<?php echo (int)($alOpt['curso_id'] ?? 0); ?>"
                                            data-search="<?php echo htmlspecialchars($searchOpt, ENT_QUOTES, 'UTF-8'); ?>"
                                            <?php echo $alumno_id === (int)$alOpt['alumno_id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($labelOpt, ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-grid" style="margin-bottom:0;">
                        <div class="form-group" style="margin-bottom:0;">
                            <label for="fechaDesdeDir">Desde</label>
                            <input type="date" id="fechaDesdeDir" name="fecha_desde" value="<?php echo htmlspecialchars($fecha_desde, ENT_QUOTES, 'UTF-8'); ?>" min="<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label for="fechaHastaDir">Hasta</label>
                            <input type="date" id="fechaHastaDir" name="fecha_hasta" value="<?php echo htmlspecialchars($fecha_hasta, ENT_QUOTES, 'UTF-8'); ?>" min="<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                    </div>
                </div>


                <div style="display:flex; gap:10px; flex-wrap:wrap; margin-top:6px;">
                    <button type="submit" name="generar" value="1" class="btn">Generar Reporte</button>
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
                </div>

            </form>

        </div>


        <?php if ($tipo === "alumno_individual" && $reporteIndividual):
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

        <div class="card hide-on-print">
            <h2 style="margin-bottom:14px;">Historial de reportes generados</h2>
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
                                $linkHist = '?tipo=' . urlencode($pTipo) . '&curso_id=' . $pCurso;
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
                                <td colspan="5" style="text-align:center;">Todavía no hay reportes registrados en el historial.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>


    </div>

</div>

<script>
(function () {
    var selTipo = document.getElementById('tipoReporteDir');
    var bloqueInd = document.getElementById('bloqueAlumnoIndividual');
    var selAlumno = document.getElementById('selectAlumnoIndividual');
    var selCurso = document.getElementById('cursoReporteDir');
    var inpBuscar = document.getElementById('buscarAlumnoSelect');

    function sincronizarTipo() {
        var esInd = selTipo && selTipo.value === 'alumno_individual';
        if (bloqueInd) bloqueInd.style.display = esInd ? 'block' : 'none';
        if (selAlumno) selAlumno.required = esInd;
    }

    function filtrarOpcionesAlumno() {
        if (!selAlumno) return;
        var q = inpBuscar ? inpBuscar.value.trim().toLowerCase() : '';
        var cid = selCurso ? parseInt(selCurso.value, 10) || 0 : 0;
        Array.from(selAlumno.options).forEach(function (opt) {
            if (opt.value === '0') {
                opt.hidden = false;
                return;
            }
            var optCurso = parseInt(opt.getAttribute('data-curso-id') || '0', 10);
            var optSearch = opt.getAttribute('data-search') || '';
            var matchCurso = (cid === 0 || optCurso === cid);
            var matchTxt = (q === '' || optSearch.indexOf(q) !== -1);
            opt.hidden = !(matchCurso && matchTxt);
        });
    }

    if (selTipo) selTipo.addEventListener('change', sincronizarTipo);
    if (selCurso) selCurso.addEventListener('change', filtrarOpcionesAlumno);
    if (inpBuscar) inpBuscar.addEventListener('input', filtrarOpcionesAlumno);
    sincronizarTipo();
    filtrarOpcionesAlumno();
})();
</script>

</body>

</html>