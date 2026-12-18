<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../preceptor/horarios_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Profesor"]);

$profesor_id = (int)$_SESSION['usuario_id'];
$materias = obtenerMateriasDeProfesor($conn, $profesor_id);

$cursosUnicos = [];
foreach ($materias as $m) {
    $cursosUnicos[(int)$m['curso_id']] = true;
}

// Registros cargados hoy por este profesor
$tomasHoy = 0;
$stmtH = mysqli_prepare(
    $conn,
    "SELECT COUNT(DISTINCT curso_materia_id) AS total
     FROM asistencias
     WHERE registrado_por_usuario_id = ? AND fecha = CURDATE()"
);
if ($stmtH) {
    mysqli_stmt_bind_param($stmtH, "i", $profesor_id);
    mysqli_stmt_execute($stmtH);
    $rH = mysqli_stmt_get_result($stmtH);
    if ($rowH = mysqli_fetch_assoc($rH)) {
        $tomasHoy = (int)$rowH['total'];
    }
    mysqli_stmt_close($stmtH);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Panel de Profesor - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_profesor.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Hola, <?php echo htmlspecialchars($_SESSION['nombre'] ?? 'Profesor', ENT_QUOTES, 'UTF-8'); ?></h1>
            <p>Panel de Profesor — Tomá asistencia en tus materias y consultá el estado de tus cursos.</p>
        </div>

        <div class="dashboard-grid">
            <div class="info-box">
                <h3>Materias asignadas</h3>
                <div class="stat-number"><?php echo count($materias); ?></div>
            </div>
            <div class="info-box">
                <h3>Cursos a cargo</h3>
                <div class="stat-number"><?php echo count($cursosUnicos); ?></div>
            </div>
            <div class="info-box">
                <h3>Asistencias tomadas hoy</h3>
                <div class="stat-number"><?php echo $tomasHoy; ?></div>
            </div>
        </div>

        <div class="card">
            <h2>Mis cursos y materias</h2>
            <?php if (count($materias) === 0): ?>
                <p>Todavía no tenés materias asignadas en cursos activos.</p>
            <?php else: ?>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Curso</th>
                                <th>Especialidad</th>
                                <th>Materia</th>
                                <th>Aula</th>
                                <th>Turno</th>
                                <th>Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($materias as $m):
                                $detTurno = obtenerDetalleTurno($m['turno'] ?? null);
                            ?>
                                <tr>
                                    <td><strong><?php echo formatearCursoHtml($m['anio'], $m['division']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($m['especialidad'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($m['materia_nombre'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($m['aula'] ?: 'Sin asignar', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($detTurno['nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                        <div style="font-size:12px; color:var(--muted);"><?php echo htmlspecialchars($detTurno['rango'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    </td>
                                    <td>
                                        <?php
                                        $puedeTomarProf = usuarioTienePermiso($conn, 'tomar_asistencia');
                                        $puedeConsultarProf = usuarioTienePermiso($conn, 'consultar_asistencia');
                                        ?>
                                        <div class="acciones-wrap">
                                        <?php if ($puedeTomarProf): ?>
                                            <a href="asistencia.php?curso_materia_id=<?php echo (int)$m['curso_materia_id']; ?>&fecha=<?php echo date('Y-m-d'); ?>" class="btn-small">Tomar asistencia</a>
                                        <?php endif; ?>
                                        <?php if ($puedeConsultarProf): ?>
                                            <a href="consultas.php?curso_materia_id=<?php echo (int)$m['curso_materia_id']; ?>" class="btn-small btn-secondary">Consultar</a>
                                        <?php endif; ?>
                                        <?php if (!$puedeTomarProf && !$puedeConsultarProf): ?>
                                            <span style="font-size:0.8rem; color:var(--muted);">Sin funciones habilitadas</span>
                                        <?php endif; ?>
                                        </div>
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
