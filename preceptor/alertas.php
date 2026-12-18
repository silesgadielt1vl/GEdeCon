<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Preceptor"]);
requerirPermiso($conn, 'alertas');

$preceptor_id = (int)$_SESSION['usuario_id'];
$cfgInst = obtenerConfigInstitucional($conn);
$n1Txt = formatearNumeroFalta((float)$cfgInst['alerta_nivel_1_faltas']);
$n2Txt = formatearNumeroFalta((float)$cfgInst['alerta_nivel_2_faltas']);
$n3Txt = formatearNumeroFalta((float)$cfgInst['alerta_nivel_3_faltas']);
$mensaje_resultado = "";
$tipo_resultado = "";

// Cursos a cargo del preceptor (titular + reemplazos activos)
$cursos = obtenerCursosDePreceptor($conn, $preceptor_id);
$curso_ids = array_map(fn($c) => (int)$c['id'], $cursos);

// Acción: marcar alerta como notificada al tutor y enviar aviso por mensajería
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['notificar_alerta'])) {
    $alerta_id = (int)($_POST['alerta_id'] ?? 0);

    if ($alerta_id > 0 && count($curso_ids) > 0) {
        $stmtInfo = mysqli_prepare(
            $conn,
            "SELECT aa.id, aa.alumno_id, aa.nivel_alerta, aa.faltas_acumuladas, aa.mensaje, aa.notificado,
                    ac.curso_id,
                    u.nombre AS alumno_nombre, u.apellido AS alumno_apellido
             FROM alertas_asistencia aa
             INNER JOIN alumnos a ON a.id = aa.alumno_id
             INNER JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
             INNER JOIN usuarios u ON u.id = a.usuario_id
             WHERE aa.id = ?
             LIMIT 1"
        );
        $alertaRow = null;
        if ($stmtInfo) {
            mysqli_stmt_bind_param($stmtInfo, "i", $alerta_id);
            mysqli_stmt_execute($stmtInfo);
            $resInfo = mysqli_stmt_get_result($stmtInfo);
            $alertaRow = mysqli_fetch_assoc($resInfo);
            mysqli_stmt_close($stmtInfo);
        }

        if (!$alertaRow || !in_array((int)$alertaRow['curso_id'], $curso_ids, true)) {
            $mensaje_resultado = "No tenés permiso para notificar alertas fuera de tus cursos asignados.";
            $tipo_resultado = "error";
        } elseif ((int)$alertaRow['notificado'] === 1) {
            $mensaje_resultado = "Esta alerta ya fue notificada anteriormente.";
            $tipo_resultado = "warning";
        } else {
            // Buscar tutor principal (o primero disponible) del alumno
            $stmtTut = mysqli_prepare(
                $conn,
                "SELECT t.id AS tutor_id, t.usuario_id
                 FROM alumno_tutor at
                 INNER JOIN tutores t ON t.id = at.tutor_id
                 INNER JOIN usuarios u ON u.id = t.usuario_id AND u.activo = 1 AND u.estado_cuenta = 'activo'
                 INNER JOIN roles r ON r.id = u.rol_id AND r.nombre = 'Tutor'
                 WHERE at.alumno_id = ?
                   AND u.id <> ?
                 ORDER BY at.es_principal DESC, t.id ASC
                 LIMIT 1"
            );
            $tutorRow = null;
            if ($stmtTut) {
                mysqli_stmt_bind_param($stmtTut, "ii", $alertaRow['alumno_id'], $preceptor_id);
                mysqli_stmt_execute($stmtTut);
                $resTut = mysqli_stmt_get_result($stmtTut);
                $tutorRow = mysqli_fetch_assoc($resTut);
                mysqli_stmt_close($stmtTut);
            }

            if (!$tutorRow) {
                $mensaje_resultado = "El alumno no tiene un tutor activo vinculado para notificar.";
                $tipo_resultado = "error";
            } else {
                mysqli_begin_transaction($conn);
                try {
                    $tutor_id = (int)$tutorRow['tutor_id'];
                    $tutor_uid = (int)$tutorRow['usuario_id'];

                    $stmtUpd = mysqli_prepare(
                        $conn,
                        "UPDATE alertas_asistencia
                         SET notificado = 1, notificado_tutor_id = ?, fecha_notificacion = NOW()
                         WHERE id = ?"
                    );
                    mysqli_stmt_bind_param($stmtUpd, "ii", $tutor_id, $alerta_id);
                    mysqli_stmt_execute($stmtUpd);
                    mysqli_stmt_close($stmtUpd);

                    // Enviar notificación automática por mensajería al tutor
                    $asunto = "Telecomunicado (" . $alertaRow['nivel_alerta'] . ") - " . $alertaRow['alumno_apellido'] . ", " . $alertaRow['alumno_nombre'];
                    $contenido = $alertaRow['mensaje'] ?: ("Se informa que el alumno " . $alertaRow['alumno_apellido'] . ", " . $alertaRow['alumno_nombre'] . " registra " . number_format((float)$alertaRow['faltas_acumuladas'], 2) . " faltas acumuladas (" . $alertaRow['nivel_alerta'] . ").");

                    $stmtConv = mysqli_prepare(
                        $conn,
                        "INSERT INTO conversaciones (creada_por_usuario_id, curso_id, asunto, activa) VALUES (?, NULL, ?, 1)"
                    );
                    mysqli_stmt_bind_param($stmtConv, "is", $preceptor_id, $asunto);
                    mysqli_stmt_execute($stmtConv);
                    $conv_id = mysqli_insert_id($conn);
                    mysqli_stmt_close($stmtConv);

                    $stmtPart = mysqli_prepare(
                        $conn,
                        "INSERT INTO conversacion_participantes (conversacion_id, usuario_id) VALUES (?, ?)"
                    );
                    foreach ([$preceptor_id, $tutor_uid] as $uid) {
                        mysqli_stmt_bind_param($stmtPart, "ii", $conv_id, $uid);
                        mysqli_stmt_execute($stmtPart);
                    }
                    mysqli_stmt_close($stmtPart);

                    $stmtMsg = mysqli_prepare(
                        $conn,
                        "INSERT INTO mensajes (conversacion_id, remitente_id, contenido) VALUES (?, ?, ?)"
                    );
                    mysqli_stmt_bind_param($stmtMsg, "iis", $conv_id, $preceptor_id, $contenido);
                    mysqli_stmt_execute($stmtMsg);
                    mysqli_stmt_close($stmtMsg);

                    registrarAuditoria($conn, 'NOTIFICAR_ALERTA', 'alertas_asistencia', $alerta_id, "Alerta notificada a tutor #$tutor_id");
                    mysqli_commit($conn);

                    $mensaje_resultado = "Alerta marcada como notificada y telecomunicado enviado al tutor.";
                    $tipo_resultado = "success";
                } catch (Exception $e) {
                    mysqli_rollback($conn);
                    $mensaje_resultado = "No se pudo notificar la alerta: " . $e->getMessage();
                    $tipo_resultado = "error";
                }
            }
        }
    }
}

