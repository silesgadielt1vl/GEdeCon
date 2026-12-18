<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/permisos_helper.php");
require_once("../includes/reporte_alumno_helper.php");
require_once("../includes/excel_helper.php");

protegerRol(["Preceptor"]);
requerirPermiso($conn, 'reportes');

$preceptor_id = (int)$_SESSION['usuario_id'];

// Cursos asignados (titular + reemplazos activos)
$cursos = obtenerCursosDePreceptor($conn, $preceptor_id);
$curso_ids_validos = array_map(fn($c) => (int)$c['id'], $cursos);

$curso_seleccionado_id = isset($_GET['curso_id'])
    ? (int)$_GET['curso_id']
    : (count($cursos) > 0 ? (int)$cursos[0]['id'] : 0);

if ($curso_seleccionado_id > 0 && !in_array($curso_seleccionado_id, $curso_ids_validos, true)) {
    $curso_seleccionado_id = count($cursos) > 0 ? (int)$cursos[0]['id'] : 0;
}

$cfgInst = obtenerConfigInstitucional($conn);
$n1Lim = (float)$cfgInst['alerta_nivel_1_faltas'];
$n2Lim = (float)$cfgInst['alerta_nivel_2_faltas'];
$n3Lim = (float)$cfgInst['alerta_nivel_3_faltas'];
$n1Txt = formatearNumeroFalta($n1Lim);
$n2Txt = formatearNumeroFalta($n2Lim);
$n3Txt = formatearNumeroFalta($n3Lim);
$pctMinAsist = (int)$cfgInst['porcentaje_asistencia_minimo'];

$tiposValidos = [
    'todos' => 'Resumen de Asistencia',
    'inasistencias' => 'Inasistencias',
    'tardanzas' => 'Llegadas Tarde',
    'riesgo' => "Alumnos en Riesgo (>= {$n1Txt} faltas)",
    'alumno_individual' => 'Reporte Individual de Alumno',
];
$tipo_reporte = isset($_GET['tipo']) && isset($tiposValidos[$_GET['tipo']]) ? $_GET['tipo'] : 'todos';
$alumno_seleccionado_id = (int)($_GET['alumno_id'] ?? 0);
$alumnoPrecLabelInicial = '';
if ($alumno_seleccionado_id > 0 && count($curso_ids_validos) > 0) {
    $inPhP = implode(',', array_fill(0, count($curso_ids_validos), '?'));
    $stmtAlSelP = mysqli_prepare(
        $conn,
        "SELECT u.apellido, u.nombre, u.dni, c.anio, c.division
         FROM alumnos a
         INNER JOIN usuarios u ON u.id = a.usuario_id
         INNER JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
         INNER JOIN cursos c ON c.id = ac.curso_id
         WHERE a.id = ? AND ac.curso_id IN ($inPhP)
         LIMIT 1"
    );
    if ($stmtAlSelP) {
        $typesP = 'i' . str_repeat('i', count($curso_ids_validos));
        $paramsP = array_merge([$alumno_seleccionado_id], $curso_ids_validos);
        mysqli_stmt_bind_param($stmtAlSelP, $typesP, ...$paramsP);
        mysqli_stmt_execute($stmtAlSelP);
        $rAlSelP = mysqli_stmt_get_result($stmtAlSelP);
        if ($rAlSelP && ($rowAlP = mysqli_fetch_assoc($rAlSelP))) {
            $cLblP = $rowAlP['anio'] !== null ? formatearCurso($rowAlP['anio'], $rowAlP['division']) : 'Sin curso';
            $alumnoPrecLabelInicial = $rowAlP['apellido'] . ', ' . $rowAlP['nombre'] . ' — DNI ' . $rowAlP['dni'] . ' (' . $cLblP . ')';
        }
        mysqli_stmt_close($stmtAlSelP);
    }
}
$reporte_individual = null;

$aviso = "";
$tipo_aviso = "";

$minFechaReporte = fechaInicioCicloLectivoReporte();
$maxFechaReporte = fechaHoy();
$defaultDesde = fechaDefaultDesdeReporte();
$defaultHasta = $maxFechaReporte;

$fechaDesdeRaw = trim((string)($_GET['fecha_desde'] ?? ''));
$fechaHastaRaw = trim((string)($_GET['fecha_hasta'] ?? ''));
$fecha_desde = $fechaDesdeRaw !== '' ? $fechaDesdeRaw : $defaultDesde;
$fecha_hasta = $fechaHastaRaw !== '' ? $fechaHastaRaw : $defaultHasta;

$exportFmtPrec = strtolower(trim((string)($_GET['export'] ?? '')));
$esExportPrec = in_array($exportFmtPrec, ['xlsx', 'csv'], true);
$esVerGuardadoPrec = ((isset($_GET['ver']) && $_GET['ver'] === '1') || isset($_GET['guardado'])) && !isset($_GET['generar']);
$consultarReporte = isset($_GET['generar'])
    || $esVerGuardadoPrec
    || $esExportPrec
    || ($tipo_reporte === 'alumno_individual' && $alumno_seleccionado_id > 0);

$fechasValidas = true;
if ($consultarReporte) {
    $errFechasPrec = validarRangoFechasReporte($fecha_desde, $fecha_hasta, $esVerGuardadoPrec);
    if ($errFechasPrec !== null) {
        $fechasValidas = false;
        $aviso = $errFechasPrec;
        $tipo_aviso = "error";
    }
}
if (!$fechasValidas) {
    $fecha_desde = esFechaValida($fecha_desde) ? $fecha_desde : $defaultDesde;
    $fecha_hasta = esFechaValida($fecha_hasta) ? $fecha_hasta : $defaultHasta;
}

$curso_detalle = null;
foreach ($cursos as $c) {
    if ((int)$c['id'] === $curso_seleccionado_id) {
        $curso_detalle = $c;
        break;
    }
}

