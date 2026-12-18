<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/notificaciones_helper.php");
require_once("../includes/fecha_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Preceptor"]);
requerirPermiso($conn, 'certificados');

$preceptor_id = (int)$_SESSION['usuario_id'];
$cursos_preceptor = obtenerCursosDePreceptor($conn, $preceptor_id);
$curso_ids = array_map(fn($c) => (int)$c['id'], $cursos_preceptor);

$mensaje = "";
$tipo_mensaje = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion_certificado'])) {
    if (!verificarCsrf()) {
        $mensaje = "Token de seguridad inválido. Volvé a intentarlo.";
        $tipo_mensaje = "error";
    } elseif (count($curso_ids) === 0) {
        $mensaje = "No tenés cursos asignados.";
        $tipo_mensaje = "error";
    } else {
        $cert_id = (int)($_POST['certificado_id'] ?? 0);
        $accion = $_POST['accion_certificado'] === 'aprobar' ? 'aprobar' : 'rechazar';
        $motivo_rechazo = trim($_POST['motivo_rechazo'] ?? '');

        $placeholders = implode(',', array_fill(0, count($curso_ids), '?'));
        $types = 'i' . str_repeat('i', count($curso_ids));
        $params = array_merge([$cert_id], $curso_ids);

        $stmtCheck = mysqli_prepare(
            $conn,
            "SELECT c.id, c.asistencia_id, c.alumno_id, c.estado, c.presentado_por_usuario_id,
                    a.fecha AS fecha_falta, al.usuario_id AS alumno_usuario_id
             FROM certificados c
             INNER JOIN asistencias a ON a.id = c.asistencia_id
             INNER JOIN alumnos al ON al.id = c.alumno_id
             INNER JOIN alumno_curso ac ON ac.alumno_id = al.id AND ac.es_actual = 1
             WHERE c.id = ?
               AND ac.curso_id IN ($placeholders)
             LIMIT 1"
        );
        $cert = null;
        if ($stmtCheck) {
            mysqli_stmt_bind_param($stmtCheck, $types, ...$params);
            mysqli_stmt_execute($stmtCheck);
            $rCh = mysqli_stmt_get_result($stmtCheck);
            $cert = $rCh ? mysqli_fetch_assoc($rCh) : null;
            mysqli_stmt_close($stmtCheck);
        }

        if (!$cert) {
            $mensaje = "El certificado no existe o no pertenece a tus cursos a cargo.";
            $tipo_mensaje = "error";
        } elseif ($cert['estado'] !== 'Pendiente') {
            $mensaje = "Este certificado ya fue procesado anteriormente.";
            $tipo_mensaje = "error";
        } elseif ($accion === 'rechazar' && ($motivo_rechazo === '' || mb_strlen($motivo_rechazo, 'UTF-8') > 255)) {
            $mensaje = "Debés indicar un motivo de rechazo (hasta 255 caracteres).";
            $tipo_mensaje = "error";
        } else {
            mysqli_begin_transaction($conn);
            try {
                if ($accion === 'aprobar') {
                    $stmtUpC = mysqli_prepare(
                        $conn,
                        "UPDATE certificados
                         SET estado = 'Aprobado', validado_por_usuario_id = ?, fecha_validacion = NOW(), motivo_rechazo = NULL
                         WHERE id = ?"
                    );
                    mysqli_stmt_bind_param($stmtUpC, "ii", $preceptor_id, $cert_id);
                    mysqli_stmt_execute($stmtUpC);
                    mysqli_stmt_close($stmtUpC);

                    $stmtUpA = mysqli_prepare(
                        $conn,
                        "UPDATE asistencias
                         SET justificada = 1, certificado_id = ?
                         WHERE id = ?"
                    );
                    $asistId = (int)$cert['asistencia_id'];
                    mysqli_stmt_bind_param($stmtUpA, "ii", $cert_id, $asistId);
                    mysqli_stmt_execute($stmtUpA);
                    mysqli_stmt_close($stmtUpA);

                    $anioFalta = (int)date('Y', strtotime($cert['fecha_falta']));
                    $nuevoAcumulado = sincronizarBloqueoPorFaltas($conn, (int)$cert['alumno_id'], $anioFalta);

                    registrarAuditoria(
                        $conn,
                        'APROBAR_CERTIFICADO',
                        'certificados',
                        $cert_id,
                        "Certificado #$cert_id aprobado. Asistencia #$asistId justificada. Nuevo acumulado anual: " . number_format($nuevoAcumulado, 2)
                    );

                    $fechaFmt = date('d/m/Y', strtotime($cert['fecha_falta']));
                    $msgNotif = "Tu certificado para la inasistencia del $fechaFmt fue aprobado y la falta quedó justificada.";
                    crearNotificacion($conn, (int)$cert['alumno_usuario_id'], 'CERTIFICADO', 'Certificado aprobado', $msgNotif, '../alumno/certificados.php');
                    notificarTutoresDeAlumno($conn, (int)$cert['alumno_id'], 'CERTIFICADO', 'Certificado aprobado', $msgNotif, '../tutor/certificados.php');

                    mysqli_commit($conn);
                    $mensaje = "Certificado aprobado, falta justificada y acumulado recalculado (" . number_format($nuevoAcumulado, 2) . " faltas injustificadas).";
                    $tipo_mensaje = "success";
                } else {
                    $stmtUpC = mysqli_prepare(
                        $conn,
                        "UPDATE certificados
                         SET estado = 'Rechazado', validado_por_usuario_id = ?, fecha_validacion = NOW(), motivo_rechazo = ?
                         WHERE id = ?"
                    );
                    mysqli_stmt_bind_param($stmtUpC, "isi", $preceptor_id, $motivo_rechazo, $cert_id);
                    mysqli_stmt_execute($stmtUpC);
                    mysqli_stmt_close($stmtUpC);

                    registrarAuditoria(
                        $conn,
                        'RECHAZAR_CERTIFICADO',
                        'certificados',
                        $cert_id,
                        "Certificado #$cert_id rechazado. Motivo: $motivo_rechazo"
                    );

                    $fechaFmt = date('d/m/Y', strtotime($cert['fecha_falta']));
                    $msgNotif = "El certificado del $fechaFmt fue rechazado. Motivo: $motivo_rechazo";
                    crearNotificacion($conn, (int)$cert['alumno_usuario_id'], 'CERTIFICADO', 'Certificado rechazado', $msgNotif, '../alumno/certificados.php');
                    notificarTutoresDeAlumno($conn, (int)$cert['alumno_id'], 'CERTIFICADO', 'Certificado rechazado', $msgNotif, '../tutor/certificados.php');

                    mysqli_commit($conn);
                    $mensaje = "Certificado rechazado y notificado correctamente.";
                    $tipo_mensaje = "success";
                }
            } catch (Throwable $e) {
                mysqli_rollback($conn);
                $mensaje = "No se pudo procesar la validación del certificado.";
                $tipo_mensaje = "error";
            }
        }
    }
}

