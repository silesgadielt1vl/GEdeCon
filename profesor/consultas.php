<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../preceptor/horarios_helper.php");
require_once("../includes/permisos_helper.php");
require_once("../includes/excel_helper.php");
require_once("../includes/fecha_helper.php");

protegerRol(["Profesor"]);
requerirPermiso($conn, 'consultar_asistencia');

$profesor_id = (int)$_SESSION['usuario_id'];
$cfgInst = obtenerConfigInstitucional($conn);
$pctMinAsist = (int)$cfgInst['porcentaje_asistencia_minimo'];
$materias = obtenerMateriasDeProfesor($conn, $profesor_id);
$materiasPorId = [];
foreach ($materias as $m) {
    $materiasPorId[(int)$m['curso_materia_id']] = $m;
}

$cm_id = (int)($_GET['curso_materia_id'] ?? 0);
if ($cm_id > 0 && !isset($materiasPorId[$cm_id])) {
    $cm_id = 0;
}
$fecha_desde_p = trim((string)($_GET['fecha_desde'] ?? ''));
$fecha_hasta_p = trim((string)($_GET['fecha_hasta'] ?? ''));
if ($fecha_desde_p !== '' && !esFechaValida($fecha_desde_p)) {
    $fecha_desde_p = '';
}
if ($fecha_hasta_p !== '' && !esFechaValida($fecha_hasta_p)) {
    $fecha_hasta_p = '';
}
if ($fecha_desde_p !== '' && $fecha_hasta_p !== '' && $fecha_hasta_p < $fecha_desde_p) {
    $fecha_hasta_p = $fecha_desde_p;
}
$paginaProf = max(1, (int)($_GET['page'] ?? 1));
$porPaginaProf = 25;

$resumenAlumnos = [];
if ($cm_id > 0) {
    $curso_id = (int)$materiasPorId[$cm_id]['curso_id'];
    $joinFechaSql = "";
    $typesProf = "i";
    $paramsProf = [$cm_id];
    if ($fecha_desde_p !== '') {
        $joinFechaSql .= " AND a.fecha >= ? ";
        $typesProf .= "s";
        $paramsProf[] = $fecha_desde_p;
    }
    if ($fecha_hasta_p !== '') {
        $joinFechaSql .= " AND a.fecha <= ? ";
        $typesProf .= "s";
        $paramsProf[] = $fecha_hasta_p;
    }
    $typesProf .= "i";
    $paramsProf[] = $curso_id;

    $stmt = mysqli_prepare(
        $conn,
        "SELECT al.legajo, u.apellido, u.nombre,
                COUNT(a.id) AS total_clases,
                COALESCE(SUM(CASE WHEN a.estado IN ('Presente', 'Llegada Tarde') OR a.justificada = 1 THEN 1 ELSE 0 END), 0) AS efectivas,
                COALESCE(SUM(CASE WHEN a.justificada = 0 THEN a.valor_falta ELSE 0.00 END), 0.00) AS faltas_injust,
                COALESCE(SUM(CASE WHEN a.justificada = 1 THEN 1 ELSE 0 END), 0) AS justificadas
         FROM alumno_curso ac
         INNER JOIN alumnos al ON al.id = ac.alumno_id
         INNER JOIN usuarios u ON u.id = al.usuario_id
         LEFT JOIN asistencias a ON a.alumno_id = al.id AND a.curso_materia_id = ? $joinFechaSql
         WHERE ac.curso_id = ? AND ac.es_actual = 1 AND al.estado = 'Activo' AND u.activo = 1
         GROUP BY al.id, al.legajo, u.apellido, u.nombre
         ORDER BY u.apellido ASC, u.nombre ASC"
    );
    mysqli_stmt_bind_param($stmt, $typesProf, ...$paramsProf);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $resumenAlumnos[] = $row;
    }
    mysqli_stmt_close($stmt);
}

$totalAlumnosProf = count($resumenAlumnos);
$totalPagProf = max(1, (int)ceil($totalAlumnosProf / $porPaginaProf));
if ($paginaProf > $totalPagProf) {
    $paginaProf = $totalPagProf;
}
$resumenAlumnosPag = array_slice($resumenAlumnos, ($paginaProf - 1) * $porPaginaProf, $porPaginaProf);

