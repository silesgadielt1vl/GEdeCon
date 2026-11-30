<?php
/**
 * Script instalador / reconstrucción de la base de datos corregida de GEdeCon.
 * Uso recomendado por terminal (CLI):
 *   C:\xampp\php\php.exe C:\xampp\htdocs\GEdeCon\database\instalar_bd.php
 *
 * Seguridad: bloqueado por defecto vía navegador HTTP.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Acceso denegado. Ejecute este script desde la línea de comandos (CLI).\n");
}

require_once __DIR__ . '/../config.php';

$sqlFile = __DIR__ . '/asistencias.sql';
if (!is_file($sqlFile)) {
    fwrite(STDERR, "ERROR: No se encontró el archivo SQL en $sqlFile\n");
    exit(1);
}

echo "=== Instalador de Base de Datos GEdeCon (Esquema V2 Corregido) ===\n";
echo "Servidor: " . GEDEC_DB_HOST . ":" . GEDEC_DB_PORT . " | Base: " . GEDEC_DB_NAME . "\n";

mysqli_report(MYSQLI_REPORT_OFF);
$conn = @mysqli_connect(GEDEC_DB_HOST, GEDEC_DB_USER, GEDEC_DB_PASS, '', GEDEC_DB_PORT);
if (!$conn) {
    fwrite(STDERR, "ERROR de conexión a MySQL/MariaDB: " . mysqli_connect_error() . "\n");
    exit(1);
}

mysqli_set_charset($conn, 'utf8mb4');

$sql = file_get_contents($sqlFile);
if ($sql === false || trim($sql) === '') {
    fwrite(STDERR, "ERROR: El archivo asistencias.sql está vacío o no se puede leer.\n");
    mysqli_close($conn);
    exit(1);
}

// Reemplazar el nombre de la BD si config.php usa otro distinto de 'asistencias'
if (GEDEC_DB_NAME !== 'asistencias') {
    $dbEsc = preg_replace('/[^a-zA-Z0-9_]/', '', GEDEC_DB_NAME);
    $sql = str_replace('`asistencias`', '`' . $dbEsc . '`', $sql);
}

if (!mysqli_multi_query($conn, $sql)) {
    fwrite(STDERR, "ERROR ejecutando SQL: " . mysqli_error($conn) . "\n");
    mysqli_close($conn);
    exit(1);
}

$sentencias = 0;
do {
    $sentencias++;
    if ($res = mysqli_store_result($conn)) {
        mysqli_free_result($res);
    }
    if (mysqli_errno($conn)) {
        fwrite(STDERR, "ERROR en sentencia #$sentencias: " . mysqli_error($conn) . "\n");
        mysqli_close($conn);
        exit(1);
    }
} while (mysqli_more_results($conn) && mysqli_next_result($conn));

if (mysqli_errno($conn)) {
    fwrite(STDERR, "ERROR finalizando importación: " . mysqli_error($conn) . "\n");
    mysqli_close($conn);
    exit(1);
}

// Verificación post-instalación
mysqli_select_db($conn, GEDEC_DB_NAME);

$tablas = [];
$rT = mysqli_query($conn, "SHOW FULL TABLES");
$numTablas = 0;
$numVistas = 0;
while ($row = mysqli_fetch_row($rT)) {
    if ($row[1] === 'VIEW') {
        $numVistas++;
    } else {
        $numTablas++;
    }
    $tablas[] = $row[0];
}

$rU = mysqli_query($conn, "SELECT u.username, r.nombre AS rol, u.estado_cuenta FROM usuarios u INNER JOIN roles r ON r.id = u.rol_id ORDER BY u.rol_id, u.id");
echo "Importación completada con éxito ($sentencias sentencias).\n";
echo "Tablas creadas: $numTablas | Vistas creadas: $numVistas\n";
echo "Usuarios demo disponibles:\n";
while ($u = mysqli_fetch_assoc($rU)) {
    echo "  - {$u['username']} ({$u['rol']}) [{$u['estado_cuenta']}]\n";
}

mysqli_close($conn);
echo "=== Base de datos lista para usar ===\n";
