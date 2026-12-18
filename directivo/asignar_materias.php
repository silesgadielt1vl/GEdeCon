<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/validacion_helper.php");
require_once("../preceptor/horarios_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'materias_horarios');
asegurarEsquemaMaterias($conn);

$rolActual = $_SESSION["rol"];
$mensaje = "";
$tipo_mensaje = "";
$turnosBloque = ['Mañana', 'Tarde', 'Vespertino'];
$ciclosMateriaValidos = ['Todos', 'Ciclo Básico', 'Ciclo Superior'];
$mapaHoras = obtenerHorasCatedraMapa();

// 1. Crear nueva materia en catálogo
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["crear_materia"])) {
    $nombre_mat = preg_replace('/\s+/u', ' ', trim($_POST["nombre_materia"] ?? "")) ?? trim($_POST["nombre_materia"] ?? "");
    $codigo_mat = trim($_POST["codigo_materia"] ?? "");
    $ciclo_mat = trim($_POST["ciclo_materia"] ?? "Todos");
    $esp_mat = preg_replace('/\s+/u', ' ', trim($_POST["especialidad_materia"] ?? "")) ?? trim($_POST["especialidad_materia"] ?? "");

    if (!in_array($ciclo_mat, $ciclosMateriaValidos, true)) {
        $ciclo_mat = 'Todos';
    }

    $espMatNorm = normalizarClaveTexto($esp_mat);
    if (!esTextoConLetrasValido($nombre_mat, 100)) {
        $mensaje = "Ingrese un nombre de materia válido (debe contener letras y hasta 100 caracteres).";
        $tipo_mensaje = "error";
    } elseif (mb_strlen($codigo_mat, 'UTF-8') > 20) {
        $mensaje = "La abreviatura de la materia no puede superar los 20 caracteres.";
        $tipo_mensaje = "error";
    } elseif ($esp_mat !== "" && !esTextoConLetrasValido($esp_mat, 120)) {
        $mensaje = "La especialidad opcional debe contener texto válido (hasta 120 caracteres).";
        $tipo_mensaje = "error";
    } elseif ($ciclo_mat === 'Ciclo Básico' && $esp_mat !== "") {
        $mensaje = "Las materias de Ciclo Básico (1° a 3°) no llevan especialidad técnica. Dejá el campo Especialidad vacío.";
        $tipo_mensaje = "error";
    } elseif ($esp_mat !== "" && $espMatNorm === 'ciclo basico') {
        $mensaje = "Para materias de Ciclo Básico elegí Ciclo aplicable = Ciclo Básico y dejá el campo Especialidad vacío.";
        $tipo_mensaje = "error";
    } elseif ($esp_mat !== "" && $ciclo_mat === 'Todos') {
        $mensaje = "Si la materia corresponde a una especialidad específica ({$esp_mat}), seleccioná Ciclo aplicable = Ciclo Superior (4° a 7°).";
        $tipo_mensaje = "error";
    } else {
        $codigoDb = $codigo_mat !== "" ? $codigo_mat : null;
        $espDb = $esp_mat !== "" ? $esp_mat : null;
        $stmt = mysqli_prepare($conn, "INSERT INTO materias (nombre, codigo, ciclo, especialidad_objetivo, activo) VALUES (?, ?, ?, ?, 1)");
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, "ssss", $nombre_mat, $codigoDb, $ciclo_mat, $espDb);
            if (mysqli_stmt_execute($stmt)) {
                $mid = mysqli_insert_id($conn);
                registrarAuditoria($conn, 'CREAR_MATERIA', 'materias', $mid, "Nueva materia: $nombre_mat ($ciclo_mat" . ($espDb ? " - $espDb" : "") . ")");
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

// 2. Guardar horarios de una materia en un curso (crear nuevos o editar todos los horarios de una materia)
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["guardar_horarios_materia"])) {
    $editar_cm_id = (int)($_POST["editar_cm_id"] ?? 0);
    $curso_id = (int)($_POST["curso_id"] ?? 0);
    $materia_id = (int)($_POST["materia_id"] ?? 0);
    $profesor_id = (int)($_POST["profesor_id"] ?? 0);
    $aula_defecto = trim($_POST["aula_defecto"] ?? "Aula 101");

    $diasPost = $_POST["bloque_dia"] ?? [];
    $iniPost = $_POST["bloque_inicio"] ?? [];
    $finPost = $_POST["bloque_fin"] ?? [];

    $bloques = [];
    $errorBloques = "";

    if ($aula_defecto === "" || mb_strlen($aula_defecto, 'UTF-8') > 50) {
        $errorBloques = "Indicá un aula válida (hasta 50 caracteres).";
    } elseif (!is_array($diasPost) || !is_array($iniPost) || !is_array($finPost) || count($diasPost) === 0) {
        $errorBloques = "Agregá al menos un día y bloque horario para la materia.";
    } else {
        $totalFilas = count($diasPost);
        for ($i = 0; $i < $totalFilas; $i++) {
            $d = (int)($diasPost[$i] ?? 0);
            $hi = (int)($iniPost[$i] ?? 0);
            $hf = (int)($finPost[$i] ?? 0);

            if ($d < 1 || $d > 6) {
                $errorBloques = "Fila #" . ($i + 1) . ": seleccioná un día válido (Lunes a Sábado).";
                break;
            }
            if ($hi <= 0 || $hf <= 0 || $hf < $hi) {
                $errorBloques = "Fila #" . ($i + 1) . " (" . obtenerNombreDia($d) . "): la hora de fin no puede ser anterior a la hora de inicio.";
                break;
            }
            if (!esBloqueHorarioValido($hi, $hf)) {
                $errorBloques = "Fila #" . ($i + 1) . " (" . obtenerNombreDia($d) . "): el bloque debe pertenecer a un mismo turno válido (Mañana, Tarde o Vespertino).";
                break;
            }

            $bloques[] = [
                'dia' => $d,
                'hora_inicio' => $hi,
                'hora_fin' => $hf,
                'aula' => $aula_defecto,
            ];
        }
    }

    // Validar que los bloques cargados en el mismo formulario no se superpongan entre sí
    if ($errorBloques === "" && count($bloques) > 1) {
        for ($a = 0; $a < count($bloques); $a++) {
            for ($b = $a + 1; $b < count($bloques); $b++) {
                if (
                    $bloques[$a]['dia'] === $bloques[$b]['dia'] &&
                    $bloques[$a]['hora_inicio'] <= $bloques[$b]['hora_fin'] &&
                    $bloques[$b]['hora_inicio'] <= $bloques[$a]['hora_fin']
                ) {
                    $diaNom = obtenerNombreDia($bloques[$a]['dia']);
                    $rA = obtenerRangoBloque($bloques[$a]['hora_inicio'], $bloques[$a]['hora_fin']);
                    $rB = obtenerRangoBloque($bloques[$b]['hora_inicio'], $bloques[$b]['hora_fin']);
                    $errorBloques = "Superposición dentro del formulario el día {$diaNom}: {$rA} se cruza con {$rB}.";
                    break 2;
                }
            }
        }
    }

    if ($errorBloques !== "") {
        $mensaje = $errorBloques;
        $tipo_mensaje = "error";
    } elseif ($editar_cm_id <= 0 && ($curso_id <= 0 || $materia_id <= 0)) {
        $mensaje = "Seleccioná un curso y una materia válidos.";
        $tipo_mensaje = "error";
    } elseif ($aula_defecto === "" || mb_strlen($aula_defecto, 'UTF-8') > 50) {
        $mensaje = "Indicá un aula válida (hasta 50 caracteres).";
        $tipo_mensaje = "error";
    } else {
        mysqli_begin_transaction($conn);
        try {
            $curso_materia_id = 0;
            $profesorExistente = 0;
            $turnoCursoActual = '';

            if ($editar_cm_id > 0) {
                $stmtEd = mysqli_prepare(
                    $conn,
                    "SELECT cm.id, cm.curso_id, cm.materia_id, cm.profesor_id, c.turno
                     FROM curso_materia cm
                     INNER JOIN cursos c ON c.id = cm.curso_id
                     WHERE cm.id = ? AND cm.activo = 1 AND c.activo = 1
                     LIMIT 1"
                );
                mysqli_stmt_bind_param($stmtEd, "i", $editar_cm_id);
                mysqli_stmt_execute($stmtEd);
                $rEd = mysqli_stmt_get_result($stmtEd);
                $rowEd = $rEd ? mysqli_fetch_assoc($rEd) : null;
                mysqli_stmt_close($stmtEd);

                if (!$rowEd) {
                    throw new Exception("La asignación de materia que intentás editar no existe o pertenece a un curso suspendido.");
                }
                $curso_materia_id = (int)$rowEd["id"];
                $curso_id = (int)$rowEd["curso_id"];
                $materia_id = (int)$rowEd["materia_id"];
                $profesorExistente = (int)($rowEd["profesor_id"] ?? 0);
                $turnoCursoActual = trim((string)($rowEd["turno"] ?? ''));
            } else {
                // Validar curso activo
                $stmtValC = mysqli_prepare($conn, "SELECT id, anio, division, especialidad, turno FROM cursos WHERE id = ? AND activo = 1 LIMIT 1");
                mysqli_stmt_bind_param($stmtValC, "i", $curso_id);
                mysqli_stmt_execute($stmtValC);
                $rVC = mysqli_stmt_get_result($stmtValC);
                $cursoRowVal = $rVC ? mysqli_fetch_assoc($rVC) : null;
                mysqli_stmt_close($stmtValC);
                if (!$cursoRowVal) {
                    throw new Exception("El curso seleccionado no existe o está suspendido.");
                }
                $turnoCursoActual = trim((string)($cursoRowVal["turno"] ?? ''));

                // Validar materia activa y compatibilidad con el ciclo / especialidad del curso
                $stmtValM = mysqli_prepare($conn, "SELECT id, nombre, ciclo, especialidad_objetivo FROM materias WHERE id = ? AND activo = 1 LIMIT 1");
                mysqli_stmt_bind_param($stmtValM, "i", $materia_id);
                mysqli_stmt_execute($stmtValM);
                $rVM = mysqli_stmt_get_result($stmtValM);
                $matRowVal = $rVM ? mysqli_fetch_assoc($rVM) : null;
                mysqli_stmt_close($stmtValM);
                if (!$matRowVal) {
                    throw new Exception("La materia seleccionada no existe o está inactiva.");
                }
                $motivoIncomp = null;
                if (!esMateriaCompatibleConCurso($matRowVal, $cursoRowVal, $motivoIncomp)) {
                    throw new Exception($motivoIncomp ?: "La materia seleccionada no corresponde al ciclo o especialidad de este curso.");
                }

                // Buscar si la materia ya estaba vinculada al curso
                $stmtFind = mysqli_prepare($conn, "SELECT id, profesor_id FROM curso_materia WHERE curso_id = ? AND materia_id = ? LIMIT 1");
                mysqli_stmt_bind_param($stmtFind, "ii", $curso_id, $materia_id);
                mysqli_stmt_execute($stmtFind);
                $rFind = mysqli_stmt_get_result($stmtFind);
                if ($rowF = mysqli_fetch_assoc($rFind)) {
                    $curso_materia_id = (int)$rowF["id"];
                    $profesorExistente = (int)($rowF["profesor_id"] ?? 0);
                }
                mysqli_stmt_close($stmtFind);
            }

            // Validar que cada bloque horario corresponda al turno del curso
            if ($turnoCursoActual !== '') {
                $horasPermitidasCurso = obtenerHorasPorTurno($turnoCursoActual);
                foreach ($bloques as $idxBl => $bl) {
                    if (!isset($horasPermitidasCurso[$bl['hora_inicio']]) || !isset($horasPermitidasCurso[$bl['hora_fin']])) {
                        $turnoBlTxt = obtenerTurnoPorHora($bl['hora_inicio']) ?: 'otro turno';
                        throw new Exception(
                            "Fila #" . ($idxBl + 1) . " (" . obtenerNombreDia($bl['dia']) . "): el horario elegido ({$turnoBlTxt}) no corresponde al turno del curso ({$turnoCursoActual})."
                        );
                    }
                }
            }

            // Validar profesor activo si se seleccionó uno
            if ($profesor_id > 0) {
                $stmtValP = mysqli_prepare(
                    $conn,
                    "SELECT u.id FROM usuarios u INNER JOIN roles r ON r.id = u.rol_id
                     WHERE u.id = ? AND r.nombre = 'Profesor' AND u.activo = 1 LIMIT 1"
                );
                mysqli_stmt_bind_param($stmtValP, "i", $profesor_id);
                mysqli_stmt_execute($stmtValP);
                $rVP = mysqli_stmt_get_result($stmtValP);
                $profOk = ($rVP && mysqli_num_rows($rVP) > 0);
                mysqli_stmt_close($stmtValP);
                if (!$profOk) {
                    throw new Exception("El profesor seleccionado no es válido o está inactivo.");
                }
            }

            $profesorEfectivo = ($editar_cm_id > 0)
                ? $profesor_id
                : ($profesor_id > 0 ? $profesor_id : $profesorExistente);

            // Verificar superposiciones contra BD (curso y profesor) para cada bloque
            $excluirCmId = $editar_cm_id > 0 ? $editar_cm_id : 0;
            foreach ($bloques as $bl) {
                $d = $bl['dia'];
                $hi = $bl['hora_inicio'];
                $hf = $bl['hora_fin'];

                $stmtSol = mysqli_prepare(
                    $conn,
                    "SELECT m.nombre AS materia_conflicto, hm.hora_inicio, hm.hora_fin
                     FROM horarios_materia hm
                     INNER JOIN curso_materia cm ON cm.id = hm.curso_materia_id
                     INNER JOIN materias m ON m.id = cm.materia_id
                     WHERE cm.curso_id = ?
                       AND cm.activo = 1
                       AND hm.dia_semana = ?
                       AND hm.hora_inicio <= ?
                       AND hm.hora_fin >= ?
                       AND hm.curso_materia_id <> ?
                     LIMIT 1"
                );
                mysqli_stmt_bind_param($stmtSol, "iiiii", $curso_id, $d, $hf, $hi, $excluirCmId);
                mysqli_stmt_execute($stmtSol);
                $rSol = mysqli_stmt_get_result($stmtSol);
                $conflicto = $rSol ? mysqli_fetch_assoc($rSol) : null;
                mysqli_stmt_close($stmtSol);

                if ($conflicto) {
                    $rangoConf = obtenerRangoBloque((int)$conflicto['hora_inicio'], (int)$conflicto['hora_fin']);
                    throw new Exception(
                        "Superposición horaria el " . obtenerNombreDia($d) . ": este curso ya tiene \"" . $conflicto['materia_conflicto'] . "\" en el horario {$rangoConf}."
                    );
                }

                if ($profesorEfectivo > 0) {
                    $stmtSolP = mysqli_prepare(
                        $conn,
                        "SELECT c.anio, c.division, m.nombre AS materia_conflicto, hm.hora_inicio, hm.hora_fin
                         FROM horarios_materia hm
                         INNER JOIN curso_materia cm ON cm.id = hm.curso_materia_id
                         INNER JOIN cursos c ON c.id = cm.curso_id
                         INNER JOIN materias m ON m.id = cm.materia_id
                         WHERE cm.profesor_id = ?
                           AND cm.activo = 1
                           AND c.activo = 1
                           AND hm.dia_semana = ?
                           AND hm.hora_inicio <= ?
                           AND hm.hora_fin >= ?
                           AND hm.curso_materia_id <> ?
                         LIMIT 1"
                    );
                    mysqli_stmt_bind_param($stmtSolP, "iiiii", $profesorEfectivo, $d, $hf, $hi, $excluirCmId);
                    mysqli_stmt_execute($stmtSolP);
                    $rSolP = mysqli_stmt_get_result($stmtSolP);
                    $confProf = $rSolP ? mysqli_fetch_assoc($rSolP) : null;
                    mysqli_stmt_close($stmtSolP);

                    if ($confProf) {
                        $rangoConfP = obtenerRangoBloque((int)$confProf['hora_inicio'], (int)$confProf['hora_fin']);
                        throw new Exception(
                            "Superposición docente el " . obtenerNombreDia($d) . ": el profesor ya dicta \"" . $confProf['materia_conflicto'] . "\" en " . formatearCurso($confProf['anio'], $confProf['division']) . " ({$rangoConfP})."
                        );
                    }
                }

                // Verificar que el aula no esté ocupada por otro curso/materia en el mismo día y horario
                $aulaNorm = mb_strtolower($aula_defecto, 'UTF-8');
                $stmtSolA = mysqli_prepare(
                    $conn,
                    "SELECT c.anio, c.division, m.nombre AS materia_conflicto, hm.hora_inicio, hm.hora_fin
                     FROM horarios_materia hm
                     INNER JOIN curso_materia cm ON cm.id = hm.curso_materia_id
                     INNER JOIN cursos c ON c.id = cm.curso_id
                     INNER JOIN materias m ON m.id = cm.materia_id
                     WHERE LOWER(TRIM(COALESCE(NULLIF(hm.aula, ''), cm.aula))) = ?
                       AND cm.activo = 1
                       AND c.activo = 1
                       AND hm.dia_semana = ?
                       AND hm.hora_inicio <= ?
                       AND hm.hora_fin >= ?
                       AND hm.curso_materia_id <> ?
                     LIMIT 1"
                );
                mysqli_stmt_bind_param($stmtSolA, "siiii", $aulaNorm, $d, $hf, $hi, $excluirCmId);
                mysqli_stmt_execute($stmtSolA);
                $rSolA = mysqli_stmt_get_result($stmtSolA);
                $confAula = $rSolA ? mysqli_fetch_assoc($rSolA) : null;
                mysqli_stmt_close($stmtSolA);

                if ($confAula) {
                    $rangoConfA = obtenerRangoBloque((int)$confAula['hora_inicio'], (int)$confAula['hora_fin']);
                    throw new Exception(
                        "Superposición de aula el " . obtenerNombreDia($d) . ": \"{$aula_defecto}\" ya está ocupada por \"" . $confAula['materia_conflicto'] . "\" de " . formatearCurso($confAula['anio'], $confAula['division']) . " ({$rangoConfA})."
                    );
                }
            }

            // Crear o actualizar el registro `curso_materia` (nunca se elimina para conservar asistencias)
            if ($curso_materia_id === 0) {
                $profVal = $profesor_id > 0 ? $profesor_id : null;
                $stmtCM = mysqli_prepare($conn, "INSERT INTO curso_materia (curso_id, materia_id, profesor_id, aula, activo) VALUES (?, ?, ?, ?, 1)");
                mysqli_stmt_bind_param($stmtCM, "iiis", $curso_id, $materia_id, $profVal, $aula_defecto);
                if (!mysqli_stmt_execute($stmtCM)) {
                    throw new Exception("No se pudo asignar la materia al curso.");
                }
                $curso_materia_id = mysqli_insert_id($conn);
                mysqli_stmt_close($stmtCM);
            } else {
                $profVal = ($editar_cm_id > 0)
                    ? ($profesor_id > 0 ? $profesor_id : null)
                    : ($profesor_id > 0 ? $profesor_id : ($profesorExistente > 0 ? $profesorExistente : null));
                $stmtUpCM = mysqli_prepare($conn, "UPDATE curso_materia SET profesor_id = ?, aula = ?, activo = 1 WHERE id = ?");
                mysqli_stmt_bind_param($stmtUpCM, "isi", $profVal, $aula_defecto, $curso_materia_id);
                mysqli_stmt_execute($stmtUpCM);
                mysqli_stmt_close($stmtUpCM);
            }

            // En modo edición, sincronizamos los bloques de la materia (no toca curso_materia ni asistencias)
            if ($editar_cm_id > 0) {
                $stmtClear = mysqli_prepare($conn, "DELETE FROM horarios_materia WHERE curso_materia_id = ?");
                mysqli_stmt_bind_param($stmtClear, "i", $curso_materia_id);
                mysqli_stmt_execute($stmtClear);
                mysqli_stmt_close($stmtClear);
            }

            $stmtHM = mysqli_prepare(
                $conn,
                "INSERT INTO horarios_materia (curso_materia_id, dia_semana, hora_inicio, hora_fin, aula)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE hora_fin = VALUES(hora_fin), aula = VALUES(aula)"
            );
            $resumenDias = [];
            foreach ($bloques as $bl) {
                mysqli_stmt_bind_param($stmtHM, "iiiis", $curso_materia_id, $bl['dia'], $bl['hora_inicio'], $bl['hora_fin'], $bl['aula']);
                if (!mysqli_stmt_execute($stmtHM)) {
                    throw new Exception("No se pudo guardar el horario del día " . obtenerNombreDia($bl['dia']) . ".");
                }
                $resumenDias[] = obtenerNombreDia($bl['dia']) . " " . obtenerRangoBloque($bl['hora_inicio'], $bl['hora_fin']);
            }
            mysqli_stmt_close($stmtHM);

            $accionAud = $editar_cm_id > 0 ? 'EDITAR_HORARIOS_MATERIA' : 'ASIGNAR_MATERIA_HORARIO';
            registrarAuditoria(
                $conn,
                $accionAud,
                'horarios_materia',
                $curso_materia_id,
                "Curso #$curso_id - Materia #$materia_id: " . implode(' | ', $resumenDias)
            );
            mysqli_commit($conn);
            $nGuard = count($bloques);
            $okCode = $editar_cm_id > 0 ? '4' : '2';
            header("Location: asignar_materias.php?ok={$okCode}&n={$nGuard}");
            exit;
        } catch (Exception $e) {
            mysqli_rollback($conn);
            $mensaje = $e->getMessage();
            $tipo_mensaje = "error";
        }
    }
}