// Consultar alumnos del curso SOLO bajo demanda (cuando se genera o exporta el reporte)
$reporte_alumnos = [];
if ($consultarReporte && $fechasValidas && $tipo_reporte !== 'alumno_individual' && $curso_seleccionado_id > 0) {
    $stmtRep = mysqli_prepare(
        $conn,
        "SELECT
            al.id AS alumno_id,
            al.legajo,
            al.estado AS estado_alumno,
            u.nombre,
            u.apellido,
            EXISTS(
                SELECT 1 FROM alumno_curso ac_act
                WHERE ac_act.alumno_id = al.id
                  AND ac_act.curso_id = ?
                  AND ac_act.es_actual = 1
            ) AS cursa_actualmente,
            COALESCE((
                SELECT SUM(a.valor_falta)
                FROM asistencias a
                WHERE a.alumno_id = al.id
                  AND a.curso_id = ?
                  AND a.justificada = 0
                  AND a.fecha BETWEEN ? AND ?
            ), 0.00) AS faltas_periodo,
            COALESCE((
                SELECT SUM(a2.valor_falta)
                FROM asistencias a2
                WHERE a2.alumno_id = al.id
                  AND a2.justificada = 0
                  AND YEAR(a2.fecha) = YEAR(?)
            ), 0.00) AS faltas_totales,
            COALESCE((
                SELECT COUNT(*)
                FROM asistencias a3
                WHERE a3.alumno_id = al.id
                  AND a3.curso_id = ?
                  AND a3.fecha BETWEEN ? AND ?
            ), 0) AS total_clases_periodo,
            COALESCE((
                SELECT SUM(CASE WHEN a4.estado IN ('Presente', 'Llegada Tarde') OR a4.justificada = 1 THEN 1 ELSE 0 END)
                FROM asistencias a4
                WHERE a4.alumno_id = al.id
                  AND a4.curso_id = ?
                  AND a4.fecha BETWEEN ? AND ?
            ), 0) AS asistencias_efectivas,
            COALESCE((
                SELECT SUM(CASE WHEN a5.estado = 'Llegada Tarde' AND a5.justificada = 0 THEN 1 ELSE 0 END)
                FROM asistencias a5
                WHERE a5.alumno_id = al.id
                  AND a5.curso_id = ?
                  AND a5.fecha BETWEEN ? AND ?
            ), 0) AS llegadas_tarde_periodo
         FROM alumnos al
         INNER JOIN usuarios u ON u.id = al.usuario_id
         WHERE (
             EXISTS (
                 SELECT 1 FROM alumno_curso ac1
                 WHERE ac1.alumno_id = al.id
                   AND ac1.curso_id = ?
                   AND (
                       (ac1.es_actual = 1 AND al.estado = 'Activo')
                       OR (ac1.fecha_inicio <= ? AND (ac1.fecha_fin IS NULL OR ac1.fecha_fin >= ?))
                   )
             )
             OR EXISTS (
                 SELECT 1 FROM asistencias ax
                 WHERE ax.alumno_id = al.id
                   AND ax.curso_id = ?
                   AND ax.fecha BETWEEN ? AND ?
             )
         )
         ORDER BY cursa_actualmente DESC, faltas_totales DESC, u.apellido ASC, u.nombre ASC"
    );

    if ($stmtRep) {
        mysqli_stmt_bind_param(
            $stmtRep,
            "iisssissississississ",
            $curso_seleccionado_id,
            $curso_seleccionado_id,
            $fecha_desde,
            $fecha_hasta,
            $fecha_hasta,
            $curso_seleccionado_id,
            $fecha_desde,
            $fecha_hasta,
            $curso_seleccionado_id,
            $fecha_desde,
            $fecha_hasta,
            $curso_seleccionado_id,
            $fecha_desde,
            $fecha_hasta,
            $curso_seleccionado_id,
            $fecha_hasta,
            $fecha_desde,
            $curso_seleccionado_id,
            $fecha_desde,
            $fecha_hasta
        );
        mysqli_stmt_execute($stmtRep);
        $resRep = mysqli_stmt_get_result($stmtRep);
        while ($row = mysqli_fetch_assoc($resRep)) {
            $ft = (float)$row['faltas_totales'];
            $fp = (float)$row['faltas_periodo'];
            $lt = (int)$row['llegadas_tarde_periodo'];

            if ($tipo_reporte === 'inasistencias' && $fp <= 0) {
                continue;
            }
            if ($tipo_reporte === 'tardanzas' && $lt <= 0) {
                continue;
            }
            if ($tipo_reporte === 'riesgo' && $ft < $n1Lim) {
                continue;
            }
            $reporte_alumnos[] = $row;
        }
        mysqli_stmt_close($stmtRep);
    }
}

// Reporte individual de un alumno concreto (siempre restringido a cursos del preceptor)
if ($consultarReporte && $fechasValidas && $tipo_reporte === 'alumno_individual') {
    if ($alumno_seleccionado_id > 0) {
        $reporte_individual = obtenerReporteIndividualAlumno(
            $conn,
            $alumno_seleccionado_id,
            $fecha_desde,
            $fecha_hasta,
            $curso_ids_validos
        );
        if (!$reporte_individual) {
            $aviso = "El alumno seleccionado no pertenece a tus cursos asignados.";
            $tipo_aviso = "error";
        }
    } elseif (isset($_GET['generar'])) {
        $aviso = "Seleccioná un alumno para generar el reporte individual.";
        $tipo_aviso = "error";
    }
}

// Registrar el reporte generado en la tabla `reportes` para historial del preceptor
if (isset($_GET['generar']) && $_GET['generar'] === '1' && $tipo_aviso !== 'error') {
    if ($tipo_reporte === 'alumno_individual' && $reporte_individual) {
        $tipoBD = 'Reporte Individual';
        $alNom = $reporte_individual['alumno']['apellido'] . ', ' . $reporte_individual['alumno']['nombre'];
        $cursoIdGuardar = !empty($reporte_individual['alumno']['curso_id'])
            ? (int)$reporte_individual['alumno']['curso_id']
            : ($curso_seleccionado_id > 0 ? $curso_seleccionado_id : null);
        $parametrosJson = json_encode([
            'tipo' => 'alumno_individual',
            'alumno_id' => $alumno_seleccionado_id,
            'alumno_nombre' => $alNom,
            'fecha_desde' => $fecha_desde,
            'fecha_hasta' => $fecha_hasta,
            'total_alumnos' => 1,
        ], JSON_UNESCAPED_UNICODE);

        $stmtSaveRep = mysqli_prepare(
            $conn,
            "INSERT INTO reportes (tipo, generado_por_usuario_id, curso_id, parametros)
             VALUES (?, ?, ?, ?)"
        );
        if ($stmtSaveRep) {
            mysqli_stmt_bind_param($stmtSaveRep, "siis", $tipoBD, $preceptor_id, $cursoIdGuardar, $parametrosJson);
            if (mysqli_stmt_execute($stmtSaveRep)) {
                $repId = mysqli_insert_id($conn);
                registrarAuditoria(
                    $conn,
                    'GENERAR_REPORTE_PRECEPTOR',
                    'reportes',
                    $repId,
                    "Reporte Individual — {$alNom} ({$fecha_desde} a {$fecha_hasta})"
                );
            }
            mysqli_stmt_close($stmtSaveRep);
        }

        $redir = http_build_query([
            'curso_id' => $curso_seleccionado_id,
            'tipo' => 'alumno_individual',
            'alumno_id' => $alumno_seleccionado_id,
            'fecha_desde' => $fecha_desde,
            'fecha_hasta' => $fecha_hasta,
            'guardado' => '1',
        ]);
        header("Location: reportes.php?" . $redir);
        exit;
    } elseif ($tipo_reporte !== 'alumno_individual' && $curso_seleccionado_id > 0 && $curso_detalle) {
        $tipoBD = $tiposValidos[$tipo_reporte];
        $parametrosJson = json_encode([
            'tipo' => $tipo_reporte,
            'fecha_desde' => $fecha_desde,
            'fecha_hasta' => $fecha_hasta,
            'total_alumnos' => count($reporte_alumnos),
        ], JSON_UNESCAPED_UNICODE);

        $stmtSaveRep = mysqli_prepare(
            $conn,
            "INSERT INTO reportes (tipo, generado_por_usuario_id, curso_id, parametros)
             VALUES (?, ?, ?, ?)"
        );
        if ($stmtSaveRep) {
            mysqli_stmt_bind_param($stmtSaveRep, "siis", $tipoBD, $preceptor_id, $curso_seleccionado_id, $parametrosJson);
            if (mysqli_stmt_execute($stmtSaveRep)) {
                $repId = mysqli_insert_id($conn);
                registrarAuditoria(
                    $conn,
                    'GENERAR_REPORTE_PRECEPTOR',
                    'reportes',
                    $repId,
                    "Reporte {$tipoBD} — Curso #{$curso_seleccionado_id} ({$fecha_desde} a {$fecha_hasta})"
                );
            }
            mysqli_stmt_close($stmtSaveRep);
        }

        $redir = http_build_query([
            'curso_id' => $curso_seleccionado_id,
            'tipo' => $tipo_reporte,
            'fecha_desde' => $fecha_desde,
            'fecha_hasta' => $fecha_hasta,
            'guardado' => '1',
        ]);
        header("Location: reportes.php?" . $redir);
        exit;
    }
}