$exportProf = strtolower(trim((string)($_GET['export'] ?? '')));
if (in_array($exportProf, ['xlsx', 'csv'], true) && $cm_id > 0 && isset($materiasPorId[$cm_id])) {
    $mInfo = $materiasPorId[$cm_id];
    $matSlug = preg_replace('/[^a-zA-Z0-9_-]/', '_', $mInfo['materia_nombre']);
    if ($exportProf === 'xlsx') {
        $rowsP = [];
        foreach ($resumenAlumnos as $r) {
            $pct = (int)$r['total_clases'] > 0 ? round(((int)$r['efectivas'] / (int)$r['total_clases']) * 100, 1) : 100.0;
            $rowsP[] = [
                $r['apellido'] . ', ' . $r['nombre'],
                ['v' => (int)$r['total_clases'], 't' => 'int'],
                ['v' => (float)$r['faltas_injust'], 't' => 'dec'],
                ['v' => (int)$r['justificadas'], 't' => 'int'],
                ['v' => number_format($pct, 1, ',', '') . '%', 't' => 'center'],
                ['v' => ($pct >= $pctMinAsist ? 'En condiciones' : "Debajo del {$pctMinAsist}%"), 't' => ($pct >= $pctMinAsist ? 'badge_ok' : 'badge_risk')],
            ];
        }
        $cursoTitP = formatearCurso($mInfo['anio'], $mInfo['division']) . ' — ' . ($mInfo['especialidad'] ?? '');
        gedeconDescargarXlsx("asistencia_{$matSlug}_" . date('Ymd') . '.xlsx', [[
            'name' => 'Asistencia',
            'title' => (string)($cfgInst['nombre_escuela'] ?? 'GEdeCon') . ' — ' . $mInfo['materia_nombre'],
            'subtitle' => 'Curso: ' . $cursoTitP . ' · Generado el ' . date('d/m/Y H:i') . ' · Mínimo: ' . $pctMinAsist . '%',
            'headers' => ['Alumno', 'Clases Registradas', 'Faltas Injustificadas', 'Justificadas', '% Asistencia', 'Condición'],
            'rows' => $rowsP,
            'empty_message' => 'No hay datos de asistencia para mostrar en esta materia.',
        ]]);
    } else {
        $fname = 'asistencia_' . $matSlug . '_' . date('Ymd') . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Alumno', 'Clases registradas', 'Faltas injustificadas', 'Justificadas', '% Asistencia', 'Condición'], ';');
        foreach ($resumenAlumnos as $r) {
            $pct = (int)$r['total_clases'] > 0 ? round(((int)$r['efectivas'] / (int)$r['total_clases']) * 100, 1) : 100.0;
            fputcsv($out, [
                $r['apellido'] . ', ' . $r['nombre'],
                (int)$r['total_clases'],
                number_format((float)$r['faltas_injust'], 2, ',', ''),
                (int)$r['justificadas'],
                number_format($pct, 1, ',', '') . '%',
                $pct >= $pctMinAsist ? 'En condiciones' : "Debajo del {$pctMinAsist}%"
            ], ';');
        }
        fclose($out);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Consultar Asistencia - Profesor - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_profesor.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Consultar Asistencia de Mis Cursos</h1>
            <p>Seguimiento de asistencias, faltas injustificadas y cumplimiento del <?php echo $pctMinAsist; ?>% en tus materias asignadas.</p>
        </div>

        <div class="filter-box">
            <form method="GET" class="filter-grid">
                <div>
                    <label for="curso_materia_id">Curso y Materia</label>
                    <select id="curso_materia_id" name="curso_materia_id">
                        <option value="0">— Seleccioná un curso y materia —</option>
                        <?php foreach ($materias as $m): ?>
                            <option value="<?php echo (int)$m['curso_materia_id']; ?>" <?php echo (int)$m['curso_materia_id'] === $cm_id ? 'selected' : ''; ?>>
                                <?php echo formatearCursoHtml($m['anio'], $m['division']) . ' (' . htmlspecialchars($m['especialidad'], ENT_QUOTES, 'UTF-8') . ') — ' . htmlspecialchars($m['materia_nombre'], ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="profFechaDesde">Desde</label>
                    <input type="date" id="profFechaDesde" name="fecha_desde" min="<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($fecha_desde_p, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div>
                    <label for="profFechaHasta">Hasta</label>
                    <input type="date" id="profFechaHasta" name="fecha_hasta" min="<?php echo htmlspecialchars($fecha_desde_p !== '' ? $fecha_desde_p : fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($fecha_hasta_p, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="filter-buttons">
                    <button type="submit" class="btn">Consultar</button>
                    <?php if ($cm_id > 0 || $fecha_desde_p !== '' || $fecha_hasta_p !== ''): ?>
                        <a href="consultas.php" class="btn-secondary">Ocultar</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <?php if ($cm_id <= 0): ?>
            <div class="card" style="text-align:center; padding:34px 20px;">
                <p style="margin:0; color:var(--muted); font-size:0.95rem;">
                    Seleccioná un <strong>Curso y Materia</strong> arriba para consultar el resumen de asistencias.
                </p>
            </div>
        <?php else: ?>
        <div class="card">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                <div>
                    <h2 style="margin:0;">Resumen por alumno</h2>
                    <?php if ($cm_id > 0 && isset($materiasPorId[$cm_id])):
                        $mSel = $materiasPorId[$cm_id];
                        $detTurnoC = obtenerDetalleTurno($mSel['turno'] ?? null);
                    ?>
                        <div style="font-size:13px; color:var(--muted); margin-top:4px;">
                            <strong>Aula:</strong> <?php echo htmlspecialchars($mSel['aula'] ?: 'Sin asignar', ENT_QUOTES, 'UTF-8'); ?>
                            &nbsp;|&nbsp;
                            <strong>Turno:</strong> <?php echo htmlspecialchars($detTurnoC['nombre'] . ' (' . $detTurnoC['rango'] . ')', ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if ($cm_id > 0 && count($resumenAlumnos) > 0):
                    $profExpQs = http_build_query(array_filter([
                        'curso_materia_id' => $cm_id,
                        'fecha_desde' => $fecha_desde_p !== '' ? $fecha_desde_p : null,
                        'fecha_hasta' => $fecha_hasta_p !== '' ? $fecha_hasta_p : null,
                        'export' => 'xlsx',
                    ], static fn($v) => $v !== null));
                ?>
                    <a href="?<?php echo htmlspecialchars($profExpQs, ENT_QUOTES, 'UTF-8'); ?>" class="btn-secondary" style="padding:8px 14px; font-size:0.84rem;">Exportar Excel (.xlsx)</a>
                <?php endif; ?>
            </div>
            <?php if (count($resumenAlumnos) === 0): ?>
                <p>No hay datos de asistencia para mostrar en esta materia.</p>
            <?php else: ?>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Alumno</th>
                                <th>Clases registradas</th>
                                <th>Faltas injustificadas</th>
                                <th>Justificadas</th>
                                <th>% Asistencia</th>
                                <th>Condición</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($resumenAlumnosPag as $r):
                                $pct = (int)$r['total_clases'] > 0 ? round(((int)$r['efectivas'] / (int)$r['total_clases']) * 100, 1) : 100.0;
                            ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($r['apellido'] . ', ' . $r['nombre'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><?php echo (int)$r['total_clases']; ?></td>
                                    <td><?php echo number_format((float)$r['faltas_injust'], 2); ?></td>
                                    <td><?php echo (int)$r['justificadas']; ?></td>
                                    <td><strong><?php echo number_format($pct, 1); ?>%</strong></td>
                                    <td>
                                        <span class="<?php echo $pct >= $pctMinAsist ? 'badge-ok' : 'badge-risk'; ?>">
                                            <?php echo $pct >= $pctMinAsist ? 'En condiciones' : "Debajo del {$pctMinAsist}%"; ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($totalPagProf > 1):
                    $basePQs = array_filter([
                        'curso_materia_id' => $cm_id,
                        'fecha_desde' => $fecha_desde_p !== '' ? $fecha_desde_p : null,
                        'fecha_hasta' => $fecha_hasta_p !== '' ? $fecha_hasta_p : null,
                    ], static fn($v) => $v !== null);
                ?>
                    <div class="ged-pagination">
                        <span>Página <?php echo $paginaProf; ?> de <?php echo $totalPagProf; ?> (<?php echo $totalAlumnosProf; ?> alumnos)</span>
                        <div class="ged-pagination-links">
                            <?php if ($paginaProf > 1): ?>
                                <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($basePQs + ['page' => $paginaProf - 1]), ENT_QUOTES, 'UTF-8'); ?>">← Anterior</a>
                            <?php endif; ?>
                            <?php for ($p = max(1, $paginaProf - 2); $p <= min($totalPagProf, $paginaProf + 2); $p++): ?>
                                <a class="ged-page-btn <?php echo $p === $paginaProf ? 'active' : ''; ?>" href="?<?php echo htmlspecialchars(http_build_query($basePQs + ['page' => $p]), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $p; ?></a>
                            <?php endfor; ?>
                            <?php if ($paginaProf < $totalPagProf): ?>
                                <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($basePQs + ['page' => $paginaProf + 1]), ENT_QUOTES, 'UTF-8'); ?>">Siguiente →</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>
<script>
(function () {
    var d1 = document.getElementById('profFechaDesde');
    var d2 = document.getElementById('profFechaHasta');
    function syncP(desdeCambio) {
        if (!d1 || !d2) return;
        d2.setCustomValidity('');
        d2.min = d1.value || '<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>';
        if (desdeCambio && d1.value && d2.value && d2.value < d1.value) d2.value = d1.value;
        else if (d1.value && d2.value && d2.value < d1.value) d2.setCustomValidity('La fecha Hasta no puede ser anterior a Desde.');
    }
    if (d1) { d1.addEventListener('input', function () { syncP(true); }); d1.addEventListener('change', function () { syncP(true); }); }
    if (d2) { d2.addEventListener('input', function () { syncP(false); }); d2.addEventListener('change', function () { syncP(false); }); }
})();
</script>
</body>
</html>
