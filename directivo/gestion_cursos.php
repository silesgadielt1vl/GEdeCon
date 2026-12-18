<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/notificaciones_helper.php");
require_once("../includes/fecha_helper.php");
require_once("../includes/validacion_helper.php");
require_once("../preceptor/horarios_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'gestion_cursos');
asegurarColumnaTurnoCursos($conn);
asegurarColumnaDivisionCursos($conn);

$rolActual = $_SESSION['rol'];
$usuario_id = (int)$_SESSION['usuario_id'];
$turnosValidos = ['Mañana', 'Tarde', 'Vespertino', 'Mañana y Tarde', 'Tarde y Noche'];

$mensaje = "";
$tipo_mensaje = "";

// Helper interno para verificar si un preceptor existe y está activo
function obtenerPreceptorActivo(mysqli $conn, int $preceptorId): ?array
{
    if ($preceptorId <= 0) {
        return null;
    }
    $stmt = mysqli_prepare(
        $conn,
        "SELECT u.id, u.nombre, u.apellido
         FROM usuarios u
         INNER JOIN roles r ON r.id = u.rol_id
         WHERE u.id = ? AND r.nombre = 'Preceptor' AND u.activo = 1
         LIMIT 1"
    );
    if (!$stmt) {
        return null;
    }
    mysqli_stmt_bind_param($stmt, "i", $preceptorId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    return $row ?: null;
}

// 1. CREAR O EDITAR CURSO Y DIVISIÓN (Año, División, Especialidad, Turno, Ciclo Lectivo, Preceptor Titular)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar_curso'])) {
    $curso_id = (int)($_POST['curso_id'] ?? 0);
    $anio = (int)($_POST['anio'] ?? 0);
    $division = normalizarDivision($_POST['division'] ?? '');
    $especialidad = preg_replace('/\s+/u', ' ', trim($_POST['especialidad'] ?? ''));
    if ($especialidad === null) {
        $especialidad = trim($_POST['especialidad'] ?? '');
    }
    $turno = trim($_POST['turno'] ?? 'Mañana');
    $ciclo_lectivo = (int)($_POST['ciclo_lectivo'] ?? 0);
    $preceptor_id = (int)($_POST['preceptor_id'] ?? 0);

    $errorCoherenciaCurso = null;
    if (
        $anio < 1 || $anio > 7 ||
        !esDivisionValida($division) ||
        !esTextoConLetrasValido($especialidad, 100) ||
        !in_array($turno, $turnosValidos, true)
    ) {
        $mensaje = "Completá correctamente año (1° a 7°), división (ej. 1, 2, A, B, C o Única, máx. 20 caracteres), especialidad (texto válido con letras) y turno.";
        $tipo_mensaje = "error";
    } elseif (!validarCoherenciaCurso($anio, $especialidad, $turno, $errorCoherenciaCurso)) {
        $mensaje = $errorCoherenciaCurso;
        $tipo_mensaje = "error";
    } elseif ($curso_id === 0 && !esCicloLectivoCreacionValido($ciclo_lectivo)) {
        $mensaje = "Para crear un curso nuevo, el ciclo lectivo debe estar entre " . cicloLectivoCreacionMin() . " y " . cicloLectivoCreacionMax() . " (año actual hasta 4 años adelante).";
        $tipo_mensaje = "error";
    } else {
        $precRow = $preceptor_id > 0 ? obtenerPreceptorActivo($conn, $preceptor_id) : null;
        if ($preceptor_id > 0 && !$precRow) {
            $mensaje = "El preceptor titular seleccionado no es válido o está inactivo.";
            $tipo_mensaje = "error";
        } elseif ($curso_id === 0 && !$precRow) {
            $mensaje = "Para crear un curso nuevo debés seleccionar un preceptor titular activo.";
            $tipo_mensaje = "error";
        } else {
            // Si es edición, validar existencia y coherencia del ciclo lectivo (permite año actual..+4 o conservar el ciclo que ya tenía)
            $cursoPrev = null;
            $cicloEdicionValido = true;
            if ($curso_id > 0) {
                $stmtCurPre = mysqli_prepare(
                    $conn,
                    "SELECT id, anio, division, especialidad, ciclo_lectivo, turno FROM cursos WHERE id = ? LIMIT 1"
                );
                mysqli_stmt_bind_param($stmtCurPre, "i", $curso_id);
                mysqli_stmt_execute($stmtCurPre);
                $rCurPre = mysqli_stmt_get_result($stmtCurPre);
                $cursoPrev = $rCurPre ? mysqli_fetch_assoc($rCurPre) : null;
                mysqli_stmt_close($stmtCurPre);

                if (!$cursoPrev) {
                    $mensaje = "El curso que intentás editar no existe.";
                    $tipo_mensaje = "error";
                    $cicloEdicionValido = false;
                } elseif (!esCicloLectivoEdicionValido($ciclo_lectivo, (int)$cursoPrev['ciclo_lectivo'])) {
                    $mensaje = "El ciclo lectivo debe estar entre " . cicloLectivoCreacionMin() . " y " . cicloLectivoCreacionMax() . " (o mantener el ciclo actual del curso: " . (int)$cursoPrev['ciclo_lectivo'] . ").";
                    $tipo_mensaje = "error";
                    $cicloEdicionValido = false;
                }
            }

            if ($cicloEdicionValido) {
            // Verificar duplicado en (anio, division, especialidad, ciclo_lectivo)
            $stmtDup = mysqli_prepare(
                $conn,
                "SELECT id FROM cursos
                 WHERE anio = ? AND LOWER(TRIM(division)) = LOWER(TRIM(?)) AND LOWER(TRIM(especialidad)) = LOWER(TRIM(?)) AND ciclo_lectivo = ? AND id <> ?
                 LIMIT 1"
            );
            mysqli_stmt_bind_param($stmtDup, "issii", $anio, $division, $especialidad, $ciclo_lectivo, $curso_id);
            mysqli_stmt_execute($stmtDup);
            $rDup = mysqli_stmt_get_result($stmtDup);
            $duplicado = ($rDup && mysqli_num_rows($rDup) > 0);
            mysqli_stmt_close($stmtDup);

            $cursoEtiqueta = formatearCurso($anio, $division);
            if ($duplicado) {
                $mensaje = "Ya existe un curso {$cursoEtiqueta} ({$especialidad}) para el ciclo lectivo {$ciclo_lectivo}.";
                $tipo_mensaje = "error";
            } else {
                mysqli_begin_transaction($conn);
                try {
                    if ($curso_id > 0) {
                        $stmtUpd = mysqli_prepare(
                            $conn,
                            "UPDATE cursos
                             SET anio = ?, division = ?, especialidad = ?, ciclo_lectivo = ?, turno = ?
                             WHERE id = ?"
                        );
                        mysqli_stmt_bind_param($stmtUpd, "issisi", $anio, $division, $especialidad, $ciclo_lectivo, $turno, $curso_id);
                        if (!mysqli_stmt_execute($stmtUpd)) {
                            throw new Exception("No se pudo actualizar el curso.");
                        }
                        mysqli_stmt_close($stmtUpd);

                        // Si se seleccionó un preceptor titular distinto al actual, actualizar asignación
                        if ($precRow) {
                            $stmtCurPrec = mysqli_prepare(
                                $conn,
                                "SELECT preceptor_id FROM asignaciones_preceptores
                                 WHERE curso_id = ? AND tipo = 'Titular' AND activo = 1 LIMIT 1"
                            );
                            mysqli_stmt_bind_param($stmtCurPrec, "i", $curso_id);
                            mysqli_stmt_execute($stmtCurPrec);
                            $rCP = mysqli_stmt_get_result($stmtCurPrec);
                            $rowCP = $rCP ? mysqli_fetch_assoc($rCP) : null;
                            mysqli_stmt_close($stmtCurPrec);

                            $precActualId = $rowCP ? (int)$rowCP['preceptor_id'] : 0;
                            if ($precActualId !== $preceptor_id) {
                                $stmtClose = mysqli_prepare(
                                    $conn,
                                    "UPDATE asignaciones_preceptores SET activo = 0, fecha_fin = CURDATE()
                                     WHERE curso_id = ? AND tipo = 'Titular' AND activo = 1"
                                );
                                mysqli_stmt_bind_param($stmtClose, "i", $curso_id);
                                mysqli_stmt_execute($stmtClose);
                                mysqli_stmt_close($stmtClose);

                                $stmtInsP = mysqli_prepare(
                                    $conn,
                                    "INSERT INTO asignaciones_preceptores (curso_id, preceptor_id, tipo, fecha_inicio, activo, asignado_por_usuario_id)
                                     VALUES (?, ?, 'Titular', CURDATE(), 1, ?)"
                                );
                                mysqli_stmt_bind_param($stmtInsP, "iii", $curso_id, $preceptor_id, $usuario_id);
                                mysqli_stmt_execute($stmtInsP);
                                mysqli_stmt_close($stmtInsP);

                                crearNotificacion(
                                    $conn,
                                    $preceptor_id,
                                    'SISTEMA',
                                    'Asignación de curso titular',
                                    "Se te asignó la preceptoría titular de {$cursoEtiqueta} ({$especialidad} {$ciclo_lectivo}).",
                                    '../preceptor/cursos.php'
                                );
                            }
                        }

                        $cursoPrevEtiqueta = formatearCurso($cursoPrev['anio'], $cursoPrev['division']);
                        registrarAuditoria(
                            $conn,
                            'EDITAR_CURSO',
                            'cursos',
                            $curso_id,
                            "Editado de {$cursoPrevEtiqueta} {$cursoPrev['especialidad']} ({$cursoPrev['ciclo_lectivo']}, {$cursoPrev['turno']}) a {$cursoEtiqueta} {$especialidad} ({$ciclo_lectivo}, {$turno})"
                        );
                        mysqli_commit($conn);
                        header("Location: gestion_cursos.php?ok=editado");
                        exit;
                    } else {
                        $stmtIns = mysqli_prepare(
                            $conn,
                            "INSERT INTO cursos (anio, division, especialidad, ciclo_lectivo, turno, activo)
                             VALUES (?, ?, ?, ?, ?, 1)"
                        );
                        mysqli_stmt_bind_param($stmtIns, "issis", $anio, $division, $especialidad, $ciclo_lectivo, $turno);
                        if (!mysqli_stmt_execute($stmtIns)) {
                            throw new Exception("No se pudo crear el curso.");
                        }
                        $nuevo_curso_id = mysqli_insert_id($conn);
                        mysqli_stmt_close($stmtIns);

                        $stmtInsP = mysqli_prepare(
                            $conn,
                            "INSERT INTO asignaciones_preceptores (curso_id, preceptor_id, tipo, fecha_inicio, activo, asignado_por_usuario_id)
                             VALUES (?, ?, 'Titular', CURDATE(), 1, ?)"
                        );
                        mysqli_stmt_bind_param($stmtInsP, "iii", $nuevo_curso_id, $preceptor_id, $usuario_id);
                        mysqli_stmt_execute($stmtInsP);
                        mysqli_stmt_close($stmtInsP);

                        registrarAuditoria(
                            $conn,
                            'CREAR_CURSO',
                            'cursos',
                            $nuevo_curso_id,
                            "Curso {$cursoEtiqueta} {$especialidad} ({$ciclo_lectivo}, {$turno}) asignado a preceptor #{$preceptor_id}"
                        );
                        mysqli_commit($conn);
                        header("Location: gestion_cursos.php?ok=creado");
                        exit;
                    }
                } catch (Throwable $e) {
                    mysqli_rollback($conn);
                    $mensaje = $e->getMessage();
                    $tipo_mensaje = "error";
                }
            }
            }
        }
    }
}

// 2. SUSPENDER / REACTIVAR CURSO (nunca se eliminan cursos para resguardar los datos e historial de los alumnos)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cambiar_estado_curso'])) {
    $cid = (int)($_POST['curso_id'] ?? 0);
    $nuevoEstado = (int)($_POST['nuevo_estado'] ?? -1);

    if ($cid > 0 && in_array($nuevoEstado, [0, 1], true)) {
        $stmtEx = mysqli_prepare($conn, "SELECT id, anio, division, especialidad FROM cursos WHERE id = ? LIMIT 1");
        mysqli_stmt_bind_param($stmtEx, "i", $cid);
        mysqli_stmt_execute($stmtEx);
        $rEx = mysqli_stmt_get_result($stmtEx);
        $cursoObj = $rEx ? mysqli_fetch_assoc($rEx) : null;
        mysqli_stmt_close($stmtEx);

        if (!$cursoObj) {
            $mensaje = "El curso seleccionado no existe.";
            $tipo_mensaje = "error";
        } elseif ($nuevoEstado === 0) {
            $stmtUp = mysqli_prepare($conn, "UPDATE cursos SET activo = 0 WHERE id = ?");
            mysqli_stmt_bind_param($stmtUp, "i", $cid);
            mysqli_stmt_execute($stmtUp);
            mysqli_stmt_close($stmtUp);
            $cursoObjEtiqueta = formatearCurso($cursoObj['anio'], $cursoObj['division']);
            registrarAuditoria(
                $conn,
                'SUSPENDER_CURSO',
                'cursos',
                $cid,
                "Curso #{$cid} ({$cursoObjEtiqueta} {$cursoObj['especialidad']}) suspendido sin eliminar datos de alumnos"
            );
            header("Location: gestion_cursos.php?ok=suspendido");
            exit;
        } else {
            $stmtUp = mysqli_prepare($conn, "UPDATE cursos SET activo = 1 WHERE id = ?");
            mysqli_stmt_bind_param($stmtUp, "i", $cid);
            mysqli_stmt_execute($stmtUp);
            mysqli_stmt_close($stmtUp);
            $cursoObjEtiqueta = formatearCurso($cursoObj['anio'], $cursoObj['division']);
            registrarAuditoria(
                $conn,
                'REACTIVAR_CURSO',
                'cursos',
                $cid,
                "Curso #{$cid} ({$cursoObjEtiqueta} {$cursoObj['especialidad']}) reactivado"
            );
            header("Location: gestion_cursos.php?ok=reactivado");
            exit;
        }
    }
}

