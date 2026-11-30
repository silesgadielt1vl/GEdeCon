<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/notificaciones_helper.php");

protegerRol(["Administrador", "Directivo"]);

$rolActual = $_SESSION['rol'];
$usuario_id = (int)$_SESSION['usuario_id'];
$mensaje = "";
$tipo_mensaje = "";

// 1. Reasignar Preceptor Titular de un curso
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reasignar_preceptor'])) {
    if (!verificarCsrf()) {
        $mensaje = "Token de seguridad inválido.";
        $tipo_mensaje = "error";
    } else {
        $curso_id = (int)($_POST['curso_id'] ?? 0);
        $nuevo_preceptor_id = (int)($_POST['preceptor_id'] ?? 0);

        $stmtValP = mysqli_prepare(
            $conn,
            "SELECT u.id, u.nombre, u.apellido FROM usuarios u INNER JOIN roles r ON r.id = u.rol_id
             WHERE u.id = ? AND r.nombre = 'Preceptor' AND u.activo = 1 LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtValP, "i", $nuevo_preceptor_id);
        mysqli_stmt_execute($stmtValP);
        $rP = mysqli_stmt_get_result($stmtValP);
        $precRow = $rP ? mysqli_fetch_assoc($rP) : null;
        mysqli_stmt_close($stmtValP);

        if ($curso_id <= 0 || !$precRow) {
            $mensaje = "Seleccioná un curso y un preceptor activo válidos.";
            $tipo_mensaje = "error";
        } else {
            mysqli_begin_transaction($conn);
            try {
                $stmtClose = mysqli_prepare(
                    $conn,
                    "UPDATE asignaciones_preceptores SET activo = 0, fecha_fin = CURDATE()
                     WHERE curso_id = ? AND tipo = 'Titular' AND activo = 1"
                );
                mysqli_stmt_bind_param($stmtClose, "i", $curso_id);
                mysqli_stmt_execute($stmtClose);
                mysqli_stmt_close($stmtClose);

                $stmtIns = mysqli_prepare(
                    $conn,
                    "INSERT INTO asignaciones_preceptores (curso_id, preceptor_id, tipo, fecha_inicio, activo, asignado_por_usuario_id)
                     VALUES (?, ?, 'Titular', CURDATE(), 1, ?)"
                );
                mysqli_stmt_bind_param($stmtIns, "iii", $curso_id, $nuevo_preceptor_id, $usuario_id);
                mysqli_stmt_execute($stmtIns);
                mysqli_stmt_close($stmtIns);

                registrarAuditoria(
                    $conn,
                    'REASIGNAR_PRECEPTOR_TITULAR',
                    'asignaciones_preceptores',
                    $curso_id,
                    "Nuevo titular del curso #$curso_id: {$precRow['apellido']}, {$precRow['nombre']} (#$nuevo_preceptor_id)"
                );
                crearNotificacion(
                    $conn,
                    $nuevo_preceptor_id,
                    'SISTEMA',
                    'Asignación de curso titular',
                    "Se te asignó la preceptoría titular del curso #$curso_id.",
                    '../preceptor/cursos.php'
                );

                mysqli_commit($conn);
                $mensaje = "Preceptor titular reasignado correctamente.";
                $tipo_mensaje = "success";
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                $mensaje = "Error al reasignar el preceptor titular.";
                $tipo_mensaje = "error";
            }
        }
    }
}

