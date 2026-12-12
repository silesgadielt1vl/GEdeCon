<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/notificaciones_helper.php';
require_once __DIR__ . '/sidebar_icons.php';
$paginaActual = basename($_SERVER['PHP_SELF']);
$mensajesNoLeidos = contarMensajesNoLeidos($conn ?? null);
$nombreCompleto = trim(($_SESSION['nombre'] ?? 'Administrador') . ' ' . ($_SESSION['apellido'] ?? ''));
?>
<div class="sidebar" data-user-name="<?php echo htmlspecialchars($nombreCompleto, ENT_QUOTES, 'UTF-8'); ?>" data-user-role="Administrador">
    <div class="logo">
        GEdeCon
        <span class="logo-role">Administrador</span>
    </div>

    <div class="sidebar-links">
        <a href="../admin/dashboard.php" class="<?php echo $paginaActual === 'dashboard.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('home'); ?><span>Inicio</span></span></a>
        <a href="../admin/usuarios.php" class="<?php echo in_array($paginaActual, ['usuarios.php', 'crear_usuario.php', 'editar_usuario.php']) ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('users'); ?><span>Usuarios</span></span></a>
        <a href="../admin/permisos.php" class="<?php echo $paginaActual === 'permisos.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('lock'); ?><span>Permisos</span></span></a>
        <a href="../directivo/gestion_cursos.php" class="<?php echo in_array($paginaActual, ['gestion_cursos.php', 'crear_curso.php']) ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('book'); ?><span>Gestión de Cursos</span></span></a>
        <a href="../directivo/asignar_materias.php" class="<?php echo $paginaActual === 'asignar_materias.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('calendar'); ?><span>Materias y Horarios</span></span></a>
        <a href="../admin/alta_alumno.php" class="<?php echo $paginaActual === 'alta_alumno.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('user-plus'); ?><span>Alta de Alumno</span></span></a>
        <a href="../admin/crear_tutor.php" class="<?php echo $paginaActual === 'crear_tutor.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('shield-user'); ?><span>Crear Tutor</span></span></a>
        <a href="../directivo/reemplazos.php" class="<?php echo $paginaActual === 'reemplazos.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('repeat'); ?><span>Reemplazos</span></span></a>
        <a href="../directivo/mensajes.php"
           data-unread-messages-link="1"
           class="<?php echo in_array($paginaActual, ['mensajes.php', 'conversacion.php']) ? 'active' : ''; ?><?php echo $mensajesNoLeidos > 0 ? ' has-unread' : ''; ?>">
            <span class="nav-left"><?php echo gedeconNavIcon('mail'); ?><span>Mensajes</span></span>
            <span class="sidebar-badge <?php echo $mensajesNoLeidos > 0 ? '' : 'hidden-badge'; ?>" data-unread-messages-badge="1">
                <?php echo $mensajesNoLeidos > 99 ? '99+' : $mensajesNoLeidos; ?>
            </span>
        </a>
        <a href="../directivo/reportes.php" class="<?php echo $paginaActual === 'reportes.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('chart'); ?><span>Reportes</span></span></a>
        <a href="../directivo/configuracion_alertas.php" class="<?php echo $paginaActual === 'configuracion_alertas.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('settings'); ?><span>Alertas y Reglas</span></span></a>
        <a href="../directivo/auditoria.php" class="<?php echo $paginaActual === 'auditoria.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('clipboard'); ?><span>Auditoría</span></span></a>
        <a href="../logout.php" class="logout-link"><span class="nav-left"><?php echo gedeconNavIcon('logout'); ?><span>Cerrar Sesión</span></span></a>
    </div>
</div>