// 3. PASE DE AÑO ALUMNO POR ALUMNO (Promover al año consecutivo siguiente / Egresado — sin repitencia por reglamento)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['aplicar_pase_anio'])) {
    $curso_origen = (int)($_POST['curso_origen_id'] ?? 0);
    $curso_destino = (int)($_POST['curso_destino_id'] ?? 0);
    $acciones_post = isset($_POST['accion_alumno']) && is_array($_POST['accion_alumno']) ? $_POST['accion_alumno'] : [];

    if ($curso_origen <= 0) {
        $mensaje = "Seleccioná un curso de origen válido para realizar el pase de año.";
        $tipo_mensaje = "error";
    } elseif (count($acciones_post) === 0) {
        $mensaje = "No se seleccionaron alumnos para procesar.";
        $tipo_mensaje = "error";
    } else {
        // Verificar curso de origen activo y su año
        $origObj = null;
        $stmtOrig = mysqli_prepare($conn, "SELECT id, anio, division, especialidad FROM cursos WHERE id = ? AND activo = 1 LIMIT 1");
        if ($stmtOrig) {
            mysqli_stmt_bind_param($stmtOrig, "i", $curso_origen);
            mysqli_stmt_execute($stmtOrig);
            $rOrig = mysqli_stmt_get_result($stmtOrig);
            $origObj = $rOrig ? mysqli_fetch_assoc($rOrig) : null;
            mysqli_stmt_close($stmtOrig);
        }

        if (!$origObj) {
            $mensaje = "El curso de origen seleccionado no existe o está suspendido.";
            $tipo_mensaje = "error";
        } else {
            // Cargar alumnos activos válidos del curso origen (anti-IDOR)
            $alumnosValidos = [];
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
            while ($rAl && ($row = mysqli_fetch_assoc($rAl))) {
                $alumnosValidos[(int)$row['alumno_id']] = true;
            }
            mysqli_stmt_close($stmtAl);

            $promoverIds = [];
            $egresarIds = [];

            foreach ($acciones_post as $aidRaw => $acc) {
                $aid = (int)$aidRaw;
                if (!isset($alumnosValidos[$aid])) {
                    continue;
                }
                if ($acc === 'promover') {
                    $promoverIds[] = $aid;
                } elseif ($acc === 'egresar') {
                    $egresarIds[] = $aid;
                }
            }

            $anioOrigen = (int)$origObj['anio'];
            if (count($promoverIds) === 0 && count($egresarIds) === 0) {
                $mensaje = "No hay alumnos válidos seleccionados para promover o egresar en este curso.";
                $tipo_mensaje = "error";
            } elseif (count($egresarIds) > 0 && $anioOrigen < 6) {
                $mensaje = "Solo los alumnos de 6° o 7° año pueden marcarse como Egresados (en {$anioOrigen}° año corresponde promover al año siguiente).";
                $tipo_mensaje = "error";
            } elseif (count($promoverIds) > 0 && $anioOrigen >= 7) {
                $mensaje = "Los alumnos de 7° año están en el último año y no pueden promoverse a otro curso; solo pueden marcarse como Egresados.";
                $tipo_mensaje = "error";
            } elseif (count($promoverIds) > 0 && ($curso_destino <= 0 || $curso_destino === $curso_origen)) {
                $mensaje = "Seleccioná un curso de destino de " . ($anioOrigen + 1) . "° año para los alumnos marcados como Promover.";
                $tipo_mensaje = "error";
            } else {
                // Si hay promociones, verificar que el curso destino exista, esté activo y sea del año consecutivo siguiente
                $destObj = null;
                if (count($promoverIds) > 0) {
                    $stmtDest = mysqli_prepare($conn, "SELECT id, anio, division, especialidad FROM cursos WHERE id = ? AND activo = 1 LIMIT 1");
                    if ($stmtDest) {
                        mysqli_stmt_bind_param($stmtDest, "i", $curso_destino);
                        mysqli_stmt_execute($stmtDest);
                        $rD = mysqli_stmt_get_result($stmtDest);
                        $destObj = $rD ? mysqli_fetch_assoc($rD) : null;
                        mysqli_stmt_close($stmtDest);
                    }
                }

                if (count($promoverIds) > 0 && !$destObj) {
                    $mensaje = "El curso de destino seleccionado no existe o está suspendido.";
                    $tipo_mensaje = "error";
                } elseif (count($promoverIds) > 0 && (int)$destObj['anio'] !== ($anioOrigen + 1)) {
                    $mensaje = "La promoción debe ser consecutiva: un curso de {$anioOrigen}° año solo puede promover a un curso de " . ($anioOrigen + 1) . "° año (no se permite saltar años ni retroceder).";
                    $tipo_mensaje = "error";
                } else {
                    mysqli_begin_transaction($conn);
                    try {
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
                        $stmtEgr = mysqli_prepare(
                            $conn,
                            "UPDATE alumnos SET estado = 'Egresado' WHERE id = ?"
                        );

                        foreach ($promoverIds as $aid) {
                            mysqli_stmt_bind_param($stmtCloseAc, "i", $aid);
                            mysqli_stmt_execute($stmtCloseAc);

                            mysqli_stmt_bind_param($stmtInsAc, "ii", $aid, $curso_destino);
                            mysqli_stmt_execute($stmtInsAc);
                        }

                        foreach ($egresarIds as $aid) {
                            mysqli_stmt_bind_param($stmtCloseAc, "i", $aid);
                            mysqli_stmt_execute($stmtCloseAc);

                            mysqli_stmt_bind_param($stmtEgr, "i", $aid);
                            mysqli_stmt_execute($stmtEgr);
                        }

                        mysqli_stmt_close($stmtCloseAc);
                        mysqli_stmt_close($stmtInsAc);
                        mysqli_stmt_close($stmtEgr);

                        $nProm = count($promoverIds);
                        $nEgr = count($egresarIds);

                        $origEtiqueta = formatearCurso($anioOrigen, $origObj['division']);
                        $destEtiqueta = $nProm > 0 ? formatearCurso($destObj['anio'], $destObj['division']) : '';
                        registrarAuditoria(
                            $conn,
                            'PASE_DE_ANIO',
                            'alumno_curso',
                            $nProm > 0 ? $curso_destino : $curso_origen,
                            "Pase de año desde curso #{$curso_origen} ({$origEtiqueta}): {$nProm} promovido(s)" . ($nProm > 0 ? " a curso #{$curso_destino} ({$destEtiqueta})" : "") . ", {$nEgr} egresado(s)"
                        );

                        mysqli_commit($conn);
                        header("Location: gestion_cursos.php?ok=pase&prom={$nProm}&egr={$nEgr}&curso_origen_id={$curso_origen}#pase-de-anio");
                        exit;
                    } catch (Throwable $e) {
                        mysqli_rollback($conn);
                        $mensaje = "Error al aplicar el pase de año: " . $e->getMessage();
                        $tipo_mensaje = "error";
                    }
                }
            }
        }
    }
}