// 2. Promoción / Pase de año de alumnos entre cursos (conservando historial)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['promover_alumnos'])) {
    if (!verificarCsrf()) {
        $mensaje = "Token de seguridad inválido.";
        $tipo_mensaje = "error";
    } else {
        $curso_origen = (int)($_POST['curso_origen_id'] ?? 0);
        $curso_destino = (int)($_POST['curso_destino_id'] ?? 0);

        if ($curso_origen <= 0 || $curso_destino <= 0) {
            $mensaje = "Seleccioná el curso de origen y el curso de destino.";
            $tipo_mensaje = "error";
        } elseif ($curso_origen === $curso_destino) {
            $mensaje = "El curso de destino debe ser distinto del curso de origen.";
            $tipo_mensaje = "error";
        } else {
            mysqli_begin_transaction($conn);
            try {
                $stmtAl = mysqli_prepare(
                    $conn,
                    "SELECT ac.alumno_id
                     FROM alumno_curso ac
                     INNER JOIN alumnos a ON a.id = ac.alumno_id
                     WHERE ac.curso_id = ? AND ac.es_actual = 1 AND a.estado = 'Activo'"
                );
                mysqli_stmt_bind_param($stmtAl, "i", $curso_origen);
                mysqli_stmt_execute($stmtAl);
                $rAl = mysqli_stmt_get_result($stmtAl);
                $idsPromover = [];
                while ($rAl && ($row = mysqli_fetch_assoc($rAl))) {
                    $idsPromover[] = (int)$row['alumno_id'];
                }
                mysqli_stmt_close($stmtAl);

                if (count($idsPromover) === 0) {
                    mysqli_rollback($conn);
                    $mensaje = "El curso de origen no tiene alumnos activos para promover.";
                    $tipo_mensaje = "error";
                } else {
                    $stmtCloseAc = mysqli_prepare(
                        $conn,
                        "UPDATE alumno_curso SET es_actual = 0, fecha_fin = CURDATE()
                         WHERE alumno_id = ? AND es_actual = 1"
                    );
                    $stmtInsAc = mysqli_prepare(
                        $conn,
                        "INSERT INTO alumno_curso (alumno_id, curso_id, fecha_inicio, es_actual)
                         VALUES (?, ?, CURDATE(), 1)"
                    );
                    foreach ($idsPromover as $aid) {
                        mysqli_stmt_bind_param($stmtCloseAc, "i", $aid);
                        mysqli_stmt_execute($stmtCloseAc);

                        mysqli_stmt_bind_param($stmtInsAc, "ii", $aid, $curso_destino);
                        mysqli_stmt_execute($stmtInsAc);
                    }
                    mysqli_stmt_close($stmtCloseAc);
                    mysqli_stmt_close($stmtInsAc);

                    $cnt = count($idsPromover);
                    registrarAuditoria(
                        $conn,
                        'PROMOVER_ALUMNOS',
                        'alumno_curso',
                        $curso_destino,
                        "Promoción masiva de $cnt alumno(s) desde curso #$curso_origen hacia curso #$curso_destino"
                    );

                    mysqli_commit($conn);
                    $mensaje = "Se promovieron $cnt alumno(s) al nuevo curso conservando todo el historial anterior.";
                    $tipo_mensaje = "success";
                }
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                $mensaje = "Error al realizar el pase de curso.";
                $tipo_mensaje = "error";
            }
        }
    }
}

