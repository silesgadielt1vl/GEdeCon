<?php
/**
 * Meta tags PWA, tema claro/oscuro y registro de Service Worker reutilizable.
 * Definir `$pwaBase = ''` antes de incluir desde la raíz (index.php).
 * En subcarpetas (admin/, directivo/, preceptor/, tutor/, alumno/) usa '../' por defecto.
 */
$pwaPrefix = isset($pwaBase) ? $pwaBase : '../';
$assetVersion = '20261214i';
$csrfMetaToken = function_exists('csrfToken') ? csrfToken() : (string)($_SESSION['csrf_token'] ?? '');
?>
<!-- PWA Meta Tags -->
<?php if ($csrfMetaToken !== ''): ?>
<meta name="csrf-token" content="<?php echo htmlspecialchars($csrfMetaToken, ENT_QUOTES, 'UTF-8'); ?>">
<?php endif; ?>
<meta name="theme-color" content="#4F46E5">
<meta name="description" content="GEdeCon - Sistema de Gestión de Asistencias Escolares">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="GEdeCon">
<link rel="apple-touch-icon" href="<?php echo $pwaPrefix; ?>images/icon-192x192.png">
<link rel="icon" type="image/png" href="<?php echo $pwaPrefix; ?>images/icon-192x192.png">
<link rel="manifest" href="<?php echo $pwaPrefix; ?>manifest.json">
<script src="<?php echo $pwaPrefix; ?>js/theme.js?v=<?php echo $assetVersion; ?>"></script>
<link rel="stylesheet" href="<?php echo $pwaPrefix; ?>css/tutienda-theme.css?v=<?php echo $assetVersion; ?>">
<script src="<?php echo $pwaPrefix; ?>js/pwa-register.js?v=<?php echo $assetVersion; ?>" defer></script>
