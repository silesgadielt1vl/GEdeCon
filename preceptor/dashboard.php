<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Preceptor"]);

$preceptor_id = (int)$_SESSION['usuario_id'];

// Cursos asignados como titular o cubiertos por reemplazo activo
$cursos_preceptor = obtenerCursosDePreceptor($conn, $preceptor_id);
$total_cursos = count($cursos_preceptor);
$curso_ids = array_map(fn($c) => (int)$c['id'], $cursos_preceptor);

// Asistencias registradas hoy por el preceptor
$asistencias_hoy = 0;
$tardes_hoy = 0;
$ausentes_hoy = 0;

$stmtStats = mysqli_prepare(
    $conn,
    "SELECT
        COUNT(*) AS total,
        COALESCE(SUM(CASE WHEN estado = 'Llegada Tarde' THEN 1 ELSE 0 END), 0) AS tardes,
        COALESCE(SUM(CASE WHEN estado IN ('Ausente', 'Ausente con Presente') THEN 1 ELSE 0 END), 0) AS ausentes
     FROM asistencias
     WHERE registrado_por_usuario_id = ?
       AND fecha = CURDATE()"
);
if ($stmtStats) {
    mysqli_stmt_bind_param($stmtStats, "i", $preceptor_id);
    mysqli_stmt_execute($stmtStats);
    $resStats = mysqli_stmt_get_result($stmtStats);
    if ($rowStats = mysqli_fetch_assoc($resStats)) {
        $asistencias_hoy = (int)$rowStats['total'];
        $tardes_hoy = (int)$rowStats['tardes'];
        $ausentes_hoy = (int)$rowStats['ausentes'];
    }
    mysqli_stmt_close($stmtStats);
}

// Materias de los cursos del preceptor (titular + reemplazos)
$materias_lista = [];
$alertas_lista = [];

if (count($curso_ids) > 0) {
    $inPlaceholders = implode(',', array_fill(0, count($curso_ids), '?'));
    $types = str_repeat('i', count($curso_ids));

    $sqlMat = "
        SELECT
            cm.id AS curso_materia_id,
            c.id AS curso_id,
            c.anio,
            c.division,
            c.especialidad,
            m.nombre AS materia
        FROM curso_materia cm
        INNER JOIN cursos c ON c.id = cm.curso_id
        INNER JOIN materias m ON m.id = cm.materia_id
        WHERE cm.curso_id IN ($inPlaceholders)
          AND cm.activo = 1
        ORDER BY c.anio ASC, c.division ASC, m.nombre ASC
        LIMIT 8
    ";
    $stmtMat = mysqli_prepare($conn, $sqlMat);
    if ($stmtMat) {
        mysqli_stmt_bind_param($stmtMat, $types, ...$curso_ids);
        mysqli_stmt_execute($stmtMat);
        $resMat = mysqli_stmt_get_result($stmtMat);
        while ($row = mysqli_fetch_assoc($resMat)) {
            $materias_lista[] = $row;
        }
        mysqli_stmt_close($stmtMat);
    }

    // Últimas 5 alertas de alertas_asistencia para alumnos de sus cursos
    $sqlAlert = "
        SELECT
            aa.nivel_alerta,
            aa.faltas_acumuladas,
            aa.fecha_generacion,
            u.nombre,
            u.apellido
        FROM alertas_asistencia aa
        INNER JOIN alumnos al ON al.id = aa.alumno_id
        INNER JOIN usuarios u ON u.id = al.usuario_id
        INNER JOIN alumno_curso ac ON ac.alumno_id = al.id AND ac.es_actual = 1
        WHERE ac.curso_id IN ($inPlaceholders)
        ORDER BY aa.fecha_generacion DESC
        LIMIT 5
    ";
    $stmtAlert = mysqli_prepare($conn, $sqlAlert);
    if ($stmtAlert) {
        mysqli_stmt_bind_param($stmtAlert, $types, ...$curso_ids);
        mysqli_stmt_execute($stmtAlert);
        $resAlert = mysqli_stmt_get_result($stmtAlert);
        while ($row = mysqli_fetch_assoc($resAlert)) {
            $alertas_lista[] = $row;
        }
        mysqli_stmt_close($stmtAlert);
    }
}

