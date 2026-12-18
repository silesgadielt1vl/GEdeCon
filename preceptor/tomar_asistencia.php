<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/auditoria_helper.php");
require_once("horarios_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Preceptor"]);
requerirPermiso($conn, 'cursos_asistencia');
asegurarEsquemaAsistencias($conn);

$preceptor_id = (int) $_SESSION['usuario_id'];
$cfgInst = obtenerConfigInstitucional($conn);
$tolMin = (int) $cfgInst['minutos_tolerancia_tarde'];
$vTardeTxt = number_format((float) $cfgInst['valor_falta_tarde'], 2, ',', '');
$vApTxt = number_format((float) $cfgInst['valor_falta_ausente_presente'], 2, ',', '');
$vAusTxt = number_format((float) $cfgInst['valor_falta_ausente'], 2, ',', '');

// Cursos autorizados para el preceptor (titular + reemplazos activos)
$cursos_preceptor = obtenerCursosDePreceptor($conn, $preceptor_id);
$curso_ids_autorizados = array_map(fn($c) => (int) $c['id'], $cursos_preceptor);

if (count($curso_ids_autorizados) === 0) {
    header("Location: cursos.php");
    exit;
}

// Obtener parámetros
$curso_materia_id = isset($_GET['curso_materia_id']) ? (int) $_GET['curso_materia_id'] : 0;
$materia_id_legacy = isset($_GET['materia_id']) ? (int) $_GET['materia_id'] : 0;
$fecha = normalizarFecha($_GET['fecha'] ?? null, date('Y-m-d'));

$placeholders = implode(',', array_fill(0, count($curso_ids_autorizados), '?'));
$typesCursos = str_repeat('i', count($curso_ids_autorizados));

// Cargar listado liviano de materias disponibles en los cursos del preceptor (sin cargar alumnos todavía)
$materias_disponibles = [];
$stmtAllM = mysqli_prepare(
    $conn,
    "SELECT cm.id AS curso_materia_id, cm.curso_id, m.nombre AS materia_nombre,
            c.anio, c.division, c.especialidad
     FROM curso_materia cm
     INNER JOIN materias m ON m.id = cm.materia_id
     INNER JOIN cursos c ON c.id = cm.curso_id
     WHERE cm.curso_id IN ($placeholders)
       AND cm.activo = 1
       AND m.activo = 1
     ORDER BY c.anio ASC, c.division ASC, m.nombre ASC"
);
if ($stmtAllM) {
    mysqli_stmt_bind_param($stmtAllM, $typesCursos, ...$curso_ids_autorizados);
    mysqli_stmt_execute($stmtAllM);
    $rAllM = mysqli_stmt_get_result($stmtAllM);
    while ($rAllM && ($rowM = mysqli_fetch_assoc($rAllM))) {
        $materias_disponibles[] = $rowM;
    }
    mysqli_stmt_close($stmtAllM);
}

// Resolver legacy solo si se pasó explícitamente materia_id; si no se eligió ninguna materia, NO cargar alumnos de una
if ($curso_materia_id <= 0 && $materia_id_legacy > 0) {
    $stmtRes = mysqli_prepare(
        $conn,
        "SELECT id FROM curso_materia WHERE materia_id = ? AND curso_id IN ($placeholders) AND activo = 1 LIMIT 1"
    );
    if ($stmtRes) {
        $params = array_merge([$materia_id_legacy], $curso_ids_autorizados);
        mysqli_stmt_bind_param($stmtRes, 'i' . $typesCursos, ...$params);
        mysqli_stmt_execute($stmtRes);
        $r = mysqli_stmt_get_result($stmtRes);
        if ($row = mysqli_fetch_assoc($r)) {
            $curso_materia_id = (int) $row['id'];
        }
        mysqli_stmt_close($stmtRes);
    }
}

$materia_info = null;
if ($curso_materia_id > 0) {
    // Obtener información de la materia y validar que pertenezca a un curso autorizado del preceptor
    $stmtInfo = mysqli_prepare(
        $conn,
        "SELECT
            cm.id AS curso_materia_id,
            cm.curso_id,
            cm.aula,
            m.id AS materia_id,
            m.nombre AS materia_nombre,
            c.anio,
            c.division,
            c.especialidad,
            c.turno
         FROM curso_materia cm
         INNER JOIN materias m ON m.id = cm.materia_id
         INNER JOIN cursos c ON c.id = cm.curso_id
         WHERE cm.id = ?
           AND cm.curso_id IN ($placeholders)
           AND cm.activo = 1
         LIMIT 1"
    );
    if ($stmtInfo) {
        $paramsInfo = array_merge([$curso_materia_id], $curso_ids_autorizados);
        mysqli_stmt_bind_param($stmtInfo, 'i' . $typesCursos, ...$paramsInfo);
        mysqli_stmt_execute($stmtInfo);
        $resInfo = mysqli_stmt_get_result($stmtInfo);
        $materia_info = mysqli_fetch_assoc($resInfo);
        mysqli_stmt_close($stmtInfo);
    }
    if (!$materia_info) {
        $curso_materia_id = 0;
    }
}

