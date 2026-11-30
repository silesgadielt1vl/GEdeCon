<?php
/**
 * Configuración centralizada de GEdeCon.
 *
 * Permite ejecutar el sistema sin cambios en XAMPP local y adaptarse
 * fácilmente a un hosting compartido mediante `config.local.php`
 * o variables de entorno (GEDEC_DB_HOST, GEDEC_DB_USER, GEDEC_MAIL_ENABLED, etc.).
 */

date_default_timezone_set('America/Argentina/Buenos_Aires');

$gedeconConfig = [
    'db_host' => getenv('GEDEC_DB_HOST') ?: 'localhost',
    'db_port' => (int)(getenv('GEDEC_DB_PORT') ?: 3306),
    'db_user' => getenv('GEDEC_DB_USER') ?: 'root',
    'db_pass' => getenv('GEDEC_DB_PASS') !== false ? getenv('GEDEC_DB_PASS') : '',
    'db_name' => getenv('GEDEC_DB_NAME') ?: 'asistencias',
    'mail_enabled' => filter_var(getenv('GEDEC_MAIL_ENABLED') ?: 'false', FILTER_VALIDATE_BOOLEAN),
    'mail_from' => getenv('GEDEC_MAIL_FROM') ?: 'notificaciones@gedecon.edu.ar',
    'mail_from_name' => getenv('GEDEC_MAIL_FROM_NAME') ?: 'GEdeCon - Asistencias Escolares',
];

$localConfigFile = __DIR__ . '/config.local.php';
if (file_exists($localConfigFile)) {
    $override = include $localConfigFile;
    if (is_array($override)) {
        $gedeconConfig = array_merge($gedeconConfig, $override);
    }
}

if (!defined('GEDEC_DB_HOST')) {
    define('GEDEC_DB_HOST', $gedeconConfig['db_host']);
    define('GEDEC_DB_PORT', (int)$gedeconConfig['db_port']);
    define('GEDEC_DB_USER', $gedeconConfig['db_user']);
    define('GEDEC_DB_PASS', $gedeconConfig['db_pass']);
    define('GEDEC_DB_NAME', $gedeconConfig['db_name']);
    define('GEDEC_MAIL_ENABLED', (bool)$gedeconConfig['mail_enabled']);
    define('GEDEC_MAIL_FROM', (string)$gedeconConfig['mail_from']);
    define('GEDEC_MAIL_FROM_NAME', (string)$gedeconConfig['mail_from_name']);
}