// Mensajes tras redirección PRG (solo en GET y sin error previo de POST)
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $mensaje === '' && isset($_GET['ok'])) {
    switch ($_GET['ok']) {
        case 'creado':
            $mensaje = "Curso y división creados correctamente.";
            $tipo_mensaje = "success";
            break;
        case 'editado':
            $mensaje = "Curso y división actualizados correctamente.";
            $tipo_mensaje = "success";
            break;
        case 'suspendido':
            $mensaje = "Curso suspendido correctamente. Se conservan todos los datos e historial de los alumnos y podés reactivarlo cuando quieras.";
            $tipo_mensaje = "success";
            break;
        case 'reactivado':
            $mensaje = "Curso reactivado correctamente.";
            $tipo_mensaje = "success";
            break;
        case 'pase':
            $nProm = (int)($_GET['prom'] ?? 0);
            $nEgr = (int)($_GET['egr'] ?? 0);
            $mensaje = "Pase de año aplicado correctamente: {$nProm} promovido(s) y {$nEgr} egresado(s). El historial anterior se conservó intacto.";
            $tipo_mensaje = "success";
            break;
    }
}

// Consultas de apoyo
$todosLosCursos = [];
$cursosActivos = [];
$cursosPorId = [];
$rCur = mysqli_query(
    $conn,
    "SELECT c.id, c.anio, c.division, c.especialidad, c.ciclo_lectivo, c.turno, c.activo,
            ap.preceptor_id AS titular_id,
            u.nombre AS prec_nombre, u.apellido AS prec_apellido,
            (SELECT COUNT(*) FROM alumno_curso ac INNER JOIN alumnos a ON a.id = ac.alumno_id WHERE ac.curso_id = c.id AND ac.es_actual = 1 AND a.estado = 'Activo') AS cant_alumnos
     FROM cursos c
     LEFT JOIN asignaciones_preceptores ap ON ap.curso_id = c.id AND ap.activo = 1 AND ap.tipo = 'Titular'
     LEFT JOIN usuarios u ON u.id = ap.preceptor_id
     ORDER BY c.activo DESC, c.ciclo_lectivo DESC, c.anio ASC, c.division ASC"
);
while ($rCur && ($row = mysqli_fetch_assoc($rCur))) {
    $todosLosCursos[] = $row;
    $cursosPorId[(int)$row['id']] = $row;
    if ((int)$row['activo'] === 1) {
        $cursosActivos[] = $row;
    }
}

