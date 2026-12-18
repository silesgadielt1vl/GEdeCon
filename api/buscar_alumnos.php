<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/permisos_helper.php");

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!isset($_SESSION['usuario_id']) || !in_array($_SESSION['rol'] ?? '', ['Administrador', 'Directivo', 'Preceptor'], true)) {
    http_response_code(403);
    echo json_encode(['error' => 'Acceso denegado', 'items' => []]);
    exit;
}

$rol = (string)$_SESSION['rol'];
$uid = (int)$_SESSION['usuario_id'];
$q = trim((string)($_GET['q'] ?? ''));
$cursoId = max(0, (int)($_GET['curso_id'] ?? 0));
$sinCurso = isset($_GET['sin_curso']) && $_GET['sin_curso'] === '1';
$limit = min(120, max(10, (int)($_GET['limit'] ?? 35)));

$where = " WHERE a.estado = 'Activo' AND u.activo = 1 ";
$types = "";
$params = [];

if ($rol === 'Preceptor') {
    $cursosPrec = obtenerCursosDePreceptor($conn, $uid);
    $cursoIds = array_map(static fn($c) => (int)$c['id'], $cursosPrec);
    if (count($cursoIds) === 0 || $sinCurso) {
        echo json_encode(['items' => []]);
        exit;
    }
    if ($cursoId > 0) {
        if (!in_array($cursoId, $cursoIds, true)) {
            echo json_encode(['items' => []]);
            exit;
        }
        $where .= " AND ac.curso_id = ? ";
        $types .= "i";
        $params[] = $cursoId;
    } else {
        $inPh = implode(',', array_fill(0, count($cursoIds), '?'));
        $where .= " AND ac.curso_id IN ($inPh) ";
        $types .= str_repeat('i', count($cursoIds));
        $params = array_merge($params, $cursoIds);
    }
} elseif ($sinCurso) {
    $where .= " AND ac.curso_id IS NULL ";
} elseif ($cursoId > 0) {
    $where .= " AND ac.curso_id = ? ";
    $types .= "i";
    $params[] = $cursoId;
}

if ($q !== '') {
    $like = '%' . $q . '%';
    $where .= " AND (u.apellido LIKE ? OR u.nombre LIKE ? OR CONCAT(u.apellido, ' ', u.nombre) LIKE ? OR CONCAT(u.nombre, ' ', u.apellido) LIKE ? OR u.dni LIKE ? OR a.legajo LIKE ?) ";
    $types .= "ssssss";
    array_push($params, $like, $like, $like, $like, $like, $like);
}

$sql = "
    SELECT DISTINCT
        a.id AS alumno_id,
        u.apellido,
        u.nombre,
        u.dni,
        ac.curso_id,
        c.anio,
        c.division
    FROM alumnos a
    INNER JOIN usuarios u ON u.id = a.usuario_id
    LEFT JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
    LEFT JOIN cursos c ON c.id = ac.curso_id
    $where
    ORDER BY u.apellido ASC, u.nombre ASC
    LIMIT ?
";

$types .= "i";
$params[] = $limit;

$items = [];
$stmt = mysqli_prepare($conn, $sql);
if ($stmt) {
    mysqli_stmt_bind_param($stmt, $types, ...$params);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $cLbl = $row['anio'] !== null ? formatearCurso($row['anio'], $row['division']) : 'Sin curso';
        $items[] = [
            'id' => (int)$row['alumno_id'],
            'curso_id' => (int)($row['curso_id'] ?? 0),
            'label' => $row['apellido'] . ', ' . $row['nombre'] . ' — DNI ' . $row['dni'] . ' (' . $cLbl . ')',
        ];
    }
    mysqli_stmt_close($stmt);
}

echo json_encode(['items' => $items], JSON_UNESCAPED_UNICODE);