if ($_SERVER["REQUEST_METHOD"] !== "POST" && $mensaje === "" && isset($_GET["ok"])) {
    $nBloques = max(1, (int)($_GET["n"] ?? 1));
    if ($_GET["ok"] === "1") {
        $mensaje = "Materia creada correctamente en el catálogo.";
        $tipo_mensaje = "success";
    } elseif ($_GET["ok"] === "2") {
        $mensaje = $nBloques > 1
            ? "Materia asignada con {$nBloques} bloques horarios correctamente."
            : "Materia y horario asignados al curso correctamente.";
        $tipo_mensaje = "success";
    } elseif ($_GET["ok"] === "4") {
        $mensaje = "Horarios de la materia actualizados correctamente ({$nBloques} " . ($nBloques === 1 ? 'día' : 'días') . "). Los datos y asistencias de los alumnos se conservaron intactos.";
        $tipo_mensaje = "success";
    }
}

// Datos para selects
$cursosArr = [];
$especialidadesCat = [];
$rCur = mysqli_query($conn, "SELECT id, anio, division, especialidad, ciclo_lectivo, turno FROM cursos WHERE activo = 1 ORDER BY anio, division");
while ($rCur && ($c = mysqli_fetch_assoc($rCur))) {
    $cursosArr[] = $c;
    $espC = trim((string)($c['especialidad'] ?? ''));
    if ($espC !== '' && !in_array($espC, $especialidadesCat, true) && normalizarClaveTexto($espC) !== 'ciclo basico') {
        $especialidadesCat[] = $espC;
    }
}