// Mapa de cobertura por curso_id
$coberturaPorCurso = [];
foreach ($cursos_preceptor as $cp) {
    $coberturaPorCurso[(int)$cp['id']] = $cp['tipo_cobertura'];
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Inicio - Preceptor | GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261211c">
    <link rel="stylesheet" href="../css/preceptor.css">
</head>
<body>
<div class="container">
    <?php include('../includes/sidebar_preceptor.php'); ?>

    <div class="main">
        <h1>Hola, <?php echo htmlspecialchars($_SESSION['nombre'], ENT_QUOTES, 'UTF-8'); ?></h1>
        <p style="color:#666; margin-top:4px; margin-bottom:24px;">Panel de Preceptor</p>

        <div class="stats-grid">
            <div class="stat-card blue">
                <div class="stat-number"><?php echo $total_cursos; ?></div>
                <div class="stat-label">Cursos a cargo</div>
            </div>
            <div class="stat-card green">
                <div class="stat-number"><?php echo $asistencias_hoy; ?></div>
                <div class="stat-label">Asistencias hoy</div>
            </div>
            <div class="stat-card orange">
                <div class="stat-number"><?php echo $tardes_hoy; ?></div>
                <div class="stat-label">Tardes hoy</div>
            </div>
            <div class="stat-card red">
                <div class="stat-number"><?php echo $ausentes_hoy; ?></div>
                <div class="stat-label">Ausentes hoy</div>
            </div>
        </div>

        <?php $puedeCursosAsist = usuarioTienePermiso($conn, 'cursos_asistencia'); ?>
        <?php if ($puedeCursosAsist): ?>
            <div style="margin-top:24px;">
                <a href="cursos.php" class="btn-primary">Tomar asistencia por materia</a>
            </div>
        <?php endif; ?>

        <div class="section-title">Mis cursos y materias</div>
        <ul class="course-list">
            <?php if (count($materias_lista) === 0): ?>
                <li style="color:#777; font-size:14px; padding:12px;">Sin materias asignadas en tus cursos actuales.</li>
            <?php endif; ?>
            <?php foreach ($materias_lista as $c): ?>
                <li class="course-item">
                    <span class="course-division"><?php echo (int)$c['anio'] . '°' . (int)$c['division'] . 'ª'; ?></span>
                    <span class="course-name">
                        <?php if ($puedeCursosAsist): ?>
                            <a href="tomar_asistencia.php?curso_materia_id=<?php echo (int)$c['curso_materia_id']; ?>&fecha=<?php echo date('Y-m-d'); ?>" style="color:#111; text-decoration:none; font-weight:600;">
                                <?php echo htmlspecialchars($c['materia'], ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                        <?php else: ?>
                            <span style="font-weight:600;"><?php echo htmlspecialchars($c['materia'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php endif; ?>
                    </span>
                    <?php if (($coberturaPorCurso[(int)$c['curso_id']] ?? '') === 'Reemplazo'): ?>
                        <span class="badge-reemplazo-sm">Reemplazo</span>
                    <?php endif; ?>
                    <?php if (!empty($c['especialidad'])): ?>
                        <span class="course-room"><?php echo htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php
        $accionesPrec = [];
        if (usuarioTienePermiso($conn, 'retiros')) {
            $accionesPrec[] = ['href' => 'retiros.php', 'label' => 'Registrar retiro'];
        }
        if (usuarioTienePermiso($conn, 'reemplazos')) {
            $accionesPrec[] = ['href' => 'reemplazos.php', 'label' => 'Ver reemplazos'];
        }
        if (usuarioTienePermiso($conn, 'mensajeria')) {
            $accionesPrec[] = ['href' => 'mensajeria.php', 'label' => 'Mensajería'];
        }
        if (usuarioTienePermiso($conn, 'reportes')) {
            $accionesPrec[] = ['href' => 'reportes.php', 'label' => 'Reportes'];
        }
        ?>
        <?php if (count($accionesPrec) > 0): ?>
            <div class="section-title">Acciones rápidas</div>
            <div class="quick-actions">
                <?php foreach ($accionesPrec as $ap): ?>
                    <a href="<?php echo htmlspecialchars($ap['href'], ENT_QUOTES, 'UTF-8'); ?>" class="quick-action-btn"><?php echo htmlspecialchars($ap['label'], ENT_QUOTES, 'UTF-8'); ?></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="section-title">Alertas importantes</div>
        <?php if (count($alertas_lista) === 0): ?>
            <p style="color:#777; font-size:14px;">Sin alertas activas.</p>
        <?php endif; ?>
        <?php
        $cfgPrecDash = obtenerConfigInstitucional($conn);
        foreach ($alertas_lista as $al):
            $nivel = (float)$al['faltas_acumuladas'];
            $sev = clasificarSeveridadAlerta((string)$al['nivel_alerta'], $cfgPrecDash, $nivel);
            $clase = $sev === 'critical' ? 'level-28' : ($sev === 'high' ? 'level-20' : 'level-10');
        ?>
            <div class="alert-item <?php echo $clase; ?>">
                <div>
                    <strong><?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
                    <span style="font-size:13px; color:#666; margin-left:8px;">
                        <?php echo htmlspecialchars($al['nivel_alerta'], ENT_QUOTES, 'UTF-8'); ?>
                        (<?php echo number_format($nivel, 2); ?> faltas)
                    </span>
                </div>
                <span style="font-size:12px; color:#888;"><?php echo date('d/m/Y', strtotime($al['fecha_generacion'])); ?></span>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<nav class="bottom-nav">
    <a href="dashboard.php" class="active">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
        Inicio
    </a>
    <?php if (usuarioTienePermiso($conn, 'cursos_asistencia')): ?>
        <a href="cursos.php">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
            Cursos
        </a>
    <?php endif; ?>
    <?php if (usuarioTienePermiso($conn, 'mensajeria')): ?>
        <a href="mensajeria.php" style="position:relative;">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>
            Mensajes
            <span class="sidebar-badge <?php echo ($mensajesNoLeidos ?? 0) > 0 ? '' : 'hidden-badge'; ?>" data-unread-messages-badge="1" style="position:absolute; top:2px; right:14%; min-width:18px; height:18px; font-size:10px;">
                <?php echo ($mensajesNoLeidos ?? 0) > 99 ? '99+' : ($mensajesNoLeidos ?? 0); ?>
            </span>
        </a>
    <?php endif; ?>
    <?php if (usuarioTienePermiso($conn, 'alertas')): ?>
        <a href="alertas.php">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 01-3.46 0"/></svg>
            Alertas
        </a>
    <?php endif; ?>
</nav>
</body>
</html>