$curso_id = $materia_info ? (int) $materia_info['curso_id'] : 0;
$reemplazo_id = $curso_id > 0 ? obtenerReemplazoActivoParaCurso($conn, $preceptor_id, $curso_id) : null;

$hora_catedra_inicio = 1;
$rango_horario_texto = '';
if ($materia_info) {
    // Determinar bloque horario de esta materia para la fecha seleccionada (hora_inicio para guardar en BD)
    $horarios_materia = obtenerHorariosCursoMateria($conn, $curso_materia_id, $materia_info['aula'] ?? 'Aula 101');
    $dia_semana = (int) date('N', strtotime($fecha));
    $bloque_actual = $horarios_materia[0];
    foreach ($horarios_materia as $h) {
        if ($h['dia'] === $dia_semana) {
            $bloque_actual = $h;
            break;
        }
    }
    $hora_catedra_inicio = (int) $bloque_actual['hora_inicio'];
    $rango_horario_texto = obtenerRangoBloque($bloque_actual['hora_inicio'], $bloque_actual['hora_fin']);
}

// Regla institucional: solo se puede editar el mes en curso y nunca fechas futuras
$es_fecha_futura = esFechaFutura($fecha);
$es_mes_editable = esFechaEditableMesActual($fecha);
$aviso_no_laborable = obtenerAvisoFechaNoLaborable($conn, $fecha);

