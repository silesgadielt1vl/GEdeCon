<?php
require_once("../auth.php");
require_once("../conexion.php");

protegerRol(["Administrador"]);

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
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Panel Administrador - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261130">
    <link rel="stylesheet" href="../css/dashboard.css">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_admin.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Bienvenido <?php echo htmlspecialchars($_SESSION['nombre'], ENT_QUOTES, 'UTF-8'); ?></h1>
            <p>Panel Administrador — Control integral del sistema GEdeCon.</p>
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
        </div>

        <div class="card">
            <h2>Administrador Global</h2>
            <p>Puede gestionar cualquier tipo de usuario, cursos, materias y horarios, reemplazos, mensajería, reportes y auditoría del sistema.</p>
            <div class="quick-actions">
                <a href="usuarios.php" class="quick-action-btn">Gestión de Usuarios</a>
                <a href="crear_curso.php" class="quick-action-btn">Crear Curso</a>
                <a href="../directivo/asignar_materias.php" class="quick-action-btn">Materias y Horarios</a>
                <a href="../directivo/reemplazos.php" class="quick-action-btn">Gestionar Reemplazos</a>
                <a href="../directivo/mensajes.php" class="quick-action-btn">Mensajes</a>
                <a href="../directivo/auditoria.php" class="btn-secondary">Ver Auditoría</a>
            </div>
        </div>
    </div>
</div>
</body>
</html>
