<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/auditoria_helper.php");
require_once("horarios_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Preceptor"]);
requerirPermiso($conn, 'retiros');

$preceptor_id = (int)$_SESSION['usuario_id'];
$mensaje_resultado = "";
$tipo_resultado = "";

// Cursos a cargo del preceptor (titular + reemplazos activos)
$cursos_preceptor = obtenerCursosDePreceptor($conn, $preceptor_id);
$curso_ids = array_map(fn($c) => (int)$c['id'], $cursos_preceptor);

// Procesar registro de retiro anticipado
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['registrar_retiro'])) {
    if (!verificarCsrf()) {
        $mensaje_resultado = "Token de seguridad inválido. Volvé a intentarlo.";
        $tipo_resultado = "error";
    } else {
    $alumno_id = (int)($_POST['alumno_id'] ?? 0);
    $tutor_id = (int)($_POST['tutor_id'] ?? 0);
    $motivo = trim($_POST['motivo'] ?? '');
    $hora_retiro = trim($_POST['hora_retiro'] ?? '');

    if ($alumno_id <= 0 || $motivo === '' || mb_strlen($motivo, 'UTF-8') > 255 || !esHoraValida($hora_retiro)) {
        $mensaje_resultado = "Complete todos los campos obligatorios con un formato válido (motivo hasta 255 caracteres).";
        $tipo_resultado = "error";
    } elseif (count($curso_ids) === 0) {
        $mensaje_resultado = "No tiene cursos asignados para registrar retiros.";
        $tipo_resultado = "error";
    } else {
        // Verificar que el alumno exista, esté activo y pertenezca a un curso a cargo del preceptor (anti-IDOR)
        $placeholdersVal = implode(',', array_fill(0, count($curso_ids), '?'));
        $typesVal = 'i' . str_repeat('i', count($curso_ids));
        $paramsVal = array_merge([$alumno_id], $curso_ids);

        $stmtAl = mysqli_prepare(
            $conn,
            "SELECT a.fecha_nacimiento, c.turno
             FROM alumnos a
             INNER JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
             INNER JOIN cursos c ON c.id = ac.curso_id
             WHERE a.id = ?
               AND a.estado = 'Activo'
               AND ac.curso_id IN ($placeholdersVal)
             LIMIT 1"
        );
        $alumnoValidoCurso = false;
        $es_mayor = 0;
        $turnoCursoAlumno = null;
        if ($stmtAl) {
            mysqli_stmt_bind_param($stmtAl, $typesVal, ...$paramsVal);
            mysqli_stmt_execute($stmtAl);
            $resAl = mysqli_stmt_get_result($stmtAl);
            if ($rowAl = mysqli_fetch_assoc($resAl)) {
                $alumnoValidoCurso = true;
                $turnoCursoAlumno = $rowAl['turno'] ?? null;
                $fnac = new DateTime($rowAl['fecha_nacimiento']);
                $hoy = new DateTime('today');
                $edad = $fnac->diff($hoy)->y;
                $es_mayor = ($edad >= 18) ? 1 : 0;
            }
            mysqli_stmt_close($stmtAl);
        }

        $detalleTurnoAlumno = obtenerDetalleTurno($turnoCursoAlumno);

        if (!$alumnoValidoCurso) {
            $mensaje_resultado = "Error: El alumno seleccionado no pertenece a tus cursos a cargo.";
            $tipo_resultado = "error";
        } elseif ($hora_retiro < $detalleTurnoAlumno['min'] || $hora_retiro > $detalleTurnoAlumno['max']) {
            $mensaje_resultado = "La hora de retiro debe estar dentro del horario de cursada del alumno ({$detalleTurnoAlumno['nombre']}: {$detalleTurnoAlumno['rango']}).";
            $tipo_resultado = "error";
        } else {
            $tutor_vinculado_valido = false;
            $tutor_para_guardar = null;

            if ($tutor_id > 0) {
                $stmtVal = mysqli_prepare(
                    $conn,
                    "SELECT at.id
                     FROM alumno_tutor at
                     INNER JOIN tutores t ON t.id = at.tutor_id
                     INNER JOIN usuarios tu ON tu.id = t.usuario_id
                     WHERE at.alumno_id = ?
                       AND at.tutor_id = ?
                       AND at.autorizado_retiro = 1
                       AND tu.activo = 1
                     LIMIT 1"
                );
                if ($stmtVal) {
                    mysqli_stmt_bind_param($stmtVal, "ii", $alumno_id, $tutor_id);
                    mysqli_stmt_execute($stmtVal);
                    $resVal = mysqli_stmt_get_result($stmtVal);
                    if ($resVal && mysqli_num_rows($resVal) > 0) {
                        $tutor_vinculado_valido = true;
                        $tutor_para_guardar = $tutor_id;
                    }
                    mysqli_stmt_close($stmtVal);
                }
            }

            if (!$es_mayor && !$tutor_vinculado_valido) {
                registrarAuditoria(
                    $conn,
                    'RETIRO_RECHAZADO',
                    'retiros_anticipados',
                    null,
                    "Intento de retiro rechazado para alumno #$alumno_id: tutor #$tutor_id no figura vinculado al alumno."
                );
                $mensaje_resultado = "Error: El adulto seleccionado no figura como tutor vinculado del alumno. Intento registrado en auditoría.";
                $tipo_resultado = "error";
            } else {
                $fecha_hora_retiro = date('Y-m-d') . ' ' . $hora_retiro . ':00';
                $stmtIns = mysqli_prepare(
                    $conn,
                    "INSERT INTO retiros_anticipados
                        (alumno_id, tutor_autorizado_id, es_mayor_edad, fecha_hora, motivo, preceptor_id)
                     VALUES (?, ?, ?, ?, ?, ?)"
                );
                if ($stmtIns) {
                    mysqli_stmt_bind_param(
                        $stmtIns,
                        "iiissi",
                        $alumno_id,
                        $tutor_para_guardar,
                        $es_mayor,
                        $fecha_hora_retiro,
                        $motivo,
                        $preceptor_id
                    );
                    if (mysqli_stmt_execute($stmtIns)) {
                        $retiro_id = mysqli_insert_id($conn);
                        registrarAuditoria(
                            $conn,
                            'REGISTRAR_RETIRO',
                            'retiros_anticipados',
                            $retiro_id,
                            "Retiro anticipado alumno #$alumno_id - Motivo: $motivo"
                        );
                        $mensaje_resultado = "Retiro anticipado registrado exitosamente.";
                        $tipo_resultado = "success";
                    } else {
                        error_log("Error registrar retiro anticipado: " . mysqli_stmt_error($stmtIns));
                        $mensaje_resultado = "Ocurrió un error al registrar el retiro anticipado. Intentá nuevamente.";
                        $tipo_resultado = "error";
                    }
                    mysqli_stmt_close($stmtIns);
                }
            }
        }
    }
    }
}