$busquedaCert = trim($_GET['buscar'] ?? '');
$filtro_estado = $_GET['estado'] ?? '';
if (!in_array($filtro_estado, ['', 'Todos', 'Pendiente', 'Aprobado', 'Rechazado'], true)) {
    $filtro_estado = '';
}

$filtro_periodo = $_GET['periodo'] ?? 'todos';
if (!in_array($filtro_periodo, ['todos', 'hoy', '7d', '30d', 'mes', 'personalizado'], true)) {
    $filtro_periodo = 'todos';
}

$hoyStr = date('Y-m-d');
$fecha_desde_raw = trim($_GET['fecha_desde'] ?? '');
$fecha_hasta_raw = trim($_GET['fecha_hasta'] ?? '');
$fecha_desde = esFechaValida($fecha_desde_raw) ? $fecha_desde_raw : '';
$fecha_hasta = esFechaValida($fecha_hasta_raw) ? $fecha_hasta_raw : '';

// Si el usuario completó fechas sin cambiar el selector de período, pasar a rango personalizado
if ($filtro_periodo === 'todos' && ($fecha_desde !== '' || $fecha_hasta !== '')) {
    $filtro_periodo = 'personalizado';
}

$rangoDesde = '';
$rangoHasta = '';
switch ($filtro_periodo) {
    case 'hoy':
        $rangoDesde = $hoyStr;
        $rangoHasta = $hoyStr;
        break;
    case '7d':
        $rangoDesde = date('Y-m-d', strtotime('-6 days'));
        $rangoHasta = $hoyStr;
        break;
    case '30d':
        $rangoDesde = date('Y-m-d', strtotime('-29 days'));
        $rangoHasta = $hoyStr;
        break;
    case 'mes':
        $rangoDesde = date('Y-m-01');
        $rangoHasta = $hoyStr;
        break;
    case 'personalizado':
        $rangoDesde = $fecha_desde;
        $rangoHasta = $fecha_hasta;
        if ($rangoDesde !== '' && $rangoHasta !== '' && $rangoDesde > $rangoHasta) {
            [$rangoDesde, $rangoHasta] = [$rangoHasta, $rangoDesde];
            [$fecha_desde, $fecha_hasta] = [$rangoDesde, $rangoHasta];
        }
        break;
}

