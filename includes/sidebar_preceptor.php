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
<nav class="sidebar" aria-label="Menú principal" data-user-name="<?php echo htmlspecialchars($nombreCompleto, ENT_QUOTES, 'UTF-8'); ?>" data-user-role="Preceptor">
    <div class="logo">
        GEdeCon
        <span class="logo-role">Preceptor</span>
    </div>

    <div class="sidebar-user">
        <?php echo htmlspecialchars($nombreCompleto, ENT_QUOTES, 'UTF-8'); ?>
    </div>

    <div class="sidebar-links">
        <a href="../preceptor/dashboard.php" class="<?php echo $paginaActual === 'dashboard.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'dashboard.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('home'); ?><span>Inicio</span></span></a>
        <?php if (usuarioTienePermiso($conn ?? null, 'cursos_asistencia')): ?>
            <a href="../preceptor/cursos.php" class="<?php echo $paginaActual === 'cursos.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'cursos.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('book'); ?><span>Cursos</span></span></a>
            <a href="../preceptor/tomar_asistencia.php" class="<?php echo $paginaActual === 'tomar_asistencia.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'tomar_asistencia.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('check-square'); ?><span>Asistencia</span></span></a>
        <?php endif; ?>
        <?php if ($puedeCertificadosPrec): ?>
            <a href="../preceptor/certificados.php" class="<?php echo $paginaActual === 'certificados.php' ? 'active' : ''; ?><?php echo $certPendientes > 0 ? ' has-unread' : ''; ?>"<?php echo $paginaActual === 'certificados.php' ? ' aria-current="page"' : ''; ?>>
                <span class="nav-left"><?php echo gedeconNavIcon('file-text'); ?><span>Certificados</span></span>
                <span class="sidebar-badge <?php echo $certPendientes > 0 ? '' : 'hidden-badge'; ?>">
                    <?php echo $certPendientes > 99 ? '99+' : $certPendientes; ?>
                </span>
            </a>
        <?php endif; ?>
        <?php if (usuarioTienePermiso($conn ?? null, 'retiros')): ?>
            <a href="../preceptor/retiros.php" class="<?php echo $paginaActual === 'retiros.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'retiros.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('door'); ?><span>Retiros</span></span></a>
        <?php endif; ?>
        <?php if (usuarioTienePermiso($conn ?? null, 'reemplazos')): ?>
            <a href="../preceptor/reemplazos.php" class="<?php echo $paginaActual === 'reemplazos.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'reemplazos.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('repeat'); ?><span>Reemplazos</span></span></a>
        <?php endif; ?>
        <?php if ($puedeMensajeriaPrec): ?>
            <a href="../preceptor/mensajeria.php"
               data-unread-messages-link="1"
               class="<?php echo in_array($paginaActual, ['mensajeria.php', 'conversacion.php']) ? 'active' : ''; ?><?php echo $mensajesNoLeidos > 0 ? ' has-unread' : ''; ?>"<?php echo in_array($paginaActual, ['mensajeria.php', 'conversacion.php']) ? ' aria-current="page"' : ''; ?>>
                <span class="nav-left"><?php echo gedeconNavIcon('mail'); ?><span>Mensajería</span></span>
                <span class="sidebar-badge <?php echo $mensajesNoLeidos > 0 ? '' : 'hidden-badge'; ?>" data-unread-messages-badge="1">
                    <?php echo $mensajesNoLeidos > 99 ? '99+' : $mensajesNoLeidos; ?>
                </span>
            </a>
        <?php endif; ?>
        <?php if (usuarioTienePermiso($conn ?? null, 'reportes')): ?>
            <a href="../preceptor/reportes.php" class="<?php echo $paginaActual === 'reportes.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'reportes.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('chart'); ?><span>Reportes</span></span></a>
        <?php endif; ?>
        <?php if (usuarioTienePermiso($conn ?? null, 'alertas')): ?>
            <a href="../preceptor/alertas.php" class="<?php echo $paginaActual === 'alertas.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'alertas.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('bell'); ?><span>Alertas</span></span></a>
        <?php endif; ?>
        <?php if (usuarioTienePermiso($conn ?? null, 'crear_tutor')): ?>
            <a href="../preceptor/crear_tutor.php" class="<?php echo $paginaActual === 'crear_tutor.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'crear_tutor.php' ? ' aria-current="page"' : ''; ?>><span class="nav-left"><?php echo gedeconNavIcon('shield-user'); ?><span>Crear Tutor</span></span></a>
        <?php endif; ?>
        <a href="../logout.php" class="logout-link"><span class="nav-left"><?php echo gedeconNavIcon('logout'); ?><span>Cerrar Sesión</span></span></a>
    </div>
</nav>
<nav class="bottom-nav hide-on-print" aria-label="Navegación rápida móvil">
    <a href="../preceptor/dashboard.php" class="<?php echo $paginaActual === 'dashboard.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'dashboard.php' ? ' aria-current="page"' : ''; ?>>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
        Inicio
    </a>
    <?php if (usuarioTienePermiso($conn ?? null, 'cursos_asistencia')): ?>
        <a href="../preceptor/cursos.php" class="<?php echo in_array($paginaActual, ['cursos.php', 'tomar_asistencia.php'], true) ? 'active' : ''; ?>"<?php echo in_array($paginaActual, ['cursos.php', 'tomar_asistencia.php'], true) ? ' aria-current="page"' : ''; ?>>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
            Cursos
        </a>
    <?php endif; ?>
    <?php if ($puedeMensajeriaPrec): ?>
        <a href="../preceptor/mensajeria.php" class="<?php echo in_array($paginaActual, ['mensajeria.php', 'conversacion.php'], true) ? 'active' : ''; ?>"<?php echo in_array($paginaActual, ['mensajeria.php', 'conversacion.php'], true) ? ' aria-current="page"' : ''; ?>>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>
            Mensajes
            <span class="sidebar-badge <?php echo $mensajesNoLeidos > 0 ? '' : 'hidden-badge'; ?>" data-unread-messages-badge="1" style="position:absolute; top:0; right:6px; min-width:18px; height:18px; font-size:10px;">
                <?php echo $mensajesNoLeidos > 99 ? '99+' : $mensajesNoLeidos; ?>
            </span>
        </a>
    <?php endif; ?>
    <?php if (usuarioTienePermiso($conn ?? null, 'alertas')): ?>
        <a href="../preceptor/alertas.php" class="<?php echo $paginaActual === 'alertas.php' ? 'active' : ''; ?>"<?php echo $paginaActual === 'alertas.php' ? ' aria-current="page"' : ''; ?>>
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 01-3.46 0"/></svg>
            Alertas
        </a>
    <?php endif; ?>
</nav>