$materiasArr = [];
$rMat = mysqli_query($conn, "SELECT id, nombre, codigo, ciclo, especialidad_objetivo FROM materias WHERE activo = 1 ORDER BY nombre");
while ($rMat && ($m = mysqli_fetch_assoc($rMat))) {
    $materiasArr[] = $m;
}

$profesoresArr = [];
$rProf = mysqli_query(
    $conn,
    "SELECT u.id, u.nombre, u.apellido
     FROM usuarios u INNER JOIN roles r ON r.id = u.rol_id
     WHERE r.nombre = 'Profesor' AND u.activo = 1 ORDER BY u.apellido, u.nombre"
);
while ($rProf && ($p = mysqli_fetch_assoc($rProf))) {
    $profesoresArr[] = $p;
}

// Mapa liviano curso:materia -> id para detectar duplicados en el formulario sin cargar todo el cronograma
$cmPorClaveCursoMateria = [];
$rCmMap = mysqli_query($conn, "SELECT id, curso_id, materia_id FROM curso_materia WHERE activo = 1");
while ($rCmMap && ($rm = mysqli_fetch_assoc($rCmMap))) {
    $cmPorClaveCursoMateria[$rm['curso_id'] . ':' . $rm['materia_id']] = (int)$rm['id'];
}

$totalAsignacionesActivas = count($cmPorClaveCursoMateria);

// Modo edición de una materia asignada (`?editar_cm=ID`)
$editarCmId = (int)($_GET["editar_cm"] ?? $_POST["editar_cm_id"] ?? 0);
$cmEditando = null;
if ($editarCmId > 0) {
    $stmtEd = mysqli_prepare(
        $conn,
        "SELECT cm.id AS curso_materia_id, cm.curso_id, cm.materia_id, cm.profesor_id, cm.aula AS cm_aula,
                c.anio, c.division, c.especialidad, c.ciclo_lectivo, c.turno AS curso_turno,
                m.nombre AS materia, m.codigo AS materia_abrev,
                u.apellido AS prof_apellido, u.nombre AS prof_nombre,
                hm.id AS horario_id, hm.dia_semana, hm.hora_inicio, hm.hora_fin, hm.aula AS hm_aula
         FROM curso_materia cm
         INNER JOIN cursos c ON c.id = cm.curso_id
         INNER JOIN materias m ON m.id = cm.materia_id
         LEFT JOIN usuarios u ON u.id = cm.profesor_id
         LEFT JOIN horarios_materia hm ON hm.curso_materia_id = cm.id
         WHERE cm.id = ? AND cm.activo = 1
         ORDER BY hm.dia_semana, hm.hora_inicio"
    );
    if ($stmtEd) {
        mysqli_stmt_bind_param($stmtEd, "i", $editarCmId);
        mysqli_stmt_execute($stmtEd);
        $rEd = mysqli_stmt_get_result($stmtEd);
        while ($rEd && ($row = mysqli_fetch_assoc($rEd))) {
            if ($cmEditando === null) {
                $cmEditando = [
                    'curso_materia_id' => (int)$row['curso_materia_id'],
                    'curso_id' => (int)$row['curso_id'],
                    'materia_id' => (int)$row['materia_id'],
                    'profesor_id' => (int)($row['profesor_id'] ?? 0),
                    'aula_defecto' => (string)($row['cm_aula'] ?: 'Aula 101'),
                    'anio' => (int)$row['anio'],
                    'division' => (string)$row['division'],
                    'especialidad' => (string)$row['especialidad'],
                    'ciclo_lectivo' => (int)$row['ciclo_lectivo'],
                    'curso_turno' => (string)$row['curso_turno'],
                    'materia' => (string)$row['materia'],
                    'materia_abrev' => (string)($row['materia_abrev'] ?? ''),
                    'profesor_nombre' => $row['prof_apellido'] ? ($row['prof_apellido'] . ', ' . $row['prof_nombre']) : '',
                    'bloques' => [],
                ];
            }
            if (!empty($row['horario_id'])) {
                $hIni = (int)$row['hora_inicio'];
                $hFin = (int)$row['hora_fin'];
                $cmEditando['bloques'][] = [
                    'horario_id' => (int)$row['horario_id'],
                    'dia' => (int)$row['dia_semana'],
                    'turno' => obtenerTurnoPorHora($hIni) ?: 'Mañana',
                    'hora_inicio' => $hIni,
                    'hora_fin' => $hFin,
                    'aula' => (string)(!empty($row['hm_aula']) ? $row['hm_aula'] : ($row['cm_aula'] ?: 'Aula 101')),
                ];
            }
        }
        mysqli_stmt_close($stmtEd);
    }
}

