<?php
require_once __DIR__ . '/config.php';

// Desactivamos excepciones automáticas sin capturar para manejar errores de forma controlada en PHP 8.2+
mysqli_report(MYSQLI_REPORT_OFF);

$conn = @mysqli_connect(
    GEDEC_DB_HOST,
    GEDEC_DB_USER,
    GEDEC_DB_PASS,
    GEDEC_DB_NAME,
    GEDEC_DB_PORT
);

if (!$conn) {
    http_response_code(500);
    die("Error de conexión con la base de datos: " . htmlspecialchars(mysqli_connect_error(), ENT_QUOTES, "UTF-8"));
}

/*
 * Configuración de caracteres.
 * Permite trabajar correctamente con á, é, í, ó, ú, ñ, etc.
 */
mysqli_set_charset($conn, "utf8mb4");

require_once __DIR__ . '/includes/curso_helper.php';
