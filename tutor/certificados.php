<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/notificaciones_helper.php");

protegerRol(["Tutor"]);

$usuario_id = (int)$_SESSION['usuario_id'];
$mensaje = "";
$tipo_mensaje = "";

$stmtT = mysqli_prepare($conn, "SELECT id FROM tutores WHERE usuario_id = ? LIMIT 1");
mysqli_stmt_bind_param($stmtT, "i", $usuario_id);
mysqli_stmt_execute($stmtT);
$rT = mysqli_stmt_get_result($stmtT);
$tutor = $rT ? mysqli_fetch_assoc($rT) : null;
mysqli_stmt_close($stmtT);

if (!$tutor) {
    gedeconMostrarError('Perfil no encontrado', 'No se encontró el perfil de tutor asociado a este usuario.', 404);
}
$tutor_id = (int)$tutor['id'];

// Alumnos vinculados al tutor
$alumnos = [];
$stmtAl = mysqli_prepare(
    $conn,
    "SELECT a.id AS alumno_id, a.legajo, u.nombre, u.apellido, ac.curso_id
     FROM alumno_tutor at
     INNER JOIN alumnos a ON a.id = at.alumno_id
     INNER JOIN usuarios u ON u.id = a.usuario_id
     LEFT JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
     WHERE at.tutor_id = ? AND a.estado = 'Activo'
     ORDER BY u.apellido ASC, u.nombre ASC"
);
mysqli_stmt_bind_param($stmtAl, "i", $tutor_id);
mysqli_stmt_execute($stmtAl);
$rAl = mysqli_stmt_get_result($stmtAl);
$alumnosPorId = [];
while ($rAl && ($row = mysqli_fetch_assoc($rAl))) {
    $alumnos[] = $row;
    $alumnosPorId[(int)$row['alumno_id']] = $row;
}
mysqli_stmt_close($stmtAl);