$mensaje_resultado = "";
$tipo_resultado = "";
$alertas_generadas_total = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar_asistencia']) && $materia_info) {
    if (!verificarCsrf()) {
        $mensaje_resultado = "Token de seguridad inválido. Volvé a intentarlo.";
        $tipo_resultado = "error";
    } elseif (!$es_mes_editable) {
        $mensaje_resultado = $es_fecha_futura
            ? "No se puede registrar asistencia en fechas futuras."
            : "El mes seleccionado ya se encuentra cerrado. Solo se permite registrar o modificar asistencias dentro del mes en curso.";
        $tipo_resultado = "error";
    } else {
        $asistencias_post = isset($_POST['asistencia']) && is_array($_POST['asistencia']) ? $_POST['asistencia'] : [];
        $minutos_post = isset($_POST['minutos_tarde']) && is_array($_POST['minutos_tarde']) ? $_POST['minutos_tarde'] : [];
        $estados_validos = ['Presente', 'Llegada Tarde', 'Ausente con Presente', 'Ausente'];

        // Pre-cargar IDs de alumnos válidos del curso para evitar manipulación (anti-IDOR)
        $alumnos_validos_curso = [];
        $stmtValAl = mysqli_prepare(
            $conn,
            "SELECT ac.alumno_id
             FROM alumno_curso ac
             INNER JOIN alumnos al ON al.id = ac.alumno_id AND al.estado = 'Activo'
             INNER JOIN usuarios u ON u.id = al.usuario_id AND u.activo = 1
             WHERE ac.curso_id = ? AND ac.es_actual = 1"
        );
        if ($stmtValAl) {
            mysqli_stmt_bind_param($stmtValAl, "i", $curso_id);
            mysqli_stmt_execute($stmtValAl);
            $resValAl = mysqli_stmt_get_result($stmtValAl);
            while ($rva = mysqli_fetch_assoc($resValAl)) {
                $alumnos_validos_curso[(int) $rva['alumno_id']] = true;
            }
            mysqli_stmt_close($stmtValAl);
        }

        mysqli_begin_transaction($conn);
        $guardado_exitoso = true;
        $error_detalle = "";
        $total_guardados = 0;

        try {
            $stmtUpsert = mysqli_prepare(
                $conn,
                "INSERT INTO asistencias
                    (alumno_id, curso_id, curso_materia_id, fecha, hora_catedra, estado, valor_falta, minutos_tarde, registrado_por_usuario_id, reemplazo_id, fecha_registro)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                 ON DUPLICATE KEY UPDATE
                    hora_catedra = VALUES(hora_catedra),
                    estado = VALUES(estado),
                    valor_falta = VALUES(valor_falta),
                    minutos_tarde = VALUES(minutos_tarde),
                    justificada = IF(VALUES(estado) = 'Presente', 0, justificada),
                    certificado_id = IF(VALUES(estado) = 'Presente', NULL, certificado_id),
                    registrado_por_usuario_id = VALUES(registrado_por_usuario_id),
                    reemplazo_id = VALUES(reemplazo_id),
                    fecha_registro = NOW()"
            );

            if (!$stmtUpsert) {
                throw new Exception("No se pudo preparar la consulta de guardado.");
            }

            foreach ($asistencias_post as $alumno_id_raw => $estado_raw) {
                $alumno_id = (int) $alumno_id_raw;
                if ($alumno_id <= 0 || !isset($alumnos_validos_curso[$alumno_id])) {
                    continue;
                }

                $estado = in_array($estado_raw, $estados_validos, true) ? $estado_raw : 'Presente';
                $minutos_val = null;
                if ($estado === 'Llegada Tarde' && isset($minutos_post[$alumno_id_raw]) && $minutos_post[$alumno_id_raw] !== '') {
                    $minCand = (int) $minutos_post[$alumno_id_raw];
                    $minutos_val = $minCand > 0 ? min(180, $minCand) : null;
                }

                // Aplicar regla de tolerancia de minutos si se especificaron minutos de demora en Llegada Tarde
                if ($estado === 'Llegada Tarde' && $minutos_val !== null && $minutos_val > 0) {
                    $estado = resolverEstadoPorDemora($estado, $minutos_val, $cfgInst);
                }

                // Calcular valor de falta según configuración institucional vigente
                $valor_falta = calcularValorFalta($estado, false, $cfgInst);

                mysqli_stmt_bind_param(
                    $stmtUpsert,
                    "iiisisdiii",
                    $alumno_id,
                    $curso_id,
                    $curso_materia_id,
                    $fecha,
                    $hora_catedra_inicio,
                    $estado,
                    $valor_falta,
                    $minutos_val,
                    $preceptor_id,
                    $reemplazo_id
                );

                if (!mysqli_stmt_execute($stmtUpsert)) {
                    throw new Exception(mysqli_stmt_error($stmtUpsert));
                }

                $total_guardados++;

                // Evaluar alertas automáticas (Llegada Tarde, 10, 20, 28 faltas)
                $nuevasAlertas = evaluarYGenerarAlertas($conn, $alumno_id, $estado, $fecha);
                if (count($nuevasAlertas) > 0) {
                    $alertas_generadas_total = array_merge($alertas_generadas_total, $nuevasAlertas);
                }
            }

            mysqli_stmt_close($stmtUpsert);

            $detalleLog = sprintf(
                "Asistencia registrada por materia: %s (%s) - Fecha %s - %d alumno(s)%s",
                $materia_info['materia_nombre'],
                formatearCurso($materia_info['anio'], $materia_info['division']),
                $fecha,
                $total_guardados,
                $reemplazo_id ? " [Reemplazo #$reemplazo_id]" : ""
            );
            registrarAuditoria($conn, 'TOMAR_ASISTENCIA', 'asistencias', $curso_materia_id, $detalleLog);

            mysqli_commit($conn);
        } catch (Exception $e) {
            mysqli_rollback($conn);
            $guardado_exitoso = false;
            $error_detalle = $e->getMessage();
        }

        if ($guardado_exitoso) {
            $mensaje_resultado = "Asistencia guardada exitosamente para " . $materia_info['materia_nombre'] . ".";
            if (count($alertas_generadas_total) > 0) {
                $mensaje_resultado .= " Se generaron alertas automáticas (" . implode(', ', array_unique($alertas_generadas_total)) . ").";
            }
            $tipo_resultado = "success";
        } else {
            error_log("Error al guardar asistencia (preceptor/tomar_asistencia.php): " . $error_detalle);
            $mensaje_resultado = "Ocurrió un error al guardar la asistencia. Intentá nuevamente.";
            $tipo_resultado = "error";
        }
    }
}

// Listado de alumnos activos y asistencias cargadas: SOLO cuando se eligió una materia
$alumnos = [];
$asistencias_cargadas = [];
$minutos_cargados = [];

