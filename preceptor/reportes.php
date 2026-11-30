<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");

protegerRol(["Preceptor"]);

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

$fecha_desde = isset($_GET['fecha_desde']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['fecha_desde'])
    ? $_GET['fecha_desde']
    : date('Y-01-01');
$fecha_hasta = isset($_GET['fecha_hasta']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['fecha_hasta'])
    ? $_GET['fecha_hasta']
    : date('Y-m-d');

$curso_detalle = null;
foreach ($cursos as $c) {
    if ((int)$c['id'] === $curso_seleccionado_id) {
        $curso_detalle = $c;
        break;
    }
}

$reporte_alumnos = [];
if ($curso_seleccionado_id > 0) {
    $stmtRep = mysqli_prepare(
        $conn,
        "SELECT
            al.id AS alumno_id,
            al.legajo,
            u.nombre,
            u.apellido,
            COALESCE((
                SELECT SUM(a.valor_falta)
                FROM asistencias a
                WHERE a.alumno_id = al.id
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
                  AND a3.fecha BETWEEN ? AND ?
            ), 0) AS total_clases_periodo,
            COALESCE((
                SELECT SUM(CASE WHEN a4.estado IN ('Presente', 'Llegada Tarde') OR a4.justificada = 1 THEN 1 ELSE 0 END)
                FROM asistencias a4
                WHERE a4.alumno_id = al.id
                  AND a4.fecha BETWEEN ? AND ?
            ), 0) AS asistencias_efectivas
         FROM alumno_curso ac
         INNER JOIN alumnos al ON al.id = ac.alumno_id
         INNER JOIN usuarios u ON u.id = al.usuario_id
         WHERE ac.curso_id = ?
           AND ac.es_actual = 1
           AND al.estado = 'Activo'
         ORDER BY faltas_totales DESC, u.apellido ASC, u.nombre ASC"
    );

    if ($stmtRep) {
        mysqli_stmt_bind_param(
            $stmtRep,
            "sssssssi",
            $fecha_desde,
            $fecha_hasta,
            $fecha_hasta,
            $fecha_desde,
            $fecha_hasta,
            $fecha_desde,
            $fecha_hasta,
            $curso_seleccionado_id
        );
        mysqli_stmt_execute($stmtRep);
        $resRep = mysqli_stmt_get_result($stmtRep);
        while ($row = mysqli_fetch_assoc($resRep)) {
            $reporte_alumnos[] = $row;
        }
        mysqli_stmt_close($stmtRep);
    }
}

