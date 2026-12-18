<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/sidebar_icons.php';
require_once __DIR__ . '/permisos_helper.php';
$paginaActual = basename($_SERVER['PHP_SELF']);
$nombreCompleto = trim(($_SESSION['nombre'] ?? 'Profesor') . ' ' . ($_SESSION['apellido'] ?? ''));
?>
<nav class="sidebar" aria-label="Menú principal" data-user-name="<?php echo htmlspecialchars($nombreCompleto, ENT_QUOTES, 'UTF-8'); ?>" data-user-role="Profesor">
    <div class="logo">
        GEdeCon
        <span class="logo-role">Profesor</span>
    </div>

    <div class="sidebar-user">
        <?php echo htmlspecialchars($nombreCompleto, ENT_QUOTES, 'UTF-8'); ?>
    </div>

    <div class="sidebar-links">
        <a href="../profesor/dashboard.php" class="<?php echo $paginaActual === 'dashboard.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'dashboard.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('home'); ?><span>Inicio</span></span></a>
        <?php if (usuarioTienePermiso($conn ?? null, 'tomar_asistencia')): ?>
            <a href="../profesor/asistencia.php" class="<?php echo $paginaActual === 'asistencia.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'asistencia.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('check-square'); ?><span>Tomar Asistencia</span></span></a>
        <?php endif; ?>
        <?php if (usuarioTienePermiso($conn ?? null, 'consultar_asistencia')): ?>
            <a href="../profesor/consultas.php" class="<?php echo $paginaActual === 'consultas.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'consultas.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('chart'); ?><span>Consultar Asistencia</span></span></a>
        <?php endif; ?>
        <a href="../logout.php" class="logout-link"><span class="nav-left"><?php echo gedeconNavIcon('logout'); ?><span>Cerrar Sesión</span></span></a>
    </div>
</nav>
