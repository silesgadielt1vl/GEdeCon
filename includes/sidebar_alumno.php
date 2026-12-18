<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/sidebar_icons.php';
$paginaActual = basename($_SERVER['PHP_SELF']);
$nombreUsuario = $_SESSION['nombre'] ?? 'Alumno';
$apellidoUsuario = $_SESSION['apellido'] ?? '';
$nombreCompleto = trim($nombreUsuario . ' ' . $apellidoUsuario);
?>
<nav class="sidebar" aria-label="Menú principal" data-user-name="<?php echo htmlspecialchars($nombreCompleto, ENT_QUOTES, 'UTF-8'); ?>" data-user-role="Alumno">
    <div class="logo">
        GEdeCon
        <span class="logo-role">Alumno</span>
    </div>

    <div class="sidebar-user">
        <?php echo htmlspecialchars($nombreCompleto, ENT_QUOTES, 'UTF-8'); ?>
    </div>

    <div class="sidebar-links">
        <a href="../alumno/dashboard.php" class="<?php echo $paginaActual === 'dashboard.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'dashboard.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('home'); ?><span>Inicio</span></span></a>
        <a href="../alumno/asistencias.php" class="<?php echo $paginaActual === 'asistencias.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'asistencias.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('check-square'); ?><span>Mis Asistencias</span></span></a>
        <a href="../alumno/certificados.php" class="<?php echo $paginaActual === 'certificados.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'certificados.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('file-text'); ?><span>Certificados</span></span></a>
        <a href="../alumno/retiros.php" class="<?php echo $paginaActual === 'retiros.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'retiros.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('door'); ?><span>Mis Retiros</span></span></a>
        <a href="../logout.php" class="logout-link"><span class="nav-left"><?php echo gedeconNavIcon('logout'); ?><span>Cerrar Sesión</span></span></a>
    </div>
</nav>