// Alumnos de los cursos a cargo del preceptor (titular + reemplazos activos)
$alumnos = [];
if (count($curso_ids) > 0) {
    $placeholders = implode(',', array_fill(0, count($curso_ids), '?'));
    $types = str_repeat('i', count($curso_ids));

    $stmtAlList = mysqli_prepare(
        $conn,
        "SELECT al.id AS alumno_id, al.fecha_nacimiento, u.nombre, u.apellido, c.id AS curso_id, c.anio, c.division, c.turno
         FROM alumno_curso ac
         INNER JOIN alumnos al ON al.id = ac.alumno_id
         INNER JOIN usuarios u ON u.id = al.usuario_id
         INNER JOIN cursos c ON c.id = ac.curso_id
         WHERE ac.curso_id IN ($placeholders)
           AND ac.es_actual = 1
           AND al.estado = 'Activo'
           AND u.activo = 1
         ORDER BY u.apellido ASC, u.nombre ASC"
    );
    if ($stmtAlList) {
        mysqli_stmt_bind_param($stmtAlList, $types, ...$curso_ids);
        mysqli_stmt_execute($stmtAlList);
        $resAlList = mysqli_stmt_get_result($stmtAlList);
        $hoy = new DateTime('today');
        while ($row = mysqli_fetch_assoc($resAlList)) {
            $fnac = new DateTime($row['fecha_nacimiento']);
            $row['edad'] = $fnac->diff($hoy)->y;
            $row['es_mayor'] = $row['edad'] >= 18;
            $alumnos[] = $row;
        }
        mysqli_stmt_close($stmtAlList);
    }
}

