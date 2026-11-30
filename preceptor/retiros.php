<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/auditoria_helper.php");

protegerRol(["Preceptor"]);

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

    if ($alumno_id <= 0 || $motivo === '' || !preg_match('/^\d{2}:\d{2}$/', $hora_retiro)) {
        $mensaje_resultado = "Complete todos los campos obligatorios con un formato válido.";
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
            "SELECT a.fecha_nacimiento
             FROM alumnos a
             INNER JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
             WHERE a.id = ?
               AND a.estado = 'Activo'
               AND ac.curso_id IN ($placeholdersVal)
             LIMIT 1"
        );
        $alumnoValidoCurso = false;
        $es_mayor = 0;
        if ($stmtAl) {
            mysqli_stmt_bind_param($stmtAl, $typesVal, ...$paramsVal);
            mysqli_stmt_execute($stmtAl);
            $resAl = mysqli_stmt_get_result($stmtAl);
            if ($rowAl = mysqli_fetch_assoc($resAl)) {
                $alumnoValidoCurso = true;
                $fnac = new DateTime($rowAl['fecha_nacimiento']);
                $hoy = new DateTime('today');
                $edad = $fnac->diff($hoy)->y;
                $es_mayor = ($edad >= 18) ? 1 : 0;
            }
            mysqli_stmt_close($stmtAl);
        }

        if (!$alumnoValidoCurso) {
            $mensaje_resultado = "Error: El alumno seleccionado no pertenece a tus cursos a cargo.";
            $tipo_resultado = "error";
        } else {
            $tutor_autorizado_valido = false;
            $tutor_para_guardar = null;

            if ($tutor_id > 0) {
                $stmtVal = mysqli_prepare(
                    $conn,
                    "SELECT id FROM alumno_tutor WHERE alumno_id = ? AND tutor_id = ? AND autorizado_retiro = 1 LIMIT 1"
                );
                if ($stmtVal) {
                    mysqli_stmt_bind_param($stmtVal, "ii", $alumno_id, $tutor_id);
                    mysqli_stmt_execute($stmtVal);
                    $resVal = mysqli_stmt_get_result($stmtVal);
                    if ($resVal && mysqli_num_rows($resVal) > 0) {
                        $tutor_autorizado_valido = true;
                        $tutor_para_guardar = $tutor_id;
                    }
                    mysqli_stmt_close($stmtVal);
                }
            }

            if (!$es_mayor && !$tutor_autorizado_valido) {
                registrarAuditoria(
                    $conn,
                    'RETIRO_RECHAZADO',
                    'retiros_anticipados',
                    null,
                    "Intento de retiro rechazado para alumno #$alumno_id: tutor #$tutor_id no figura autorizado en el legajo."
                );
                $mensaje_resultado = "Error: El adulto seleccionado no figura como autorizado en el legajo del alumno. Intento registrado en auditoría.";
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
                        $mensaje_resultado = "Error al registrar en la base de datos: " . mysqli_stmt_error($stmtIns);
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
        "SELECT al.id AS alumno_id, al.legajo, al.fecha_nacimiento, u.nombre, u.apellido, c.anio, c.division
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

// Mapeo de tutores autorizados por alumno (con DNI para validación en legajo - Flujo_02 / Sec_04)
$tutores_mapeo = [];
$res_tutores = mysqli_query(
    $conn,
    "SELECT at.alumno_id, t.id AS tutor_id, tu.nombre AS tutor_nombre, tu.apellido AS tutor_apellido, tu.dni AS tutor_dni, at.parentesco
     FROM alumno_tutor at
     INNER JOIN tutores t ON at.tutor_id = t.id
     INNER JOIN usuarios tu ON t.usuario_id = tu.id
     WHERE at.autorizado_retiro = 1
       AND tu.activo = 1"
);
if ($res_tutores) {
    while ($row = mysqli_fetch_assoc($res_tutores)) {
        $aid = (int)$row['alumno_id'];
        $tutores_mapeo[$aid][] = [
            'id' => (int)$row['tutor_id'],
            'nombre' => $row['tutor_apellido'] . ', ' . $row['tutor_nombre'],
            'dni' => $row['tutor_dni'],
            'parentesco' => $row['parentesco']
        ];
    }
}

$mayores_mapeo = [];
foreach ($alumnos as $al) {
    $mayores_mapeo[(int)$al['alumno_id']] = $al['es_mayor'];
}

// Retiros anticipados de hoy registrados por el preceptor
$retiros_hoy = [];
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
     WHERE DATE(r.fecha_hora) = CURDATE()
       AND r.preceptor_id = ?
     ORDER BY r.fecha_hora DESC"
);
if ($stmtHoy) {
    mysqli_stmt_bind_param($stmtHoy, "i", $preceptor_id);
    mysqli_stmt_execute($stmtHoy);
    $resHoy = mysqli_stmt_get_result($stmtHoy);
    while ($row = mysqli_fetch_assoc($resHoy)) {
        $retiros_hoy[] = $row;
    }
    mysqli_stmt_close($stmtHoy);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>GEdeCon - Registrar Retiros Anticipados</title>
    <link rel="stylesheet" href="../css/style.css?v=20261130b">
    <link rel="stylesheet" href="../css/preceptor_sidebar.css">
    <link rel="stylesheet" href="../css/preceptor_retiros.css">
</head>
<body>
    <div class="container">
        <?php include("../includes/sidebar_preceptor.php"); ?>

        <div class="main">
            <div class="page-header">
                <h1>Retiros Anticipados</h1>
                <p>Registra las salidas anticipadas de alumnos (requiere tutor autorizado para menores de 18 años)</p>
            </div>

            <?php if (!empty($mensaje_resultado)): ?>
                <div class="alert-box alert-<?php echo htmlspecialchars($tipo_resultado, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo htmlspecialchars($mensaje_resultado, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <div class="retiros-layout">
                <div class="card form-card">
                    <h2>Registrar Retiro</h2>

                    <form method="POST" id="formRetiro">
                        <?php echo csrfField(); ?>
                        <div class="form-group">
                            <label for="alumno_id">Seleccionar Alumno:</label>
                            <select name="alumno_id" id="alumno_id" required onchange="actualizarTutores()">
                                <option value="">Seleccionar Alumno...</option>
                                <?php foreach ($alumnos as $al): ?>
                                    <option value="<?php echo (int)$al['alumno_id']; ?>">
                                        <?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                        (<?php echo (int)$al['anio']; ?>°<?php echo (int)$al['division']; ?>ª - Legajo: <?php echo htmlspecialchars($al['legajo'], ENT_QUOTES, 'UTF-8'); ?> - <?php echo $al['es_mayor'] ? 'Mayor de edad' : 'Menor de edad'; ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="tutor_id">Tutor Autorizado:</label>
                            <select name="tutor_id" id="tutor_id" required disabled>
                                <option value="">Primero selecciona un alumno...</option>
                            </select>
                            <span class="help-text" id="tutor-help">Solo se listan tutores con autorización de retiro en el legajo.</span>
                        </div>

                        <div class="form-group">
                            <label for="hora_retiro">Hora de Retiro:</label>
                            <input type="time" name="hora_retiro" id="hora_retiro" value="<?php echo date('H:i'); ?>" required>
                        </div>

                        <div class="form-group">
                            <label for="motivo">Motivo del Retiro:</label>
                            <input type="text" name="motivo" id="motivo" placeholder="Ej: Turno médico, Trámite familiar, Descompuesto..." required autocomplete="off">
                        </div>

                        <button type="submit" name="registrar_retiro" class="btn-submit">
                            Registrar Retiro
                        </button>
                    </form>
                </div>

                <div class="card table-card">
                    <h2>Retiros de Hoy</h2>
                    <div class="table-container">
                        <table class="retiros-table">
                            <thead>
                                <tr>
                                    <th>Hora</th>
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
                                            <td class="cell-time"><?php echo date('H:i', strtotime($row['fecha_hora'])); ?></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($row['alumno_apellido'] . ', ' . $row['alumno_nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                                <div class="cell-subtext">
                                                    <?php echo $row['anio'] !== null ? ((int)$row['anio'] . '° ' . (int)$row['division'] . 'ª') : 'Sin curso'; ?>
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
                                        <td colspan="5" class="empty-table">No se han registrado retiros en el día de hoy.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
    const tutoresMapeo = <?php echo json_encode($tutores_mapeo); ?>;
    const mayoresMapeo = <?php echo json_encode($mayores_mapeo); ?>;

    function actualizarTutores() {
        const alumnoSelect = document.getElementById('alumno_id');
        const tutorSelect = document.getElementById('tutor_id');
        const tutorHelp = document.getElementById('tutor-help');
        const alumnoId = alumnoSelect.value;

        tutorSelect.innerHTML = '';

        if (!alumnoId) {
            tutorSelect.disabled = true;
            tutorSelect.required = true;
            tutorSelect.add(new Option('Primero selecciona un alumno...', ''));
            tutorHelp.textContent = 'Solo se listan tutores con autorización de retiro en el legajo.';
            tutorHelp.style.color = '';
            return;
        }

        const esMayor = !!mayoresMapeo[alumnoId];
        const tutoresAutorizados = tutoresMapeo[alumnoId] || [];

        if (esMayor) {
            tutorSelect.disabled = false;
            tutorSelect.required = false;
            tutorSelect.add(new Option('Se retira por sus propios medios (Mayor de edad)', '0'));
            tutoresAutorizados.forEach(t => {
                tutorSelect.add(new Option(`${t.nombre} (${t.parentesco} · DNI ${t.dni})`, t.id));
            });
            tutorHelp.textContent = 'Alumno mayor de 18 años: puede retirarse solo o acompañado por un tutor autorizado.';
            tutorHelp.style.color = 'var(--green)';
        } else if (tutoresAutorizados.length > 0) {
            tutorSelect.disabled = false;
            tutorSelect.required = true;
            tutorSelect.add(new Option('Seleccionar Tutor Autorizado...', ''));
            tutoresAutorizados.forEach(t => {
                tutorSelect.add(new Option(`${t.nombre} (${t.parentesco} · DNI ${t.dni})`, t.id));
            });
            tutorHelp.textContent = 'Alumno menor de edad: seleccione el tutor autorizado que retira.';
            tutorHelp.style.color = 'var(--green)';
        } else {
            tutorSelect.disabled = true;
            tutorSelect.required = true;
            tutorSelect.add(new Option('Sin tutores autorizados.', ''));
            tutorHelp.textContent = 'Atención: Este alumno menor de edad no tiene tutores registrados con autorización de retiro.';
            tutorHelp.style.color = 'var(--red)';
        }
    }
    </script>
</body>
</html>