$alumno_seleccionado = (int)($_REQUEST['alumno_id'] ?? (count($alumnos) > 0 ? $alumnos[0]['alumno_id'] : 0));
if ($alumno_seleccionado > 0 && !isset($alumnosPorId[$alumno_seleccionado])) {
    $alumno_seleccionado = 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['presentar_certificado'])) {
    if (!verificarCsrf()) {
        $mensaje = "Token de seguridad inválido. Volvé a intentarlo.";
        $tipo_mensaje = "error";
    } elseif ($alumno_seleccionado <= 0 || !isset($alumnosPorId[$alumno_seleccionado])) {
        $mensaje = "El alumno seleccionado no está vinculado a tu cuenta.";
        $tipo_mensaje = "error";
    } else {
        $asistencia_id = (int)($_POST['asistencia_id'] ?? 0);
        $observaciones = trim($_POST['observaciones'] ?? '');
        $archivo = $_FILES['archivo'] ?? null;

        if ($asistencia_id <= 0 || !$archivo || (int)$archivo['error'] !== UPLOAD_ERR_OK) {
            $mensaje = "Seleccioná una inasistencia y adjuntá el certificado (PDF, JPG o PNG).";
            $tipo_mensaje = "error";
        } elseif (mb_strlen($observaciones, 'UTF-8') > 500) {
            $mensaje = "Las observaciones no pueden superar los 500 caracteres.";
            $tipo_mensaje = "error";
        } elseif ((int)$archivo['size'] > 5 * 1024 * 1024) {
            $mensaje = "El archivo supera el máximo permitido de 5 MB.";
            $tipo_mensaje = "error";
        } else {
            $stmtAs = mysqli_prepare(
                $conn,
                "SELECT a.id, a.fecha, a.estado,
                        EXISTS(SELECT 1 FROM certificados c WHERE c.asistencia_id = a.id AND c.estado = 'Pendiente') AS tiene_pendiente
                 FROM asistencias a
                 WHERE a.id = ? AND a.alumno_id = ? AND a.justificada = 0 AND a.valor_falta > 0
                 LIMIT 1"
            );
            mysqli_stmt_bind_param($stmtAs, "ii", $asistencia_id, $alumno_seleccionado);
            mysqli_stmt_execute($stmtAs);
            $rAs = mysqli_stmt_get_result($stmtAs);
            $asistRow = $rAs ? mysqli_fetch_assoc($rAs) : null;
            mysqli_stmt_close($stmtAs);

            if (!$asistRow) {
                $mensaje = "La inasistencia seleccionada no es válida o ya fue justificada.";
                $tipo_mensaje = "error";
            } elseif ((int)$asistRow['tiene_pendiente'] === 1) {
                $mensaje = "Ya existe un certificado pendiente de validación para esa inasistencia.";
                $tipo_mensaje = "error";
            } else {
                $finfo = new finfo(FILEINFO_MIME_TYPE);
                $mimeReal = $finfo->file($archivo['tmp_name']) ?: '';
                $extPorMime = [
                    'application/pdf' => 'pdf',
                    'image/jpeg' => 'jpg',
                    'image/png' => 'png',
                    'image/webp' => 'webp',
                ];

                if (!isset($extPorMime[$mimeReal])) {
                    $mensaje = "Formato no permitido. Solo se aceptan PDF, JPG, PNG o WEBP.";
                    $tipo_mensaje = "error";
                } else {
                    $uploadDir = __DIR__ . '/../uploads/certificados';
                    if (!is_dir($uploadDir)) {
                        @mkdir($uploadDir, 0755, true);
                    }
                    $nombreFisico = 'cert_' . $alumno_seleccionado . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $extPorMime[$mimeReal];
                    $destino = $uploadDir . DIRECTORY_SEPARATOR . $nombreFisico;
                    $nombreOriginal = basename((string)$archivo['name']);
                    $tamano = (int)$archivo['size'];

                    if (!move_uploaded_file($archivo['tmp_name'], $destino)) {
                        $mensaje = "No se pudo guardar el archivo.";
                        $tipo_mensaje = "error";
                    } else {
                        $stmtIns = mysqli_prepare(
                            $conn,
                            "INSERT INTO certificados
                                (asistencia_id, alumno_id, archivo_ruta, archivo_nombre, mime_type, tamano_bytes, estado, observaciones, presentado_por_usuario_id)
                             VALUES (?, ?, ?, ?, ?, ?, 'Pendiente', ?, ?)"
                        );
                        mysqli_stmt_bind_param(
                            $stmtIns,
                            "iisssisi",
                            $asistencia_id,
                            $alumno_seleccionado,
                            $nombreFisico,
                            $nombreOriginal,
                            $mimeReal,
                            $tamano,
                            $observaciones,
                            $usuario_id
                        );

                        if (mysqli_stmt_execute($stmtIns)) {
                            $certId = mysqli_insert_id($conn);
                            mysqli_stmt_close($stmtIns);

                            registrarAuditoria(
                                $conn,
                                'PRESENTAR_CERTIFICADO',
                                'certificados',
                                $certId,
                                "Certificado #$certId presentado por tutor para alumno #$alumno_seleccionado"
                            );

                            $cursoIdAl = (int)($alumnosPorId[$alumno_seleccionado]['curso_id'] ?? 0);
                            if ($cursoIdAl > 0) {
                                $stmtPrec = mysqli_prepare(
                                    $conn,
                                    "SELECT preceptor_id AS uid FROM asignaciones_preceptores WHERE curso_id = ? AND activo = 1
                                     UNION
                                     SELECT preceptor_reemplazante_id AS uid FROM reemplazos_preceptores
                                     WHERE curso_id = ? AND activo = 1 AND fecha_inicio <= NOW() AND (fecha_fin IS NULL OR fecha_fin >= NOW())"
                                );
                                if ($stmtPrec) {
                                    mysqli_stmt_bind_param($stmtPrec, "ii", $cursoIdAl, $cursoIdAl);
                                    mysqli_stmt_execute($stmtPrec);
                                    $rPrec = mysqli_stmt_get_result($stmtPrec);
                                    $nomAl = trim($alumnosPorId[$alumno_seleccionado]['nombre'] . ' ' . $alumnosPorId[$alumno_seleccionado]['apellido']);
                                    $fechaFmt = date('d/m/Y', strtotime($asistRow['fecha']));
                                    while ($rPrec && ($p = mysqli_fetch_assoc($rPrec))) {
                                        crearNotificacion(
                                            $conn,
                                            (int)$p['uid'],
                                            'CERTIFICADO',
                                            'Nuevo certificado presentado por Tutor',
                                            "Se presentó un certificado para $nomAl correspondiente a la falta del $fechaFmt.",
                                            '../preceptor/certificados.php'
                                        );
                                    }
                                    mysqli_stmt_close($stmtPrec);
                                }
                            }

                            $mensaje = "Certificado enviado correctamente. Quedó pendiente de validación por Preceptoría.";
                            $tipo_mensaje = "success";
                        } else {
                            @unlink($destino);
                            $mensaje = "Error al guardar el certificado.";
                            $tipo_mensaje = "error";
                            mysqli_stmt_close($stmtIns);
                        }
                    }
                }
            }
        }
    }
}

