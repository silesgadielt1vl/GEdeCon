<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/permisos_helper.php");

verificarSesion();

$certId = (int)($_GET['id'] ?? 0);
if ($certId <= 0) {
    http_response_code(400);
    exit('Certificado inválido.');
}

$stmt = mysqli_prepare(
    $conn,
    "SELECT c.id, c.alumno_id, c.archivo_ruta, c.archivo_nombre, c.mime_type,
            a.usuario_id AS alumno_usuario_id,
            ac.curso_id
     FROM certificados c
     INNER JOIN alumnos a ON a.id = c.alumno_id
     LEFT JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
     WHERE c.id = ?
     LIMIT 1"
);
if (!$stmt) {
    http_response_code(500);
    exit('Error interno.');
}
mysqli_stmt_bind_param($stmt, "i", $certId);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$cert = $res ? mysqli_fetch_assoc($res) : null;
mysqli_stmt_close($stmt);

if (!$cert) {
    http_response_code(404);
    exit('Certificado no encontrado.');
}

$uid = (int)$_SESSION['usuario_id'];
$rol = (string)$_SESSION['rol'];
$autorizado = false;

if (in_array($rol, ['Administrador', 'Directivo'], true)) {
    $autorizado = true;
} elseif ($rol === 'Alumno') {
    $autorizado = ((int)$cert['alumno_usuario_id'] === $uid);
} elseif ($rol === 'Tutor') {
    $stmtT = mysqli_prepare(
        $conn,
        "SELECT 1
         FROM alumno_tutor at
         INNER JOIN tutores t ON t.id = at.tutor_id
         WHERE at.alumno_id = ? AND t.usuario_id = ?
         LIMIT 1"
    );
    if ($stmtT) {
        $aid = (int)$cert['alumno_id'];
        mysqli_stmt_bind_param($stmtT, "ii", $aid, $uid);
        mysqli_stmt_execute($stmtT);
        $rT = mysqli_stmt_get_result($stmtT);
        $autorizado = ($rT && mysqli_num_rows($rT) > 0);
        mysqli_stmt_close($stmtT);
    }
} elseif ($rol === 'Preceptor') {
    if (usuarioTienePermiso($conn, 'certificados')) {
        $cursos = obtenerCursosDePreceptor($conn, $uid);
        $cursoIds = array_map(fn($c) => (int)$c['id'], $cursos);
        $autorizado = in_array((int)($cert['curso_id'] ?? 0), $cursoIds, true);
    }
}

if (!$autorizado) {
    http_response_code(403);
    exit('Acceso denegado.');
}

$baseDir = realpath(__DIR__ . '/../uploads/certificados');
$filePath = $baseDir ? realpath($baseDir . DIRECTORY_SEPARATOR . basename((string)$cert['archivo_ruta'])) : false;

if (!$baseDir || !$filePath || strpos($filePath, $baseDir) !== 0 || !is_file($filePath)) {
    http_response_code(404);
    exit('Archivo físico no disponible.');
}

$mimePermitidos = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];
$mime = in_array($cert['mime_type'], $mimePermitidos, true) ? $cert['mime_type'] : 'application/octet-stream';
$safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)$cert['archivo_nombre']);

header('Content-Type: ' . $mime);
header('Content-Disposition: inline; filename="' . $safeName . '"');
header('Content-Length: ' . filesize($filePath));
header('X-Content-Type-Options: nosniff');
readfile($filePath);
exit;
