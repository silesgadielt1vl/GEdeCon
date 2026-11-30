<?php
/**
 * Ejemplo de configuración local / hosting.
 *
 * Para publicar en un hosting compartido:
 * 1. Copie este archivo como `config.local.php`.
 * 2. Complete los datos de conexión y correo entregados por el proveedor.
 * 3. No suba `config.local.php` a repositorios públicos (está en .gitignore).
 */

return [
    'db_host' => 'localhost',
    'db_port' => 3306,
    'db_user' => 'root',
    'db_pass' => '',
    'db_name' => 'asistencias',

    // Correo electrónico opcional para alertas 10/20/28 y certificados en hosting
    'mail_enabled' => false,
    'mail_from' => 'notificaciones@tu-escuela.edu.ar',
    'mail_from_name' => 'GEdeCon - Asistencias Escolares',
];
