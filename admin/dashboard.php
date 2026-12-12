<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/config_institucional_helper.php");

protegerRol(["Administrador"]);
$cfgInst = obtenerConfigInstitucional($conn);

function contarAdmin($conn, $sql)
{
    $res = mysqli_query($conn, $sql);
    if (!$res) return 0;
    $row = mysqli_fetch_assoc($res);
    return (int)($row['total'] ?? 0);
}

$totalUsuarios = contarAdmin($conn, "SELECT COUNT(*) AS total FROM usuarios WHERE activo = 1");
$totalAlumnos = contarAdmin($conn, "SELECT COUNT(*) AS total FROM alumnos WHERE estado = 'Activo'");
$totalCursos = contarAdmin($conn, "SELECT COUNT(*) AS total FROM cursos WHERE activo = 1");
$totalAlertas = contarAdmin($conn, "SELECT COUNT(*) AS total FROM alertas_asistencia WHERE notificado = 0");
$totalBloqueados = contarAdmin($conn, "SELECT COUNT(*) AS total FROM usuarios WHERE estado_cuenta = 'bloqueado'");

// Datos para gráfico de estados de asistencia del mes en curso
$estadosMes = ['Presente' => 0, 'Llegada Tarde' => 0, 'Ausente con Presente' => 0, 'Ausente' => 0];
$rEst = mysqli_query(
    $conn,
    "SELECT estado, COUNT(*) AS total
     FROM asistencias
     WHERE DATE_FORMAT(fecha, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')
     GROUP BY estado"
);
$totalAsistMes = 0;
while ($rEst && ($row = mysqli_fetch_assoc($rEst))) {
    $estadosMes[$row['estado']] = (int)$row['total'];
    $totalAsistMes += (int)$row['total'];
}

// Alumnos con más faltas acumuladas (riesgo)
$enRiesgo = [];
$rRiesgo = mysqli_query(
    $conn,
    "SELECT nombre, apellido, legajo, faltas_acumuladas
     FROM vw_resumen_asistencia_alumno
     WHERE faltas_acumuladas > 0
     ORDER BY faltas_acumuladas DESC
     LIMIT 5"
);
while ($rRiesgo && ($row = mysqli_fetch_assoc($rRiesgo))) {
    $enRiesgo[] = $row;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Panel Administrador - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261211c">
    <link rel="stylesheet" href="../css/dashboard.css">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_admin.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Bienvenido <?php echo htmlspecialchars($_SESSION['nombre'], ENT_QUOTES, 'UTF-8'); ?></h1>
            <p>Panel Administrador — <?php echo htmlspecialchars((string)$cfgInst['nombre_escuela'], ENT_QUOTES, 'UTF-8'); ?>.</p>
        </div>

        <div class="dashboard-grid">
            <div class="info-box">
                <h3>Usuarios activos</h3>
                <div class="stat-number"><?php echo $totalUsuarios; ?></div>
            </div>
            <div class="info-box">
                <h3>Alumnos activos</h3>
                <div class="stat-number"><?php echo $totalAlumnos; ?></div>
            </div>
            <div class="info-box">
                <h3>Cursos activos</h3>
                <div class="stat-number"><?php echo $totalCursos; ?></div>
            </div>
            <div class="info-box">
                <h3>Alertas pendientes</h3>
                <div class="stat-number"><?php echo $totalAlertas; ?></div>
            </div>
            <div class="info-box">
                <h3>Cuentas bloqueadas</h3>
                <div class="stat-number" style="color:<?php echo $totalBloqueados > 0 ? 'var(--danger)' : 'var(--text)'; ?>;"><?php echo $totalBloqueados; ?></div>
            </div>
        </div>

        <div class="ged-charts-grid">
            <div class="card" style="margin-bottom:0;">
                <h2>Asistencias del mes actual</h2>
                <?php if ($totalAsistMes === 0): ?>
                    <p style="margin-bottom:0;">Todavía no se cargaron asistencias este mes.</p>
                <?php else: ?>
                    <div class="ged-hbar-list">
                        <?php
                        $colores = [
                            'Presente' => 'success',
                            'Llegada Tarde' => 'warning',
                            'Ausente con Presente' => '',
                            'Ausente' => 'danger',
                        ];
                        foreach ($estadosMes as $est => $cnt):
                            $pct = $totalAsistMes > 0 ? round(($cnt / $totalAsistMes) * 100) : 0;
                        ?>
                            <div class="ged-hbar-row">
                                <span class="ged-hbar-label"><?php echo htmlspecialchars($est, ENT_QUOTES, 'UTF-8'); ?></span>
                                <div class="ged-hbar-track">
                                    <div class="ged-hbar-fill <?php echo $colores[$est]; ?>" style="width:<?php echo $pct; ?>%;"></div>
                                </div>
                                <span class="ged-hbar-val"><?php echo $cnt; ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>

            <div class="card" style="margin-bottom:0;">
                <h2>Seguimiento de faltas acumuladas</h2>
                <?php if (count($enRiesgo) === 0): ?>
                    <p style="margin-bottom:0;">Ningún alumno registra faltas injustificadas acumuladas.</p>
                <?php else: ?>
                    <div class="ged-hbar-list">
                        <?php
                        $n1Adm = (float)$cfgInst['alerta_nivel_1_faltas'];
                        $n2Adm = (float)$cfgInst['alerta_nivel_2_faltas'];
                        $n3Adm = max(1.0, (float)$cfgInst['alerta_nivel_3_faltas']);
                        foreach ($enRiesgo as $al):
                            $f = (float)$al['faltas_acumuladas'];
                            $pct = min(100, round(($f / $n3Adm) * 100));
                            $cls = $f >= $n2Adm ? 'danger' : ($f >= $n1Adm ? 'warning' : '');
                        ?>
                            <div class="ged-hbar-row">
                                <span class="ged-hbar-label" title="<?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?>">
                                    <?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                                <div class="ged-hbar-track">
                                    <div class="ged-hbar-fill <?php echo $cls; ?>" style="width:<?php echo max(4, $pct); ?>%;"></div>
                                </div>
                                <span class="ged-hbar-val"><?php echo number_format($f, 2); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <h2>Administrador Global</h2>
            <p>Control exclusivo para habilitar o restringir permisos de Directivos, Preceptores y Profesores, además de gestionar usuarios, cursos y divisiones, pase de año, materias y horarios, reemplazos, mensajería, reportes y auditoría del sistema.</p>
            <div class="quick-actions">
                <a href="permisos.php" class="quick-action-btn">Permisos de Usuarios</a>
                <a href="usuarios.php" class="quick-action-btn">Gestión de Usuarios</a>
                <a href="../directivo/gestion_cursos.php" class="quick-action-btn">Gestión de Cursos y Pase de Año</a>
                <a href="../directivo/asignar_materias.php" class="quick-action-btn">Materias y Horarios</a>
                <a href="../directivo/reemplazos.php" class="quick-action-btn">Gestionar Reemplazos</a>
                <a href="../directivo/reportes.php" class="quick-action-btn">Reportes</a>
                <a href="../directivo/configuracion_alertas.php" class="quick-action-btn">Alertas y Reglas</a>
                <a href="../directivo/auditoria.php" class="btn-secondary">Ver Auditoría</a>
            </div>
        </div>
    </div>
</div>
</body>
</html>