// 3. Alta / Baja de feriados y días no laborables
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['agregar_feriado'])) {
    if (!verificarCsrf()) {
        $mensaje = "Token de seguridad inválido.";
        $tipo_mensaje = "error";
    } else {
        $fechaF = trim($_POST['fecha_feriado'] ?? '');
        $descF = trim($_POST['descripcion_feriado'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaF) || $descF === '') {
            $mensaje = "Ingresá una fecha y descripción válidas.";
            $tipo_mensaje = "error";
        } else {
            $stmtF = mysqli_prepare(
                $conn,
                "INSERT INTO dias_no_laborables (fecha, descripcion, creado_por_usuario_id)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE descripcion = VALUES(descripcion)"
            );
            mysqli_stmt_bind_param($stmtF, "ssi", $fechaF, $descF, $usuario_id);
            if (mysqli_stmt_execute($stmtF)) {
                registrarAuditoria($conn, 'AGREGAR_FERIADO', 'dias_no_laborables', null, "$fechaF - $descF");
                $mensaje = "Fecha no laborable guardada correctamente.";
                $tipo_mensaje = "success";
            } else {
                $mensaje = "No se pudo guardar el feriado.";
                $tipo_mensaje = "error";
            }
            mysqli_stmt_close($stmtF);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['eliminar_feriado'])) {
    if (verificarCsrf()) {
        $fid = (int)($_POST['feriado_id'] ?? 0);
        if ($fid > 0) {
            $stmtDel = mysqli_prepare($conn, "DELETE FROM dias_no_laborables WHERE id = ?");
            mysqli_stmt_bind_param($stmtDel, "i", $fid);
            mysqli_stmt_execute($stmtDel);
            mysqli_stmt_close($stmtDel);
            registrarAuditoria($conn, 'ELIMINAR_FERIADO', 'dias_no_laborables', $fid, "Feriado #$fid eliminado");
            $mensaje = "Fecha no laborable eliminada.";
            $tipo_mensaje = "success";
        }
    }
}

// Consultas de apoyo
$cursos = [];
$rCur = mysqli_query(
    $conn,
    "SELECT c.id, c.anio, c.division, c.especialidad, c.ciclo_lectivo, c.turno,
            u.nombre AS prec_nombre, u.apellido AS prec_apellido,
            (SELECT COUNT(*) FROM alumno_curso ac INNER JOIN alumnos a ON a.id = ac.alumno_id WHERE ac.curso_id = c.id AND ac.es_actual = 1 AND a.estado = 'Activo') AS cant_alumnos
     FROM cursos c
     LEFT JOIN asignaciones_preceptores ap ON ap.curso_id = c.id AND ap.activo = 1 AND ap.tipo = 'Titular'
     LEFT JOIN usuarios u ON u.id = ap.preceptor_id
     WHERE c.activo = 1
     ORDER BY c.ciclo_lectivo DESC, c.anio ASC, c.division ASC"
);
while ($rCur && ($row = mysqli_fetch_assoc($rCur))) {
    $cursos[] = $row;
}

$preceptores = [];
$rPrec = mysqli_query(
    $conn,
    "SELECT u.id, u.nombre, u.apellido
     FROM usuarios u INNER JOIN roles r ON r.id = u.rol_id
     WHERE r.nombre = 'Preceptor' AND u.activo = 1
     ORDER BY u.apellido, u.nombre"
);
while ($rPrec && ($row = mysqli_fetch_assoc($rPrec))) {
    $preceptores[] = $row;
}

$feriados = [];
$rFer = mysqli_query($conn, "SELECT id, fecha, descripcion FROM dias_no_laborables ORDER BY fecha ASC");
while ($rFer && ($row = mysqli_fetch_assoc($rFer))) {
    $feriados[] = $row;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Gestión de Cursos y Calendario - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261130b">
</head>
<body>
<div class="container">
    <?php include($rolActual === 'Administrador' ? "../includes/sidebar_admin.php" : "../includes/sidebar_directivo.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Gestión de Cursos, Promoción y Feriados</h1>
            <p>Reasigná preceptores titulares, promoví alumnos de curso conservando su historial y administrá días no laborables.</p>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="<?php echo $tipo_mensaje === 'success' ? 'alert-success' : 'alert-error'; ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <div class="ged-charts-grid">
            <div class="card">
                <h2>Reasignar Preceptor Titular</h2>
                <p>Cambia el preceptor titular de un curso cerrando la asignación anterior con fecha de hoy.</p>
                <form method="POST">
                    <?php echo csrfField(); ?>
                    <div class="form-group">
                        <label for="curso_id">Curso *</label>
                        <select id="curso_id" name="curso_id" required>
                            <option value="">Seleccionar curso...</option>
                            <?php foreach ($cursos as $c): ?>
                                <option value="<?php echo (int)$c['id']; ?>">
                                    <?php echo (int)$c['anio'] . '° ' . (int)$c['division'] . 'ª ' . htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8') . ' (' . (int)$c['ciclo_lectivo'] . ') — Titular: ' . ($c['prec_apellido'] ? htmlspecialchars($c['prec_apellido'] . ', ' . $c['prec_nombre'], ENT_QUOTES, 'UTF-8') : 'Sin asignar'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="preceptor_id">Nuevo Preceptor Titular *</label>
                        <select id="preceptor_id" name="preceptor_id" required>
                            <option value="">Seleccionar preceptor...</option>
                            <?php foreach ($preceptores as $p): ?>
                                <option value="<?php echo (int)$p['id']; ?>">
                                    <?php echo htmlspecialchars($p['apellido'] . ', ' . $p['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" name="reasignar_preceptor" class="btn">Guardar reasignación</button>
                </form>
            </div>

            <div class="card">
                <h2>Pase de Año / Promoción de Alumnos</h2>
                <p>Transfiere los alumnos activos de un curso al nuevo ciclo lectivo sin borrar su historial anterior.</p>
                <form method="POST" onsubmit="return confirm('¿Confirmás promover todos los alumnos activos del curso de origen al curso de destino?');">
                    <?php echo csrfField(); ?>
                    <div class="form-group">
                        <label for="curso_origen_id">Curso origen *</label>
                        <select id="curso_origen_id" name="curso_origen_id" required>
                            <option value="">Seleccionar curso origen...</option>
                            <?php foreach ($cursos as $c): ?>
                                <option value="<?php echo (int)$c['id']; ?>">
                                    <?php echo (int)$c['anio'] . '° ' . (int)$c['division'] . 'ª ' . htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8') . ' (' . (int)$c['cant_alumnos'] . ' alumnos)'; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="curso_destino_id">Curso destino *</label>
                        <select id="curso_destino_id" name="curso_destino_id" required>
                            <option value="">Seleccionar curso destino...</option>
                            <?php foreach ($cursos as $c): ?>
                                <option value="<?php echo (int)$c['id']; ?>">
                                    <?php echo (int)$c['anio'] . '° ' . (int)$c['division'] . 'ª ' . htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8') . ' (' . (int)$c['ciclo_lectivo'] . ')'; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" name="promover_alumnos" class="btn">Promover alumnos</button>
                </form>
            </div>
        </div>

        <div class="card">
            <h2>Calendario de Feriados y Días No Laborables</h2>
            <p>Las fechas cargadas acá muestran un aviso automático al intentar tomar asistencia en esos días.</p>
            <form method="POST" class="filter-grid" style="margin-bottom:20px;">
                <?php echo csrfField(); ?>
                <div>
                    <label for="fecha_feriado">Fecha *</label>
                    <input type="date" id="fecha_feriado" name="fecha_feriado" required>
                </div>
                <div>
                    <label for="descripcion_feriado">Motivo / Feriado *</label>
                    <input type="text" id="descripcion_feriado" name="descripcion_feriado" placeholder="Ej: Feriado Nacional, Jornada Docente..." required>
                </div>
                <div class="filter-buttons">
                    <button type="submit" name="agregar_feriado" class="btn">Agregar fecha</button>
                </div>
            </form>

            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Fecha</th>
                            <th>Descripción</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($feriados) === 0): ?>
                            <tr><td colspan="3" style="text-align:center; padding:20px;">No hay días no laborables cargados.</td></tr>
                        <?php else: ?>
                            <?php foreach ($feriados as $f): ?>
                                <tr>
                                    <td><strong><?php echo date('d/m/Y', strtotime($f['fecha'])); ?></strong></td>
                                    <td><?php echo htmlspecialchars($f['descripcion'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('¿Eliminar esta fecha no laborable?');">
                                            <?php echo csrfField(); ?>
                                            <input type="hidden" name="feriado_id" value="<?php echo (int)$f['id']; ?>">
                                            <button type="submit" name="eliminar_feriado" class="btn-small btn-danger">Eliminar</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
</body>
</html>