// Cronograma agrupado por curso_materia: CARGA BAJO DEMANDA (al elegir curso, buscar o tocar Ver todo)
$filtroCursoGet = (int)($_GET['filtro_curso'] ?? 0);
$buscarCronoGet = trim($_GET['buscar_crono'] ?? '');
$verCronoGet = isset($_GET['ver_crono']) && $_GET['ver_crono'] === '1';
$debeCargarCrono = ($filtroCursoGet > 0 || $buscarCronoGet !== '' || $verCronoGet);

$asignacionesAgrupadas = [];
if ($debeCargarCrono) {
    $whereCr = " WHERE cm.activo = 1 AND c.activo = 1 ";
    $typesCr = "";
    $paramsCr = [];
    if ($filtroCursoGet > 0) {
        $whereCr .= " AND cm.curso_id = ? ";
        $typesCr .= "i";
        $paramsCr[] = $filtroCursoGet;
    }
    if ($buscarCronoGet !== '') {
        $whereCr .= " AND (m.nombre LIKE ? OR m.codigo LIKE ? OR u.nombre LIKE ? OR u.apellido LIKE ? OR cm.aula LIKE ? OR hm.aula LIKE ? OR c.especialidad LIKE ?) ";
        $likeCr = '%' . $buscarCronoGet . '%';
        array_push($paramsCr, $likeCr, $likeCr, $likeCr, $likeCr, $likeCr, $likeCr, $likeCr);
        $typesCr .= "sssssss";
    }

    $stmtAsig = mysqli_prepare(
        $conn,
        "SELECT cm.id AS curso_materia_id, cm.curso_id, cm.materia_id, cm.profesor_id, cm.aula AS cm_aula,
                c.anio, c.division, c.especialidad, c.ciclo_lectivo, c.turno AS curso_turno,
                m.nombre AS materia, m.codigo AS materia_abrev,
                u.apellido AS prof_apellido, u.nombre AS prof_nombre,
                hm.id AS horario_id, hm.dia_semana, hm.hora_inicio, hm.hora_fin, hm.aula AS hm_aula
         FROM curso_materia cm
         INNER JOIN cursos c ON c.id = cm.curso_id
         INNER JOIN materias m ON m.id = cm.materia_id
         LEFT JOIN usuarios u ON u.id = cm.profesor_id
         LEFT JOIN horarios_materia hm ON hm.curso_materia_id = cm.id
         $whereCr
         ORDER BY c.anio, c.division, m.nombre, hm.dia_semana, hm.hora_inicio"
    );
    if ($stmtAsig) {
        if ($typesCr !== '') {
            mysqli_stmt_bind_param($stmtAsig, $typesCr, ...$paramsCr);
        }
        mysqli_stmt_execute($stmtAsig);
        $rAsig = mysqli_stmt_get_result($stmtAsig);
        while ($rAsig && ($row = mysqli_fetch_assoc($rAsig))) {
            $cmId = (int)$row['curso_materia_id'];
            if (!isset($asignacionesAgrupadas[$cmId])) {
                $asignacionesAgrupadas[$cmId] = [
                    'curso_materia_id' => $cmId,
                    'curso_id' => (int)$row['curso_id'],
                    'materia_id' => (int)$row['materia_id'],
                    'profesor_id' => (int)($row['profesor_id'] ?? 0),
                    'aula_defecto' => (string)($row['cm_aula'] ?: 'Aula 101'),
                    'anio' => (int)$row['anio'],
                    'division' => (string)$row['division'],
                    'especialidad' => (string)$row['especialidad'],
                    'ciclo_lectivo' => (int)$row['ciclo_lectivo'],
                    'curso_turno' => (string)$row['curso_turno'],
                    'materia' => (string)$row['materia'],
                    'materia_abrev' => (string)($row['materia_abrev'] ?? ''),
                    'profesor_nombre' => $row['prof_apellido'] ? ($row['prof_apellido'] . ', ' . $row['prof_nombre']) : '',
                    'bloques' => [],
                ];
            }
            if (!empty($row['horario_id'])) {
                $hIni = (int)$row['hora_inicio'];
                $hFin = (int)$row['hora_fin'];
                $asignacionesAgrupadas[$cmId]['bloques'][] = [
                    'horario_id' => (int)$row['horario_id'],
                    'dia' => (int)$row['dia_semana'],
                    'turno' => obtenerTurnoPorHora($hIni) ?: 'Mañana',
                    'hora_inicio' => $hIni,
                    'hora_fin' => $hFin,
                    'aula' => (string)(!empty($row['hm_aula']) ? $row['hm_aula'] : ($row['cm_aula'] ?: 'Aula 101')),
                ];
            }
        }
        mysqli_stmt_close($stmtAsig);
    }
}
$paginaCrono = max(1, (int)($_GET['page'] ?? 1));
$porPaginaCrono = 15;
$totalCrono = count($asignacionesAgrupadas);
$totalPagCrono = max(1, (int)ceil($totalCrono / $porPaginaCrono));
if ($paginaCrono > $totalPagCrono) {
    $paginaCrono = $totalPagCrono;
}
$asignacionesPagina = array_slice($asignacionesAgrupadas, ($paginaCrono - 1) * $porPaginaCrono, $porPaginaCrono);

// Valores iniciales del formulario (soporta conservar datos si hubo error de POST)
$cursoFormDef = $cmEditando ? $cmEditando['curso_id'] : (int)($_POST['curso_id'] ?? 0);
$materiaFormDef = $cmEditando ? $cmEditando['materia_id'] : (int)($_POST['materia_id'] ?? 0);
$profFormDef = $cmEditando ? $cmEditando['profesor_id'] : (int)($_POST['profesor_id'] ?? 0);
$aulaFormDef = $cmEditando ? $cmEditando['aula_defecto'] : trim((string)($_POST['aula_defecto'] ?? 'Aula 101'));

$bloquesInicialesJs = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar_horarios_materia']) && !empty($_POST['bloque_dia']) && is_array($_POST['bloque_dia'])) {
    $dArr = $_POST['bloque_dia'];
    $iArr = $_POST['bloque_inicio'] ?? [];
    $fArr = $_POST['bloque_fin'] ?? [];
    for ($k = 0; $k < count($dArr); $k++) {
        $hi = (int)($iArr[$k] ?? 1);
        $hf = (int)($fArr[$k] ?? 2);
        $bloquesInicialesJs[] = [
            'dia' => (int)($dArr[$k] ?? 1),
            'turno' => obtenerTurnoPorHora($hi) ?: 'Mañana',
            'hora_inicio' => $hi,
            'hora_fin' => max($hi, $hf),
        ];
    }
} elseif ($cmEditando && count($cmEditando['bloques']) > 0) {
    $bloquesInicialesJs = $cmEditando['bloques'];
} else {
    $turnoDef = 'Mañana';
    if ($cmEditando && in_array($cmEditando['curso_turno'], $turnosBloque, true)) {
        $turnoDef = $cmEditando['curso_turno'];
    }
    $horasDef = array_keys(obtenerHorasPorTurno($turnoDef));
    $bloquesInicialesJs = [[
        'dia' => 1,
        'turno' => $turnoDef,
        'hora_inicio' => $horasDef[0] ?? 1,
        'hora_fin' => $horasDef[1] ?? ($horasDef[0] ?? 1),
        'aula' => $aulaFormDef ?: 'Aula 101',
    ]];
}

