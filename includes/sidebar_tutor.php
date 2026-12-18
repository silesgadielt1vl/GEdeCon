<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/notificaciones_helper.php';
require_once __DIR__ . '/sidebar_icons.php';
$paginaActual = basename($_SERVER['PHP_SELF']);
$nombreUsuario = $_SESSION['nombre'] ?? 'Tutor';
$apellidoUsuario = $_SESSION['apellido'] ?? '';
$nombreCompleto = trim($nombreUsuario . ' ' . $apellidoUsuario);
$mensajesNoLeidos = contarMensajesNoLeidos($conn ?? null);
?>
<nav class="sidebar" aria-label="Menú principal" data-user-name="<?php echo htmlspecialchars($nombreCompleto, ENT_QUOTES, 'UTF-8'); ?>" data-user-role="Padre / Tutor">
    <div class="logo">
        GEdeCon
        <span class="logo-role">Padre / Tutor</span>
    </div>

    <div class="sidebar-user">
        <?php echo htmlspecialchars($nombreCompleto, ENT_QUOTES, 'UTF-8'); ?>
    </div>

    <div class="sidebar-links">
        <a href="../tutor/dashboard.php" class="<?php echo $paginaActual === 'dashboard.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'dashboard.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('home'); ?><span>Inicio</span></span></a>
        <a href="../tutor/alumnos.php" class="<?php echo $paginaActual === 'alumnos.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'alumnos.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('users'); ?><span>Mis Alumnos</span></span></a>
        <a href="../tutor/asistencia.php" class="<?php echo $paginaActual === 'asistencia.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'asistencia.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('check-square'); ?><span>Asistencia</span></span></a>
        <a href="../tutor/certificados.php" class="<?php echo $paginaActual === 'certificados.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'certificados.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('file-text'); ?><span>Certificados</span></span></a>
        <a href="../tutor/alertas.php" class="<?php echo $paginaActual === 'alertas.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'alertas.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('bell'); ?><span>Alertas</span></span></a>
        <a href="../tutor/mensajes.php"
           data-unread-messages-link="1"
           class="<?php echo in_array($paginaActual, ['mensajes.php', 'conversacion.php']) ? 'active' : ''; ?><?php echo $mensajesNoLeidos > 0 ? ' has-unread' : ''; ?>"<?php echo in_array($paginaActual, ['mensajes.php', 'conversacion.php']) ? ' aria-current="page"' : ''; ?>>
            <span class="nav-left"><?php echo gedeconNavIcon('mail'); ?><span>Mensajes</span></span>
            <span class="sidebar-badge <?php echo $mensajesNoLeidos > 0 ? '' : 'hidden-badge'; ?>" data-unread-messages-badge="1">
                <?php echo $mensajesNoLeidos > 99 ? '99+' : $mensajesNoLeidos; ?>
            </span>
        </a>
        <a href="../logout.php" class="logout-link"><span class="nav-left"><?php echo gedeconNavIcon('logout'); ?><span>Cerrar Sesión</span></span></a>
    </div>
</nav>