// Curso seleccionado para edición
$editarCursoId = (int)($_GET['editar_curso'] ?? 0);
$cursoEditando = ($editarCursoId > 0 && isset($cursosPorId[$editarCursoId])) ? $cursosPorId[$editarCursoId] : null;

// Especialidades sugeridas para Ciclo Superior (4° a 7°; 1° a 3° completa automáticamente "Ciclo Básico")
$especialidadesSugeridas = ['Programación', 'Electrónica', 'Electromecánica'];
foreach ($todosLosCursos as $c) {
    $espSug = trim((string)($c['especialidad'] ?? ''));
    if (
        $espSug !== '' &&
        normalizarClaveTexto($espSug) !== 'ciclo basico' &&
        !in_array($espSug, $especialidadesSugeridas, true)
    ) {
        $especialidadesSugeridas[] = $espSug;
    }
}

// Preceptores activos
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

// Filtros bajo demanda para el listado de cursos
$buscarCurso = trim($_GET['buscar_curso'] ?? '');
$filtroEstadoCurso = trim($_GET['estado_curso'] ?? '');
if (!in_array($filtroEstadoCurso, ['', 'activo', 'inactivo'], true)) {
    $filtroEstadoCurso = '';
}
$debeCargarListadoCursos = ($buscarCurso !== '' || $filtroEstadoCurso !== '');
$cursosFiltrados = [];
if ($debeCargarListadoCursos) {
    $qCur = mb_strtolower($buscarCurso, 'UTF-8');
    foreach ($todosLosCursos as $cItem) {
        if ($filtroEstadoCurso === 'activo' && (int)$cItem['activo'] !== 1) continue;
        if ($filtroEstadoCurso === 'inactivo' && (int)$cItem['activo'] !== 0) continue;
        if ($qCur !== '') {
            $haystack = mb_strtolower(
                formatearCurso($cItem['anio'], $cItem['division']) . ' ' .
                $cItem['anio'] . '° ' . $cItem['division'] . ' ' .
                ($cItem['especialidad'] ?? '') . ' ' .
                ($cItem['turno'] ?? '') . ' ' .
                ($cItem['ciclo_lectivo'] ?? '') . ' ' .
                ($cItem['prec_apellido'] ?? '') . ' ' .
                ($cItem['prec_nombre'] ?? ''),
                'UTF-8'
            );
            if (mb_strpos($haystack, $qCur, 0, 'UTF-8') === false) {
                continue;
            }
        }
        $cursosFiltrados[] = $cItem;
    }
}
$paginaCursos = max(1, (int)($_GET['cpage'] ?? 1));
$porPaginaCursos = 15;
$totalCursosFiltrados = count($cursosFiltrados);
$totalPagCursos = max(1, (int)ceil($totalCursosFiltrados / $porPaginaCursos));
if ($paginaCursos > $totalPagCursos) {
    $paginaCursos = $totalPagCursos;
}
$cursosFiltradosPag = array_slice($cursosFiltrados, ($paginaCursos - 1) * $porPaginaCursos, $porPaginaCursos);

// Datos para el pase de año alumno por alumno (solo bajo demanda al elegir un curso origen)
$cursoOrigenSel = (int)($_GET['curso_origen_id'] ?? $_POST['curso_origen_id'] ?? 0);
$cursoOrigenInfo = ($cursoOrigenSel > 0 && isset($cursosPorId[$cursoOrigenSel]) && (int)$cursosPorId[$cursoOrigenSel]['activo'] === 1)
    ? $cursosPorId[$cursoOrigenSel]
    : null;