$debeCargarCert = ($busquedaCert !== '' || $filtro_estado !== '' || $filtro_periodo !== 'todos' || $_SERVER['REQUEST_METHOD'] === 'POST');
$pendientesCount = contarCertificadosPendientes($conn, $preceptor_id);

$certificados = [];
if ($debeCargarCert && count($curso_ids) > 0) {
    $placeholders = implode(',', array_fill(0, count($curso_ids), '?'));
    $sql = "
        SELECT c.id, c.archivo_nombre, c.estado, c.observaciones, c.motivo_rechazo, c.fecha_presentacion, c.fecha_validacion,
               a.fecha AS fecha_falta, a.estado AS estado_falta, a.valor_falta,
               m.nombre AS materia,
               al.legajo, u.nombre AS alumno_nombre, u.apellido AS alumno_apellido,
               cur.anio, cur.division,
               up.nombre AS pres_nombre, up.apellido AS pres_apellido
        FROM certificados c
        INNER JOIN asistencias a ON a.id = c.asistencia_id
        INNER JOIN alumnos al ON al.id = c.alumno_id
        INNER JOIN usuarios u ON u.id = al.usuario_id
        INNER JOIN alumno_curso ac ON ac.alumno_id = al.id AND ac.es_actual = 1
        INNER JOIN cursos cur ON cur.id = ac.curso_id
        INNER JOIN usuarios up ON up.id = c.presentado_por_usuario_id
        LEFT JOIN curso_materia cm ON cm.id = a.curso_materia_id
        LEFT JOIN materias m ON m.id = cm.materia_id
        WHERE ac.curso_id IN ($placeholders)
    ";
    $types = str_repeat('i', count($curso_ids));
    $params = $curso_ids;

    if ($filtro_estado !== '' && $filtro_estado !== 'Todos') {
        $sql .= " AND c.estado = ? ";
        $types .= 's';
        $params[] = $filtro_estado;
    }
    if ($busquedaCert !== '') {
        $sql .= " AND (u.nombre LIKE ? OR u.apellido LIKE ? OR u.dni LIKE ? OR m.nombre LIKE ?) ";
        $likeC = '%' . $busquedaCert . '%';
        array_push($params, $likeC, $likeC, $likeC, $likeC);
        $types .= 'ssss';
    }
    if ($rangoDesde !== '') {
        $sql .= " AND DATE(c.fecha_presentacion) >= ? ";
        $types .= 's';
        $params[] = $rangoDesde;
    }
    if ($rangoHasta !== '') {
        $sql .= " AND DATE(c.fecha_presentacion) <= ? ";
        $types .= 's';
        $params[] = $rangoHasta;
    }
    $sql .= " ORDER BY (c.estado = 'Pendiente') DESC, c.fecha_presentacion DESC LIMIT 50";

    $stmtList = mysqli_prepare($conn, $sql);
    if ($stmtList) {
        mysqli_stmt_bind_param($stmtList, $types, ...$params);
        mysqli_stmt_execute($stmtList);
        $rL = mysqli_stmt_get_result($stmtList);
        while ($rL && ($row = mysqli_fetch_assoc($rL))) {
            $certificados[] = $row;
        }
        mysqli_stmt_close($stmtList);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Validación de Certificados - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <style>
        .cert-reject-form { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
        .cert-reject-input { min-height: 34px; padding: 6px 10px; margin-bottom: 0; width: 185px; font-size: 13px; }
        @media (max-width: 768px) {
            .cert-reject-form { flex-direction: column; align-items: stretch; }
            .cert-reject-input { width: 100%; min-height: 40px; font-size: 14px; }
        }
    </style>
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_preceptor.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Validación de Certificados</h1>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="<?php echo $tipo_mensaje === 'success' ? 'alert-success' : 'alert-error'; ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <div class="filter-box">
            <form method="GET" class="filter-grid" id="formFiltrosCertificados">
                <div>
                    <label for="buscarCert">Buscar alumno o materia</label>
                    <input type="text" id="buscarCert" name="buscar" placeholder="Apellido, nombre, DNI o materia..." value="<?php echo htmlspecialchars($busquedaCert, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div>
                    <label for="estado">Estado</label>
                    <select id="estado" name="estado">
                        <option value="">Seleccionar estado...</option>
                        <?php foreach (['Pendiente', 'Aprobado', 'Rechazado', 'Todos'] as $est): ?>
                            <option value="<?php echo $est; ?>" <?php echo $filtro_estado === $est ? 'selected' : ''; ?>>
                                <?php echo $est; ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="periodo">Período de presentación</label>
                    <select id="periodo" name="periodo" onchange="sincronizarFechasPeriodo()">
                        <option value="todos" <?php echo $filtro_periodo === 'todos' ? 'selected' : ''; ?>>Todo el historial</option>
                        <option value="hoy" <?php echo $filtro_periodo === 'hoy' ? 'selected' : ''; ?>>Hoy</option>
                        <option value="7d" <?php echo $filtro_periodo === '7d' ? 'selected' : ''; ?>>Últimos 7 días</option>
                        <option value="30d" <?php echo $filtro_periodo === '30d' ? 'selected' : ''; ?>>Últimos 30 días</option>
                        <option value="mes" <?php echo $filtro_periodo === 'mes' ? 'selected' : ''; ?>>Este mes</option>
                        <option value="personalizado" <?php echo $filtro_periodo === 'personalizado' ? 'selected' : ''; ?>>Rango personalizado</option>
                    </select>
                </div>
                <?php
                $minFechaCert = fechaMinEscolar();
                $valDesdeCert = ($filtro_periodo === 'personalizado' ? $fecha_desde : $rangoDesde);
                $valHastaCert = ($filtro_periodo === 'personalizado' ? $fecha_hasta : $rangoHasta);
                $minHastaCert = ($valDesdeCert !== '' && $valDesdeCert >= $minFechaCert) ? $valDesdeCert : $minFechaCert;
                ?>
                <div>
                    <label for="fecha_desde">Desde</label>
                    <input type="date" id="fecha_desde" name="fecha_desde"
                           min="<?php echo htmlspecialchars($minFechaCert, ENT_QUOTES, 'UTF-8'); ?>"
                           max="<?php echo htmlspecialchars($hoyStr, ENT_QUOTES, 'UTF-8'); ?>"
                           value="<?php echo htmlspecialchars($valDesdeCert, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div>
                    <label for="fecha_hasta">Hasta</label>
                    <input type="date" id="fecha_hasta" name="fecha_hasta"
                           min="<?php echo htmlspecialchars($minHastaCert, ENT_QUOTES, 'UTF-8'); ?>"
                           max="<?php echo htmlspecialchars($hoyStr, ENT_QUOTES, 'UTF-8'); ?>"
                           value="<?php echo htmlspecialchars($valHastaCert, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="filter-buttons">
                    <button type="submit" class="btn">Buscar / Filtrar</button>
                    <a href="certificados.php?estado=Pendiente" class="btn-secondary">Pendientes (<?php echo $pendientesCount; ?>)</a>
                    <?php if ($debeCargarCert): ?>
                        <a href="certificados.php" class="btn-secondary">Limpiar</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>

        <?php if (!$debeCargarCert): ?>
            <div class="card" style="text-align:center; padding:32px 20px;">
                <p style="margin:0 0 14px; color:var(--muted); font-size:0.95rem;">
                    Buscá por alumno/materia o elegí un estado para cargar los certificados.
                </p>
                <div style="display:flex; justify-content:center; gap:8px; flex-wrap:wrap;">
                    <a href="certificados.php?estado=Pendiente" class="btn">Ver pendientes (<?php echo $pendientesCount; ?>)</a>
                    <a href="certificados.php?estado=Todos" class="btn-secondary">Ver todos</a>
                </div>
            </div>
        <?php else: ?>
        <div class="card">
            <h2>Certificados (<?php echo count($certificados); ?>)</h2>
            <?php if (count($certificados) === 0): ?>
                <p>No hay certificados para el filtro seleccionado.</p>
            <?php else: ?>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Alumno / Curso</th>
                                <th>Inasistencia</th>
                                <th>Archivo</th>
                                <th>Presentado por</th>
                                <th>Estado</th>
                                <th>Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($certificados as $c):
                                $badgeClass = $c['estado'] === 'Aprobado' ? 'badge-ok' : ($c['estado'] === 'Rechazado' ? 'badge-risk' : 'badge-reemplazo');
                            ?>
                                <tr>
                                    <td>
                                        <strong><?php echo htmlspecialchars($c['alumno_apellido'] . ', ' . $c['alumno_nombre'], ENT_QUOTES, 'UTF-8'); ?></strong><br>
                                        <span class="cell-subtext"><?php echo formatearCursoHtml($c['anio'], $c['division']); ?></span>
                                    </td>
                                    <td>
                                        <?php echo date('d/m/Y', strtotime($c['fecha_falta'])); ?><br>
                                        <span class="cell-subtext"><?php echo htmlspecialchars(($c['materia'] ?? 'Materia') . ' · ' . $c['estado_falta'] . ' (' . number_format((float)$c['valor_falta'], 2) . ')', ENT_QUOTES, 'UTF-8'); ?></span>
                                    </td>
                                    <td>
                                        <a href="../api/ver_certificado.php?id=<?php echo (int)$c['id']; ?>" target="_blank" rel="noopener" class="btn-small">Ver archivo</a>
                                        <?php if (!empty($c['observaciones'])): ?>
                                            <div class="cell-subtext"><?php echo htmlspecialchars($c['observaciones'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php echo htmlspecialchars($c['pres_apellido'] . ', ' . $c['pres_nombre'], ENT_QUOTES, 'UTF-8'); ?><br>
                                        <span class="cell-subtext"><?php echo date('d/m/Y H:i', strtotime($c['fecha_presentacion'])); ?></span>
                                    </td>
                                    <td>
                                        <span class="<?php echo $badgeClass; ?>"><?php echo htmlspecialchars($c['estado'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php if ($c['estado'] === 'Rechazado' && !empty($c['motivo_rechazo'])): ?>
                                            <div class="cell-subtext"><?php echo htmlspecialchars($c['motivo_rechazo'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($c['estado'] === 'Pendiente'): ?>
                                            <form method="POST" style="display:inline-block; margin-bottom:6px;" onsubmit="return confirm('¿Confirmás aprobar este certificado y justificar la inasistencia?');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="certificado_id" value="<?php echo (int)$c['id']; ?>">
                                                <button type="submit" name="accion_certificado" value="aprobar" class="btn-small" style="background:var(--success);">Aprobar</button>
                                            </form>
                                            <form method="POST" class="cert-reject-form" onsubmit="return confirm('¿Confirmás rechazar este certificado?');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="certificado_id" value="<?php echo (int)$c['id']; ?>">
                                                <input type="text" name="motivo_rechazo" maxlength="255" placeholder="Motivo del rechazo..." required class="cert-reject-input">
                                                <button type="submit" name="accion_certificado" value="rechazar" class="btn-small btn-danger">Rechazar</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="cell-subtext">Validado <?php echo $c['fecha_validacion'] ? date('d/m/Y H:i', strtotime($c['fecha_validacion'])) : ''; ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>
<script>
const CERT_MIN_BASE = <?php echo json_encode($minFechaCert); ?>;
const CERT_MAX_HOY = <?php echo json_encode($hoyStr); ?>;

function sincronizarRangoCertificados(desdeCambio) {
    const desde = document.getElementById('fecha_desde');
    const hasta = document.getElementById('fecha_hasta');
    if (!desde || !hasta) return;
    desde.setCustomValidity('');
    hasta.setCustomValidity('');
    desde.min = CERT_MIN_BASE;
    desde.max = CERT_MAX_HOY;
    hasta.max = CERT_MAX_HOY;
    const minHasta = (desde.value && desde.value >= CERT_MIN_BASE) ? desde.value : CERT_MIN_BASE;
    hasta.min = minHasta;
    if (desdeCambio && desde.value && hasta.value && hasta.value < desde.value) {
        hasta.value = desde.value <= CERT_MAX_HOY ? desde.value : CERT_MAX_HOY;
    } else if (desde.value && hasta.value && hasta.value < desde.value) {
        hasta.setCustomValidity('La fecha Hasta no puede ser anterior a la fecha Desde.');
    }
}

function sincronizarFechasPeriodo() {
    const periodo = document.getElementById('periodo');
    const desde = document.getElementById('fecha_desde');
    const hasta = document.getElementById('fecha_hasta');
    if (!periodo || !desde || !hasta) return;
    if (periodo.value !== 'personalizado') {
        desde.value = '';
        hasta.value = '';
    }
    sincronizarRangoCertificados(false);
}

(function () {
    const desde = document.getElementById('fecha_desde');
    const hasta = document.getElementById('fecha_hasta');
    const periodo = document.getElementById('periodo');
    const form = document.getElementById('formFiltrosCertificados');

    if (desde) {
        const onDesde = () => {
            if (periodo && desde.value) periodo.value = 'personalizado';
            sincronizarRangoCertificados(true);
        };
        desde.addEventListener('input', onDesde);
        desde.addEventListener('change', onDesde);
    }
    if (hasta) {
        const onHasta = () => {
            if (periodo && hasta.value) periodo.value = 'personalizado';
            sincronizarRangoCertificados(false);
        };
        hasta.addEventListener('input', onHasta);
        hasta.addEventListener('change', onHasta);
    }
    if (form) {
        form.addEventListener('submit', (ev) => {
            sincronizarRangoCertificados(false);
            if (desde && hasta && desde.value && hasta.value && hasta.value < desde.value) {
                ev.preventDefault();
                hasta.setCustomValidity('La fecha Hasta no puede ser anterior a la fecha Desde.');
                hasta.reportValidity();
            }
        });
    }
    sincronizarRangoCertificados(false);
})();
</script>
</body>
</html>