$buscarCertTut = trim($_GET['buscar_cert'] ?? '');
$estadoCertTut = trim($_GET['estado_cert'] ?? '');
if (!in_array($estadoCertTut, ['', 'Pendiente', 'Aprobado', 'Rechazado', 'Todos'], true)) {
    $estadoCertTut = '';
}
$debeCargarCertTut = ($buscarCertTut !== '' || $estadoCertTut !== '');

$inasistencias = [];
$certificados = [];
if ($alumno_seleccionado > 0) {
    $stmtIn = mysqli_prepare(
        $conn,
        "SELECT a.id, a.fecha, a.estado, a.valor_falta, m.nombre AS materia
         FROM asistencias a
         LEFT JOIN curso_materia cm ON cm.id = a.curso_materia_id
         LEFT JOIN materias m ON m.id = cm.materia_id
         WHERE a.alumno_id = ?
           AND a.justificada = 0
           AND a.valor_falta > 0
           AND NOT EXISTS (
               SELECT 1 FROM certificados c
               WHERE c.asistencia_id = a.id AND c.estado = 'Pendiente'
           )
         ORDER BY a.fecha DESC, a.id DESC"
    );
    mysqli_stmt_bind_param($stmtIn, "i", $alumno_seleccionado);
    mysqli_stmt_execute($stmtIn);
    $rIn = mysqli_stmt_get_result($stmtIn);
    while ($rIn && ($row = mysqli_fetch_assoc($rIn))) {
        $inasistencias[] = $row;
    }
    mysqli_stmt_close($stmtIn);

    if ($debeCargarCertTut) {
        $whereCT = " WHERE c.alumno_id = ? ";
        $typesCT = "i";
        $paramsCT = [$alumno_seleccionado];
        if ($estadoCertTut !== '' && $estadoCertTut !== 'Todos') {
            $whereCT .= " AND c.estado = ? ";
            $typesCT .= "s";
            $paramsCT[] = $estadoCertTut;
        }
        if ($buscarCertTut !== '') {
            $whereCT .= " AND (m.nombre LIKE ? OR c.archivo_nombre LIKE ? OR c.observaciones LIKE ?) ";
            $likeCT = '%' . $buscarCertTut . '%';
            array_push($paramsCT, $likeCT, $likeCT, $likeCT);
            $typesCT .= "sss";
        }
        $stmtCert = mysqli_prepare(
            $conn,
            "SELECT c.id, c.archivo_nombre, c.estado, c.observaciones, c.motivo_rechazo, c.fecha_presentacion,
                    a.fecha AS fecha_falta, m.nombre AS materia
             FROM certificados c
             INNER JOIN asistencias a ON a.id = c.asistencia_id
             LEFT JOIN curso_materia cm ON cm.id = a.curso_materia_id
             LEFT JOIN materias m ON m.id = cm.materia_id
             $whereCT
             ORDER BY c.fecha_presentacion DESC
             LIMIT 40"
        );
        if ($stmtCert) {
            mysqli_stmt_bind_param($stmtCert, $typesCT, ...$paramsCT);
            mysqli_stmt_execute($stmtCert);
            $rC = mysqli_stmt_get_result($stmtCert);
            while ($rC && ($row = mysqli_fetch_assoc($rC))) {
                $certificados[] = $row;
            }
            mysqli_stmt_close($stmtCert);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Certificados - Padre / Tutor - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_tutor.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Certificados de Falta</h1>
            <p>Presentá certificados para justificar inasistencias de tus estudiantes a cargo y seguí su validación.</p>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="<?php echo $tipo_mensaje === 'success' ? 'alert-success' : 'alert-error'; ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <?php if (count($alumnos) === 0): ?>
            <div class="card"><p>No tenés alumnos vinculados actualmente.</p></div>
        <?php else: ?>
            <div class="card">
                <form method="GET">
                    <label for="sel_alumno">Estudiante a cargo</label>
                    <select id="sel_alumno" name="alumno_id" onchange="this.form.submit()" style="max-width:460px; margin-bottom:0;">
                        <?php foreach ($alumnos as $al): ?>
                            <option value="<?php echo (int)$al['alumno_id']; ?>" <?php echo (int)$al['alumno_id'] === $alumno_seleccionado ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>

            <div class="card">
                <h2>Presentar certificado</h2>
                <?php if (count($inasistencias) === 0): ?>
                    <p>Este alumno no tiene inasistencias pendientes de justificar.</p>
                <?php else: ?>
                    <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('¿Confirmás enviar este certificado para su validación?');">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="alumno_id" value="<?php echo $alumno_seleccionado; ?>">
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="asistencia_id">Inasistencia a justificar *</label>
                                <select id="asistencia_id" name="asistencia_id" required>
                                    <option value="">Seleccioná una inasistencia...</option>
                                    <?php foreach ($inasistencias as $in): ?>
                                        <option value="<?php echo (int)$in['id']; ?>">
                                            <?php echo date('d/m/Y', strtotime($in['fecha'])) . ' — ' . htmlspecialchars($in['materia'] ?? 'Materia', ENT_QUOTES, 'UTF-8') . ' (' . htmlspecialchars($in['estado'], ENT_QUOTES, 'UTF-8') . ')'; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="archivo">Archivo (PDF, JPG, PNG · máx. 5 MB) *</label>
                                <input type="file" id="archivo" name="archivo" accept=".pdf,.jpg,.jpeg,.png,.webp" required>
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="observaciones">Observaciones (opcional)</label>
                            <textarea id="observaciones" name="observaciones" maxlength="500" placeholder="Aclaración para Preceptoría..."></textarea>
                        </div>
                        <button type="submit" name="presentar_certificado" class="btn">Enviar certificado</button>
                    </form>
                <?php endif; ?>
            </div>

            <div class="card" id="historial-certificados">
                <h2 style="margin-bottom:14px;">Historial de certificados</h2>
                <form method="GET" action="certificados.php#historial-certificados" class="filter-grid" style="margin-bottom:14px;">
                    <input type="hidden" name="alumno_id" value="<?php echo (int)$alumno_seleccionado; ?>">
                    <div>
                        <label for="buscarCertTut">Buscar materia o archivo</label>
                        <input type="text" id="buscarCertTut" name="buscar_cert" placeholder="Buscar..." value="<?php echo htmlspecialchars($buscarCertTut, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                    </div>
                    <div>
                        <label for="estadoCertTut">Estado</label>
                        <select id="estadoCertTut" name="estado_cert" style="margin-bottom:0;">
                            <option value="">Seleccionar estado...</option>
                            <?php foreach (['Pendiente', 'Aprobado', 'Rechazado', 'Todos'] as $estT): ?>
                                <option value="<?php echo $estT; ?>" <?php echo $estadoCertTut === $estT ? 'selected' : ''; ?>><?php echo $estT; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-buttons">
                        <button type="submit" class="btn">Buscar</button>
                        <a href="certificados.php?alumno_id=<?php echo (int)$alumno_seleccionado; ?>&estado_cert=Todos#historial-certificados" class="btn-secondary">Ver todos</a>
                        <?php if ($debeCargarCertTut): ?>
                            <a href="certificados.php?alumno_id=<?php echo (int)$alumno_seleccionado; ?>" class="btn-secondary">Ocultar</a>
                        <?php endif; ?>
                    </div>
                </form>
                <?php if (!$debeCargarCertTut): ?>
                    <p style="margin:6px 0 0; color:var(--muted); text-align:center;">Buscá o elegí un estado para cargar el historial de certificados.</p>
                <?php elseif (count($certificados) === 0): ?>
                    <p>No se encontraron certificados con los filtros seleccionados.</p>
                <?php else: ?>
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr>
                                    <th>Fecha falta</th>
                                    <th>Materia</th>
                                    <th>Archivo</th>
                                    <th>Presentado</th>
                                    <th>Estado</th>
                                    <th>Detalle / Motivo</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($certificados as $c):
                                    $badgeClass = $c['estado'] === 'Aprobado' ? 'badge-ok' : ($c['estado'] === 'Rechazado' ? 'badge-risk' : 'badge-reemplazo');
                                ?>
                                    <tr>
                                        <td><?php echo date('d/m/Y', strtotime($c['fecha_falta'])); ?></td>
                                        <td><?php echo htmlspecialchars($c['materia'] ?? '—', ENT_QUOTES, 'UTF-8'); ?></td>
                                        <td>
                                            <a href="../api/ver_certificado.php?id=<?php echo (int)$c['id']; ?>" target="_blank" rel="noopener">
                                                <?php echo htmlspecialchars($c['archivo_nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                            </a>
                                        </td>
                                        <td><?php echo date('d/m/Y H:i', strtotime($c['fecha_presentacion'])); ?></td>
                                        <td><span class="<?php echo $badgeClass; ?>"><?php echo htmlspecialchars($c['estado'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                                        <td>
                                            <?php
                                            if ($c['estado'] === 'Rechazado' && !empty($c['motivo_rechazo'])) {
                                                echo htmlspecialchars($c['motivo_rechazo'], ENT_QUOTES, 'UTF-8');
                                            } elseif (!empty($c['observaciones'])) {
                                                echo htmlspecialchars($c['observaciones'], ENT_QUOTES, 'UTF-8');
                                            } else {
                                                echo '—';
                                            }
                                            ?>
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
</body>
</html>