$alumnosOrigen = [];
if ($cursoOrigenInfo) {
    $stmtAlOr = mysqli_prepare(
        $conn,
        "SELECT
            a.id AS alumno_id,
            a.legajo,
            u.apellido,
            u.nombre,
            COALESCE((
                SELECT SUM(asist.valor_falta)
                FROM asistencias asist
                WHERE asist.alumno_id = a.id
                  AND asist.justificada = 0
                  AND YEAR(asist.fecha) = ?
            ), 0.00) AS faltas_ciclo
         FROM alumno_curso ac
         INNER JOIN alumnos a ON a.id = ac.alumno_id
         INNER JOIN usuarios u ON u.id = a.usuario_id
         WHERE ac.curso_id = ?
           AND ac.es_actual = 1
           AND a.estado = 'Activo'
         ORDER BY u.apellido ASC, u.nombre ASC"
    );
    $cicloOrigen = (int)$cursoOrigenInfo['ciclo_lectivo'];
    mysqli_stmt_bind_param($stmtAlOr, "ii", $cicloOrigen, $cursoOrigenSel);
    mysqli_stmt_execute($stmtAlOr);
    $rAlOr = mysqli_stmt_get_result($stmtAlOr);
    while ($rAlOr && ($row = mysqli_fetch_assoc($rAlOr))) {
        $alumnosOrigen[] = $row;
    }
    mysqli_stmt_close($stmtAlOr);
}