// Mapeo de tutores autorizados vinculados SOLO a los alumnos de los cursos del preceptor
$tutores_mapeo = [];
$alumno_ids_prec = array_values(array_unique(array_map(fn($a) => (int)$a['alumno_id'], $alumnos)));
if (count($alumno_ids_prec) > 0) {
    $phAlTut = implode(',', array_fill(0, count($alumno_ids_prec), '?'));
    $typesAlTut = str_repeat('i', count($alumno_ids_prec));
    $stmtTutMap = mysqli_prepare(
        $conn,
        "SELECT at.alumno_id, t.id AS tutor_id, tu.nombre AS tutor_nombre, tu.apellido AS tutor_apellido, tu.dni AS tutor_dni, at.parentesco
         FROM alumno_tutor at
         INNER JOIN tutores t ON at.tutor_id = t.id
         INNER JOIN usuarios tu ON t.usuario_id = tu.id
         WHERE at.alumno_id IN ($phAlTut)
           AND at.autorizado_retiro = 1
           AND tu.activo = 1"
    );
    if ($stmtTutMap) {
        mysqli_stmt_bind_param($stmtTutMap, $typesAlTut, ...$alumno_ids_prec);
        mysqli_stmt_execute($stmtTutMap);
        $res_tutores = mysqli_stmt_get_result($stmtTutMap);
        while ($res_tutores && ($row = mysqli_fetch_assoc($res_tutores))) {
            $aid = (int)$row['alumno_id'];
            $tutores_mapeo[$aid][] = [
                'id' => (int)$row['tutor_id'],
                'nombre' => $row['tutor_apellido'] . ', ' . $row['tutor_nombre'],
                'dni' => $row['tutor_dni'],
                'parentesco' => $row['parentesco']
            ];
        }
        mysqli_stmt_close($stmtTutMap);
    }
}

$mayores_mapeo = [];
$turnos_mapeo = [];
$alumnos_retiro_js = [];
foreach ($alumnos as $al) {
    $aid = (int)$al['alumno_id'];
    $mayores_mapeo[$aid] = $al['es_mayor'];
    $turnos_mapeo[$aid] = obtenerDetalleTurno($al['turno'] ?? null);
    $alumnos_retiro_js[] = [
        'id' => $aid,
        'curso_id' => (int)$al['curso_id'],
        'label' => $al['apellido'] . ', ' . $al['nombre'] . ' (' . formatearCurso($al['anio'], $al['division'], false) . ' · ' . ($al['turno'] ?? 'Mañana') . ' - ' . ($al['es_mayor'] ? 'Mayor de edad' : 'Menor de edad') . ')',
    ];
}

$rangoGeneralCursada = obtenerDetalleTurno(null);
$horaActualDef = date('H:i');
if ($horaActualDef < $rangoGeneralCursada['min'] || $horaActualDef > $rangoGeneralCursada['max']) {
    $horaActualDef = $rangoGeneralCursada['min'];
}

