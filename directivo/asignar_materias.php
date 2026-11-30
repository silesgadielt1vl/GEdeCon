<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../preceptor/horarios_helper.php");

protegerRol(["Administrador", "Directivo"]);

$rolActual = $_SESSION["rol"];
$mensaje = "";
$tipo_mensaje = "";

// 1. Crear nueva materia en catálogo
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["crear_materia"])) {
    $nombre_mat = trim($_POST["nombre_materia"] ?? "");
    $codigo_mat = trim($_POST["codigo_materia"] ?? "");

    if ($nombre_mat === "") {
        $mensaje = "Ingrese el nombre de la materia.";
        $tipo_mensaje = "error";
    } else {
        $stmt = mysqli_prepare($conn, "INSERT INTO materias (nombre, codigo, activo) VALUES (?, ?, 1)");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, "ss", $nombre_mat, $codigo_mat);
            if (mysqli_stmt_execute($stmt)) {
                $mid = mysqli_insert_id($conn);
                registrarAuditoria($conn, 'CREAR_MATERIA', 'materias', $mid, "Nueva materia: $nombre_mat");
                mysqli_stmt_close($stmt);
                header("Location: asignar_materias.php?ok=1");
                exit;
            } else {
                $mensaje = "No se pudo crear la materia (posiblemente ya existe).";
                $tipo_mensaje = "error";
                mysqli_stmt_close($stmt);
            }
        }
    }
}

// 2. Asignar materia a un curso y crear bloque de horario
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["asignar_horario"])) {
    $curso_id = (int)($_POST["curso_id"] ?? 0);
    $materia_id = (int)($_POST["materia_id"] ?? 0);
    $profesor_id = (int)($_POST["profesor_id"] ?? 0);
    $aula = trim($_POST["aula"] ?? "Aula 101");
    $dia_semana = (int)($_POST["dia_semana"] ?? 0);
    $hora_inicio = (int)($_POST["hora_inicio"] ?? 1);
    $hora_fin = (int)($_POST["hora_fin"] ?? $hora_inicio);

    if ($curso_id <= 0 || $materia_id <= 0 || $dia_semana < 1 || $dia_semana > 6 || $hora_inicio < 1 || $hora_fin < $hora_inicio) {
        $mensaje = "Complete correctamente curso, materia, día y bloque horario.";
        $tipo_mensaje = "error";
    } else {
        mysqli_begin_transaction($conn);
        try {
            // Buscar o crear curso_materia
            $curso_materia_id = 0;
            $stmtFind = mysqli_prepare($conn, "SELECT id FROM curso_materia WHERE curso_id = ? AND materia_id = ? LIMIT 1");
            mysqli_stmt_bind_param($stmtFind, "ii", $curso_id, $materia_id);
            mysqli_stmt_execute($stmtFind);
            $rFind = mysqli_stmt_get_result($stmtFind);
            if ($row = mysqli_fetch_assoc($rFind)) {
                $curso_materia_id = (int)$row["id"];
            }
            mysqli_stmt_close($stmtFind);

            if ($curso_materia_id === 0) {
                $profVal = $profesor_id > 0 ? $profesor_id : null;
                $stmtCM = mysqli_prepare($conn, "INSERT INTO curso_materia (curso_id, materia_id, profesor_id, aula, activo) VALUES (?, ?, ?, ?, 1)");
                mysqli_stmt_bind_param($stmtCM, "iiis", $curso_id, $materia_id, $profVal, $aula);
                if (!mysqli_stmt_execute($stmtCM)) {
                    throw new Exception("No se pudo asignar la materia al curso.");
                }
                $curso_materia_id = mysqli_insert_id($conn);
                mysqli_stmt_close($stmtCM);
            }

            // Insertar bloque horario
            $stmtHM = mysqli_prepare(
                $conn,
                "INSERT INTO horarios_materia (curso_materia_id, dia_semana, hora_inicio, hora_fin, aula)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE hora_fin = VALUES(hora_fin), aula = VALUES(aula)"
            );
            mysqli_stmt_bind_param($stmtHM, "iiiis", $curso_materia_id, $dia_semana, $hora_inicio, $hora_fin, $aula);
            if (!mysqli_stmt_execute($stmtHM)) {
                throw new Exception("No se pudo guardar el bloque horario.");
            }
            mysqli_stmt_close($stmtHM);

            registrarAuditoria($conn, 'ASIGNAR_MATERIA_HORARIO', 'horarios_materia', $curso_materia_id, "Curso #$curso_id - Materia #$materia_id - Día $dia_semana ($hora_inicio a $hora_fin)");
            mysqli_commit($conn);
            header("Location: asignar_materias.php?ok=2");
            exit;
        } catch (Exception $e) {
            mysqli_rollback($conn);
            $mensaje = $e->getMessage();
            $tipo_mensaje = "error";
        }
    }
}