// Filtros y carga bajo demanda (evita consultar todo el historial de alertas al entrar)
$busqueda = trim($_GET['buscar'] ?? '');
$filtro_curso_id = (int)($_GET['curso_id'] ?? 0);
if ($filtro_curso_id > 0 && !in_array($filtro_curso_id, $curso_ids, true)) {
    $filtro_curso_id = 0;
}
$filtro_estado = trim($_GET['estado'] ?? '');
if (!in_array($filtro_estado, ['', 'pendiente', 'notificada', 'todas'], true)) {
    $filtro_estado = '';
}
$ver_todos = isset($_GET['ver_todos']) && $_GET['ver_todos'] === '1';
$pagina = max(1, (int)($_GET['page'] ?? 1));
$porPagina = 25;

// Contadores rápidos livianos
$totalAlertasCurso = 0;
$totalPendientesCurso = 0;
if (count($curso_ids) > 0) {
    $placeholdersCnt = implode(',', array_fill(0, count($curso_ids), '?'));
    $typesCnt = str_repeat('i', count($curso_ids));
    $stmtResAl = mysqli_prepare(
        $conn,
        "SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN aa.notificado = 0 THEN 1 ELSE 0 END) AS pendientes
         FROM alertas_asistencia aa
         INNER JOIN alumnos al ON aa.alumno_id = al.id
         INNER JOIN alumno_curso ac ON ac.alumno_id = al.id AND ac.es_actual = 1
         WHERE ac.curso_id IN ($placeholdersCnt)"
    );
    if ($stmtResAl) {
        mysqli_stmt_bind_param($stmtResAl, $typesCnt, ...$curso_ids);
        mysqli_stmt_execute($stmtResAl);
        $rResAl = mysqli_stmt_get_result($stmtResAl);
        if ($rResAl && ($rowResAl = mysqli_fetch_assoc($rResAl))) {
            $totalAlertasCurso = (int)($rowResAl['total'] ?? 0);
            $totalPendientesCurso = (int)($rowResAl['pendientes'] ?? 0);
        }
        mysqli_stmt_close($stmtResAl);
    }
}