if ($materia_info && $curso_id > 0) {
    $stmtAl = mysqli_prepare(
        $conn,
        "SELECT al.id AS alumno_id, al.legajo, u.nombre, u.apellido
         FROM alumno_curso ac
         INNER JOIN alumnos al ON al.id = ac.alumno_id
         INNER JOIN usuarios u ON u.id = al.usuario_id
         WHERE ac.curso_id = ?
           AND ac.es_actual = 1
           AND al.estado = 'Activo'
           AND u.activo = 1
         ORDER BY u.apellido ASC, u.nombre ASC"
    );
    if ($stmtAl) {
        mysqli_stmt_bind_param($stmtAl, "i", $curso_id);
        mysqli_stmt_execute($stmtAl);
        $resAl = mysqli_stmt_get_result($stmtAl);
        while ($row = mysqli_fetch_assoc($resAl)) {
            $alumnos[] = $row;
        }
        mysqli_stmt_close($stmtAl);
    }

    $stmtCar = mysqli_prepare(
        $conn,
        "SELECT alumno_id, estado, minutos_tarde
         FROM asistencias
         WHERE curso_materia_id = ?
           AND fecha = ?"
    );
    if ($stmtCar) {
        mysqli_stmt_bind_param($stmtCar, "is", $curso_materia_id, $fecha);
        mysqli_stmt_execute($stmtCar);
        $resCar = mysqli_stmt_get_result($stmtCar);
        while ($row = mysqli_fetch_assoc($resCar)) {
            $asistencias_cargadas[(int) $row['alumno_id']] = $row['estado'];
            $minutos_cargados[(int) $row['alumno_id']] = $row['minutos_tarde'];
        }
        mysqli_stmt_close($stmtCar);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>GEdeCon - Registrar Asistencia</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <link rel="stylesheet" href="../css/preceptor_asistencia.css?v=20261218a">
    <style>
        .minutos-input {
            width: 72px !important;
            padding: 6px 8px !important;
            margin-bottom: 0 !important;
            text-align: center;
            font-size: 13px;
        }
        .cell-minutos {
            text-align: center;
            width: 110px;
        }
        .btn-status:disabled,
        .btn-save-asistencia:disabled {
            opacity: 0.55;
            cursor: not-allowed;
        }
        @media (max-width: 768px) {
            .minutos-input {
                width: 100% !important;
                min-height: 42px;
                font-size: 16px;
                padding: 8px 12px !important;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <?php include("../includes/sidebar_preceptor.php"); ?>

        <div class="main">
            <?php if ($materia_info): ?>
            <div class="materia-header-card">
                <div class="materia-info-primary">
                    <h1><?php echo htmlspecialchars($materia_info['materia_nombre'], ENT_QUOTES, 'UTF-8'); ?></h1>
                    <p class="materia-curso">
                        <?php echo formatearCursoHtml($materia_info['anio'], $materia_info['division']); ?> -
                        <?php echo htmlspecialchars($materia_info['especialidad'], ENT_QUOTES, 'UTF-8'); ?>
                        <?php if ($reemplazo_id): ?>
                                · <strong style="color:#b45309;">En cobertura de reemplazo</strong>
                        <?php endif; ?>
                    </p>
                </div>
                <div class="materia-info-secondary">
                    <span class="materia-date"><?php echo date('d/m/Y', strtotime($fecha)); ?></span>
                    <span class="materia-time">Bloque de materia: <?php echo htmlspecialchars($rango_horario_texto, ENT_QUOTES, 'UTF-8'); ?></span>
                </div>
            </div>
            <?php else: ?>
            <div class="page-header">
                <h1>Tomar Asistencia por Materia</h1>
            </div>
            <?php endif; ?>

            <?php if ($aviso_no_laborable !== null): ?>
                    <div class="alert-warning">
                        <strong>Atención:</strong> <?php echo htmlspecialchars($aviso_no_laborable, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
            <?php endif; ?>

            <?php if (!$es_mes_editable): ?>
                    <div class="alert-warning">
                        <?php if ($es_fecha_futura): ?>
                                <strong>Fecha futura (solo lectura):</strong> No se puede registrar asistencia para una fecha posterior a hoy (<?php echo date('d/m/Y'); ?>).
                        <?php else: ?>
                                <strong>Mes cerrado (solo lectura):</strong> La fecha <?php echo date('d/m/Y', strtotime($fecha)); ?> no corresponde al mes en curso (<?php echo date('m/Y'); ?>). Los registros cerrados no pueden modificarse.
                        <?php endif; ?>
                    </div>
            <?php endif; ?>

            <?php if (!empty($mensaje_resultado)): ?>
                    <div class="alert-box alert-<?php echo htmlspecialchars($tipo_resultado, ENT_QUOTES, 'UTF-8'); ?>">
                        <?php echo htmlspecialchars($mensaje_resultado, ENT_QUOTES, 'UTF-8'); ?>
                    </div>
            <?php endif; ?>

            <!-- Panel de Controles: Cambiar Materia, Fecha y Buscador -->
            <div class="card panel-controles">
                <div class="controles-asistencia">
                    <div class="control-select">
                        <label for="select-materia">Curso y Materia:</label>
                        <select id="select-materia" onchange="cambiarParametros()">
                            <option value="0">— Seleccioná un curso y materia —</option>
                            <?php foreach ($materias_disponibles as $mc): ?>
                                    <option value="<?php echo (int) $mc['curso_materia_id']; ?>" <?php echo (int) $mc['curso_materia_id'] === $curso_materia_id ? 'selected' : ''; ?>>
                                        <?php echo formatearCursoHtml($mc['anio'], $mc['division']) . ' (' . htmlspecialchars($mc['especialidad'], ENT_QUOTES, 'UTF-8') . ') — ' . htmlspecialchars($mc['materia_nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="control-date">
                        <label for="input-fecha">Fecha:</label>
                        <input type="date" id="input-fecha" value="<?php echo htmlspecialchars($fecha, ENT_QUOTES, 'UTF-8'); ?>" min="<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>" onchange="cambiarParametros()">
                    </div>
                    <?php if ($materia_info): ?>
                    <div class="control-search">
                        <label for="alumno-search">Buscar Alumno:</label>
                        <input type="text" id="alumno-search" placeholder="Buscar por apellido o nombre..." autocomplete="off">
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!$materia_info): ?>
                <div class="card" style="text-align:center; padding:34px 20px;">
                    <p style="margin:0; color:var(--muted); font-size:0.95rem;">
                        Seleccioná un <strong>Curso y Materia</strong> arriba (o elegí uno desde <a href="cursos.php">Cursos</a>) para cargar la lista de alumnos.
                    </p>
                </div>
            <?php else: ?>

            <!-- Resumen en tiempo real -->
            <div class="resumen-grid">
                <div class="resumen-card res-presente">
                    <span class="res-count" id="count-presente">0</span>
                    <span class="res-label">Presentes (0,00)</span>
                </div>
                <div class="resumen-card res-tarde">
                    <span class="res-count" id="count-tarde">0</span>
                    <span class="res-label">Llegadas Tarde (<?php echo $vTardeTxt; ?>)</span>
                </div>
                <div class="resumen-card res-ausente-p">
                    <span class="res-count" id="count-ausente-p">0</span>
                    <span class="res-label">Ausente c/ Pres. (<?php echo $vApTxt; ?>)</span>
                </div>
                <div class="resumen-card res-ausente">
                    <span class="res-count" id="count-ausente">0</span>
                    <span class="res-label">Ausentes (<?php echo $vAusTxt; ?>)</span>
                </div>
            </div>

            <form id="formAsistencia" method="POST">
                <?php echo csrfField(); ?>
                <?php if ($es_mes_editable && count($alumnos) > 0): ?>
                        <div style="display:flex; justify-content:flex-end; margin-bottom:12px;">
                            <button type="button" id="btnTodosPresentes" class="btn-secondary" style="padding:8px 14px; font-size:0.84rem;">Marcar todos Presentes</button>
                        </div>
                <?php endif; ?>
                <div class="card list-alumnos-card">
                    <div class="table-container asist-responsive-table">
                        <table class="alumnos-table">
                            <thead>
                                <tr>
                                    <th>Alumno</th>
                                    <th class="cell-minutos">Demora (min)</th>
                                    <th class="actions-header">Estado de Asistencia</th>
                                </tr>
                            </thead>
                            <tbody id="alumnos-list">
                                <?php if (count($alumnos) > 0): ?>
                                        <?php foreach ($alumnos as $al): ?>
                                                <?php

                                                $aid = (int) $al['alumno_id'];
                                                $estado_cargado = $asistencias_cargadas[$aid] ?? 'Presente';
                                                $min_cargado = $minutos_cargados[$aid] ?? '';
                                                $puede_editar_min = $es_mes_editable && ($estado_cargado === 'Llegada Tarde');
                                                ?>
                                                <tr class="alumno-row" data-search="<?php echo htmlspecialchars(mb_strtolower($al['apellido'] . ' ' . $al['nombre'], 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>">
                                                    <td class="cell-nombre">
                                                        <strong><?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                                        <span class="asist-mobile-badge" id="badge-prec-<?php echo $aid; ?>" data-estado="<?php echo htmlspecialchars($estado_cargado, ENT_QUOTES, 'UTF-8'); ?>">
                                                            <?php echo htmlspecialchars($estado_cargado, ENT_QUOTES, 'UTF-8'); ?>
                                                        </span>
                                                    </td>
                                                    <td class="cell-minutos" data-label="Demora (min — solo Llegada Tarde)">
                                                        <input
                                                            type="number"
                                                            min="1"
                                                            max="180"
                                                            class="minutos-input"
                                                            name="minutos_tarde[<?php echo $aid; ?>]"
                                                            id="min-<?php echo $aid; ?>"
                                                            data-alumno-id="<?php echo $aid; ?>"
                                                            placeholder="<?php echo $puede_editar_min ? 'Ej: 10' : '—'; ?>"
                                                            value="<?php echo $estado_cargado === 'Llegada Tarde' ? htmlspecialchars((string) $min_cargado, ENT_QUOTES, 'UTF-8') : ''; ?>"
                                                            <?php echo !$puede_editar_min ? 'disabled' : ''; ?>
                                                        >
                                                    </td>
                                                    <td class="cell-actions" data-label="Estado de Asistencia (P · T · AP · A)">
                                                        <input type="hidden" name="asistencia[<?php echo $aid; ?>]" id="input-<?php echo $aid; ?>" value="<?php echo htmlspecialchars($estado_cargado, ENT_QUOTES, 'UTF-8'); ?>">

                                                        <div class="btn-group-asistencia" role="group" aria-label="Estado de asistencia de <?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?>" data-alumno-id="<?php echo $aid; ?>">
                                                            <button type="button" class="btn-status status-presente <?php echo $estado_cargado === 'Presente' ? 'active' : ''; ?>" data-status="Presente" title="Presente (0,00)" aria-label="Presente" aria-pressed="<?php echo $estado_cargado === 'Presente' ? 'true' : 'false'; ?>" <?php echo !$es_mes_editable ? 'disabled' : ''; ?>>P</button>
                                                            <button type="button" class="btn-status status-tarde <?php echo $estado_cargado === 'Llegada Tarde' ? 'active' : ''; ?>" data-status="Llegada Tarde" title="Llegada Tarde hasta <?php echo $tolMin; ?> min (<?php echo $vTardeTxt; ?>)" aria-label="Llegada Tarde" aria-pressed="<?php echo $estado_cargado === 'Llegada Tarde' ? 'true' : 'false'; ?>" <?php echo !$es_mes_editable ? 'disabled' : ''; ?>>T</button>
                                                            <button type="button" class="btn-status status-ausente-p <?php echo $estado_cargado === 'Ausente con Presente' ? 'active' : ''; ?>" data-status="Ausente con Presente" title="Ausente con Presente más de <?php echo $tolMin; ?> min (<?php echo $vApTxt; ?>)" aria-label="Ausente con Presente" aria-pressed="<?php echo $estado_cargado === 'Ausente con Presente' ? 'true' : 'false'; ?>" <?php echo !$es_mes_editable ? 'disabled' : ''; ?>>AP</button>
                                                            <button type="button" class="btn-status status-ausente <?php echo $estado_cargado === 'Ausente' ? 'active' : ''; ?>" data-status="Ausente" title="Ausente (<?php echo $vAusTxt; ?>)" aria-label="Ausente" aria-pressed="<?php echo $estado_cargado === 'Ausente' ? 'true' : 'false'; ?>" <?php echo !$es_mes_editable ? 'disabled' : ''; ?>>A</button>
                                                        </div>
                                                    </td>
                                                </tr>
                                        <?php endforeach; ?>
                                        <tr id="sinResultadosAlumnoPrec" style="display:none;">
                                            <td colspan="3" class="empty-table">No se encontraron alumnos que coincidan con la búsqueda.</td>
                                        </tr>
                                <?php else: ?>
                                        <tr>
                                            <td colspan="3" class="empty-table">No hay alumnos activos inscritos en este curso.</td>
                                        </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <?php if (count($alumnos) > 0 && $es_mes_editable): ?>
                        <div class="form-submit-container">
                            <button type="button" class="btn-save-asistencia" id="btnConfirmarGuardar">
                                Guardar Asistencia de la Materia
                            </button>
                        </div>
                <?php endif; ?>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($materia_info): ?>
    <div class="modal-overlay" id="confirmModal" role="dialog" aria-modal="true" aria-labelledby="confirmModalTitle">
        <div class="modal-card">
            <h3 id="confirmModalTitle">¿Confirmar registro de asistencia?</h3>
            <p>Se guardará la asistencia de <strong><?php echo htmlspecialchars($materia_info['materia_nombre'], ENT_QUOTES, 'UTF-8'); ?></strong> para la fecha <strong><?php echo date('d/m/Y', strtotime($fecha)); ?></strong>.</p>

            <div class="modal-summary">
                <div class="summary-item"><span class="sum-dot" style="background:var(--green);"></span> Presentes: <strong id="modal-presente">0</strong></div>
                <div class="summary-item"><span class="sum-dot" style="background:var(--orange);"></span> Tardes (<?php echo $vTardeTxt; ?>): <strong id="modal-tarde">0</strong></div>
                <div class="summary-item"><span class="sum-dot" style="background:var(--primary);"></span> Ausentes c/ Pres. (<?php echo $vApTxt; ?>): <strong id="modal-ausente-p">0</strong></div>
                <div class="summary-item"><span class="sum-dot" style="background:var(--red);"></span> Ausentes (<?php echo $vAusTxt; ?>): <strong id="modal-ausente">0</strong></div>
            </div>

            <div class="modal-actions">
                <button type="button" class="modal-btn btn-cancel" id="btnModalCancelar">Cancelar</button>
                <button type="button" class="modal-btn btn-confirm" id="btnModalConfirmar">Sí, Guardar</button>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <script>
    function cambiarParametros() {
        const selectMateria = document.getElementById('select-materia');
        const inputFecha = document.getElementById('input-fecha');
        if (!inputFecha || !inputFecha.value || !/^\d{4}-\d{2}-\d{2}$/.test(inputFecha.value)) {
            return;
        }
        if (!inputFecha.checkValidity() || (inputFecha.min && inputFecha.value < inputFecha.min) || (inputFecha.max && inputFecha.value > inputFecha.max)) {
            inputFecha.reportValidity();
            return;
        }
        if (!selectMateria || !selectMateria.value || selectMateria.value === '0') {
            window.location.href = `tomar_asistencia.php?fecha=${encodeURIComponent(inputFecha.value)}`;
            return;
        }
        window.location.href = `tomar_asistencia.php?curso_materia_id=${encodeURIComponent(selectMateria.value)}&fecha=${encodeURIComponent(inputFecha.value)}`;
    }

    let formDirty = false;

    const esMesEditable = <?php echo $es_mes_editable ? 'true' : 'false'; ?>;

    function sincronizarMinutosAlumno(alumnoId, status) {
        const minInput = document.getElementById(`min-${alumnoId}`);
        if (!minInput) return;
        const habilitar = esMesEditable && status === 'Llegada Tarde';
        minInput.disabled = !habilitar;
        minInput.placeholder = habilitar ? 'Ej: 10' : '—';
        if (!habilitar) {
            minInput.value = '';
        }
    }

    function seleccionarEstadoAlumno(alumnoId, status) {
        const group = document.querySelector(`.btn-group-asistencia[data-alumno-id="${alumnoId}"]`);
        if (!group) return;
        group.querySelectorAll('.btn-status').forEach(b => {
            const activo = b.getAttribute('data-status') === status;
            b.classList.toggle('active', activo);
            b.setAttribute('aria-pressed', activo ? 'true' : 'false');
        });
        const hiddenInput = document.getElementById(`input-${alumnoId}`);
        if (hiddenInput) hiddenInput.value = status;
        const badgePrec = document.getElementById(`badge-prec-${alumnoId}`);
        if (badgePrec) {
            badgePrec.textContent = status;
            badgePrec.setAttribute('data-estado', status);
        }
        sincronizarMinutosAlumno(alumnoId, status);
        formDirty = true;
        calcularResumen();
    }

    window.addEventListener('beforeunload', function(e) {
        if (!formDirty) return;
        e.preventDefault();
        e.returnValue = '';
    });

    document.addEventListener('DOMContentLoaded', function() {
        document.querySelectorAll('.btn-status').forEach(btn => {
            btn.addEventListener('click', function() {
                const alumnoId = this.parentElement.getAttribute('data-alumno-id');
                const status = this.getAttribute('data-status');
                seleccionarEstadoAlumno(alumnoId, status);
            });
        });

        // Sanitizar rango 1..180 en minutos de demora (la regla > 15 min se aplica al guardar)
        document.querySelectorAll('.minutos-input').forEach(inp => {
            inp.addEventListener('input', function() {
                const mins = parseInt(this.value, 10);
                if (!isNaN(mins) && mins > 180) {
                    this.value = '180';
                }
                formDirty = true;
            });
        });

        const searchInput = document.getElementById('alumno-search');
        const emptyRowPrec = document.getElementById('sinResultadosAlumnoPrec');
        if (searchInput) {
            searchInput.addEventListener('input', function(e) {
                const query = e.target.value.trim().toLowerCase();
                let visibles = 0;
                document.querySelectorAll('.alumno-row').forEach(row => {
                    const text = row.getAttribute('data-search') || '';
                    const ok = text.includes(query);
                    row.style.display = ok ? '' : 'none';
                    if (ok) visibles++;
                });
                if (emptyRowPrec) {
                    emptyRowPrec.style.display = visibles === 0 ? '' : 'none';
                }
            });
        }

        const btnConfirmarGuardar = document.getElementById('btnConfirmarGuardar');
        const confirmModal = document.getElementById('confirmModal');
        const btnModalCancelar = document.getElementById('btnModalCancelar');
        const btnModalConfirmar = document.getElementById('btnModalConfirmar');
        const formAsistencia = document.getElementById('formAsistencia');
        let enviandoAsistencia = false;

        function abrirConfirmModal() {
            if (!confirmModal) return;
            confirmModal.classList.add('active');
            document.body.classList.add('ged-modal-open');
            if (btnModalConfirmar) btnModalConfirmar.focus();
        }

        function cerrarConfirmModal() {
            if (!confirmModal || enviandoAsistencia) return;
            confirmModal.classList.remove('active');
            document.body.classList.remove('ged-modal-open');
            if (btnConfirmarGuardar) btnConfirmarGuardar.focus();
        }

        if (btnConfirmarGuardar) {
            btnConfirmarGuardar.addEventListener('click', function() {
                calcularResumen();
                document.getElementById('modal-presente').textContent = document.getElementById('count-presente').textContent;
                document.getElementById('modal-tarde').textContent = document.getElementById('count-tarde').textContent;
                document.getElementById('modal-ausente-p').textContent = document.getElementById('count-ausente-p').textContent;
                document.getElementById('modal-ausente').textContent = document.getElementById('count-ausente').textContent;
                abrirConfirmModal();
            });
        }

        if (btnModalCancelar) {
            btnModalCancelar.addEventListener('click', cerrarConfirmModal);
        }

        if (confirmModal) {
            confirmModal.addEventListener('click', function(ev) {
                if (ev.target === confirmModal) cerrarConfirmModal();
            });
            confirmModal.addEventListener('keydown', function(ev) {
                if (ev.key === 'Escape') {
                    cerrarConfirmModal();
                } else if (ev.key === 'Tab') {
                    const focusables = confirmModal.querySelectorAll('button:not(:disabled)');
                    if (focusables.length >= 2) {
                        const first = focusables[0];
                        const last = focusables[focusables.length - 1];
                        if (ev.shiftKey && document.activeElement === first) {
                            ev.preventDefault();
                            last.focus();
                        } else if (!ev.shiftKey && document.activeElement === last) {
                            ev.preventDefault();
                            first.focus();
                        }
                    }
                }
            });
        }

        if (btnModalConfirmar) {
            btnModalConfirmar.addEventListener('click', function() {
                if (enviandoAsistencia) return;
                enviandoAsistencia = true;
                formDirty = false;
                btnModalConfirmar.disabled = true;
                btnModalConfirmar.textContent = 'Guardando...';
                if (btnModalCancelar) btnModalCancelar.disabled = true;
                let hiddenSubmit = formAsistencia.querySelector('input[name="guardar_asistencia"]');
                if (!hiddenSubmit) {
                    hiddenSubmit = document.createElement('input');
                    hiddenSubmit.type = 'hidden';
                    hiddenSubmit.name = 'guardar_asistencia';
                    formAsistencia.appendChild(hiddenSubmit);
                }
                hiddenSubmit.value = '1';
                formAsistencia.submit();
            });
        }

        const btnTodosPresentes = document.getElementById('btnTodosPresentes');
        if (btnTodosPresentes) {
            btnTodosPresentes.addEventListener('click', function() {
                document.querySelectorAll('.btn-group-asistencia').forEach(g => {
                    const aid = g.getAttribute('data-alumno-id');
                    seleccionarEstadoAlumno(aid, 'Presente');
                    const minInp = document.getElementById(`min-${aid}`);
                    if (minInp) minInp.value = '';
                });
            });
        }

        calcularResumen();
    });

    function calcularResumen() {
        let p = 0, t = 0, ap = 0, a = 0;
        document.querySelectorAll('input[id^="input-"]').forEach(input => {
            const val = input.value;
            if (val === 'Presente') p++;
            else if (val === 'Llegada Tarde') t++;
            else if (val === 'Ausente con Presente') ap++;
            else if (val === 'Ausente') a++;
        });
        const elP = document.getElementById('count-presente');
        const elT = document.getElementById('count-tarde');
        const elAp = document.getElementById('count-ausente-p');
        const elA = document.getElementById('count-ausente');
        if (elP) elP.textContent = p;
        if (elT) elT.textContent = t;
        if (elAp) elAp.textContent = ap;
        if (elA) elA.textContent = a;
    }
    </script>
</body>
</html>