if (isset($_GET["ok"])) {
    if ($_GET["ok"] === "1") {
        $mensaje = "Materia creada correctamente.";
        $tipo_mensaje = "success";
    } elseif ($_GET["ok"] === "2") {
        $mensaje = "Materia y bloque horario asignados al curso correctamente.";
        $tipo_mensaje = "success";
    }
}

$cursos = mysqli_query($conn, "SELECT id, anio, division, especialidad, ciclo_lectivo FROM cursos WHERE activo = 1 ORDER BY anio, division");
$materias = mysqli_query($conn, "SELECT id, nombre, codigo FROM materias WHERE activo = 1 ORDER BY nombre");
$profesores = mysqli_query(
    $conn,
    "SELECT u.id, u.nombre, u.apellido
     FROM usuarios u INNER JOIN roles r ON r.id = u.rol_id
     WHERE r.nombre = 'Profesor' AND u.activo = 1 ORDER BY u.apellido, u.nombre"
);
$asignaciones = mysqli_query(
    $conn,
    "SELECT c.anio, c.division, c.especialidad, m.nombre AS materia,
            hm.dia_semana, hm.hora_inicio, hm.hora_fin, COALESCE(hm.aula, cm.aula) AS aula,
            u.apellido AS prof_apellido, u.nombre AS prof_nombre
     FROM curso_materia cm
     INNER JOIN cursos c ON c.id = cm.curso_id
     INNER JOIN materias m ON m.id = cm.materia_id
     LEFT JOIN horarios_materia hm ON hm.curso_materia_id = cm.id
     LEFT JOIN usuarios u ON u.id = cm.profesor_id
     WHERE cm.activo = 1
     ORDER BY c.anio, c.division, hm.dia_semana, hm.hora_inicio, m.nombre"
);

