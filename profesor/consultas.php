<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");

protegerRol(["Profesor"]);

$profesor_id = (int)$_SESSION['usuario_id'];
$materias = obtenerMateriasDeProfesor($conn, $profesor_id);
$materiasPorId = [];
foreach ($materias as $m) {
    $materiasPorId[(int)$m['curso_materia_id']] = $m;
}

$cm_id = (int)($_GET['curso_materia_id'] ?? (count($materias) > 0 ? $materias[0]['curso_materia_id'] : 0));
if ($cm_id > 0 && !isset($materiasPorId[$cm_id])) {
    $cm_id = 0;
}

$resumenAlumnos = [];
if ($cm_id > 0) {
    $curso_id = (int)$materiasPorId[$cm_id]['curso_id'];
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
         LEFT JOIN asistencias a ON a.alumno_id = al.id AND a.curso_materia_id = ?
         WHERE ac.curso_id = ? AND ac.es_actual = 1 AND al.estado = 'Activo'
         GROUP BY al.id, al.legajo, u.apellido, u.nombre
         ORDER BY u.apellido ASC, u.nombre ASC"
    );
    mysqli_stmt_bind_param($stmt, "ii", $cm_id, $curso_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $resumenAlumnos[] = $row;
    }
    mysqli_stmt_close($stmt);
}

if (isset($_GET['export']) && $_GET['export'] === 'csv' && $cm_id > 0 && isset($materiasPorId[$cm_id])) {
    $mInfo = $materiasPorId[$cm_id];
    $fname = 'asistencia_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $mInfo['materia_nombre']) . '_' . date('Ymd') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Legajo', 'Alumno', 'Clases registradas', 'Faltas injustificadas', 'Justificadas', '% Asistencia', 'Condición'], ';');
    foreach ($resumenAlumnos as $r) {
        $pct = (int)$r['total_clases'] > 0 ? round(((int)$r['efectivas'] / (int)$r['total_clases']) * 100, 1) : 100.0;
        fputcsv($out, [
            $r['legajo'],
            $r['apellido'] . ', ' . $r['nombre'],
            (int)$r['total_clases'],
            number_format((float)$r['faltas_injust'], 2, ',', ''),
            (int)$r['justificadas'],
            number_format($pct, 1, ',', '') . '%',
            $pct >= 75 ? 'En condiciones' : 'Debajo del 75%'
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
    <title>Consultar Asistencia - Profesor - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261130b">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_profesor.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Consultar Asistencia de Mis Cursos</h1>
            <p>Seguimiento de asistencias, faltas injustificadas y cumplimiento del 75% en tus materias asignadas.</p>
        </div>

        <div class="filter-box">
            <form method="GET" class="filter-grid">
                <div>
                    <label for="curso_materia_id">Curso y Materia</label>
                    <select id="curso_materia_id" name="curso_materia_id" onchange="this.form.submit()">
                        <?php foreach ($materias as $m): ?>
                            <option value="<?php echo (int)$m['curso_materia_id']; ?>" <?php echo (int)$m['curso_materia_id'] === $cm_id ? 'selected' : ''; ?>>
                                <?php echo (int)$m['anio'] . '° ' . (int)$m['division'] . 'ª (' . htmlspecialchars($m['especialidad'], ENT_QUOTES, 'UTF-8') . ') — ' . htmlspecialchars($m['materia_nombre'], ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>
        </div>

        <div class="card">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                <h2 style="margin:0;">Resumen por alumno</h2>
                <?php if ($cm_id > 0 && count($resumenAlumnos) > 0): ?>
                    <a href="?curso_materia_id=<?php echo $cm_id; ?>&export=csv" class="btn-secondary" style="padding:8px 14px; font-size:0.84rem;">Exportar CSV</a>
                <?php endif; ?>
            </div>
            <?php if (count($resumenAlumnos) === 0): ?>
                <p>No hay datos de asistencia para mostrar en esta materia.</p>
            <?php else: ?>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Legajo</th>
                                <th>Alumno</th>
                                <th>Clases registradas</th>
                                <th>Faltas injustificadas</th>
                                <th>Justificadas</th>
                                <th>% Asistencia</th>
                                <th>Condición</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($resumenAlumnos as $r):
                                $pct = (int)$r['total_clases'] > 0 ? round(((int)$r['efectivas'] / (int)$r['total_clases']) * 100, 1) : 100.0;
                            ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($r['legajo'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><strong><?php echo htmlspecialchars($r['apellido'] . ', ' . $r['nombre'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><?php echo (int)$r['total_clases']; ?></td>
                                    <td><?php echo number_format((float)$r['faltas_injust'], 2); ?></td>
                                    <td><?php echo (int)$r['justificadas']; ?></td>
                                    <td><strong><?php echo number_format($pct, 1); ?>%</strong></td>
                                    <td>
                                        <span class="<?php echo $pct >= 75 ? 'badge-ok' : 'badge-risk'; ?>">
                                            <?php echo $pct >= 75 ? 'En condiciones' : 'Debajo del 75%'; ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