if (isset($_GET['guardado']) && $_GET['guardado'] === '1' && $aviso === '') {
    $aviso = "Reporte generado y guardado correctamente en tu historial.";
    $tipo_aviso = "success";
}

// Exportación Excel (.xlsx nativo) o CSV (fallback)
if ($fechasValidas && $esExportPrec) {
    if ($tipo_reporte === 'alumno_individual' && $reporte_individual) {
        if ($exportFmtPrec === 'xlsx') {
            exportarExcelReporteIndividualAlumno($reporte_individual, $cfgInst);
        } else {
            exportarCsvReporteIndividualAlumno($reporte_individual);
        }
    } elseif ($curso_seleccionado_id > 0 && $curso_detalle) {
        $divSlug = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$curso_detalle['division']);
        $cursoTit = formatearCurso($curso_detalle['anio'], $curso_detalle['division']) . ' — ' . ($curso_detalle['especialidad'] ?? '');
        $periodoTit = date('d/m/Y', strtotime($fecha_desde)) . ' al ' . date('d/m/Y', strtotime($fecha_hasta));

        if ($exportFmtPrec === 'xlsx') {
            $rowsX = [];
            foreach ($reporte_alumnos as $al) {
                $totC = (int)$al['total_clases_periodo'];
                $pct = $totC > 0 ? round(((int)$al['asistencias_efectivas'] / $totC) * 100, 1) : 100.0;
                $ft = (float)$al['faltas_totales'];
                if ($ft >= $n3Lim) {
                    $estCell = ['v' => $cfgInst['alerta_nivel_3_etiqueta'] . " ({$n3Txt} faltas)", 't' => 'badge_risk'];
                } elseif ($ft >= $n2Lim) {
                    $estCell = ['v' => $cfgInst['alerta_nivel_2_etiqueta'] . " ({$n2Txt} faltas)", 't' => 'badge_risk'];
                } elseif ($ft >= $n1Lim) {
                    $estCell = ['v' => $cfgInst['alerta_nivel_1_etiqueta'] . " ({$n1Txt} faltas)", 't' => 'badge_warn'];
                } else {
                    $estCell = ['v' => 'Normal', 't' => 'badge_ok'];
                }
                $sit = ((int)$al['cursa_actualmente'] === 1)
                    ? 'Cursando'
                    : (($al['estado_alumno'] === 'Egresado') ? 'Egresado' : 'Promovido / Histórico');
                $rowsX[] = [
                    $al['apellido'] . ', ' . $al['nombre'],
                    ['v' => $sit, 't' => 'center'],
                    ['v' => number_format($pct, 1, ',', '') . '%', 't' => ($pct >= $pctMinAsist ? 'badge_ok' : 'badge_risk')],
                    ['v' => (int)$al['llegadas_tarde_periodo'], 't' => 'int'],
                    ['v' => (float)$al['faltas_periodo'], 't' => 'dec'],
                    ['v' => $ft, 't' => 'dec'],
                    $estCell,
                ];
            }
            $filename = 'reporte_asistencias_' . (int)$curso_detalle['anio'] . 'ro_' . $divSlug . '_' . date('Ymd') . '.xlsx';
            gedeconDescargarXlsx($filename, [[
                'name' => 'Reporte Asistencias',
                'title' => (string)($cfgInst['nombre_escuela'] ?? 'GEdeCon') . ' — ' . $tiposValidos[$tipo_reporte],
                'subtitle' => 'Curso: ' . $cursoTit . ' · Período: ' . $periodoTit . ' · Generado el ' . date('d/m/Y H:i'),
                'headers' => ['Alumno', 'Situación en Curso', '% Asistencia', 'Llegadas Tarde', 'Faltas Período', 'Faltas Totales Ciclo', 'Estado'],
                'rows' => $rowsX,
                'empty_message' => 'No hay alumnos para el filtro y período seleccionados.',
            ]]);
        } else {
            $filename = 'reporte_asistencias_' . (int)$curso_detalle['anio'] . 'ro_' . $divSlug . '_' . date('Ymd') . '.csv';
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            echo "\xEF\xBB\xBF";
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Alumno', 'Situación en Curso', 'Asistencia %', 'Llegadas Tarde', 'Faltas Período', 'Faltas Totales Ciclo', 'Estado'], ';');
            foreach ($reporte_alumnos as $al) {
                $totC = (int)$al['total_clases_periodo'];
                $pct = $totC > 0 ? round(((int)$al['asistencias_efectivas'] / $totC) * 100, 1) : 100.0;
                $ft = (float)$al['faltas_totales'];
                $est = $ft >= $n3Lim
                    ? ($cfgInst['alerta_nivel_3_etiqueta'] . " ({$n3Txt} faltas)")
                    : ($ft >= $n2Lim
                        ? ($cfgInst['alerta_nivel_2_etiqueta'] . " ({$n2Txt} faltas)")
                        : ($ft >= $n1Lim
                            ? ($cfgInst['alerta_nivel_1_etiqueta'] . " ({$n1Txt} faltas)")
                            : 'Normal'));
                $sit = ((int)$al['cursa_actualmente'] === 1)
                    ? 'Cursando'
                    : (($al['estado_alumno'] === 'Egresado') ? 'Egresado' : 'Promovido / Histórico');
                fputcsv($out, [
                    $al['apellido'] . ', ' . $al['nombre'],
                    $sit,
                    number_format($pct, 1, ',', '') . '%',
                    (int)$al['llegadas_tarde_periodo'],
                    number_format((float)$al['faltas_periodo'], 2, ',', ''),
                    number_format($ft, 2, ',', ''),
                    $est
                ], ';');
            }
            fclose($out);
            exit;
        }
    }
}

// Paginación del reporte y del historial de reportes generados (carga bajo demanda)
$rPagePrec = max(1, (int)($_GET['rpage'] ?? 1));
$porPagRepPrec = 25;
$totalAlRepPrec = count($reporte_alumnos);
$totalPagRepPrec = max(1, (int)ceil($totalAlRepPrec / $porPagRepPrec));
if ($rPagePrec > $totalPagRepPrec) {
    $rPagePrec = $totalPagRepPrec;
}
$reporte_alumnos_pag = array_slice($reporte_alumnos, ($rPagePrec - 1) * $porPagRepPrec, $porPagRepPrec);