$sidebar = ($rolActual === "Administrador")
    ? "../includes/sidebar_admin.php"
    : "../includes/sidebar_directivo.php";
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Materias y Horarios - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261130b">
</head>
<body>
<div class="container">
    <?php include($sidebar); ?>

    <div class="main">
        <div class="page-header">
            <h1>Materias y Horarios por Curso</h1>
            <p>Configurá las materias y bloques horarios de cada curso. Cada bloque genera una única toma de asistencia por materia.</p>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="alert-<?php echo htmlspecialchars($tipo_mensaje, ENT_QUOTES, 'UTF-8'); ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2 style="margin-bottom:14px;">1. Nueva Materia (Catálogo)</h2>
            <form method="POST">
    <?php echo csrfField(); ?>
                <div class="form-grid">
                    <div>
                        <label>Nombre de la Materia *</label>
                        <input type="text" name="nombre_materia" placeholder="Ej: Física, Laboratorio de Hardware..." required>
                    </div>
                    <div>
                        <label>Código (opcional)</label>
                        <input type="text" name="codigo_materia" placeholder="Ej: FIS">
                    </div>
                </div>
                <button type="submit" name="crear_materia" class="btn">Agregar Materia</button>
            </form>
        </div>

        <div class="card">
            <h2 style="margin-bottom:14px;">2. Asignar Materia y Bloque Horario a Curso</h2>
            <form method="POST">
    <?php echo csrfField(); ?>
                <div class="form-grid">
                    <div>
                        <label>Curso *</label>
                        <select name="curso_id" required>
                            <option value="">Seleccionar curso...</option>
                            <?php while ($c = mysqli_fetch_assoc($cursos)): ?>
                                <option value="<?php echo (int)$c['id']; ?>">
                                    <?php echo (int)$c['anio']; ?>° <?php echo (int)$c['division']; ?>ª - <?php echo htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo (int)$c['ciclo_lectivo']; ?>)
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div>
                        <label>Materia *</label>
                        <select name="materia_id" required>
                            <option value="">Seleccionar materia...</option>
                            <?php while ($m = mysqli_fetch_assoc($materias)): ?>
                                <option value="<?php echo (int)$m['id']; ?>">
                                    <?php echo htmlspecialchars($m['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div>
                        <label>Profesor (opcional)</label>
                        <select name="profesor_id">
                            <option value="0">Sin asignar</option>
                            <?php while ($p = mysqli_fetch_assoc($profesores)): ?>
                                <option value="<?php echo (int)$p['id']; ?>">
                                    <?php echo htmlspecialchars($p['apellido'] . ', ' . $p['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div>
                        <label>Aula</label>
                        <input type="text" name="aula" value="Aula 101" required>
                    </div>
                    <div>
                        <label>Día de la semana *</label>
                        <select name="dia_semana" required>
                            <option value="1">Lunes</option>
                            <option value="2">Martes</option>
                            <option value="3">Miércoles</option>
                            <option value="4">Jueves</option>
                            <option value="5">Viernes</option>
                        </select>
                    </div>
                    <div class="form-grid" style="gap:10px;">
                        <div>
                            <label>Desde hora *</label>
                            <select name="hora_inicio" required>
                                <?php for ($i = 1; $i <= 6; $i++): ?>
                                    <option value="<?php echo $i; ?>"><?php echo $i; ?>ª (<?php echo obtenerRangoHorario($i); ?>)</option>
                                <?php endfor; ?>
                            </select>
                        </div>
                        <div>
                            <label>Hasta hora *</label>
                            <select name="hora_fin" required>
                                <?php for ($i = 1; $i <= 6; $i++): ?>
                                    <option value="<?php echo $i; ?>" <?php echo $i === 2 ? 'selected' : ''; ?>><?php echo $i; ?>ª (<?php echo obtenerRangoHorario($i); ?>)</option>
                                <?php endfor; ?>
                            </select>
                        </div>
                    </div>
                </div>
                <button type="submit" name="asignar_horario" class="btn">Guardar Asignación</button>
            </form>
        </div>

        <div class="card">
            <h2 style="margin-bottom:14px;">Cronograma Actual</h2>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Curso</th>
                            <th>Materia</th>
                            <th>Día</th>
                            <th>Bloque Horario</th>
                            <th>Aula</th>
                            <th>Profesor</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if ($asignaciones && mysqli_num_rows($asignaciones) > 0): ?>
                            <?php while ($row = mysqli_fetch_assoc($asignaciones)): ?>
                                <tr>
                                    <td><strong><?php echo (int)$row['anio']; ?>° <?php echo (int)$row['division']; ?>ª</strong> - <?php echo htmlspecialchars($row['especialidad'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($row['materia'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo $row['dia_semana'] ? obtenerNombreDia((int)$row['dia_semana']) : 'Sin horario'; ?></td>
                                    <td>
                                        <?php if ($row['hora_inicio']): ?>
                                            <?php echo obtenerRangoBloque((int)$row['hora_inicio'], (int)$row['hora_fin']); ?>
                                            (<?php echo (int)$row['hora_inicio']; ?>ª–<?php echo (int)$row['hora_fin']; ?>ª)
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($row['aula'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo $row['prof_apellido'] ? htmlspecialchars($row['prof_apellido'] . ', ' . $row['prof_nombre'], ENT_QUOTES, 'UTF-8') : '—'; ?></td>
                                </tr>
                            <?php endwhile; ?>
                        <?php else: ?>
                            <tr><td colspan="6" style="text-align:center; color:#777;">No hay materias asignadas todavía.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</body>
</html>
