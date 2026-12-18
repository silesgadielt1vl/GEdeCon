<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/config_institucional_helper.php");

protegerRol(["Alumno"]);
$cfgInst = obtenerConfigInstitucional($conn);
$n2Alu = (float)$cfgInst['alerta_nivel_2_faltas'];
$pctMinAlu = (int)$cfgInst['porcentaje_asistencia_minimo'];

$usuario_id = (int)$_SESSION['usuario_id'];

// Obtener perfil del alumno y su curso actual
$stmtAl = mysqli_prepare(
    $conn,
    "SELECT
        a.id AS alumno_id,
        a.legajo,
        a.fecha_nacimiento,
        a.estado,
        u.nombre,
        u.apellido,
        u.dni,
        u.email,
        c.id AS curso_id,
        c.anio,
        c.division,
        c.especialidad,
        c.ciclo_lectivo,
        c.turno
     FROM alumnos a
     INNER JOIN usuarios u ON u.id = a.usuario_id
     LEFT JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
     LEFT JOIN cursos c ON c.id = ac.curso_id
     WHERE a.usuario_id = ?
     LIMIT 1"
);
mysqli_stmt_bind_param($stmtAl, "i", $usuario_id);
mysqli_stmt_execute($stmtAl);
$resAl = mysqli_stmt_get_result($stmtAl);
$alumno = mysqli_fetch_assoc($resAl);
mysqli_stmt_close($stmtAl);

if (!$alumno) {
    gedeconMostrarError('Perfil no encontrado', 'No se encontró el perfil de alumno asociado a este usuario.', 404, '../logout.php', 'Cerrar sesión');
}

$alumno_id = (int)$alumno['alumno_id'];

// Resumen de asistencias del alumno
$resumen = [
    'registros_asistencia' => 0,
    'faltas_acumuladas' => 0.00,
    'ausencias' => 0,
    'llegadas_tarde' => 0,
    'registros_justificados' => 0,
];
$stmtRes = mysqli_prepare(
    $conn,
    "SELECT registros_asistencia, faltas_acumuladas, ausencias, llegadas_tarde, registros_justificados
     FROM vw_resumen_asistencia_alumno
     WHERE alumno_id = ?
     LIMIT 1"
);
if ($stmtRes) {
    mysqli_stmt_bind_param($stmtRes, "i", $alumno_id);
    mysqli_stmt_execute($stmtRes);
    $r = mysqli_stmt_get_result($stmtRes);
    if ($row = mysqli_fetch_assoc($r)) {
        $resumen = $row;
    }
    mysqli_stmt_close($stmtRes);
}

$total_reg = (int)$resumen['registros_asistencia'];
$presentes_efectivos = max(0, $total_reg - (int)$resumen['ausencias']);
$porcentaje_asistencia = $total_reg > 0 ? round(($presentes_efectivos / $total_reg) * 100, 1) : 100.0;

// Alertas del alumno
$alertas = [];
$stmtAlert = mysqli_prepare(
    $conn,
    "SELECT nivel_alerta, faltas_acumuladas, mensaje, fecha_generacion
     FROM alertas_asistencia
     WHERE alumno_id = ?
     ORDER BY fecha_generacion DESC
     LIMIT 5"
);
if ($stmtAlert) {
    mysqli_stmt_bind_param($stmtAlert, "i", $alumno_id);
    mysqli_stmt_execute($stmtAlert);
    $rAl = mysqli_stmt_get_result($stmtAlert);
    while ($row = mysqli_fetch_assoc($rAl)) {
        $alertas[] = $row;
    }
    mysqli_stmt_close($stmtAlert);
}