// Búsqueda bajo demanda de retiros anticipados (no carga el historial al entrar)
$buscarRetiro = trim($_GET['buscar_retiro'] ?? '');
$fechaRetiroRaw = trim($_GET['fecha_retiro'] ?? '');
$fechaRetiro = esFechaValida($fechaRetiroRaw) ? $fechaRetiroRaw : '';
$verRetirosHoy = isset($_GET['ver_hoy']) && $_GET['ver_hoy'] === '1';
$debeCargarRetiros = ($buscarRetiro !== '' || $fechaRetiro !== '' || $verRetirosHoy);

$totalRetirosHoy = 0;
$stmtCntHoy = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM retiros_anticipados WHERE DATE(fecha_hora) = CURDATE() AND preceptor_id = ?");
if ($stmtCntHoy) {
    mysqli_stmt_bind_param($stmtCntHoy, "i", $preceptor_id);
    mysqli_stmt_execute($stmtCntHoy);
    $rCH = mysqli_stmt_get_result($stmtCntHoy);
    $totalRetirosHoy = (int)(mysqli_fetch_assoc($rCH)['total'] ?? 0);
    mysqli_stmt_close($stmtCntHoy);
}

$retiros_hoy = [];
if ($debeCargarRetiros) {
    $whereRet = " WHERE r.preceptor_id = ? ";
    $typesRet = "i";
    $paramsRet = [$preceptor_id];

    if ($fechaRetiro !== '') {
        $whereRet .= " AND DATE(r.fecha_hora) = ? ";
        $typesRet .= "s";
        $paramsRet[] = $fechaRetiro;
    } elseif ($verRetirosHoy && $buscarRetiro === '') {
        $whereRet .= " AND DATE(r.fecha_hora) = CURDATE() ";
    }
    if ($buscarRetiro !== '') {
        $whereRet .= " AND (u.nombre LIKE ? OR u.apellido LIKE ? OR r.motivo LIKE ? OR tu.nombre LIKE ? OR tu.apellido LIKE ?) ";
        $likeR = '%' . $buscarRetiro . '%';
        array_push($paramsRet, $likeR, $likeR, $likeR, $likeR, $likeR);
        $typesRet .= "sssss";
    }

    $stmtHoy = mysqli_prepare(
        $conn,
        "SELECT
            r.id, r.fecha_hora, r.motivo, r.es_mayor_edad,
            u.nombre AS alumno_nombre, u.apellido AS alumno_apellido,
            c.anio, c.division,
            tu.nombre AS tutor_nombre, tu.apellido AS tutor_apellido,
            at.parentesco
         FROM retiros_anticipados r
         INNER JOIN alumnos al ON r.alumno_id = al.id
         INNER JOIN usuarios u ON al.usuario_id = u.id
         LEFT JOIN alumno_curso ac ON ac.alumno_id = al.id AND ac.es_actual = 1
         LEFT JOIN cursos c ON c.id = ac.curso_id
         LEFT JOIN tutores t ON r.tutor_autorizado_id = t.id
         LEFT JOIN usuarios tu ON t.usuario_id = tu.id
         LEFT JOIN alumno_tutor at ON at.alumno_id = r.alumno_id AND at.tutor_id = r.tutor_autorizado_id
         $whereRet
         ORDER BY r.fecha_hora DESC
         LIMIT 30"
    );
    if ($stmtHoy) {
        mysqli_stmt_bind_param($stmtHoy, $typesRet, ...$paramsRet);
        mysqli_stmt_execute($stmtHoy);
        $resHoy = mysqli_stmt_get_result($stmtHoy);
        while ($row = mysqli_fetch_assoc($resHoy)) {
            $retiros_hoy[] = $row;
        }
        mysqli_stmt_close($stmtHoy);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>GEdeCon - Registrar Retiros Anticipados</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <link rel="stylesheet" href="../css/preceptor_retiros.css?v=20261218a">
</head>
<body>
    <div class="container">
        <?php include("../includes/sidebar_preceptor.php"); ?>

        <div class="main">
            <div class="page-header">
                <h1>Retiros Anticipados</h1>
            </div>

            <?php if (!empty($mensaje_resultado)): ?>
                <div class="alert-box alert-<?php echo htmlspecialchars($tipo_resultado, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo htmlspecialchars($mensaje_resultado, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <div class="retiros-layout">
                <div class="card form-card">
                    <h2>Registrar Retiro</h2>

                    <form method="POST" id="formRetiro" onsubmit="return confirm('¿Confirmás registrar este retiro anticipado?');">
                        <?php echo csrfField(); ?>
                        <div class="form-group">
                            <label for="filtro_curso_retiro">Filtrar por Curso:</label>
                            <select id="filtro_curso_retiro" onchange="filtrarAlumnosPorCurso()">
                                <?php if (count($cursos_preceptor) === 0): ?>
                                    <option value="">Sin cursos asignados</option>
                                <?php elseif (count($cursos_preceptor) > 1): ?>
                                    <option value="">Todos mis cursos (<?php echo count($cursos_preceptor); ?>)</option>
                                <?php endif; ?>
                                <?php foreach ($cursos_preceptor as $cp): ?>
                                    <option value="<?php echo (int)$cp['id']; ?>">
                                        <?php echo formatearCursoHtml($cp['anio'], $cp['division']) . ' - ' . htmlspecialchars($cp['especialidad'], ENT_QUOTES, 'UTF-8') . ' (' . htmlspecialchars($cp['turno'] ?? 'Mañana', ENT_QUOTES, 'UTF-8') . ')'; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="alumno_id">Seleccionar Alumno:</label>
                            <select name="alumno_id" id="alumno_id" required onchange="actualizarTutores()">
                                <option value="">Seleccionar Alumno...</option>
                                <?php foreach ($alumnos as $al): ?>
                                    <option value="<?php echo (int)$al['alumno_id']; ?>" data-curso-id="<?php echo (int)$al['curso_id']; ?>">
                                        <?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                        (<?php echo formatearCursoHtml($al['anio'], $al['division'], false); ?> · <?php echo htmlspecialchars($al['turno'] ?? 'Mañana', ENT_QUOTES, 'UTF-8'); ?> - <?php echo $al['es_mayor'] ? 'Mayor de edad' : 'Menor de edad'; ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="tutor_id">Tutor:</label>
                            <select name="tutor_id" id="tutor_id" required disabled>
                                <option value="">Primero selecciona un alumno...</option>
                            </select>
                            <span class="help-text" id="tutor-help" style="display:none;"></span>
                        </div>

                        <div class="form-group">
                            <label for="hora_retiro">Hora de Retiro:</label>
                            <input
                                type="time"
                                name="hora_retiro"
                                id="hora_retiro"
                                value="<?php echo htmlspecialchars($horaActualDef, ENT_QUOTES, 'UTF-8'); ?>"
                                min="<?php echo htmlspecialchars($rangoGeneralCursada['min'], ENT_QUOTES, 'UTF-8'); ?>"
                                max="<?php echo htmlspecialchars($rangoGeneralCursada['max'], ENT_QUOTES, 'UTF-8'); ?>"
                                required
                            >
                            <span class="help-text" id="hora-help" style="display:block; margin-top:4px; color:var(--muted); font-size:0.82rem;">Horario habilitado de cursada: <?php echo htmlspecialchars($rangoGeneralCursada['nombre'] . ' (' . $rangoGeneralCursada['rango'] . ')', ENT_QUOTES, 'UTF-8'); ?>.</span>
                        </div>

                        <div class="form-group">
                            <label for="motivo">Motivo del Retiro:</label>
                            <input type="text" name="motivo" id="motivo" maxlength="255" placeholder="Ej: Turno médico, Trámite familiar, Descompuesto..." required autocomplete="off">
                        </div>

                        <button type="submit" name="registrar_retiro" class="btn-submit">
                            Registrar Retiro
                        </button>
                    </form>
                </div>

                <div class="card table-card">
                    <h2>Consultar Retiros</h2>
                    <form method="GET" class="filter-grid" style="margin-bottom:16px;">
                        <div>
                            <label for="buscar_retiro">Alumno, tutor o motivo</label>
                            <input type="text" id="buscar_retiro" name="buscar_retiro" placeholder="Buscar..." value="<?php echo htmlspecialchars($buscarRetiro, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                        </div>
                        <div>
                            <label for="fecha_retiro">Fecha</label>
                            <input type="date" id="fecha_retiro" name="fecha_retiro" value="<?php echo htmlspecialchars($fechaRetiro, ENT_QUOTES, 'UTF-8'); ?>" min="<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                        </div>
                        <div class="filter-buttons">
                            <button type="submit" class="btn">Buscar</button>
                            <a href="retiros.php?ver_hoy=1" class="btn-secondary">Hoy (<?php echo $totalRetirosHoy; ?>)</a>
                            <?php if ($debeCargarRetiros): ?>
                                <a href="retiros.php" class="btn-secondary">Limpiar</a>
                            <?php endif; ?>
                        </div>
                    </form>
                    <?php if (!$debeCargarRetiros): ?>
                        <p style="margin:12px 0 0; color:var(--muted); text-align:center; font-size:0.92rem;">
                            Buscá por alumno/fecha o tocá <strong>Hoy (<?php echo $totalRetirosHoy; ?>)</strong> para consultar los retiros registrados.
                        </p>
                    <?php else: ?>
                    <div class="table-container">
                        <table class="retiros-table">
                            <thead>
                                <tr>
                                    <th>Fecha / Hora</th>
                                    <th>Alumno</th>
                                    <th>Retira / Condición</th>
                                    <th>Motivo</th>
                                    <th>Comprobante</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (count($retiros_hoy) > 0): ?>
                                    <?php foreach ($retiros_hoy as $row): ?>
                                        <tr>
                                            <td class="cell-time"><?php echo date('d/m/Y H:i', strtotime($row['fecha_hora'])); ?></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($row['alumno_apellido'] . ', ' . $row['alumno_nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                                <div class="cell-subtext">
                                                    <?php echo $row['anio'] !== null ? formatearCursoHtml($row['anio'], $row['division']) : 'Sin curso'; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <?php if (!empty($row['tutor_apellido'])): ?>
                                                    <?php echo htmlspecialchars($row['tutor_apellido'] . ', ' . $row['tutor_nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                                    <div class="parentesco-badge"><?php echo htmlspecialchars($row['parentesco'] ?? 'Tutor', ENT_QUOTES, 'UTF-8'); ?></div>
                                                <?php else: ?>
                                                    <strong>Retiro propio</strong>
                                                    <div class="parentesco-badge">Mayor de edad</div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="cell-motivo"><?php echo htmlspecialchars($row['motivo'], ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td>
                                                <a href="comprobante_retiro.php?id=<?php echo (int)$row['id']; ?>" target="_blank" rel="noopener" class="btn-small">Comprobante</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" class="empty-table">No se encontraron retiros con los filtros aplicados.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <script>
    const tutoresMapeo = <?php echo json_encode($tutores_mapeo); ?>;
    const mayoresMapeo = <?php echo json_encode($mayores_mapeo); ?>;
    const turnosMapeo = <?php echo json_encode($turnos_mapeo); ?>;
    const rangoGeneral = <?php echo json_encode($rangoGeneralCursada); ?>;
    const alumnosRetiroLista = <?php echo json_encode($alumnos_retiro_js, JSON_UNESCAPED_UNICODE); ?>;

    function filtrarAlumnosPorCurso() {
        const cursoSel = document.getElementById('filtro_curso_retiro');
        const alumnoSel = document.getElementById('alumno_id');
        if (!cursoSel || !alumnoSel) return;
        const cid = cursoSel.value;
        const valorPrevio = alumnoSel.value;

        alumnoSel.innerHTML = '';
        const filtrados = cid
            ? alumnosRetiroLista.filter(a => String(a.curso_id) === String(cid))
            : alumnosRetiroLista;

        if (filtrados.length === 0) {
            alumnoSel.add(new Option('No hay alumnos activos en este curso...', ''));
        } else {
            alumnoSel.add(new Option('Seleccionar Alumno...', ''));
            filtrados.forEach(a => {
                const opt = new Option(a.label, String(a.id));
                if (valorPrevio && String(a.id) === String(valorPrevio)) {
                    opt.selected = true;
                }
                alumnoSel.add(opt);
            });
        }
        actualizarTutores();
    }

    function actualizarTutores() {
        const alumnoSelect = document.getElementById('alumno_id');
        const tutorSelect = document.getElementById('tutor_id');
        const tutorHelp = document.getElementById('tutor-help');
        const horaInput = document.getElementById('hora_retiro');
        const horaHelp = document.getElementById('hora-help');
        const alumnoId = alumnoSelect.value;

        tutorSelect.innerHTML = '';

        // Actualizar rango horario de cursada según el turno del curso del alumno
        const turnoInfo = (alumnoId && turnosMapeo[alumnoId]) ? turnosMapeo[alumnoId] : rangoGeneral;
        if (horaInput && turnoInfo) {
            horaInput.min = turnoInfo.min;
            horaInput.max = turnoInfo.max;
            if (!horaInput.value || horaInput.value < turnoInfo.min || horaInput.value > turnoInfo.max) {
                horaInput.value = turnoInfo.min;
            }
        }
        if (horaHelp && turnoInfo) {
            horaHelp.textContent = `Horario habilitado de cursada: ${turnoInfo.nombre} (${turnoInfo.rango}).`;
        }

        if (!alumnoId) {
            tutorSelect.disabled = true;
            tutorSelect.required = true;
            tutorSelect.add(new Option('Primero selecciona un alumno...', ''));
            if (tutorHelp) {
                tutorHelp.textContent = '';
                tutorHelp.style.display = 'none';
            }
            return;
        }

        const esMayor = !!mayoresMapeo[alumnoId];
        const tutoresVinculados = tutoresMapeo[alumnoId] || [];

        if (esMayor) {
            tutorSelect.disabled = false;
            tutorSelect.required = false;
            tutorSelect.add(new Option('Se retira por sus propios medios (Mayor de edad)', '0'));
            tutoresVinculados.forEach(t => {
                tutorSelect.add(new Option(`${t.nombre} (${t.parentesco} · DNI ${t.dni})`, t.id));
            });
            if (tutorHelp) {
                tutorHelp.textContent = '';
                tutorHelp.style.display = 'none';
            }
        } else if (tutoresVinculados.length > 0) {
            tutorSelect.disabled = false;
            tutorSelect.required = true;
            tutorSelect.add(new Option('Seleccionar Tutor...', ''));
            tutoresVinculados.forEach(t => {
                tutorSelect.add(new Option(`${t.nombre} (${t.parentesco} · DNI ${t.dni})`, t.id));
            });
            if (tutorHelp) {
                tutorHelp.textContent = '';
                tutorHelp.style.display = 'none';
            }
        } else {
            tutorSelect.disabled = true;
            tutorSelect.required = true;
            tutorSelect.add(new Option('Sin tutores vinculados.', ''));
            if (tutorHelp) {
                tutorHelp.textContent = 'Atención: Este alumno menor de edad no tiene tutores registrados.';
                tutorHelp.style.color = 'var(--red)';
                tutorHelp.style.display = 'block';
            }
        }
    }
    </script>
</body>
</html>