// Exportación CSV compatible con Excel (UTF-8 con BOM)
if (isset($_GET['export']) && $_GET['export'] === 'csv' && $curso_seleccionado_id > 0 && $curso_detalle) {
    $filename = 'reporte_asistencias_' . (int)$curso_detalle['anio'] . 'ro_' . (int)$curso_detalle['division'] . '_' . date('Ymd') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Legajo', 'Alumno', 'Asistencia %', 'Faltas Período', 'Faltas Totales Ciclo', 'Estado'], ';');
    foreach ($reporte_alumnos as $al) {
        $totC = (int)$al['total_clases_periodo'];
        $pct = $totC > 0 ? round(((int)$al['asistencias_efectivas'] / $totC) * 100, 1) : 100.0;
        $ft = (float)$al['faltas_totales'];
        $est = $ft >= 28 ? 'Límite 28 faltas' : ($ft >= 20 ? 'Acta 20 faltas' : ($ft >= 10 ? 'Telecomunicado 10 faltas' : 'Normal'));
        fputcsv($out, [
            $al['legajo'],
            $al['apellido'] . ', ' . $al['nombre'],
            number_format($pct, 1, ',', '') . '%',
            number_format((float)$al['faltas_periodo'], 2, ',', ''),
            number_format($ft, 2, ',', ''),
            $est
        ], ';');
    }
    fclose($out);
    exit;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>GEdeCon - Reportes de Asistencias</title>
    <link rel="stylesheet" href="../css/style.css?v=20261130b">
    <link rel="stylesheet" href="../css/preceptor_sidebar.css">
    <link rel="stylesheet" href="../css/preceptor_reportes.css">
</head>
<body>
    <div class="container">
        <?php include("../includes/sidebar_preceptor.php"); ?>

        <div class="main">
            <div class="page-header hide-on-print">
                <h1>Reporte de Inasistencias</h1>
                <p>Consulte las faltas acumuladas, porcentaje de asistencia (requisito 75%) y nivel de alerta por curso</p>
            </div>

            <div class="card filters-card hide-on-print">
                <h2>Parámetros de Búsqueda</h2>

                <form method="GET" class="report-filter-form">
                    <div class="filter-group">
                        <label for="curso_id">Curso:</label>
                        <select name="curso_id" id="curso_id" required>
                            <option value="">Seleccionar curso...</option>
                            <?php foreach ($cursos as $c): ?>
                                <option value="<?php echo (int)$c['id']; ?>" <?php echo $curso_seleccionado_id === (int)$c['id'] ? 'selected' : ''; ?>>
                                    <?php echo (int)$c['anio']; ?>° <?php echo (int)$c['division']; ?>ª - <?php echo htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8'); ?>
                                    <?php echo $c['tipo_cobertura'] === 'Reemplazo' ? ' (Reemplazo)' : ''; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="filter-group">
                        <label for="fecha_desde">Desde:</label>
                        <input type="date" name="fecha_desde" id="fecha_desde" value="<?php echo htmlspecialchars($fecha_desde, ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>

                    <div class="filter-group">
                        <label for="fecha_hasta">Hasta:</label>
                        <input type="date" name="fecha_hasta" id="fecha_hasta" value="<?php echo htmlspecialchars($fecha_hasta, ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>

                    <div class="filter-actions">
                        <button type="submit" class="btn-filter">Generar Reporte</button>
                    </div>
                </form>
            </div>

            <?php if ($curso_seleccionado_id > 0 && $curso_detalle): ?>
                <div class="card report-card">
                    <div class="report-header">
                        <div class="report-meta-info">
                            <span class="report-title-print">GEdeCon - Reporte de Inasistencias</span>
                            <h2>Curso: <?php echo (int)$curso_detalle['anio']; ?>° <?php echo (int)$curso_detalle['division']; ?>ª</h2>
                            <p class="report-subtitle"><?php echo htmlspecialchars($curso_detalle['especialidad'], ENT_QUOTES, 'UTF-8'); ?></p>
                            <p class="report-range">Período: <strong><?php echo date('d/m/Y', strtotime($fecha_desde)); ?></strong> al <strong><?php echo date('d/m/Y', strtotime($fecha_hasta)); ?></strong></p>
                        </div>
                        <div class="report-actions hide-on-print" style="display:flex; gap:10px; flex-wrap:wrap;">
                            <a href="?curso_id=<?php echo $curso_seleccionado_id; ?>&fecha_desde=<?php echo urlencode($fecha_desde); ?>&fecha_hasta=<?php echo urlencode($fecha_hasta); ?>&export=csv" class="btn-secondary">
                                Exportar CSV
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
                                    <th>Legajo</th>
                                    <th>Alumno</th>
                                    <th class="cell-center">Asistencia %</th>
                                    <th class="cell-center">Faltas Período</th>
                                    <th class="cell-center">Faltas Totales Ciclo</th>
                                    <th>Estado de Alerta</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($reporte_alumnos) > 0): ?>
                                    <?php foreach ($reporte_alumnos as $al): ?>
                                        <?php
                                            $total = (float)$al['faltas_totales'];
                                            $clases = (int)$al['total_clases_periodo'];
                                            $efectivas = (int)$al['asistencias_efectivas'];
                                            $porcentaje = $clases > 0 ? round(($efectivas / $clases) * 100, 1) : 100.0;

                                            $badge_class = 'status-ok';
                                            $badge_text = 'Normal';
                                            $row_class = '';

                                            if ($total >= 28) {
                                                $badge_class = 'status-critical';
                                                $badge_text = 'Límite Superado (>= 28)';
                                                $row_class = 'row-critical';
                                            } elseif ($total >= 20) {
                                                $badge_class = 'status-warning';
                                                $badge_text = 'Alerta Alta (>= 20)';
                                                $row_class = 'row-warning';
                                            } elseif ($total >= 10) {
                                                $badge_class = 'status-info';
                                                $badge_text = 'Alerta Media (>= 10)';
                                                $row_class = 'row-info';
                                            }
                                        ?>
                                        <tr class="<?php echo $row_class; ?>">
                                            <td class="cell-legajo"><?php echo htmlspecialchars($al['legajo'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                            </td>
                                            <td class="cell-center text-bold" style="color: <?php echo $porcentaje < 75 ? '#BE292F' : '#008750'; ?>;">
                                                <?php echo number_format($porcentaje, 1); ?>%
                                            </td>
                                            <td class="cell-center text-bold">
                                                <?php echo number_format((float)$al['faltas_periodo'], 2); ?>
                                            </td>
                                            <td class="cell-center text-bold">
                                                <?php echo number_format($total, 2); ?>
                                            </td>
                                            <td>
                                                <span class="alert-badge-report <?php echo $badge_class; ?>">
                                                    <?php echo $badge_text; ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="empty-table">No se encontraron alumnos registrados en este curso.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php else: ?>
                <div class="card empty-state-card hide-on-print">
                    <div class="empty-state">
                        <p>Selecciona un curso y haz clic en "Generar Reporte" para ver las inasistencias.</p>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