$anioFormDef = $cursoEditando ? (int)$cursoEditando['anio'] : (int)($_POST['anio'] ?? 0);
$divFormDef = $cursoEditando ? (string)$cursoEditando['division'] : normalizarDivision($_POST['division'] ?? '');
$espFormDef = $cursoEditando ? (string)$cursoEditando['especialidad'] : trim($_POST['especialidad'] ?? '');
$turnoFormDef = $cursoEditando ? (string)$cursoEditando['turno'] : trim($_POST['turno'] ?? 'Mañana');
$cicloFormDef = $cursoEditando ? (int)$cursoEditando['ciclo_lectivo'] : (int)($_POST['ciclo_lectivo'] ?? (int)date('Y'));
$precFormDef = $cursoEditando ? (int)($cursoEditando['titular_id'] ?? 0) : (int)($_POST['preceptor_id'] ?? 0);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Gestión de Cursos y Pase de Año - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <style>
        .badge-curso-activo { display:inline-block; padding:3px 10px; border-radius:999px; font-size:12px; font-weight:600; background:var(--success-bg); color:var(--success-text); }
        .badge-curso-suspendido { display:inline-block; padding:3px 10px; border-radius:999px; font-size:12px; font-weight:600; background:var(--warning-bg); color:var(--warning-text); }
        .acciones-inline { display:flex; gap:6px; flex-wrap:wrap; align-items:center; }
        .pase-ayuda { background:var(--surface-alt, #f8fafc); border:1px solid var(--border, #e2e8f0); border-radius:10px; padding:12px 16px; margin-bottom:16px; font-size:13px; line-height:1.5; }
        .pase-quick-bar { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:14px; }
        .campo-ayuda { display:block; margin-top:4px; color:var(--muted, #64748b); font-size:0.8rem; line-height:1.35; }
        html body .form-group input.campo-bloqueado { background:var(--surface-alt, #f1f5f9); color:var(--muted, #475569); cursor:not-allowed; }
        html[data-theme="dark"] body .form-group input.campo-bloqueado { background:rgba(148, 163, 184, 0.14); color:var(--muted, #cbd5e1); }
    </style>
</head>
<body>
<div class="container">
    <?php include($rolActual === 'Administrador' ? "../includes/sidebar_admin.php" : "../includes/sidebar_directivo.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Gestión de Cursos, Divisiones y Pase de Año</h1>
            <p>Creá, editá o suspendé cursos y divisiones (ej. 5° A o 7° 2ª), asigná preceptores titulares y gestioná el pase de año alumno por alumno. Los cursos no se eliminan para resguardar los datos e historial de los alumnos.</p>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="<?php echo $tipo_mensaje === 'success' ? 'alert-success' : 'alert-error'; ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <!-- 1. CREAR O EDITAR CURSO Y DIVISIÓN -->
        <div class="card" id="editar-curso">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                <h2 style="margin:0;">
                    <?php if ($cursoEditando): ?>
                        Editar Curso: <?php echo formatearCursoHtml($cursoEditando['anio'], $cursoEditando['division']) . ' — ' . htmlspecialchars($cursoEditando['especialidad'], ENT_QUOTES, 'UTF-8'); ?>
                    <?php else: ?>
                        Crear Nuevo Curso y División
                    <?php endif; ?>
                </h2>
                <?php if ($cursoEditando): ?>
                    <a href="gestion_cursos.php" class="btn-secondary" style="padding:8px 14px; font-size:0.85rem;">Cancelar edición</a>
                <?php endif; ?>
            </div>

            <?php
            $esCicloBasicoForm = ($anioFormDef >= 1 && $anioFormDef <= 3);
            $turnosPermitidosForm = $anioFormDef > 0 ? turnosPermitidosPorAnio($anioFormDef) : $turnosValidos;
            $formCursoAction = 'gestion_cursos.php' . ($cursoEditando ? ('?editar_curso=' . (int)$cursoEditando['id']) : '');
            ?>
            <form method="POST" action="<?php echo htmlspecialchars($formCursoAction, ENT_QUOTES, 'UTF-8'); ?>" id="formGestionCurso">
                <?php echo csrfField(); ?>
                <input type="hidden" name="curso_id" value="<?php echo $cursoEditando ? (int)$cursoEditando['id'] : 0; ?>">

                <div class="form-grid">
                    <div class="form-group">
                        <label for="anio">Año *</label>
                        <select id="anio" name="anio" required>
                            <option value="">Seleccionar...</option>
                            <?php for ($i = 1; $i <= 7; $i++): ?>
                                <option value="<?php echo $i; ?>" <?php echo $anioFormDef === $i ? 'selected' : ''; ?>>
                                    <?php echo $i; ?>°
                                </option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="division">División *</label>
                        <input
                            type="text"
                            id="division"
                            name="division"
                            maxlength="20"
                            placeholder="Ej: 1, 2, A, B, C, Única..."
                            value="<?php echo htmlspecialchars($divFormDef, ENT_QUOTES, 'UTF-8'); ?>"
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label for="especialidad">Especialidad *</label>
                        <input
                            type="text"
                            id="especialidad"
                            name="especialidad"
                            list="lista_especialidades_gestion"
                            maxlength="100"
                            placeholder="Ej: Programación, Electrónica..."
                            value="<?php echo htmlspecialchars($espFormDef, ENT_QUOTES, 'UTF-8'); ?>"
                            <?php echo $esCicloBasicoForm ? 'readonly class="campo-bloqueado"' : ''; ?>
                            required
                        >
                        <datalist id="lista_especialidades_gestion">
                            <?php foreach ($especialidadesSugeridas as $esp): ?>
                                <option value="<?php echo htmlspecialchars($esp, ENT_QUOTES, 'UTF-8'); ?>">
                            <?php endforeach; ?>
                        </datalist>
                        <small id="especialidadHelp" class="campo-ayuda"></small>
                    </div>

                    <div class="form-group">
                        <label for="turno">Turno *</label>
                        <select id="turno" name="turno" required>
                            <?php foreach ($turnosValidos as $t): ?>
                                <?php $turnoDeshabilitado = !in_array($t, $turnosPermitidosForm, true); ?>
                                <option value="<?php echo htmlspecialchars($t, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $turnoFormDef === $t ? 'selected' : ''; ?> <?php echo $turnoDeshabilitado ? 'disabled' : ''; ?>>
                                    <?php echo htmlspecialchars($t, ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <small id="turnoHelp" class="campo-ayuda"></small>
                    </div>

                    <div class="form-group">
                        <label for="ciclo_lectivo">Ciclo Lectivo * (<?php echo cicloLectivoCreacionMin() . '–' . cicloLectivoCreacionMax(); ?>)</label>
                        <select id="ciclo_lectivo" name="ciclo_lectivo" required>
                            <?php
                            $aniosCicloOpciones = range(cicloLectivoCreacionMin(), cicloLectivoCreacionMax());
                            if ($cursoEditando && (int)$cursoEditando['ciclo_lectivo'] < cicloLectivoCreacionMin()) {
                                array_unshift($aniosCicloOpciones, (int)$cursoEditando['ciclo_lectivo']);
                            }
                            foreach ($aniosCicloOpciones as $y):
                                $esHistoricoActual = ($cursoEditando && $y < cicloLectivoCreacionMin());
                            ?>
                                <option value="<?php echo $y; ?>" <?php echo $cicloFormDef === $y ? 'selected' : ''; ?>>
                                    <?php echo $y . ($esHistoricoActual ? ' (ciclo actual del curso)' : ''); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="preceptor_id">Preceptor Titular <?php echo $cursoEditando ? '(opcional si mantiene el actual)' : '*'; ?></label>
                        <select id="preceptor_id" name="preceptor_id" <?php echo $cursoEditando ? '' : 'required'; ?>>
                            <option value="<?php echo $cursoEditando ? '0' : ''; ?>"><?php echo $cursoEditando ? 'Mantener actual / Sin cambios' : 'Seleccionar preceptor...'; ?></option>
                            <?php foreach ($preceptores as $p): ?>
                                <option value="<?php echo (int)$p['id']; ?>" <?php echo $precFormDef === (int)$p['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($p['apellido'] . ', ' . $p['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div style="display:flex; gap:10px; flex-wrap:wrap;">
                    <button type="submit" name="guardar_curso" class="btn">
                        <?php echo $cursoEditando ? 'Guardar cambios del curso' : 'Crear curso'; ?>
                    </button>
                    <?php if ($cursoEditando): ?>
                        <a href="gestion_cursos.php" class="btn-secondary">Cancelar</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- 2. LISTADO DE CURSOS Y DIVISIONES -->
        <div class="card" id="listado-cursos">
            <h2 style="margin-bottom:14px;">Cursos y Divisiones Registrados (<?php echo count($todosLosCursos); ?>)</h2>
            <form method="GET" action="gestion_cursos.php#listado-cursos" class="filter-grid" style="margin-bottom:14px;">
                <div>
                    <label for="buscarCurso">Buscar curso, especialidad o preceptor</label>
                    <input type="text" id="buscarCurso" name="buscar_curso" placeholder="Ej: 5°, Electrónica, Mañana..." value="<?php echo htmlspecialchars($buscarCurso, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                </div>
                <div>
                    <label for="estadoCurso">Estado</label>
                    <select id="estadoCurso" name="estado_curso" style="margin-bottom:0;">
                        <option value="">Seleccionar estado...</option>
                        <option value="activo" <?php echo $filtroEstadoCurso === 'activo' ? 'selected' : ''; ?>>Activos</option>
                        <option value="inactivo" <?php echo $filtroEstadoCurso === 'inactivo' ? 'selected' : ''; ?>>Suspendidos / Inactivos</option>
                    </select>
                </div>
                <div class="filter-buttons">
                    <button type="submit" class="btn">Buscar</button>
                    <a href="gestion_cursos.php?estado_curso=activo#listado-cursos" class="btn-secondary">Ver activos</a>
                    <?php if ($debeCargarListadoCursos): ?>
                        <a href="gestion_cursos.php" class="btn-secondary">Ocultar</a>
                    <?php endif; ?>
                </div>
            </form>
            <?php if (!$debeCargarListadoCursos): ?>
                <p style="margin:8px 0 0; color:var(--muted); text-align:center; font-size:0.92rem;">
                    Buscá un curso o tocá <strong>Ver activos</strong> para mostrar el listado.
                </p>
            <?php else: ?>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Curso / División</th>
                            <th>Especialidad</th>
                            <th>Ciclo</th>
                            <th>Turno</th>
                            <th>Preceptor Titular</th>
                            <th>Alumnos</th>
                            <th>Estado</th>
                            <th>Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($cursosFiltrados) === 0): ?>
                            <tr><td colspan="8" style="text-align:center; padding:20px;">No se encontraron cursos con esos filtros.</td></tr>
                        <?php else: ?>
                            <?php foreach ($cursosFiltradosPag as $c): ?>
                                <tr>
                                    <td><strong><?php echo formatearCursoHtml($c['anio'], $c['division']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo (int)$c['ciclo_lectivo']; ?></td>
                                    <td><?php echo htmlspecialchars($c['turno'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td>
                                        <?php echo $c['prec_apellido'] ? htmlspecialchars($c['prec_apellido'] . ', ' . $c['prec_nombre'], ENT_QUOTES, 'UTF-8') : 'Sin asignar'; ?>
                                    </td>
                                    <td><strong><?php echo (int)$c['cant_alumnos']; ?></strong></td>
                                    <td>
                                        <?php if ((int)$c['activo'] === 1): ?>
                                            <span class="badge-curso-activo">Activo</span>
                                        <?php else: ?>
                                            <span class="badge-curso-suspendido">Suspendido</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="acciones-inline">
                                            <a href="gestion_cursos.php?editar_curso=<?php echo (int)$c['id']; ?>#editar-curso" class="btn-small">Editar</a>
                                            <?php if ((int)$c['activo'] === 1): ?>
                                                <form method="POST" style="display:inline;" onsubmit="return confirm(<?php echo htmlspecialchars(json_encode('¿Suspender el curso ' . formatearCurso($c['anio'], $c['division']) . '? No se eliminará ningún dato ni historial de los alumnos y podrás reactivarlo cuando quieras.', JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>);">
                                                    <?php echo csrfField(); ?>
                                                    <input type="hidden" name="curso_id" value="<?php echo (int)$c['id']; ?>">
                                                    <input type="hidden" name="nuevo_estado" value="0">
                                                    <button type="submit" name="cambiar_estado_curso" class="btn-small btn-danger">Suspender</button>
                                                </form>
                                            <?php else: ?>
                                                <form method="POST" style="display:inline;">
                                                    <?php echo csrfField(); ?>
                                                    <input type="hidden" name="curso_id" value="<?php echo (int)$c['id']; ?>">
                                                    <input type="hidden" name="nuevo_estado" value="1">
                                                    <button type="submit" name="cambiar_estado_curso" class="btn-small">Reactivar</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($totalPagCursos > 1):
                $baseCurQs = array_filter([
                    'buscar_curso' => $buscarCurso !== '' ? $buscarCurso : null,
                    'estado_curso' => $filtroEstadoCurso !== '' ? $filtroEstadoCurso : null,
                ], static fn($v) => $v !== null);
            ?>
                <div class="ged-pagination">
                    <span>Página <?php echo $paginaCursos; ?> de <?php echo $totalPagCursos; ?> (<?php echo $totalCursosFiltrados; ?> cursos)</span>
                    <div class="ged-pagination-links">
                        <?php if ($paginaCursos > 1): ?>
                            <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseCurQs + ['cpage' => $paginaCursos - 1]), ENT_QUOTES, 'UTF-8'); ?>#listado-cursos">← Anterior</a>
                        <?php endif; ?>
                        <?php for ($p = max(1, $paginaCursos - 2); $p <= min($totalPagCursos, $paginaCursos + 2); $p++): ?>
                            <a class="ged-page-btn <?php echo $p === $paginaCursos ? 'active' : ''; ?>" href="?<?php echo htmlspecialchars(http_build_query($baseCurQs + ['cpage' => $p]), ENT_QUOTES, 'UTF-8'); ?>#listado-cursos"><?php echo $p; ?></a>
                        <?php endfor; ?>
                        <?php if ($paginaCursos < $totalPagCursos): ?>
                            <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseCurQs + ['cpage' => $paginaCursos + 1]), ENT_QUOTES, 'UTF-8'); ?>#listado-cursos">Siguiente →</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>

        <!-- 3. PASE DE AÑO ALUMNO POR ALUMNO -->
        <div class="card" id="pase-de-anio">
            <h2 style="margin-bottom:14px;">Pase de Año / Promoción Alumno por Alumno</h2>

            <form method="GET" action="gestion_cursos.php#pase-de-anio" class="filter-grid" style="margin-bottom:20px;">
                <div>
                    <label for="curso_origen_sel">1. Seleccionar curso origen</label>
                    <select id="curso_origen_sel" name="curso_origen_id" onchange="this.form.submit()">
                        <option value="">Seleccionar curso origen...</option>
                        <?php foreach ($cursosActivos as $c): ?>
                            <option value="<?php echo (int)$c['id']; ?>" <?php echo $cursoOrigenSel === (int)$c['id'] ? 'selected' : ''; ?>>
                                <?php echo formatearCursoHtml($c['anio'], $c['division']) . ' ' . htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8') . ' (' . (int)$c['ciclo_lectivo'] . ') — ' . (int)$c['cant_alumnos'] . ' alumno(s)'; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </form>

            <?php if ($cursoOrigenInfo): ?>
                <?php if (count($alumnosOrigen) === 0): ?>
                    <p style="margin-bottom:0; color:var(--muted);">
                        El curso <strong><?php echo formatearCursoHtml($cursoOrigenInfo['anio'], $cursoOrigenInfo['division']); ?></strong> no tiene alumnos activos actualmente para procesar.
                    </p>
                <?php else: ?>
                    <?php
                    $anioOrigenUI = (int)$cursoOrigenInfo['anio'];
                    $esSeptimo = ($anioOrigenUI >= 7);
                    $puedeEgresarUI = ($anioOrigenUI >= 6);
                    $anioSiguienteUI = $anioOrigenUI + 1;
                    $cursosDestinoConsecutivos = [];
                    if (!$esSeptimo) {
                        foreach ($cursosActivos as $c) {
                            if ((int)$c['id'] !== (int)$cursoOrigenInfo['id'] && (int)$c['anio'] === $anioSiguienteUI) {
                                $cursosDestinoConsecutivos[] = $c;
                            }
                        }
                    }
                    ?>
                    <form method="POST" action="gestion_cursos.php?curso_origen_id=<?php echo (int)$cursoOrigenInfo['id']; ?>#pase-de-anio" id="formPaseAnio" onsubmit="return confirmarPaseAnio();">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="curso_origen_id" value="<?php echo (int)$cursoOrigenInfo['id']; ?>">

                        <?php if ($esSeptimo): ?>
                            <input type="hidden" name="curso_destino_id" id="curso_destino_id" value="0">
                            <div class="alert-info" style="margin-bottom:16px;">
                                <strong>7° año (último año):</strong> los alumnos de este curso finalizan la escuela técnica y se registran como <strong>Egresados</strong>.
                            </div>
                        <?php else: ?>
                            <div class="form-group" style="max-width:540px; margin-bottom:16px;">
                                <label for="curso_destino_id">2. Curso destino de <?php echo $anioSiguienteUI; ?>° año (promoción consecutiva)</label>
                                <select id="curso_destino_id" name="curso_destino_id">
                                    <option value="0">Seleccionar curso de <?php echo $anioSiguienteUI; ?>° año...</option>
                                    <?php foreach ($cursosDestinoConsecutivos as $c): ?>
                                        <option value="<?php echo (int)$c['id']; ?>">
                                            <?php echo formatearCursoHtml($c['anio'], $c['division']) . ' ' . htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8') . ' (' . (int)$c['ciclo_lectivo'] . ' · ' . htmlspecialchars($c['turno'], ENT_QUOTES, 'UTF-8') . ')'; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <?php if (count($cursosDestinoConsecutivos) === 0): ?>
                                    <div class="alert-error" style="margin-top:10px; margin-bottom:0;">
                                        No hay cursos activos de <strong><?php echo $anioSiguienteUI; ?>° año</strong> creados todavía. Creá primero un curso de <?php echo $anioSiguienteUI; ?>° año arriba para poder promover desde <?php echo $anioOrigenUI; ?>°.
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <?php if (!$esSeptimo): ?>
                            <div class="pase-quick-bar">
                                <button type="button" class="btn-secondary" style="padding:7px 12px; font-size:0.84rem;" onclick="marcarTodosPase('promover')">Marcar todos: Promover</button>
                                <?php if ($puedeEgresarUI): ?>
                                    <button type="button" class="btn-secondary" style="padding:7px 12px; font-size:0.84rem;" onclick="marcarTodosPase('egresar')">Marcar todos: Egresado</button>
                                <?php endif; ?>
                                <button type="button" class="btn-secondary" style="padding:7px 12px; font-size:0.84rem;" onclick="marcarTodosPase('')">Sin cambios</button>
                            </div>
                        <?php endif; ?>

                        <div class="table-wrapper" style="margin-bottom:16px;">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Alumno</th>
                                        <th>Faltas ciclo <?php echo (int)$cursoOrigenInfo['ciclo_lectivo']; ?></th>
                                        <th>Decisión de pase de año</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($alumnosOrigen as $al):
                                        $aid = (int)$al['alumno_id'];
                                        $accionDef = $esSeptimo ? 'egresar' : 'promover';
                                    ?>
                                        <tr>
                                            <td><strong><?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                            <td><?php echo number_format((float)$al['faltas_ciclo'], 2); ?></td>
                                            <td>
                                                <select name="accion_alumno[<?php echo $aid; ?>]" class="select-pase-alumno" style="margin-bottom:0; max-width:260px;">
                                                    <?php if (!$esSeptimo): ?>
                                                        <option value="promover" <?php echo $accionDef === 'promover' ? 'selected' : ''; ?>>Promover a <?php echo $anioSiguienteUI; ?>° año</option>
                                                    <?php endif; ?>
                                                    <?php if ($puedeEgresarUI): ?>
                                                        <option value="egresar" <?php echo $accionDef === 'egresar' ? 'selected' : ''; ?>>Marcar como Egresado</option>
                                                    <?php endif; ?>
                                                    <option value="">Sin cambios por ahora</option>
                                                </select>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <button type="submit" name="aplicar_pase_anio" class="btn">Aplicar Pase de Año</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
(function () {
    const selAnio = document.getElementById('anio');
    const inpEsp = document.getElementById('especialidad');
    const selTurno = document.getElementById('turno');
    const espHelp = document.getElementById('especialidadHelp');
    const turnoHelp = document.getElementById('turnoHelp');
    const turnosNocturnos = ['Vespertino', 'Tarde y Noche'];

    function normalizarTexto(txt) {
        return (txt || '')
            .trim()
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '')
            .replace(/\s+/g, ' ');
    }

    function validarEspecialidadSuperior() {
        if (!selAnio || !inpEsp) return;
        const anio = parseInt(selAnio.value, 10) || 0;
        if (anio >= 4 && anio <= 7 && normalizarTexto(inpEsp.value) === 'ciclo basico') {
            inpEsp.setCustomValidity('A partir de 4° año (Ciclo Superior) debés indicar una especialidad (no Ciclo Básico).');
        } else {
            inpEsp.setCustomValidity('');
        }
    }

    function sincronizarReglasCicloCurso() {
        if (!selAnio || !inpEsp || !selTurno) return;
        const anio = parseInt(selAnio.value, 10) || 0;
        const esBasico = anio >= 1 && anio <= 3;
        const esSuperior = anio >= 4 && anio <= 7;

        Array.from(selTurno.options).forEach(function (opt) {
            const bloquear = esBasico && turnosNocturnos.includes(opt.value);
            opt.disabled = bloquear;
        });

        if (esBasico) {
            const valActual = inpEsp.value.trim();
            if (valActual !== '' && normalizarTexto(valActual) !== 'ciclo basico') {
                inpEsp.dataset.prevSupEsp = valActual;
            }
            inpEsp.value = 'Ciclo Básico';
            inpEsp.readOnly = true;
            inpEsp.classList.add('campo-bloqueado');
            inpEsp.setCustomValidity('');

            let notaTurno = 'En 1° a 3° solo están habilitados Mañana, Tarde y Mañana y Tarde.';
            if (turnosNocturnos.includes(selTurno.value)) {
                selTurno.value = 'Mañana';
                notaTurno = 'Turno ajustado a Mañana: 1° a 3° no cursa en Vespertino ni Tarde y Noche.';
            }
            if (espHelp) espHelp.textContent = '1° a 3° corresponde a Ciclo Básico (sin especialidad técnica).';
            if (turnoHelp) turnoHelp.textContent = notaTurno;
        } else if (esSuperior) {
            inpEsp.readOnly = false;
            inpEsp.classList.remove('campo-bloqueado');
            if (normalizarTexto(inpEsp.value) === 'ciclo basico') {
                inpEsp.value = inpEsp.dataset.prevSupEsp || '';
            }
            if (espHelp) espHelp.textContent = '';
            if (turnoHelp) turnoHelp.textContent = '';
            validarEspecialidadSuperior();
        } else {
            inpEsp.readOnly = false;
            inpEsp.classList.remove('campo-bloqueado');
            inpEsp.setCustomValidity('');
            if (espHelp) espHelp.textContent = '';
            if (turnoHelp) turnoHelp.textContent = '';
        }
    }

    if (selAnio && inpEsp && selTurno) {
        selAnio.addEventListener('change', sincronizarReglasCicloCurso);
        inpEsp.addEventListener('input', validarEspecialidadSuperior);
        sincronizarReglasCicloCurso();
    }
})();

function marcarTodosPase(accion) {
    document.querySelectorAll('.select-pase-alumno').forEach(function (sel) {
        if ([...sel.options].some(o => o.value === accion)) {
            sel.value = accion;
        }
    });
}

function confirmarPaseAnio() {
    let prom = 0, egr = 0;
    document.querySelectorAll('.select-pase-alumno').forEach(function (sel) {
        if (sel.value === 'promover') prom++;
        else if (sel.value === 'egresar') egr++;
    });

    if (prom === 0 && egr === 0) {
        alert('Seleccioná al menos un alumno para promover o marcar como egresado.');
        return false;
    }

    const destSel = document.getElementById('curso_destino_id');
    if (prom > 0 && (!destSel || !destSel.value || destSel.value === '0')) {
        alert('Seleccioná un curso de destino del año siguiente para los alumnos marcados en "Promover".');
        if (destSel && destSel.focus) destSel.focus();
        return false;
    }

    return confirm(
        '¿Confirmás aplicar el pase de año?\n' +
        '• Promueven: ' + prom + '\n' +
        '• Egresan: ' + egr
    );
}
</script>
</body>
</html>