$buscarHist = trim($_GET['buscar_hist'] ?? '');
$hPagePrec = max(1, (int)($_GET['hpage'] ?? 1));
$porPagHistPrec = 15;
$verHistorial = ($buscarHist !== '' || isset($_GET['hpage']) || (isset($_GET['ver_historial']) && $_GET['ver_historial'] === '1'));
$historial_reportes = [];
$totalHistPrec = 0;
$totalPagHistPrec = 1;
if ($verHistorial) {
    $whereH = " WHERE r.generado_por_usuario_id = ? ";
    $typesH = "i";
    $paramsH = [$preceptor_id];
    if ($buscarHist !== '') {
        $whereH .= " AND (r.tipo LIKE ? OR r.parametros LIKE ? OR c.especialidad LIKE ?) ";
        $likeH = '%' . $buscarHist . '%';
        array_push($paramsH, $likeH, $likeH, $likeH);
        $typesH .= "sss";
    }
    $stmtCntH = mysqli_prepare(
        $conn,
        "SELECT COUNT(*) AS total
         FROM reportes r
         LEFT JOIN cursos c ON c.id = r.curso_id
         $whereH"
    );
    if ($stmtCntH) {
        mysqli_stmt_bind_param($stmtCntH, $typesH, ...$paramsH);
        mysqli_stmt_execute($stmtCntH);
        $totalHistPrec = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCntH))['total'] ?? 0);
        mysqli_stmt_close($stmtCntH);
    }
    $totalPagHistPrec = max(1, (int)ceil($totalHistPrec / $porPagHistPrec));
    if ($hPagePrec > $totalPagHistPrec) {
        $hPagePrec = $totalPagHistPrec;
    }
    $offsetH = ($hPagePrec - 1) * $porPagHistPrec;

    $stmtHist = mysqli_prepare(
        $conn,
        "SELECT r.id, r.tipo, r.curso_id, r.parametros, r.fecha_generacion,
                c.anio, c.division, c.especialidad
         FROM reportes r
         LEFT JOIN cursos c ON c.id = r.curso_id
         $whereH
         ORDER BY r.fecha_generacion DESC, r.id DESC
         LIMIT ? OFFSET ?"
    );
    if ($stmtHist) {
        $typesHPag = $typesH . "ii";
        $paramsHPag = array_merge($paramsH, [$porPagHistPrec, $offsetH]);
        mysqli_stmt_bind_param($stmtHist, $typesHPag, ...$paramsHPag);
        mysqli_stmt_execute($stmtHist);
        $resHist = mysqli_stmt_get_result($stmtHist);
        while ($resHist && ($rowH = mysqli_fetch_assoc($resHist))) {
            $historial_reportes[] = $rowH;
        }
        mysqli_stmt_close($stmtHist);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>GEdeCon - Reportes de Asistencias</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <link rel="stylesheet" href="../css/preceptor_reportes.css?v=20261218a">
    <style>
        .badge-sit-actual { display:inline-block; font-size:11px; font-weight:600; padding:2px 8px; border-radius:999px; background:var(--info-bg); color:var(--info-text); margin-left:6px; }
        .badge-sit-hist { display:inline-block; font-size:11px; font-weight:600; padding:2px 8px; border-radius:999px; background:var(--surface-alt); color:var(--muted); border:1px solid var(--border); margin-left:6px; }
    </style>
</head>
<body>
    <div class="container">
        <?php include("../includes/sidebar_preceptor.php"); ?>

        <div class="main">
            <div class="page-header hide-on-print">
                <h1>Reportes de Asistencias</h1>
            </div>

            <?php if ($aviso !== ""): ?>
                <div class="alert-<?php echo htmlspecialchars($tipo_aviso === 'success' ? 'success' : ($tipo_aviso === 'warning' ? 'warning' : 'error'), ENT_QUOTES, 'UTF-8'); ?> hide-on-print">
                    <?php echo htmlspecialchars($aviso, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <div class="card filters-card hide-on-print">
                <h2>Parámetros de Búsqueda</h2>

                <form method="GET" id="formReportePrec" class="report-filter-form">
                    <div class="filter-group">
                        <label for="curso_id">Curso:</label>
                        <select name="curso_id" id="curso_id" <?php echo $tipo_reporte === 'alumno_individual' ? '' : 'required'; ?>>
                            <option value=""><?php echo $tipo_reporte === 'alumno_individual' ? 'Todos mis cursos (filtro opcional)' : 'Seleccionar curso...'; ?></option>
                            <?php foreach ($cursos as $c): ?>
                                <option value="<?php echo (int)$c['id']; ?>" <?php echo $curso_seleccionado_id === (int)$c['id'] ? 'selected' : ''; ?>>
                                    <?php echo formatearCursoHtml($c['anio'], $c['division']); ?> - <?php echo htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8'); ?>
                                    <?php echo $c['tipo_cobertura'] === 'Reemplazo' ? ' (Reemplazo)' : ''; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label for="tipo">Tipo de Reporte:</label>
                        <select name="tipo" id="tipo">
                            <?php foreach ($tiposValidos as $clave => $etiqueta): ?>
                                <option value="<?php echo htmlspecialchars($clave, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $tipo_reporte === $clave ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($etiqueta, ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label for="fecha_desde">Desde (ciclo <?php echo date('Y'); ?>):</label>
                        <input
                            type="date"
                            name="fecha_desde"
                            id="fecha_desde"
                            value="<?php echo htmlspecialchars($fecha_desde, ENT_QUOTES, 'UTF-8'); ?>"
                            min="<?php echo htmlspecialchars($minFechaReporte, ENT_QUOTES, 'UTF-8'); ?>"
                            max="<?php echo htmlspecialchars($maxFechaReporte, ENT_QUOTES, 'UTF-8'); ?>"
                            required
                        >
                    </div>

                    <?php $minHastaPrec = ($fecha_desde >= $minFechaReporte && $fecha_desde <= $maxFechaReporte) ? $fecha_desde : $minFechaReporte; ?>
                    <div class="filter-group">
                        <label for="fecha_hasta">Hasta (máx. hoy):</label>
                        <input
                            type="date"
                            name="fecha_hasta"
                            id="fecha_hasta"
                            value="<?php echo htmlspecialchars($fecha_hasta, ENT_QUOTES, 'UTF-8'); ?>"
                            min="<?php echo htmlspecialchars($minHastaPrec, ENT_QUOTES, 'UTF-8'); ?>"
                            max="<?php echo htmlspecialchars($maxFechaReporte, ENT_QUOTES, 'UTF-8'); ?>"
                            required
                        >
                    </div>

                    <div style="grid-column: 1 / -1; display:flex; gap:8px; flex-wrap:wrap;">
                        <button type="button" class="btn-small btn-secondary" data-preset-rango-prec="7d">Últimos 7 días</button>
                        <button type="button" class="btn-small btn-secondary" data-preset-rango-prec="30d">Últimos 30 días</button>
                        <button type="button" class="btn-small btn-secondary" data-preset-rango-prec="mes">Este mes</button>
                        <button type="button" class="btn-small btn-secondary" data-preset-rango-prec="ciclo">Todo el ciclo <?php echo date('Y'); ?></button>
                    </div>

                    <!-- Buscador unificado de alumno individual (visible cuando tipo = alumno_individual) -->
                    <div id="precAlumnoIndWrap" class="filter-group" style="display:<?php echo $tipo_reporte === 'alumno_individual' ? 'block' : 'none'; ?>; grid-column: 1 / -1;">
                        <label for="buscarAlumnoPrec">Alumno (escribí para buscar o tocá para elegir) *</label>
                        <div class="ged-combobox" id="comboboxAlumnoPrec">
                            <input type="hidden" name="alumno_id" id="alumnoIdPrec" value="<?php echo (int)$alumno_seleccionado_id; ?>">
                            <div class="ged-combobox-input-wrap">
                                <input
                                    type="text"
                                    id="buscarAlumnoPrec"
                                    class="ged-combobox-input"
                                    role="combobox"
                                    aria-autocomplete="list"
                                    aria-expanded="false"
                                    aria-controls="listaAlumnosPrec"
                                    placeholder="Buscá por apellido, nombre o DNI..."
                                    value="<?php echo htmlspecialchars($alumnoPrecLabelInicial, ENT_QUOTES, 'UTF-8'); ?>"
                                    autocomplete="off"
                                >
                                <button type="button" id="limpiarAlumnoPrec" class="ged-combobox-clear" title="Limpiar alumno" aria-label="Limpiar alumno">×</button>
                            </div>
                            <div id="listaAlumnosPrec" class="ged-combobox-list" role="listbox"></div>
                        </div>
                    </div>

                    <div class="filter-actions" style="grid-column: 1 / -1;">
                        <button type="submit" name="generar" value="1" class="btn-filter">Generar Reporte</button>
                    </div>
                </form>
            </div>

            <?php if (!$consultarReporte): ?>
                <div class="card" style="text-align:center; padding:32px 20px;">
                    <p style="margin:0; color:var(--muted); font-size:0.95rem;">
                        Seleccioná el curso, el tipo de reporte y el rango de fechas del ciclo <?php echo date('Y'); ?>, y hacé clic en <strong>«Generar Reporte»</strong>.
                    </p>
                </div>
            <?php elseif (!$fechasValidas): ?>
                <!-- Error ya mostrado arriba -->
            <?php elseif ($tipo_reporte === 'alumno_individual' && $reporte_individual):
                $xlsxPrecInd = '?' . http_build_query([
                    'curso_id' => $curso_seleccionado_id,
                    'tipo' => 'alumno_individual',
                    'alumno_id' => $alumno_seleccionado_id,
                    'fecha_desde' => $fecha_desde,
                    'fecha_hasta' => $fecha_hasta,
                    'export' => 'xlsx',
                ]);
                renderizarReporteIndividualAlumno($reporte_individual, $cfgInst, $xlsxPrecInd);
            elseif ($curso_seleccionado_id > 0 && $curso_detalle): ?>
                <div class="card report-card">
                    <div class="report-header">
                        <div class="report-meta-info">
                            <span class="report-title-print">GEdeCon - <?php echo htmlspecialchars($tiposValidos[$tipo_reporte], ENT_QUOTES, 'UTF-8'); ?></span>
                            <h2>Curso: <?php echo formatearCursoHtml($curso_detalle['anio'], $curso_detalle['division']); ?> — <?php echo htmlspecialchars($tiposValidos[$tipo_reporte], ENT_QUOTES, 'UTF-8'); ?></h2>
                            <p class="report-subtitle"><?php echo htmlspecialchars($curso_detalle['especialidad'], ENT_QUOTES, 'UTF-8'); ?></p>
                            <p class="report-range">Período: <strong><?php echo date('d/m/Y', strtotime($fecha_desde)); ?></strong> al <strong><?php echo date('d/m/Y', strtotime($fecha_hasta)); ?></strong></p>
                        </div>
                        <div class="report-actions hide-on-print" style="display:flex; gap:10px; flex-wrap:wrap;">
                            <a href="?curso_id=<?php echo $curso_seleccionado_id; ?>&tipo=<?php echo urlencode($tipo_reporte); ?>&fecha_desde=<?php echo urlencode($fecha_desde); ?>&fecha_hasta=<?php echo urlencode($fecha_hasta); ?>&export=xlsx" class="btn-secondary">
                                Exportar Excel (.xlsx)
                            </a>
                            <button type="button" onclick="window.print()" class="btn-print">
                                Imprimir Reporte
                            </button>
                        </div>
                    </div>

                    <div class="table-container">
                        <table class="report-table">
                            <thead>
                                <tr>
                                    <th>Alumno</th>
                                    <th class="cell-center">Asistencia %</th>
                                    <th class="cell-center">Tardanzas</th>
                                    <th class="cell-center">Faltas Período</th>
                                    <th class="cell-center">Faltas Totales Ciclo</th>
                                    <th>Estado de Alerta</th>
                                    <th class="hide-on-print">Ficha</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($reporte_alumnos_pag) > 0): ?>
                                    <?php foreach ($reporte_alumnos_pag as $al): ?>
                                        <?php
                                            $total = (float)$al['faltas_totales'];
                                            $clases = (int)$al['total_clases_periodo'];
                                            $efectivas = (int)$al['asistencias_efectivas'];
                                            $porcentaje = $clases > 0 ? round(($efectivas / $clases) * 100, 1) : 100.0;
                                            $cursaActual = ((int)$al['cursa_actualmente'] === 1);

                                            $badge_class = 'status-ok';
                                            $badge_text = 'Normal';
                                            $row_class = '';

                                            if ($total >= $n3Lim) {
                                                $badge_class = 'status-critical';
                                                $badge_text = $cfgInst['alerta_nivel_3_etiqueta'] . " (>= {$n3Txt})";
                                                $row_class = 'row-critical';
                                            } elseif ($total >= $n2Lim) {
                                                $badge_class = 'status-warning';
                                                $badge_text = $cfgInst['alerta_nivel_2_etiqueta'] . " (>= {$n2Txt})";
                                                $row_class = 'row-warning';
                                            } elseif ($total >= $n1Lim) {
                                                $badge_class = 'status-info';
                                                $badge_text = $cfgInst['alerta_nivel_1_etiqueta'] . " (>= {$n1Txt})";
                                                $row_class = 'row-info';
                                            }
                                        ?>
                                        <tr class="<?php echo $row_class; ?>">
                                            <td>
                                                <strong><?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                                <?php if ($cursaActual): ?>
                                                    <span class="badge-sit-actual">Cursando</span>
                                                <?php elseif ($al['estado_alumno'] === 'Egresado'): ?>
                                                    <span class="badge-sit-hist">Egresado</span>
                                                <?php else: ?>
                                                    <span class="badge-sit-hist">Promovido / Histórico</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="cell-center text-bold" style="color: <?php echo $porcentaje < $pctMinAsist ? '#BE292F' : '#008750'; ?>;">
                                                <?php echo number_format($porcentaje, 1); ?>%
                                            </td>
                                            <td class="cell-center">
                                                <?php echo (int)$al['llegadas_tarde_periodo']; ?>
                                            </td>
                                            <td class="cell-center text-bold">
                                                <?php echo number_format((float)$al['faltas_periodo'], 2); ?>
                                            </td>
                                            <td class="cell-center text-bold">
                                                <?php echo number_format($total, 2); ?>
                                            </td>
                                            <td>
                                                <span class="alert-badge-report <?php echo $badge_class; ?>">
                                                    <?php echo htmlspecialchars($badge_text, ENT_QUOTES, 'UTF-8'); ?>
                                                </span>
                                            </td>
                                            <td class="hide-on-print">
                                                <a href="?curso_id=<?php echo $curso_seleccionado_id; ?>&tipo=alumno_individual&alumno_id=<?php echo (int)$al['alumno_id']; ?>&fecha_desde=<?php echo urlencode($fecha_desde); ?>&fecha_hasta=<?php echo urlencode($fecha_hasta); ?>" class="btn-small">
                                                    Ver ficha
                                                </a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="7" class="empty-table">No se encontraron registros para los filtros seleccionados en este curso.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($totalPagRepPrec > 1):
                        $baseRepPQs = [
                            'curso_id' => $curso_seleccionado_id,
                            'tipo' => $tipo_reporte,
                            'fecha_desde' => $fecha_desde,
                            'fecha_hasta' => $fecha_hasta,
                            'ver' => '1',
                        ];
                    ?>
                        <div class="ged-pagination hide-on-print">
                            <span>Página <?php echo $rPagePrec; ?> de <?php echo $totalPagRepPrec; ?> (<?php echo $totalAlRepPrec; ?> alumnos)</span>
                            <div class="ged-pagination-links">
                                <?php if ($rPagePrec > 1): ?>
                                    <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseRepPQs + ['rpage' => $rPagePrec - 1]), ENT_QUOTES, 'UTF-8'); ?>">← Anterior</a>
                                <?php endif; ?>
                                <?php for ($p = max(1, $rPagePrec - 2); $p <= min($totalPagRepPrec, $rPagePrec + 2); $p++): ?>
                                    <a class="ged-page-btn <?php echo $p === $rPagePrec ? 'active' : ''; ?>" href="?<?php echo htmlspecialchars(http_build_query($baseRepPQs + ['rpage' => $p]), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $p; ?></a>
                                <?php endfor; ?>
                                <?php if ($rPagePrec < $totalPagRepPrec): ?>
                                    <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseRepPQs + ['rpage' => $rPagePrec + 1]), ENT_QUOTES, 'UTF-8'); ?>">Siguiente →</a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="card empty-state-card hide-on-print">
                    <div class="empty-state">
                        <p>No tenés cursos asignados o seleccioná un curso y hacé clic en "Generar Reporte" para consultar las asistencias.</p>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Historial de reportes generados por el preceptor -->
            <div class="card hide-on-print" style="margin-top:24px;" id="historial-reportes">
                <h2 style="margin-bottom:14px;">Mis Reportes Generados</h2>
                <form method="GET" action="reportes.php#historial-reportes" style="display:flex; flex-wrap:wrap; gap:10px; align-items:flex-end; margin-bottom:14px;">
                    <div style="flex:1 1 220px;">
                        <label for="buscar_hist">Buscar en el historial</label>
                        <input type="text" id="buscar_hist" name="buscar_hist" placeholder="Tipo, alumno o curso..." value="<?php echo htmlspecialchars($buscarHist, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                    </div>
                    <div style="display:flex; gap:8px; flex-wrap:wrap;">
                        <button type="submit" class="btn">Buscar</button>
                        <a href="reportes.php?ver_historial=1#historial-reportes" class="btn-secondary">Ver recientes</a>
                        <?php if ($verHistorial): ?>
                            <a href="reportes.php" class="btn-secondary">Ocultar</a>
                        <?php endif; ?>
                    </div>
                </form>
                <?php if (!$verHistorial): ?>
                    <p style="margin:6px 0 0; color:var(--muted); font-size:0.9rem;">
                        Buscá en tu historial o tocá <strong>Ver recientes</strong> para consultar reportes anteriores.
                    </p>
                <?php else: ?>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Fecha de generación</th>
                                <th>Tipo</th>
                                <th>Curso</th>
                                <th>Período</th>
                                <th>Alumnos</th>
                                <th>Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($historial_reportes) > 0): ?>
                                <?php foreach ($historial_reportes as $hr):
                                    $params = json_decode((string)($hr['parametros'] ?? '{}'), true);
                                    if (!is_array($params)) $params = [];
                                    $pTipo = isset($params['tipo']) && isset($tiposValidos[$params['tipo']]) ? $params['tipo'] : 'todos';
                                    $pDesde = normalizarFecha($params['fecha_desde'] ?? null, date('Y-01-01'));
                                    $pHasta = normalizarFecha($params['fecha_hasta'] ?? null, date('Y-m-d'));
                                    $pTotal = isset($params['total_alumnos']) ? (int)$params['total_alumnos'] : null;
                                    $pAlId = (int)($params['alumno_id'] ?? 0);
                                    $pAlNom = (string)($params['alumno_nombre'] ?? '');
                                    $hCursoId = (int)($hr['curso_id'] ?? 0);
                                    $puedeAbrir = ($pTipo === 'alumno_individual' && $pAlId > 0) || ($hCursoId > 0 && in_array($hCursoId, $curso_ids_validos, true));
                                    $qsParams = [
                                        'curso_id' => $hCursoId,
                                        'tipo' => $pTipo,
                                        'fecha_desde' => $pDesde,
                                        'fecha_hasta' => $pHasta,
                                        'ver' => '1',
                                    ];
                                    if ($pTipo === 'alumno_individual' && $pAlId > 0) {
                                        $qsParams['alumno_id'] = $pAlId;
                                    }
                                    $qs = http_build_query($qsParams);
                                ?>
                                    <tr>
                                        <td><?php echo date('d/m/Y H:i', strtotime($hr['fecha_generacion'])); ?></td>
                                        <td><strong><?php echo htmlspecialchars($hr['tipo'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                        <td>
                                            <?php if ($pAlNom !== ''): ?>
                                                <strong><?php echo htmlspecialchars($pAlNom, ENT_QUOTES, 'UTF-8'); ?></strong>
                                                <?php if ($hr['anio'] !== null): ?>
                                                    <small>(<?php echo formatearCursoHtml($hr['anio'], $hr['division']); ?>)</small>
                                                <?php endif; ?>
                                            <?php elseif ($hr['anio'] !== null): ?>
                                                <?php echo formatearCursoHtml($hr['anio'], $hr['division']) . ' — ' . htmlspecialchars($hr['especialidad'] ?? '', ENT_QUOTES, 'UTF-8'); ?>
                                            <?php else: ?>
                                                Todos los cursos
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo date('d/m/Y', strtotime($pDesde)) . ' al ' . date('d/m/Y', strtotime($pHasta)); ?></td>
                                        <td><?php echo $pTotal !== null ? $pTotal : '—'; ?></td>
                                        <td>
                                            <?php if ($puedeAbrir): ?>
                                                <a href="?<?php echo htmlspecialchars($qs, ENT_QUOTES, 'UTF-8'); ?>" class="btn-small">Ver reporte</a>
                                                <a href="?<?php echo htmlspecialchars($qs, ENT_QUOTES, 'UTF-8'); ?>&export=xlsx" class="btn-small btn-secondary">Excel</a>
                                            <?php else: ?>
                                                <span style="color:var(--muted); font-size:12px;">Curso no asignado</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6" style="text-align:center; padding:18px; color:var(--muted);">
                                        No se encontraron reportes con esa búsqueda.
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($totalPagHistPrec > 1):
                    $baseHPQs = array_filter([
                        'buscar_hist' => $buscarHist !== '' ? $buscarHist : null,
                        'ver_historial' => '1',
                    ], static fn($v) => $v !== null);
                ?>
                    <div class="ged-pagination">
                        <span>Página <?php echo $hPagePrec; ?> de <?php echo $totalPagHistPrec; ?> (<?php echo $totalHistPrec; ?> reportes)</span>
                        <div class="ged-pagination-links">
                            <?php if ($hPagePrec > 1): ?>
                                <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseHPQs + ['hpage' => $hPagePrec - 1]), ENT_QUOTES, 'UTF-8'); ?>#historial-reportes">← Anterior</a>
                            <?php endif; ?>
                            <?php for ($p = max(1, $hPagePrec - 2); $p <= min($totalPagHistPrec, $hPagePrec + 2); $p++): ?>
                                <a class="ged-page-btn <?php echo $p === $hPagePrec ? 'active' : ''; ?>" href="?<?php echo htmlspecialchars(http_build_query($baseHPQs + ['hpage' => $p]), ENT_QUOTES, 'UTF-8'); ?>#historial-reportes"><?php echo $p; ?></a>
                            <?php endfor; ?>
                            <?php if ($hPagePrec < $totalPagHistPrec): ?>
                                <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseHPQs + ['hpage' => $hPagePrec + 1]), ENT_QUOTES, 'UTF-8'); ?>#historial-reportes">Siguiente →</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <script>
    (function () {
        var selTipoP = document.getElementById('tipo');
        var selCursoP = document.getElementById('curso_id');
        var wrapAlP = document.getElementById('precAlumnoIndWrap');
        var inpBusP = document.getElementById('buscarAlumnoPrec');
        var hidAlP = document.getElementById('alumnoIdPrec');
        var listAlP = document.getElementById('listaAlumnosPrec');
        var btnClearP = document.getElementById('limpiarAlumnoPrec');
        var comboboxPrec = document.getElementById('comboboxAlumnoPrec');
        var formPrec = document.getElementById('formReportePrec');
        var cachePrec = {};
        var lastItemsPrec = [];
        var activeIdxPrec = -1;
        var debouncePrec = null;

        function updateClearBtnPrec() {
            if (btnClearP && inpBusP) {
                btnClearP.style.display = inpBusP.value.trim() !== '' ? 'inline-flex' : 'none';
            }
        }

        function cerrarListaPrec() {
            if (listAlP) listAlP.classList.remove('open');
            if (inpBusP) inpBusP.setAttribute('aria-expanded', 'false');
            activeIdxPrec = -1;
        }

        function seleccionarAlumnoPrec(item) {
            if (!item) return;
            if (hidAlP) hidAlP.value = String(item.id);
            if (inpBusP) {
                inpBusP.value = item.label;
                inpBusP.setCustomValidity('');
            }
            cerrarListaPrec();
            updateClearBtnPrec();
        }

        function pintarItemsPrec(items, abrir) {
            if (!listAlP || !inpBusP) return;
            lastItemsPrec = items;
            activeIdxPrec = -1;
            var selectedId = hidAlP ? parseInt(hidAlP.value, 10) || 0 : 0;
            listAlP.innerHTML = '';
            if (items.length === 0) {
                var empty = document.createElement('div');
                empty.className = 'ged-combobox-empty';
                empty.textContent = 'No se encontraron alumnos con ese filtro.';
                listAlP.appendChild(empty);
            } else {
                items.forEach(function (a, idx) {
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.setAttribute('role', 'option');
                    btn.setAttribute('aria-selected', a.id === selectedId ? 'true' : 'false');
                    btn.dataset.idx = String(idx);
                    btn.className = 'ged-combobox-item' + (a.id === selectedId ? ' selected' : '');
                    btn.textContent = a.label;
                    btn.addEventListener('click', function () {
                        seleccionarAlumnoPrec(a);
                    });
                    listAlP.appendChild(btn);
                });
            }
            if (abrir) {
                listAlP.classList.add('open');
                inpBusP.setAttribute('aria-expanded', 'true');
            }
        }

        function moverFocoPrec(delta) {
            if (!listAlP || !listAlP.classList.contains('open')) {
                cargarListaPrec(true);
                return;
            }
            var btns = listAlP.querySelectorAll('.ged-combobox-item');
            if (btns.length === 0) return;
            activeIdxPrec = (activeIdxPrec + delta + btns.length) % btns.length;
            btns.forEach(function (b, i) {
                var act = i === activeIdxPrec;
                b.classList.toggle('selected', act);
                b.setAttribute('aria-selected', act ? 'true' : 'false');
                if (act && b.scrollIntoView) b.scrollIntoView({ block: 'nearest' });
            });
        }

        function cargarListaPrec(abrir) {
            if (!listAlP || !inpBusP) return;
            var q = inpBusP.value.trim();
            var cid = selCursoP ? parseInt(selCursoP.value, 10) || 0 : 0;
            var key = cid + '|' + q.toLowerCase();
            if (cachePrec[key]) {
                pintarItemsPrec(cachePrec[key], abrir);
                return;
            }
            listAlP.innerHTML = '<div class="ged-combobox-empty">Buscando alumnos...</div>';
            if (abrir) {
                listAlP.classList.add('open');
                inpBusP.setAttribute('aria-expanded', 'true');
            }
            fetch('../api/buscar_alumnos.php?q=' + encodeURIComponent(q) + '&curso_id=' + cid, { credentials: 'same-origin' })
                .then(function (r) { return r.ok ? r.json() : { items: [] }; })
                .then(function (data) {
                    var items = Array.isArray(data.items) ? data.items : [];
                    cachePrec[key] = items;
                    pintarItemsPrec(items, abrir);
                })
                .catch(function () {
                    pintarItemsPrec([], abrir);
                });
        }

        function syncTipoPrec() {
            var esInd = selTipoP && selTipoP.value === 'alumno_individual';
            if (wrapAlP) wrapAlP.style.display = esInd ? 'block' : 'none';
            if (selCursoP) {
                selCursoP.required = !esInd;
                if (selCursoP.options.length > 0 && selCursoP.options[0].value === '') {
                    selCursoP.options[0].textContent = esInd ? 'Todos mis cursos (filtro opcional)' : 'Seleccionar curso...';
                }
            }
            if (inpBusP) {
                inpBusP.required = esInd;
                if (!esInd) inpBusP.setCustomValidity('');
            }
        }

        if (selTipoP) selTipoP.addEventListener('change', syncTipoPrec);
        if (selCursoP) {
            selCursoP.addEventListener('change', function () {
                var cid = parseInt(selCursoP.value, 10) || 0;
                var curId = hidAlP ? parseInt(hidAlP.value, 10) || 0 : 0;
                if (cid > 0 && curId > 0) {
                    var found = lastItemsPrec.find(function (a) { return a.id === curId; });
                    if (found && found.curso_id !== cid) {
                        hidAlP.value = '0';
                        if (inpBusP) inpBusP.value = '';
                        updateClearBtnPrec();
                    }
                }
            });
        }
        if (inpBusP) {
            inpBusP.addEventListener('focus', function () { cargarListaPrec(true); });
            inpBusP.addEventListener('click', function () { cargarListaPrec(true); });
            inpBusP.addEventListener('input', function () {
                if (hidAlP) hidAlP.value = '0';
                inpBusP.setCustomValidity('');
                updateClearBtnPrec();
                clearTimeout(debouncePrec);
                debouncePrec = setTimeout(function () { cargarListaPrec(true); }, 160);
            });
            inpBusP.addEventListener('keydown', function (ev) {
                if (ev.key === 'ArrowDown') {
                    ev.preventDefault();
                    moverFocoPrec(1);
                } else if (ev.key === 'ArrowUp') {
                    ev.preventDefault();
                    moverFocoPrec(-1);
                } else if (ev.key === 'Enter' && listAlP && listAlP.classList.contains('open') && activeIdxPrec >= 0 && lastItemsPrec[activeIdxPrec]) {
                    ev.preventDefault();
                    seleccionarAlumnoPrec(lastItemsPrec[activeIdxPrec]);
                } else if (ev.key === 'Escape') {
                    cerrarListaPrec();
                }
            });
        }
        document.addEventListener('pointerdown', function (ev) {
            if (comboboxPrec && !comboboxPrec.contains(ev.target)) {
                cerrarListaPrec();
            }
        });
        if (btnClearP) {
            btnClearP.addEventListener('click', function () {
                if (hidAlP) hidAlP.value = '0';
                if (inpBusP) {
                    inpBusP.value = '';
                    inpBusP.setCustomValidity('');
                    inpBusP.focus();
                }
                updateClearBtnPrec();
                cargarListaPrec(true);
            });
        }
        var inpDesdeP = document.getElementById('fecha_desde');
        var inpHastaP = document.getElementById('fecha_hasta');
        var minAnioP = '<?php echo $minFechaReporte; ?>';
        var maxHoyP = '<?php echo $maxFechaReporte; ?>';

        function formatLocalYmdPrec(dt) {
            var y = dt.getFullYear();
            var m = String(dt.getMonth() + 1).padStart(2, '0');
            var d = String(dt.getDate()).padStart(2, '0');
            return y + '-' + m + '-' + d;
        }

        function parseLocalYmdPrec(str) {
            var p = String(str || '').split('-').map(Number);
            return new Date(p[0], (p[1] || 1) - 1, p[2] || 1);
        }

        function syncRangoFechasPrec(desdeCambio) {
            if (!inpDesdeP || !inpHastaP) return;
            inpDesdeP.setCustomValidity('');
            inpHastaP.setCustomValidity('');
            inpDesdeP.min = minAnioP;
            inpDesdeP.max = maxHoyP;
            inpHastaP.max = maxHoyP;
            var minH = (inpDesdeP.value && inpDesdeP.value >= minAnioP) ? inpDesdeP.value : minAnioP;
            inpHastaP.min = minH;
            if (desdeCambio && inpDesdeP.value && inpHastaP.value && inpHastaP.value < inpDesdeP.value) {
                inpHastaP.value = inpDesdeP.value <= maxHoyP ? inpDesdeP.value : maxHoyP;
            } else if (inpDesdeP.value && inpHastaP.value && inpHastaP.value < inpDesdeP.value) {
                inpHastaP.setCustomValidity('La fecha Hasta no puede ser anterior a la fecha Desde.');
            }
        }
        if (inpDesdeP) {
            inpDesdeP.addEventListener('input', function () { syncRangoFechasPrec(true); });
            inpDesdeP.addEventListener('change', function () { syncRangoFechasPrec(true); });
        }
        if (inpHastaP) {
            inpHastaP.addEventListener('input', function () { syncRangoFechasPrec(false); });
            inpHastaP.addEventListener('change', function () { syncRangoFechasPrec(false); });
        }
        syncRangoFechasPrec(false);

        document.querySelectorAll('[data-preset-rango-prec]').forEach(function (btnP) {
            btnP.addEventListener('click', function () {
                if (!inpDesdeP || !inpHastaP) return;
                var modo = btnP.getAttribute('data-preset-rango-prec');
                var hoy = parseLocalYmdPrec(maxHoyP);
                var dDesde = minAnioP;
                if (modo === '7d') {
                    hoy.setDate(hoy.getDate() - 6);
                    dDesde = formatLocalYmdPrec(hoy);
                } else if (modo === '30d') {
                    hoy.setDate(hoy.getDate() - 29);
                    dDesde = formatLocalYmdPrec(hoy);
                } else if (modo === 'mes') {
                    dDesde = maxHoyP.slice(0, 8) + '01';
                }
                if (dDesde < minAnioP) dDesde = minAnioP;
                inpDesdeP.value = dDesde;
                inpHastaP.value = maxHoyP;
                syncRangoFechasPrec(false);
            });
        });

        if (formPrec) {
            formPrec.addEventListener('submit', function (ev) {
                if (inpDesdeP && inpHastaP) {
                    var d1 = inpDesdeP.value || '';
                    var d2 = inpHastaP.value || '';
                    if (d1 < minAnioP || d2 < minAnioP) {
                        ev.preventDefault();
                        inpDesdeP.setCustomValidity('Solo se permiten fechas dentro del ciclo lectivo actual (desde el ' + minAnioP.split('-').reverse().join('/') + ').');
                        inpDesdeP.reportValidity();
                        return;
                    }
                    if (d1 > maxHoyP || d2 > maxHoyP) {
                        ev.preventDefault();
                        inpHastaP.setCustomValidity('No se permiten fechas futuras.');
                        inpHastaP.reportValidity();
                        return;
                    }
                    if (d1 > d2) {
                        ev.preventDefault();
                        inpHastaP.setCustomValidity('La fecha Hasta no puede ser anterior a la fecha Desde.');
                        inpHastaP.reportValidity();
                        return;
                    }
                }
                var esInd = selTipoP && selTipoP.value === 'alumno_individual';
                if (!esInd) return;
                var selId = hidAlP ? parseInt(hidAlP.value, 10) || 0 : 0;
                if (selId <= 0 && inpBusP) {
                    if (inpBusP.value.trim() !== '' && lastItemsPrec.length === 1) {
                        seleccionarAlumnoPrec(lastItemsPrec[0]);
                    } else {
                        ev.preventDefault();
                        inpBusP.setCustomValidity('Elegí un alumno de la lista.');
                        inpBusP.reportValidity();
                        cargarListaPrec(true);
                    }
                }
            });
        }
        syncTipoPrec();
        updateClearBtnPrec();
    })();
    </script>
</body>
</html>