$debeCargarAlertas = ($busqueda !== '' || $filtro_curso_id > 0 || $filtro_estado !== '' || $ver_todos || $_SERVER['REQUEST_METHOD'] === 'POST');

$alertas = [];
$totalCoincidencias = 0;
$totalPaginas = 1;

if ($debeCargarAlertas && count($curso_ids) > 0) {
    $cursosConsulta = $filtro_curso_id > 0 ? [$filtro_curso_id] : $curso_ids;
    $placeholders = implode(',', array_fill(0, count($cursosConsulta), '?'));
    $types = str_repeat('i', count($cursosConsulta));
    $params = $cursosConsulta;

    $whereExtra = "";
    if ($filtro_estado === 'pendiente') {
        $whereExtra .= " AND aa.notificado = 0 ";
    } elseif ($filtro_estado === 'notificada') {
        $whereExtra .= " AND aa.notificado = 1 ";
    }
    if ($busqueda !== '') {
        $whereExtra .= " AND (u.nombre LIKE ? OR u.apellido LIKE ? OR u.dni LIKE ? OR aa.nivel_alerta LIKE ?) ";
        $like = '%' . $busqueda . '%';
        array_push($params, $like, $like, $like, $like);
        $types .= 'ssss';
    }

    $stmtCountAl = mysqli_prepare(
        $conn,
        "SELECT COUNT(*) AS total
         FROM alertas_asistencia aa
         INNER JOIN alumnos al ON aa.alumno_id = al.id
         INNER JOIN usuarios u ON al.usuario_id = u.id
         INNER JOIN alumno_curso ac ON ac.alumno_id = al.id AND ac.es_actual = 1
         WHERE ac.curso_id IN ($placeholders)
           $whereExtra"
    );
    if ($stmtCountAl) {
        mysqli_stmt_bind_param($stmtCountAl, $types, ...$params);
        mysqli_stmt_execute($stmtCountAl);
        $totalCoincidencias = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCountAl))['total'] ?? 0);
        mysqli_stmt_close($stmtCountAl);
    }

    $totalPaginas = max(1, (int)ceil($totalCoincidencias / $porPagina));
    if ($pagina > $totalPaginas) {
        $pagina = $totalPaginas;
    }
    $offset = ($pagina - 1) * $porPagina;

    $sqlAlertas = "
        SELECT
            aa.id,
            aa.alumno_id,
            aa.faltas_acumuladas,
            aa.nivel_alerta,
            aa.mensaje,
            aa.fecha_generacion,
            aa.notificado,
            aa.notificado_tutor_id,
            aa.fecha_notificacion,
            u.nombre AS alumno_nombre,
            u.apellido AS alumno_apellido,
            u.dni AS alumno_dni,
            al.legajo,
            c.anio,
            c.division,
            c.especialidad,
            tu_u.nombre AS tutor_nombre,
            tu_u.apellido AS tutor_apellido
        FROM alertas_asistencia aa
        INNER JOIN alumnos al ON aa.alumno_id = al.id
        INNER JOIN usuarios u ON al.usuario_id = u.id
        INNER JOIN alumno_curso ac ON ac.alumno_id = al.id AND ac.es_actual = 1
        INNER JOIN cursos c ON ac.curso_id = c.id
        LEFT JOIN tutores t ON aa.notificado_tutor_id = t.id
        LEFT JOIN usuarios tu_u ON t.usuario_id = tu_u.id
        WHERE ac.curso_id IN ($placeholders)
          $whereExtra
        ORDER BY
            aa.notificado ASC,
            aa.faltas_acumuladas DESC,
            aa.fecha_generacion DESC
        LIMIT ? OFFSET ?
    ";

    $stmtAl = mysqli_prepare($conn, $sqlAlertas);
    if ($stmtAl) {
        $paramsPag = array_merge($params, [$porPagina, $offset]);
        $typesPag = $types . 'ii';
        mysqli_stmt_bind_param($stmtAl, $typesPag, ...$paramsPag);
        mysqli_stmt_execute($stmtAl);
        $resAl = mysqli_stmt_get_result($stmtAl);
        while ($row = mysqli_fetch_assoc($resAl)) {
            $alertas[] = $row;
        }
        mysqli_stmt_close($stmtAl);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>GEdeCon - Alertas de Telecomunicados</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <link rel="stylesheet" href="../css/preceptor_alertas.css?v=20261218a">
</head>
<body>
    <div class="container">
        <?php include("../includes/sidebar_preceptor.php"); ?>

        <div class="main">
            <div class="page-header">
                <h1>Alertas de Telecomunicados</h1>
                <p>Monitorea llegadas tarde y alertas automáticas por acumulación de faltas (<?php echo htmlspecialchars("{$n1Txt}, {$n2Txt} y {$n3Txt}", ENT_QUOTES, 'UTF-8'); ?>) en tus cursos (<strong><?php echo $totalPendientesCurso; ?></strong> pendientes de <?php echo $totalAlertasCurso; ?> registradas).</p>
            </div>

            <?php if (!empty($mensaje_resultado)): ?>
                <div class="alert-<?php echo htmlspecialchars($tipo_resultado, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo htmlspecialchars($mensaje_resultado, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <div class="filter-box" style="margin-bottom:18px;">
                <form method="GET">
                    <div class="filter-grid">
                        <div>
                            <label for="buscarAlerta">Buscar alumno o nivel</label>
                            <input type="text" id="buscarAlerta" name="buscar" placeholder="Apellido, nombre, DNI o nivel..." value="<?php echo htmlspecialchars($busqueda, ENT_QUOTES, 'UTF-8'); ?>">
                        </div>
                        <div>
                            <label for="cursoAlerta">Curso</label>
                            <select id="cursoAlerta" name="curso_id">
                                <option value="0">Todos mis cursos</option>
                                <?php foreach ($cursos as $cOpt): ?>
                                    <option value="<?php echo (int)$cOpt['id']; ?>" <?php echo $filtro_curso_id === (int)$cOpt['id'] ? 'selected' : ''; ?>>
                                        <?php echo formatearCursoHtml($cOpt['anio'], $cOpt['division']) . ' - ' . htmlspecialchars($cOpt['especialidad'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="estadoAlerta">Estado</label>
                            <select id="estadoAlerta" name="estado">
                                <option value="">Seleccionar estado...</option>
                                <option value="pendiente" <?php echo $filtro_estado === 'pendiente' ? 'selected' : ''; ?>>Pendientes de notificar</option>
                                <option value="notificada" <?php echo $filtro_estado === 'notificada' ? 'selected' : ''; ?>>Notificadas</option>
                                <option value="todas" <?php echo $filtro_estado === 'todas' ? 'selected' : ''; ?>>Todas</option>
                            </select>
                        </div>
                        <div class="filter-buttons">
                            <button type="submit" class="btn">Buscar / Filtrar</button>
                            <a href="alertas.php?estado=pendiente" class="btn-secondary">Pendientes (<?php echo $totalPendientesCurso; ?>)</a>
                            <?php if ($debeCargarAlertas): ?>
                                <a href="alertas.php" class="btn-secondary">Limpiar</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </form>
            </div>

            <?php if (!$debeCargarAlertas): ?>
                <div class="card" style="text-align:center; padding:34px 20px;">
                    <p style="margin:0 0 14px; color:var(--muted); font-size:0.95rem;">
                        Usá el buscador por <strong>alumno, DNI o curso</strong>, o elegí un filtro rápido para cargar solo las alertas que necesitás revisar.
                    </p>
                    <div style="display:flex; justify-content:center; gap:8px; flex-wrap:wrap;">
                        <a href="alertas.php?estado=pendiente" class="btn">Ver alertas pendientes (<?php echo $totalPendientesCurso; ?>)</a>
                        <a href="alertas.php?ver_todos=1" class="btn-secondary">Ver todas las alertas (<?php echo $totalAlertasCurso; ?>)</a>
                    </div>
                </div>
            <?php else: ?>
            <div class="card alerts-panel-card">
                <h2>Listado de Alertas Registradas (<?php echo $totalCoincidencias; ?>)</h2>

                <div class="table-container">
                    <table class="alertas-table">
                        <thead>
                            <tr>
                                <th>Fecha Generación</th>
                                <th>Alumno</th>
                                <th>Curso</th>
                                <th class="cell-center">Faltas Acumuladas</th>
                                <th>Nivel de Alerta</th>
                                <th>Estado de Notificación</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($alertas) > 0): ?>
                                <?php foreach ($alertas as $row): ?>
                                    <?php
                                        $sevAl = clasificarSeveridadAlerta((string)$row['nivel_alerta'], $cfgInst, (float)$row['faltas_acumuladas']);
                                        $alert_class = 'alert-level-yellow';
                                        if ($sevAl === 'critical') {
                                            $alert_class = 'alert-level-red';
                                        } elseif ($sevAl === 'high') {
                                            $alert_class = 'alert-level-orange';
                                        }
                                        $tutor_notificado = ((int)$row['notificado'] === 1);
                                    ?>
                                    <tr class="<?php echo $alert_class; ?>-row">
                                        <td class="cell-date"><?php echo date('d/m/Y H:i', strtotime($row['fecha_generacion'])); ?></td>
                                        <td>
                                            <strong><?php echo htmlspecialchars($row['alumno_apellido'] . ', ' . $row['alumno_nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                            <div class="cell-subtext">DNI: <?php echo htmlspecialchars($row['alumno_dni'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        </td>
                                        <td>
                                            <?php echo formatearCursoHtml($row['anio'], $row['division']); ?>
                                            <div class="cell-subtext"><?php echo htmlspecialchars($row['especialidad'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        </td>
                                        <td class="cell-center text-bold"><?php echo number_format((float)$row['faltas_acumuladas'], 2); ?></td>
                                        <td>
                                            <span class="badge-level <?php echo $alert_class; ?>">
                                                <?php echo htmlspecialchars($row['nivel_alerta'], ENT_QUOTES, 'UTF-8'); ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($tutor_notificado): ?>
                                                <div class="tutor-status-badge status-notified">
                                                    Notificado<?php if (!empty($row['tutor_apellido'])): ?>: <?php echo htmlspecialchars($row['tutor_apellido'] . ', ' . $row['tutor_nombre'], ENT_QUOTES, 'UTF-8'); ?><?php endif; ?>
                                                </div>
                                            <?php else: ?>
                                                <form method="POST" style="display:inline;" onsubmit="return confirm('¿Confirmás registrar la notificación al tutor para esta alerta?');">
                                                    <?php echo csrfField(); ?>
                                                    <input type="hidden" name="alerta_id" value="<?php echo (int)$row['id']; ?>">
                                                    <button type="submit" name="notificar_alerta" class="btn" style="padding:6px 12px; font-size:12px;">
                                                        Notificar a Tutor
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6" class="empty-table">No se encontraron alertas de telecomunicados con los filtros aplicados.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($totalPaginas > 1):
                    $baseAlQs = array_filter([
                        'buscar' => $busqueda !== '' ? $busqueda : null,
                        'curso_id' => $filtro_curso_id > 0 ? $filtro_curso_id : null,
                        'estado' => $filtro_estado !== '' ? $filtro_estado : null,
                        'ver_todos' => $ver_todos ? '1' : null,
                    ], static fn($v) => $v !== null);
                ?>
                    <div class="ged-pagination">
                        <span>
                            Página <?php echo $pagina; ?> de <?php echo $totalPaginas; ?> (<?php echo $totalCoincidencias; ?> alertas)
                        </span>
                        <div class="ged-pagination-links">
                            <?php if ($pagina > 1): ?>
                                <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseAlQs + ['page' => $pagina - 1]), ENT_QUOTES, 'UTF-8'); ?>">← Anterior</a>
                            <?php endif; ?>
                            <?php for ($p = max(1, $pagina - 2); $p <= min($totalPaginas, $pagina + 2); $p++): ?>
                                <a class="ged-page-btn <?php echo $p === $pagina ? 'active' : ''; ?>" href="?<?php echo htmlspecialchars(http_build_query($baseAlQs + ['page' => $p]), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $p; ?></a>
                            <?php endfor; ?>
                            <?php if ($pagina < $totalPaginas): ?>
                                <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseAlQs + ['page' => $pagina + 1]), ENT_QUOTES, 'UTF-8'); ?>">Siguiente →</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