// Últimos 6 registros de asistencia
$ultimas = [];
$stmtUlt = mysqli_prepare(
    $conn,
    "SELECT a.fecha, a.estado, a.valor_falta, a.justificada, m.nombre AS materia
     FROM asistencias a
     LEFT JOIN curso_materia cm ON cm.id = a.curso_materia_id
     LEFT JOIN materias m ON m.id = cm.materia_id
     WHERE a.alumno_id = ?
     ORDER BY a.fecha DESC, a.id DESC
     LIMIT 6"
);
if ($stmtUlt) {
    mysqli_stmt_bind_param($stmtUlt, "i", $alumno_id);
    mysqli_stmt_execute($stmtUlt);
    $rUlt = mysqli_stmt_get_result($stmtUlt);
    while ($row = mysqli_fetch_assoc($rUlt)) {
        $ultimas[] = $row;
    }
    mysqli_stmt_close($stmtUlt);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Panel del Alumno - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <style>
        .stats-grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; margin: 20px 0; }
        .stat-card { background: var(--surface); padding: 20px; border-radius: 12px; border: 1px solid var(--border); box-shadow: var(--shadow-card); }
        .stat-card h3 { font-size: 13px; color: var(--muted); margin-bottom: 8px; text-transform: uppercase; letter-spacing: 0.4px; }
        .stat-card .val { font-size: 28px; font-weight: 700; color: var(--primary); }
        .perfil-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; margin-top: 12px; }
        .perfil-item { background: var(--surface-alt); border: 1px solid var(--border); padding: 12px; border-radius: 8px; font-size: 14px; }
        .perfil-item span { display: block; font-size: 12px; color: var(--muted); margin-bottom: 4px; }
        @media (max-width: 900px) { .stats-grid { grid-template-columns: repeat(2, 1fr); } .perfil-grid { grid-template-columns: 1fr; } }
        @media (max-width: 480px) { .stats-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_alumno.php"); ?>

    <div class="main">
        <h1>Hola, <?php echo htmlspecialchars($alumno['nombre'] . ' ' . $alumno['apellido'], ENT_QUOTES, 'UTF-8'); ?></h1>
        <p style="color:var(--muted); margin-top:4px;">Panel del Alumno — Consulta de situación personal y asistencias</p>

        <div class="card" style="margin-top:20px;">
            <h2>Mis datos escolares</h2>
            <div class="perfil-grid">
                <div class="perfil-item">
                    <span>DNI</span>
                    <strong><?php echo htmlspecialchars($alumno['dni'], ENT_QUOTES, 'UTF-8'); ?></strong>
                </div>
                <div class="perfil-item">
                    <span>Curso actual</span>
                    <strong>
                        <?php if ($alumno['curso_id'] !== null): ?>
                            <?php echo formatearCursoHtml($alumno['anio'], $alumno['division']); ?> — <?php echo htmlspecialchars($alumno['especialidad'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo (int)$alumno['ciclo_lectivo']; ?>)
                        <?php else: ?>
                            Sin curso asignado
                        <?php endif; ?>
                    </strong>
                </div>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <h3>Faltas acumuladas</h3>
                <div class="val" style="color: <?php echo (float)$resumen['faltas_acumuladas'] >= $n2Alu ? '#BE292F' : '#0067B8'; ?>;">
                    <?php echo number_format((float)$resumen['faltas_acumuladas'], 2); ?>
                </div>
            </div>
            <div class="stat-card">
                <h3>Porcentaje de asistencia</h3>
                <div class="val" style="color: <?php echo $porcentaje_asistencia < $pctMinAlu ? '#BE292F' : '#008750'; ?>;">
                    <?php echo number_format($porcentaje_asistencia, 1); ?>%
                </div>
            </div>
            <div class="stat-card">
                <h3>Llegadas tarde</h3>
                <div class="val" style="color:#F26900;"><?php echo (int)$resumen['llegadas_tarde']; ?></div>
            </div>
            <div class="stat-card">
                <h3>Ausencias registradas</h3>
                <div class="val" style="color:#BE292F;"><?php echo (int)$resumen['ausencias']; ?></div>
            </div>
        </div>

        <?php if (count($alertas) > 0): ?>
            <div class="card">
                <h2 style="margin-bottom:12px;">Alertas de asistencia</h2>
                <?php foreach ($alertas as $al): ?>
                    <div class="alert-warning" style="margin-bottom:10px;">
                        <strong><?php echo htmlspecialchars($al['nivel_alerta'], ENT_QUOTES, 'UTF-8'); ?></strong>
                        (<?php echo number_format((float)$al['faltas_acumuladas'], 2); ?> faltas) —
                        <?php echo htmlspecialchars($al['mensaje'] ?? '', ENT_QUOTES, 'UTF-8'); ?>
                        <span style="font-size:12px; opacity:0.8;"> (<?php echo date('d/m/Y', strtotime($al['fecha_generacion'])); ?>)</span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                <h2>Últimos registros de asistencia</h2>
                <a href="asistencias.php" class="btn">Ver historial completo</a>
            </div>

            <?php if (count($ultimas) === 0): ?>
                <p style="color:var(--muted);">Todavía no tenés registros de asistencia cargados.</p>
            <?php else: ?>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Fecha</th>
                                <th>Materia</th>
                                <th>Estado</th>
                                <th>Valor falta</th>
                                <th>Justificada</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ultimas as $u): ?>
                                <tr>
                                    <td><?php echo date('d/m/Y', strtotime($u['fecha'])); ?></td>
                                    <td><?php echo htmlspecialchars($u['materia'] ?? 'General', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><strong><?php echo htmlspecialchars($u['estado'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><?php echo number_format((float)$u['valor_falta'], 2); ?></td>
                                    <td><?php echo (int)$u['justificada'] === 1 ? 'Sí' : 'No'; ?></td>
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