// Mapa JSON de horas por turno para el constructor dinámico
$horasPorTurnoJs = [];
foreach ($turnosBloque as $tb) {
    $horasPorTurnoJs[$tb] = [];
    foreach (obtenerHorasPorTurno($tb) as $hid => $hinfo) {
        $horasPorTurnoJs[$tb][] = [
            'id' => $hid,
            'label' => $hinfo['num_turno'] . 'ª ' . $tb . ' (' . $hinfo['inicio'] . ' - ' . $hinfo['fin'] . ')',
            'inicio' => $hinfo['inicio'],
            'fin' => $hinfo['fin'],
        ];
    }
}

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
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <style>
        .step-block {
            border: 1px solid var(--border, rgba(148,163,184,0.22));
            border-radius: 12px;
            padding: 16px;
            margin-bottom: 16px;
            background: var(--surface-alt, rgba(148,163,184,0.05));
        }
        .step-title {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 14px;
            font-weight: 700;
            margin: 0 0 12px 0;
        }
        .step-num {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 24px;
            height: 24px;
            border-radius: 999px;
            background: var(--primary, #6366f1);
            color: #fff;
            font-size: 12px;
            font-weight: 700;
            flex-shrink: 0;
        }
        .bloques-lista {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .bloque-fila {
            display: grid;
            grid-template-columns: 140px 160px 1fr 1fr auto;
            gap: 10px;
            align-items: end;
            padding: 12px;
            border-radius: 10px;
            border: 1px solid var(--border, rgba(148,163,184,0.25));
            background: var(--surface, rgba(15,23,42,0.25));
        }
        .bloque-fila label {
            display: block;
            font-size: 12px;
            margin-bottom: 4px;
            opacity: 0.85;
        }
        .bloque-fila select,
        .bloque-fila input {
            margin-bottom: 0 !important;
        }
        .btn-quitar-fila {
            padding: 9px 12px;
            border-radius: 8px;
            border: 1px solid var(--border, rgba(148,163,184,0.3));
            background: transparent;
            color: var(--text, inherit);
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            height: 40px;
        }
        .btn-quitar-fila:hover:not(:disabled) {
            background: rgba(239, 68, 68, 0.14);
            border-color: rgba(239, 68, 68, 0.45);
            color: #ef4444;
        }
        .btn-quitar-fila:disabled {
            opacity: 0.35;
            cursor: not-allowed;
        }
        .resumen-preview {
            margin-top: 12px;
            padding: 10px 14px;
            border-radius: 10px;
            background: rgba(99, 102, 241, 0.1);
            border: 1px solid rgba(99, 102, 241, 0.28);
            font-size: 13px;
            line-height: 1.5;
        }
        .aviso-existente {
            display: none;
            margin-top: 10px;
            padding: 10px 14px;
            border-radius: 10px;
            background: rgba(245, 158, 11, 0.12);
            border: 1px solid rgba(245, 158, 11, 0.35);
            font-size: 13px;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }
        .horarios-chips {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .horario-chip {
            display: inline-flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            padding: 5px 10px;
            border-radius: 8px;
            font-size: 12.5px;
            border: 1px solid var(--border, rgba(148,163,184,0.25));
            background: var(--surface-alt, rgba(148,163,184,0.08));
        }
        .horario-chip-dia {
            font-weight: 700;
        }
        .horario-chip-turno {
            font-size: 11px;
            font-weight: 600;
            padding: 2px 7px;
            border-radius: 999px;
            background: rgba(99, 102, 241, 0.18);
            color: var(--primary, #818cf8);
        }
        .edit-mode-banner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            padding: 12px 16px;
            margin-bottom: 16px;
            border-radius: 10px;
            background: rgba(99, 102, 241, 0.12);
            border: 1px solid rgba(99, 102, 241, 0.35);
        }
        @media (max-width: 1020px) {
            .bloque-fila {
                grid-template-columns: 1fr 1fr;
            }
        }
        @media (max-width: 600px) {
            .bloque-fila {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>
<body>
<div class="container">
    <?php include($sidebar); ?>

    <div class="main">
        <div class="page-header">
            <h1>Materias y Horarios por Curso</h1>
            <p>Creá materias, armá todos sus días y horarios en un solo lugar (Mañana, Tarde o Vespertino) y editalos cuando quieras sin afectar las asistencias de los alumnos.</p>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="alert-<?php echo htmlspecialchars($tipo_mensaje, ENT_QUOTES, 'UTF-8'); ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <!-- 1. CREAR MATERIA EN CATÁLOGO -->
        <div class="card">
            <h2 style="margin-bottom:14px;">1. Nueva Materia (Catálogo)</h2>
            <form method="POST" action="asignar_materias.php">
                <?php echo csrfField(); ?>
                <div class="form-grid">
                    <div>
                        <label for="nombre_materia">Nombre de la Materia *</label>
                        <input type="text" id="nombre_materia" name="nombre_materia" maxlength="100" placeholder="Ej: Física, Filosofía, Laboratorio de Hardware..." required>
                    </div>
                    <div>
                        <label for="codigo_materia">Abreviatura (opcional)</label>
                        <input type="text" id="codigo_materia" name="codigo_materia" maxlength="20" placeholder="Ej: FIL, FIS, MAT">
                    </div>
                    <div>
                        <label for="ciclo_materia">Ciclo aplicable</label>
                        <select id="ciclo_materia" name="ciclo_materia">
                            <option value="Todos">Todos los ciclos (1° a 7°)</option>
                            <option value="Ciclo Básico">Ciclo Básico (1° a 3°)</option>
                            <option value="Ciclo Superior">Ciclo Superior (4° a 7°)</option>
                        </select>
                    </div>
                    <div>
                        <label for="especialidad_materia">Especialidad (opcional, vacío = común)</label>
                        <input type="text" id="especialidad_materia" name="especialidad_materia" list="lista_esp_materias" maxlength="120" placeholder="Dejar vacío para todas o ej: Electrónica, Programación...">
                        <datalist id="lista_esp_materias">
                            <?php foreach ($especialidadesCat as $ec): ?>
                                <option value="<?php echo htmlspecialchars($ec, ENT_QUOTES, 'UTF-8'); ?>">
                            <?php endforeach; ?>
                        </datalist>
                        <small id="espMateriaHelp" style="display:block; margin-top:4px; color:var(--muted); font-size:0.8rem;"></small>
                    </div>
                </div>
                <button type="submit" name="crear_materia" class="btn">Agregar Materia</button>
            </form>
        </div>

        <!-- 2. CONSTRUCTOR INTUITIVO DE HORARIOS (CREAR O EDITAR TODOS LOS HORARIOS DE UNA MATERIA) -->
        <div class="card" id="bloque-form">
            <h2 style="margin-bottom:12px;">
                <?php if ($cmEditando): ?>
                    2. Editar Horarios: <?php echo htmlspecialchars($cmEditando['materia'], ENT_QUOTES, 'UTF-8'); ?> — <?php echo formatearCursoHtml($cmEditando['anio'], $cmEditando['division']); ?>
                <?php else: ?>
                    2. Asignar Materia y Horarios a un Curso
                <?php endif; ?>
            </h2>

            <?php if ($cmEditando): ?>
                <div class="edit-mode-banner">
                    <div>
                        <strong>Modo edición:</strong> modificá los días, turnos, horarios, aula o profesor de <strong><?php echo htmlspecialchars($cmEditando['materia'], ENT_QUOTES, 'UTF-8'); ?></strong> en <strong><?php echo formatearCursoHtml($cmEditando['anio'], $cmEditando['division']) . ' (' . htmlspecialchars($cmEditando['especialidad'], ENT_QUOTES, 'UTF-8') . ')'; ?></strong>. Los datos y asistencias de los alumnos no se borran.
                    </div>
                    <a href="asignar_materias.php" class="btn-secondary" style="padding:7px 14px; font-size:0.85rem;">Cancelar edición</a>
                </div>
            <?php endif; ?>

            <form method="POST" action="asignar_materias.php<?php echo $cmEditando ? ('?editar_cm=' . (int)$cmEditando['curso_materia_id']) : ''; ?>" id="formHorariosMateria">
                <?php echo csrfField(); ?>
                <input type="hidden" name="editar_cm_id" value="<?php echo $cmEditando ? (int)$cmEditando['curso_materia_id'] : 0; ?>">

                <!-- PASO 1: CURSO, MATERIA, PROFESOR Y AULA -->
                <div class="step-block">
                    <div class="step-title">
                        <span class="step-num">1</span>
                        <span>Elegí el curso, la materia, el profesor y el aula</span>
                    </div>
                    <div class="form-grid">
                        <div>
                            <label for="curso_id">Curso *</label>
                            <?php if ($cmEditando): ?>
                                <input type="hidden" name="curso_id" value="<?php echo $cursoFormDef; ?>">
                            <?php endif; ?>
                            <select name="<?php echo $cmEditando ? 'curso_id_visual' : 'curso_id'; ?>" id="curso_id" <?php echo $cmEditando ? 'disabled' : 'required'; ?>>
                                <option value="">Seleccionar curso...</option>
                                <?php foreach ($cursosArr as $c): ?>
                                    <option
                                        value="<?php echo (int)$c['id']; ?>"
                                        data-turno="<?php echo htmlspecialchars($c['turno'], ENT_QUOTES, 'UTF-8'); ?>"
                                        data-anio="<?php echo (int)$c['anio']; ?>"
                                        data-especialidad="<?php echo htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8'); ?>"
                                        <?php echo $cursoFormDef === (int)$c['id'] ? 'selected' : ''; ?>
                                    >
                                        <?php echo formatearCursoHtml($c['anio'], $c['division']); ?> - <?php echo htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo (int)$c['ciclo_lectivo']; ?> · <?php echo htmlspecialchars($c['turno'], ENT_QUOTES, 'UTF-8'); ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="materia_id">Materia *</label>
                            <?php if ($cmEditando): ?>
                                <input type="hidden" name="materia_id" value="<?php echo $materiaFormDef; ?>">
                            <?php endif; ?>
                            <select name="<?php echo $cmEditando ? 'materia_id_visual' : 'materia_id'; ?>" id="materia_id" <?php echo $cmEditando ? 'disabled' : 'required'; ?>>
                                <option value="">Seleccionar materia...</option>
                                <?php foreach ($materiasArr as $m):
                                    $etMat = $m['nombre'] . (!empty($m['codigo']) ? ' (' . $m['codigo'] . ')' : '');
                                    if (!empty($m['ciclo']) && $m['ciclo'] !== 'Todos') {
                                        $etMat .= ' — ' . $m['ciclo'];
                                    }
                                ?>
                                    <option
                                        value="<?php echo (int)$m['id']; ?>"
                                        data-ciclo="<?php echo htmlspecialchars((string)($m['ciclo'] ?? 'Todos'), ENT_QUOTES, 'UTF-8'); ?>"
                                        data-especialidad="<?php echo htmlspecialchars((string)($m['especialidad_objetivo'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                        <?php echo $materiaFormDef === (int)$m['id'] ? 'selected' : ''; ?>
                                    >
                                        <?php echo htmlspecialchars($etMat, ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="profesor_id">Profesor (opcional)</label>
                            <select name="profesor_id" id="profesor_id">
                                <option value="0">Sin asignar</option>
                                <?php foreach ($profesoresArr as $p): ?>
                                    <option value="<?php echo (int)$p['id']; ?>" <?php echo $profFormDef === (int)$p['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($p['apellido'] . ', ' . $p['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="aula_defecto">Aula *</label>
                            <input type="text" name="aula_defecto" id="aula_defecto" maxlength="50" value="<?php echo htmlspecialchars($aulaFormDef, ENT_QUOTES, 'UTF-8'); ?>" placeholder="Ej: Aula 101, Lab. 2..." required>
                        </div>
                    </div>

                    <?php if (!$cmEditando): ?>
                        <div class="aviso-existente" id="avisoYaExiste">
                            <span id="avisoYaExisteTexto">Esta materia ya tiene horarios cargados en este curso.</span>
                            <a href="#" id="btnIrEditarExistente" class="btn-small">Editar sus horarios existentes</a>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- PASO 2: DÍAS Y HORARIOS DE LA MATERIA (UNA FILA POR DÍA) -->
                <div class="step-block">
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                        <div class="step-title" style="margin:0;">
                            <span class="step-num">2</span>
                            <span>Definí cada día y horario en que se dicta la materia</span>
                        </div>
                        <button type="button" id="btnAgregarDia" class="btn-secondary" style="padding:7px 14px; font-size:0.85rem;">
                            + Agregar otro día / horario
                        </button>
                    </div>

                    <div class="bloques-lista" id="bloquesLista"></div>

                    <div class="resumen-preview" id="resumenPreview"></div>
                </div>

                <div style="display:flex; gap:10px; flex-wrap:wrap;">
                    <button type="submit" name="guardar_horarios_materia" class="btn">
                        <?php echo $cmEditando ? 'Guardar cambios de horarios' : 'Guardar Materia y Horarios'; ?>
                    </button>
                    <?php if ($cmEditando): ?>
                        <a href="asignar_materias.php" class="btn-secondary">Cancelar</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <!-- 3. CRONOGRAMA AGRUPADO POR CURSO Y MATERIA -->
        <div class="card" id="cronograma-actual">
            <h2 style="margin-bottom:14px;">Cronograma Actual (<?php echo $debeCargarCrono ? count($asignacionesAgrupadas) . ' encontradas' : $totalAsignacionesActivas . ' materias asignadas'; ?>)</h2>
            <form method="GET" action="asignar_materias.php#cronograma-actual" class="filter-grid" style="margin-bottom:14px;">
                <div>
                    <label for="filtroCursoCrono">Filtrar por curso</label>
                    <select id="filtroCursoCrono" name="filtro_curso" style="margin-bottom:0;">
                        <option value="0">Seleccionar curso...</option>
                        <?php foreach ($cursosArr as $c): ?>
                            <option value="<?php echo (int)$c['id']; ?>" <?php echo $filtroCursoGet === (int)$c['id'] ? 'selected' : ''; ?>>
                                <?php echo formatearCursoHtml($c['anio'], $c['division']) . ' - ' . htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8') . ' (' . (int)$c['ciclo_lectivo'] . ' · ' . htmlspecialchars($c['turno'], ENT_QUOTES, 'UTF-8') . ')'; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="buscarCrono">Buscar materia, profesor o aula</label>
                    <input type="search" id="buscarCrono" name="buscar_crono" placeholder="Ej: Matemática, Messi, Lab..." value="<?php echo htmlspecialchars($buscarCronoGet, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                </div>
                <div class="filter-buttons">
                    <button type="submit" class="btn">Buscar</button>
                    <a href="asignar_materias.php?ver_crono=1#cronograma-actual" class="btn-secondary">Ver todo</a>
                    <?php if ($debeCargarCrono): ?>
                        <a href="asignar_materias.php#cronograma-actual" class="btn-secondary">Ocultar</a>
                    <?php endif; ?>
                </div>
            </form>
            <?php if (!$debeCargarCrono): ?>
                <p style="margin:8px 0 0; color:var(--muted); text-align:center; font-size:0.92rem;">
                    Elegí un curso o buscá una materia/profesor para cargar el cronograma.
                </p>
            <?php else: ?>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Curso</th>
                            <th>Materia</th>
                            <th>Profesor</th>
                            <th>Días y Horarios Semanales</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($asignacionesPagina) > 0): ?>
                            <?php foreach ($asignacionesPagina as $asig):
                                $aulasTxt = implode(' ', array_unique(array_map(fn($b) => $b['aula'], $asig['bloques'])));
                                $searchCrono = mb_strtolower(
                                    formatearCurso($asig['anio'], $asig['division']) . ' ' . $asig['anio'] . '° ' . $asig['division'] . ' ' . $asig['especialidad'] . ' ' .
                                    $asig['materia'] . ' ' . $asig['materia_abrev'] . ' ' .
                                    $asig['profesor_nombre'] . ' ' . $aulasTxt,
                                    'UTF-8'
                                );
                            ?>
                                <tr class="crono-row" data-curso-id="<?php echo (int)$asig['curso_id']; ?>" data-search="<?php echo htmlspecialchars($searchCrono, ENT_QUOTES, 'UTF-8'); ?>">
                                    <td>
                                        <strong><?php echo formatearCursoHtml($asig['anio'], $asig['division']); ?></strong><br>
                                        <span style="font-size:12px; color:var(--muted);">
                                            <?php echo htmlspecialchars($asig['especialidad'] . ' (' . $asig['ciclo_lectivo'] . ')', ENT_QUOTES, 'UTF-8'); ?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($asig['materia'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                        <?php if ($asig['materia_abrev'] !== ''): ?>
                                            <span style="font-size:11px; color:var(--muted);">(<?php echo htmlspecialchars($asig['materia_abrev'], ENT_QUOTES, 'UTF-8'); ?>)</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo $asig['profesor_nombre'] !== '' ? htmlspecialchars($asig['profesor_nombre'], ENT_QUOTES, 'UTF-8') : 'Sin asignar'; ?></td>
                                    <td>
                                        <?php if (count($asig['bloques']) > 0): ?>
                                            <div class="horarios-chips">
                                                <?php foreach ($asig['bloques'] as $b): ?>
                                                    <div class="horario-chip">
                                                        <span class="horario-chip-dia"><?php echo htmlspecialchars(obtenerNombreDia($b['dia']), ENT_QUOTES, 'UTF-8'); ?></span>
                                                        <span class="horario-chip-turno"><?php echo htmlspecialchars($b['turno'], ENT_QUOTES, 'UTF-8'); ?></span>
                                                        <span><?php echo htmlspecialchars(obtenerRangoBloque($b['hora_inicio'], $b['hora_fin']), ENT_QUOTES, 'UTF-8'); ?></span>
                                                        <span style="color:var(--muted);">· <?php echo htmlspecialchars($b['aula'], ENT_QUOTES, 'UTF-8'); ?></span>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php else: ?>
                                            <span style="color:var(--muted); font-size:12px;">Sin horarios definidos todavía</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <a href="asignar_materias.php?editar_cm=<?php echo (int)$asig['curso_materia_id']; ?>#bloque-form" class="btn-small">
                                            Editar horarios
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="5" style="text-align:center; color:var(--muted);">No se encontraron materias con esos filtros.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($totalPagCrono > 1):
                $baseCronoQs = array_filter([
                    'filtro_curso' => $filtroCursoGet > 0 ? $filtroCursoGet : null,
                    'buscar_crono' => $buscarCronoGet !== '' ? $buscarCronoGet : null,
                    'ver_crono' => $verCronoGet ? '1' : null,
                ], static fn($v) => $v !== null);
            ?>
                <div class="ged-pagination">
                    <span>Página <?php echo $paginaCrono; ?> de <?php echo $totalPagCrono; ?> (<?php echo $totalCrono; ?> materias)</span>
                    <div class="ged-pagination-links">
                        <?php if ($paginaCrono > 1): ?>
                            <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseCronoQs + ['page' => $paginaCrono - 1]), ENT_QUOTES, 'UTF-8'); ?>#cronograma-actual">← Anterior</a>
                        <?php endif; ?>
                        <?php for ($p = max(1, $paginaCrono - 2); $p <= min($totalPagCrono, $paginaCrono + 2); $p++): ?>
                            <a class="ged-page-btn <?php echo $p === $paginaCrono ? 'active' : ''; ?>" href="?<?php echo htmlspecialchars(http_build_query($baseCronoQs + ['page' => $p]), ENT_QUOTES, 'UTF-8'); ?>#cronograma-actual"><?php echo $p; ?></a>
                        <?php endfor; ?>
                        <?php if ($paginaCrono < $totalPagCrono): ?>
                            <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseCronoQs + ['page' => $paginaCrono + 1]), ENT_QUOTES, 'UTF-8'); ?>#cronograma-actual">Siguiente →</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
(function () {
    const HORAS_POR_TURNO = <?php echo json_encode($horasPorTurnoJs, JSON_UNESCAPED_UNICODE); ?>;
    const BLOQUES_INICIALES = <?php echo json_encode($bloquesInicialesJs, JSON_UNESCAPED_UNICODE); ?>;
    const CM_EXISTENTES = <?php echo json_encode($cmPorClaveCursoMateria, JSON_UNESCAPED_UNICODE); ?>;
    const MATERIAS_CATALOGO = <?php echo json_encode(array_map(static function ($m) {
        $et = $m['nombre'] . (!empty($m['codigo']) ? ' (' . $m['codigo'] . ')' : '');
        if (!empty($m['ciclo']) && $m['ciclo'] !== 'Todos') {
            $et .= ' — ' . $m['ciclo'];
        }
        return [
            'id' => (int)$m['id'],
            'label' => $et,
            'ciclo' => (string)($m['ciclo'] ?? 'Todos'),
            'especialidad' => (string)($m['especialidad_objetivo'] ?? ''),
        ];
    }, $materiasArr), JSON_UNESCAPED_UNICODE); ?>;
    const MODO_EDICION = <?php echo $cmEditando ? 'true' : 'false'; ?>;
    const DIAS_SEMANA = [
        { id: 1, nombre: 'Lunes' },
        { id: 2, nombre: 'Martes' },
        { id: 3, nombre: 'Miércoles' },
        { id: 4, nombre: 'Jueves' },
        { id: 5, nombre: 'Viernes' },
        { id: 6, nombre: 'Sábado' }
    ];

    const contenedor = document.getElementById('bloquesLista');
    const preview = document.getElementById('resumenPreview');
    const btnAgregar = document.getElementById('btnAgregarDia');
    const selCurso = document.getElementById('curso_id');
    const selMateria = document.getElementById('materia_id');
    const inpAulaDef = document.getElementById('aula_defecto');
    const avisoExiste = document.getElementById('avisoYaExiste');
    const btnIrEditar = document.getElementById('btnIrEditarExistente');

    function escHtml(str) {
        return String(str).replace(/[&<>"']/g, (ch) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[ch]));
    }

    function nombreDia(d) {
        const f = DIAS_SEMANA.find(x => x.id === Number(d));
        return f ? f.nombre : '';
    }

    function obtenerTurnosPermitidosCurso() {
        if (!selCurso) return ['Mañana', 'Tarde', 'Vespertino'];
        const opt = selCurso.options[selCurso.selectedIndex];
        const t = opt ? (opt.getAttribute('data-turno') || '') : '';
        if (!t) return ['Mañana', 'Tarde', 'Vespertino'];
        if (t === 'Mañana y Tarde' || t === 'Doble Jornada') return ['Mañana', 'Tarde'];
        if (t === 'Tarde y Noche') return ['Tarde', 'Vespertino'];
        if (t === 'Mañana' || t === 'Tarde' || t === 'Vespertino') return [t];
        return ['Mañana', 'Tarde', 'Vespertino'];
    }

    function obtenerTurnoCursoSeleccionado() {
        const permitidos = obtenerTurnosPermitidosCurso();
        return permitidos[0] || 'Mañana';
    }

    function aplicarTurnosPermitidosEnFila(fila) {
        if (!fila) return;
        const permitidos = obtenerTurnosPermitidosCurso();
        const fTurno = fila.querySelector('.f-turno');
        const fIni = fila.querySelector('.f-ini');
        const fFin = fila.querySelector('.f-fin');
        if (!fTurno || !fIni || !fFin) return;

        Array.from(fTurno.options).forEach((opt) => {
            opt.disabled = !permitidos.includes(opt.value);
        });
        if (!permitidos.includes(fTurno.value)) {
            fTurno.value = permitidos[0];
            poblarHorasSelect(fIni, fFin, permitidos[0], null, null);
        }
    }

    function sincronizarTurnosTodasLasFilas() {
        contenedor.querySelectorAll('.bloque-fila').forEach(aplicarTurnosPermitidosEnFila);
        actualizarEstadoQuitarYPreview();
    }

    function poblarHorasSelect(selIni, selFin, turno, iniPre, finPre) {
        const lista = HORAS_POR_TURNO[turno] || HORAS_POR_TURNO['Mañana'] || [];
        selIni.innerHTML = '';
        selFin.innerHTML = '';
        lista.forEach((h, idx) => {
            selIni.add(new Option(h.label, String(h.id)));
            selFin.add(new Option(h.label, String(h.id)));
            if (finPre === null && idx === 1) {
                selFin.value = String(h.id);
            }
        });
        if (iniPre !== null && lista.some(h => h.id === Number(iniPre))) {
            selIni.value = String(iniPre);
        }
        if (finPre !== null && lista.some(h => h.id === Number(finPre))) {
            selFin.value = String(finPre);
        } else if (lista.length === 1) {
            selFin.value = String(lista[0].id);
        }
        sincronizarHastaFila(selIni, selFin);
    }

    function sincronizarHastaFila(selIni, selFin) {
        const iniVal = parseInt(selIni.value, 10) || 0;
        const finVal = parseInt(selFin.value, 10) || 0;
        Array.from(selFin.options).forEach((opt) => {
            opt.disabled = (parseInt(opt.value, 10) || 0) < iniVal;
        });
        if (finVal < iniVal) {
            selFin.value = String(iniVal);
        }
    }

    function actualizarEstadoQuitarYPreview() {
        const filas = Array.from(contenedor.querySelectorAll('.bloque-fila'));
        filas.forEach((f) => {
            const btn = f.querySelector('.btn-quitar-fila');
            if (btn) {
                btn.disabled = filas.length <= 1;
            }
        });

        if (!preview) return;
        const aulaActual = inpAulaDef ? inpAulaDef.value.trim() : '';
        const items = filas.map((f) => {
            const d = nombreDia(f.querySelector('.f-dia').value);
            const t = f.querySelector('.f-turno').value;
            const hi = parseInt(f.querySelector('.f-ini').value, 10);
            const hf = parseInt(f.querySelector('.f-fin').value, 10);
            const lista = HORAS_POR_TURNO[t] || [];
            const objI = lista.find(h => h.id === hi);
            const objF = lista.find(h => h.id === hf);
            const rango = (objI && objF) ? (objI.inicio + ' a ' + objF.fin) : '';
            return '<strong>' + escHtml(d) + '</strong> (' + escHtml(t) + ' ' + escHtml(rango) + ')';
        });

        preview.innerHTML = '<strong>Resumen (' + filas.length + (filas.length === 1 ? ' día' : ' días') + (aulaActual ? ' · ' + escHtml(aulaActual) : '') + '):</strong> ' + items.join(' &nbsp;|&nbsp; ');
    }

    function crearFilaBloque(datos) {
        const fila = document.createElement('div');
        fila.className = 'bloque-fila';

        const diaSel = Number(datos.dia || 1);
        const turnoSel = datos.turno || obtenerTurnoCursoSeleccionado();

        fila.innerHTML =
            '<div>' +
                '<label>Día *</label>' +
                '<select name="bloque_dia[]" class="f-dia" required>' +
                    DIAS_SEMANA.map(d => '<option value="' + d.id + '"' + (d.id === diaSel ? ' selected' : '') + '>' + d.nombre + '</option>').join('') +
                '</select>' +
            '</div>' +
            '<div>' +
                '<label>Turno *</label>' +
                '<select class="f-turno" required>' +
                    '<option value="Mañana"' + (turnoSel === 'Mañana' ? ' selected' : '') + '>Mañana</option>' +
                    '<option value="Tarde"' + (turnoSel === 'Tarde' ? ' selected' : '') + '>Tarde</option>' +
                    '<option value="Vespertino"' + (turnoSel === 'Vespertino' ? ' selected' : '') + '>Vespertino</option>' +
                '</select>' +
            '</div>' +
            '<div>' +
                '<label>Desde hora *</label>' +
                '<select name="bloque_inicio[]" class="f-ini" required></select>' +
            '</div>' +
            '<div>' +
                '<label>Hasta hora *</label>' +
                '<select name="bloque_fin[]" class="f-fin" required></select>' +
            '</div>' +
            '<div>' +
                '<button type="button" class="btn-quitar-fila" title="Quitar este día" aria-label="Quitar este día">✕</button>' +
            '</div>';

        const fDia = fila.querySelector('.f-dia');
        const fTurno = fila.querySelector('.f-turno');
        const fIni = fila.querySelector('.f-ini');
        const fFin = fila.querySelector('.f-fin');
        const btnQuitar = fila.querySelector('.btn-quitar-fila');

        poblarHorasSelect(
            fIni,
            fFin,
            turnoSel,
            datos.hora_inicio !== undefined ? datos.hora_inicio : null,
            datos.hora_fin !== undefined ? datos.hora_fin : null
        );

        fTurno.addEventListener('change', () => {
            poblarHorasSelect(fIni, fFin, fTurno.value, null, null);
            actualizarEstadoQuitarYPreview();
        });
        fIni.addEventListener('change', () => {
            sincronizarHastaFila(fIni, fFin);
            actualizarEstadoQuitarYPreview();
        });
        fFin.addEventListener('change', actualizarEstadoQuitarYPreview);
        fDia.addEventListener('change', actualizarEstadoQuitarYPreview);
        btnQuitar.addEventListener('click', () => {
            if (contenedor.querySelectorAll('.bloque-fila').length > 1) {
                fila.remove();
                actualizarEstadoQuitarYPreview();
            }
        });

        contenedor.appendChild(fila);
        aplicarTurnosPermitidosEnFila(fila);
        actualizarEstadoQuitarYPreview();
    }

    function sugerirSiguienteDia() {
        const usados = new Set(Array.from(contenedor.querySelectorAll('.f-dia')).map(s => Number(s.value)));
        for (const d of DIAS_SEMANA) {
            if (!usados.has(d.id)) return d.id;
        }
        return 1;
    }

    function verificarExistente() {
        if (MODO_EDICION || !avisoExiste || !selCurso || !selMateria) return;
        const clave = selCurso.value + ':' + selMateria.value;
        const cmId = CM_EXISTENTES[clave];
        if (cmId) {
            avisoExiste.style.display = 'flex';
            if (btnIrEditar) {
                btnIrEditar.href = 'asignar_materias.php?editar_cm=' + cmId + '#bloque-form';
            }
        } else {
            avisoExiste.style.display = 'none';
        }
    }

    if (btnAgregar) {
        btnAgregar.addEventListener('click', () => {
            const filas = contenedor.querySelectorAll('.bloque-fila');
            const ultima = filas.length > 0 ? filas[filas.length - 1] : null;
            const turnoUlt = ultima ? ultima.querySelector('.f-turno').value : obtenerTurnoCursoSeleccionado();
            const iniUlt = ultima ? parseInt(ultima.querySelector('.f-ini').value, 10) : undefined;
            const finUlt = ultima ? parseInt(ultima.querySelector('.f-fin').value, 10) : undefined;

            crearFilaBloque({
                dia: sugerirSiguienteDia(),
                turno: turnoUlt,
                hora_inicio: iniUlt,
                hora_fin: finUlt
            });
        });
    }

    function normalizarTextoJs(str) {
        return String(str || '')
            .trim()
            .toLowerCase()
            .normalize('NFD')
            .replace(/[\u0300-\u036f]/g, '');
    }

    function filtrarMateriasPorCurso() {
        if (MODO_EDICION || !selCurso || !selMateria) return;
        const optCur = selCurso.options[selCurso.selectedIndex];
        const curVal = selCurso.value;
        const prevMat = selMateria.value;

        selMateria.innerHTML = '';
        selMateria.add(new Option(curVal ? 'Seleccionar materia...' : 'Primero seleccioná un curso...', ''));

        if (!curVal || !optCur) {
            return;
        }

        const anio = parseInt(optCur.getAttribute('data-anio') || '0', 10);
        const espCurso = optCur.getAttribute('data-especialidad') || '';
        const espCursoNorm = normalizarTextoJs(espCurso);
        const esBasico = espCursoNorm.indexOf('ciclo basico') !== -1 || (anio > 0 && anio <= 3);

        let prevSigueValida = false;
        MATERIAS_CATALOGO.forEach((m) => {
            const cicloMat = m.ciclo || 'Todos';
            if (cicloMat === 'Ciclo Superior' && esBasico) return;
            if (cicloMat === 'Ciclo Básico' && !esBasico) return;
            if (m.especialidad && m.especialidad.trim() !== '') {
                const permitidas = m.especialidad.split(',').map(normalizarTextoJs).filter(Boolean);
                if (permitidas.length > 0 && !permitidas.includes(espCursoNorm)) {
                    return;
                }
            }
            selMateria.add(new Option(m.label, String(m.id)));
            if (String(m.id) === String(prevMat)) {
                prevSigueValida = true;
            }
        });

        if (prevSigueValida) {
            selMateria.value = String(prevMat);
        }
    }

    if (selCurso && !MODO_EDICION) {
        selCurso.addEventListener('change', () => {
            filtrarMateriasPorCurso();
            sincronizarTurnosTodasLasFilas();
            verificarExistente();
        });
    }
    if (selMateria && !MODO_EDICION) {
        selMateria.addEventListener('change', verificarExistente);
    }
    if (inpAulaDef) {
        inpAulaDef.addEventListener('input', actualizarEstadoQuitarYPreview);
    }

    // Coherencia del formulario 1 (Nueva Materia: Ciclo Básico no lleva especialidad técnica)
    const selCicloMat = document.getElementById('ciclo_materia');
    const inpEspMat = document.getElementById('especialidad_materia');
    const espMatHelp = document.getElementById('espMateriaHelp');

    function sincronizarNuevaMateria() {
        if (!selCicloMat || !inpEspMat) return;
        const ciclo = selCicloMat.value;
        const espNorm = normalizarTextoJs(inpEspMat.value).replace(/\s+/g, ' ');

        if (ciclo === 'Ciclo Básico') {
            if (inpEspMat.value.trim() !== '') {
                inpEspMat.dataset.prevEsp = inpEspMat.value.trim();
            }
            inpEspMat.value = '';
            inpEspMat.readOnly = true;
            inpEspMat.style.opacity = '0.65';
            inpEspMat.setCustomValidity('');
            if (espMatHelp) espMatHelp.textContent = 'En Ciclo Básico (1° a 3°) no corresponde especialidad técnica.';
        } else {
            inpEspMat.readOnly = false;
            inpEspMat.style.opacity = '';
            if (espNorm === 'ciclo basico') {
                inpEspMat.setCustomValidity('Para materias de Ciclo Básico elegí Ciclo aplicable = Ciclo Básico y dejá Especialidad vacío.');
            } else {
                inpEspMat.setCustomValidity('');
            }
            if (espMatHelp) {
                espMatHelp.textContent = (ciclo === 'Ciclo Superior')
                    ? 'Dejalo vacío si aplica a todas las especialidades de 4° a 7°.'
                    : '';
            }
        }
    }

    if (selCicloMat && inpEspMat) {
        selCicloMat.addEventListener('change', sincronizarNuevaMateria);
        inpEspMat.addEventListener('input', () => {
            const val = inpEspMat.value.trim();
            if (val !== '' && selCicloMat.value === 'Todos') {
                selCicloMat.value = 'Ciclo Superior';
            }
            sincronizarNuevaMateria();
        });
        sincronizarNuevaMateria();
    }

    // Cargar filas iniciales
    BLOQUES_INICIALES.forEach((bl) => crearFilaBloque(bl));
    sincronizarTurnosTodasLasFilas();
    filtrarMateriasPorCurso();
    verificarExistente();
})();
</script>
</body>
</html>
