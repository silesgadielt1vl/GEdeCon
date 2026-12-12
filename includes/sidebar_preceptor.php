<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/notificaciones_helper.php';
require_once __DIR__ . '/sidebar_icons.php';
require_once __DIR__ . '/permisos_helper.php';
$paginaActual = basename($_SERVER['PHP_SELF']);
$puedeMensajeriaPrec = usuarioTienePermiso($conn ?? null, 'mensajeria');
$puedeCertificadosPrec = usuarioTienePermiso($conn ?? null, 'certificados');
$mensajesNoLeidos = $puedeMensajeriaPrec ? contarMensajesNoLeidos($conn ?? null) : 0;
$certPendientes = $puedeCertificadosPrec ? contarCertificadosPendientes($conn ?? null) : 0;
$nombreCompleto = trim(($_SESSION['nombre'] ?? 'Preceptor') . ' ' . ($_SESSION['apellido'] ?? ''));
?>
<div class="sidebar" data-user-name="<?php echo htmlspecialchars($nombreCompleto, ENT_QUOTES, 'UTF-8'); ?>" data-user-role="Preceptor">
    <div class="logo">
        GEdeCon
        <span class="logo-role">Preceptor</span>
    </div>

    <div class="sidebar-links">
        <a href="../preceptor/dashboard.php" class="<?php echo $paginaActual === 'dashboard.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('home'); ?><span>Inicio</span></span></a>
        <?php if (usuarioTienePermiso($conn ?? null, 'cursos_asistencia')): ?>
            <a href="../preceptor/cursos.php" class="<?php echo $paginaActual === 'cursos.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('book'); ?><span>Cursos</span></span></a>
            <a href="../preceptor/tomar_asistencia.php" class="<?php echo $paginaActual === 'tomar_asistencia.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('check-square'); ?><span>Asistencia</span></span></a>
        <?php endif; ?>
        <?php if ($puedeCertificadosPrec): ?>
            <a href="../preceptor/certificados.php" class="<?php echo $paginaActual === 'certificados.php' ? 'active' : ''; ?><?php echo $certPendientes > 0 ? ' has-unread' : ''; ?>">
                <span class="nav-left"><?php echo gedeconNavIcon('file-text'); ?><span>Certificados</span></span>
                <span class="sidebar-badge <?php echo $certPendientes > 0 ? '' : 'hidden-badge'; ?>">
                    <?php echo $certPendientes > 99 ? '99+' : $certPendientes; ?>
                </span>
            </a>
        <?php endif; ?>
        <?php if (usuarioTienePermiso($conn ?? null, 'retiros')): ?>
            <a href="../preceptor/retiros.php" class="<?php echo $paginaActual === 'retiros.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('door'); ?><span>Retiros</span></span></a>
        <?php endif; ?>
        <?php if (usuarioTienePermiso($conn ?? null, 'reemplazos')): ?>
            <a href="../preceptor/reemplazos.php" class="<?php echo $paginaActual === 'reemplazos.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('repeat'); ?><span>Reemplazos</span></span></a>
        <?php endif; ?>
        <?php if ($puedeMensajeriaPrec): ?>
            <a href="../preceptor/mensajeria.php"
               data-unread-messages-link="1"
               class="<?php echo in_array($paginaActual, ['mensajeria.php', 'conversacion.php']) ? 'active' : ''; ?><?php echo $mensajesNoLeidos > 0 ? ' has-unread' : ''; ?>">
                <span class="nav-left"><?php echo gedeconNavIcon('mail'); ?><span>Mensajería</span></span>
                <span class="sidebar-badge <?php echo $mensajesNoLeidos > 0 ? '' : 'hidden-badge'; ?>" data-unread-messages-badge="1">
                    <?php echo $mensajesNoLeidos > 99 ? '99+' : $mensajesNoLeidos; ?>
                </span>
            </a>
        <?php endif; ?>
        <?php if (usuarioTienePermiso($conn ?? null, 'reportes')): ?>
            <a href="../preceptor/reportes.php" class="<?php echo $paginaActual === 'reportes.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('chart'); ?><span>Reportes</span></span></a>
        <?php endif; ?>
        <?php if (usuarioTienePermiso($conn ?? null, 'alertas')): ?>
            <a href="../preceptor/alertas.php" class="<?php echo $paginaActual === 'alertas.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('bell'); ?><span>Alertas</span></span></a>
        <?php endif; ?>
        <?php if (usuarioTienePermiso($conn ?? null, 'crear_tutor')): ?>
            <a href="../preceptor/crear_tutor.php" class="<?php echo $paginaActual === 'crear_tutor.php' ? 'active' : ''; ?>"><span class="nav-left"><?php echo gedeconNavIcon('shield-user'); ?><span>Crear Tutor</span></span></a>
        <?php endif; ?>
        <a href="../logout.php" class="logout-link"><span class="nav-left"><?php echo gedeconNavIcon('logout'); ?><span>Cerrar Sesión</span></span></a>
    </div>
</div>
