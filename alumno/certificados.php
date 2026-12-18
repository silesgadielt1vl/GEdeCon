<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/notificaciones_helper.php");

protegerRol(["Alumno"]);

$usuario_id = (int)$_SESSION['usuario_id'];
$mensaje = "";
$tipo_mensaje = "";

$stmtAl = mysqli_prepare(
    $conn,
    "SELECT a.id, a.legajo, ac.curso_id
     FROM alumnos a
     LEFT JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
     WHERE a.usuario_id = ?
     LIMIT 1"
);
mysqli_stmt_bind_param($stmtAl, "i", $usuario_id);
mysqli_stmt_execute($stmtAl);
$resAl = mysqli_stmt_get_result($stmtAl);
$alumno = $resAl ? mysqli_fetch_assoc($resAl) : null;
mysqli_stmt_close($stmtAl);

if (!$alumno) {
    gedeconMostrarError('Perfil no encontrado', 'No se encontró el legajo de alumno asociado a este usuario.', 404);
}

$alumno_id = (int)$alumno['id'];
$curso_id = (int)($alumno['curso_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['presentar_certificado'])) {
    if (!verificarCsrf()) {
        $mensaje = "Token de seguridad inválido. Volvé a intentarlo.";
        $tipo_mensaje = "error";
    } else {
        $asistencia_id = (int)($_POST['asistencia_id'] ?? 0);
        $observaciones = trim($_POST['observaciones'] ?? '');
        $archivo = $_FILES['archivo'] ?? null;

        if ($asistencia_id <= 0 || !$archivo || (int)$archivo['error'] !== UPLOAD_ERR_OK) {
            $mensaje = "Seleccioná una inasistencia y adjuntá el archivo del certificado (PDF, JPG o PNG).";
            $tipo_mensaje = "error";
        } elseif (mb_strlen($observaciones, 'UTF-8') > 500) {
            $mensaje = "Las observaciones no pueden superar los 500 caracteres.";
            $tipo_mensaje = "error";
        } elseif ((int)$archivo['size'] > 5 * 1024 * 1024) {
            $mensaje = "El archivo supera el tamaño máximo permitido de 5 MB.";
            $tipo_mensaje = "error";
        } else {
            // Validar que la asistencia pertenezca al alumno, sea falta no justificada y sin certificado pendiente
            $stmtAs = mysqli_prepare(
                $conn,
                "SELECT a.id, a.fecha, a.estado,
                        EXISTS(SELECT 1 FROM certificados c WHERE c.asistencia_id = a.id AND c.estado = 'Pendiente') AS tiene_pendiente
                 FROM asistencias a
                 WHERE a.id = ? AND a.alumno_id = ? AND a.justificada = 0 AND a.valor_falta > 0
                 LIMIT 1"
            );
            mysqli_stmt_bind_param($stmtAs, "ii", $asistencia_id, $alumno_id);
            mysqli_stmt_execute($stmtAs);
            $rAs = mysqli_stmt_get_result($stmtAs);
            $asistRow = $rAs ? mysqli_fetch_assoc($rAs) : null;
            mysqli_stmt_close($stmtAs);

            if (!$asistRow) {
                $mensaje = "La inasistencia seleccionada no es válida o ya está justificada.";
                $tipo_mensaje = "error";
            } elseif ((int)$asistRow['tiene_pendiente'] === 1) {
                $mensaje = "Ya existe un certificado pendiente de revisión para esa inasistencia.";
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
                    $mensaje = "Formato no permitido. Solo se aceptan archivos PDF, JPG, PNG o WEBP.";
                    $tipo_mensaje = "error";
                } else {
                    $uploadDir = __DIR__ . '/../uploads/certificados';
                    if (!is_dir($uploadDir)) {
                        @mkdir($uploadDir, 0755, true);
                    }
                    $nombreFisico = 'cert_' . $alumno_id . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . $extPorMime[$mimeReal];
                    $destino = $uploadDir . DIRECTORY_SEPARATOR . $nombreFisico;
                    $nombreOriginal = basename((string)$archivo['name']);
                    $tamano = (int)$archivo['size'];

                    if (!move_uploaded_file($archivo['tmp_name'], $destino)) {
                        $mensaje = "No se pudo guardar el archivo en el servidor.";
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
                            $alumno_id,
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
                                "Certificado #$certId presentado por alumno para asistencia #$asistencia_id"
                            );

                            // Notificar a preceptores titulares y reemplazantes del curso
                            if ($curso_id > 0) {
                                $stmtPrec = mysqli_prepare(
                                    $conn,
                                    "SELECT preceptor_id AS uid FROM asignaciones_preceptores WHERE curso_id = ? AND activo = 1
                                     UNION
                                     SELECT preceptor_reemplazante_id AS uid FROM reemplazos_preceptores
                                     WHERE curso_id = ? AND activo = 1 AND fecha_inicio <= NOW() AND (fecha_fin IS NULL OR fecha_fin >= NOW())"
                                );
                                if ($stmtPrec) {
                                    mysqli_stmt_bind_param($stmtPrec, "ii", $curso_id, $curso_id);
                                    mysqli_stmt_execute($stmtPrec);
                                    $rPrec = mysqli_stmt_get_result($stmtPrec);
                                    $nomAl = nombreUsuario();
                                    $fechaFmt = date('d/m/Y', strtotime($asistRow['fecha']));
                                    while ($rPrec && ($p = mysqli_fetch_assoc($rPrec))) {
                                        crearNotificacion(
                                            $conn,
                                            (int)$p['uid'],
                                            'CERTIFICADO',
                                            'Nuevo certificado pendiente de validación',
                                            "$nomAl presentó un certificado para la inasistencia del $fechaFmt.",
                                            '../preceptor/certificados.php'
                                        );
                                    }
                                    mysqli_stmt_close($stmtPrec);
                                }
                            }

                            $mensaje = "Certificado enviado correctamente. Quedó pendiente de revisión por Preceptoría.";
                            $tipo_mensaje = "success";
                        } else {
                            @unlink($destino);
                            $mensaje = "Error al registrar el certificado.";
                            $tipo_mensaje = "error";
                            mysqli_stmt_close($stmtIns);
                        }
                    }
                }
            }
        }
    }
}

// Inasistencias justificables (valor_falta > 0, no justificadas y sin certificado pendiente)
$inasistencias = [];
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
if ($stmtIn) {
    mysqli_stmt_bind_param($stmtIn, "i", $alumno_id);
    mysqli_stmt_execute($stmtIn);
    $rIn = mysqli_stmt_get_result($stmtIn);
    while ($rIn && ($row = mysqli_fetch_assoc($rIn))) {
        $inasistencias[] = $row;
    }
    mysqli_stmt_close($stmtIn);
}

// Historial de certificados presentados (carga bajo demanda)
$buscarCertAlu = trim($_GET['buscar_cert'] ?? '');
$estadoCertAlu = trim($_GET['estado_cert'] ?? '');
if (!in_array($estadoCertAlu, ['', 'Pendiente', 'Aprobado', 'Rechazado', 'Todos'], true)) {
    $estadoCertAlu = '';
}
$debeCargarCertAlu = ($buscarCertAlu !== '' || $estadoCertAlu !== '');

$certificados = [];
if ($debeCargarCertAlu) {
    $whereCA = " WHERE c.alumno_id = ? ";
    $typesCA = "i";
    $paramsCA = [$alumno_id];
    if ($estadoCertAlu !== '' && $estadoCertAlu !== 'Todos') {
        $whereCA .= " AND c.estado = ? ";
        $typesCA .= "s";
        $paramsCA[] = $estadoCertAlu;
    }
    if ($buscarCertAlu !== '') {
        $whereCA .= " AND (m.nombre LIKE ? OR c.archivo_nombre LIKE ? OR c.observaciones LIKE ?) ";
        $likeCA = '%' . $buscarCertAlu . '%';
        array_push($paramsCA, $likeCA, $likeCA, $likeCA);
        $typesCA .= "sss";
    }
    $stmtCert = mysqli_prepare(
        $conn,
        "SELECT c.id, c.archivo_nombre, c.estado, c.observaciones, c.motivo_rechazo, c.fecha_presentacion, c.fecha_validacion,
                a.fecha AS fecha_falta, a.estado AS estado_falta, m.nombre AS materia
         FROM certificados c
         INNER JOIN asistencias a ON a.id = c.asistencia_id
         LEFT JOIN curso_materia cm ON cm.id = a.curso_materia_id
         LEFT JOIN materias m ON m.id = cm.materia_id
         $whereCA
         ORDER BY c.fecha_presentacion DESC
         LIMIT 40"
    );
    if ($stmtCert) {
        mysqli_stmt_bind_param($stmtCert, $typesCA, ...$paramsCA);
        mysqli_stmt_execute($stmtCert);
        $rC = mysqli_stmt_get_result($stmtCert);
        while ($rC && ($row = mysqli_fetch_assoc($rC))) {
            $certificados[] = $row;
        }
        mysqli_stmt_close($stmtCert);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Certificados de Falta - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_alumno.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Certificados de Falta</h1>
            <p>Presentá certificados médicos o justificativos para tus inasistencias y consultá el estado de validación.</p>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="<?php echo $tipo_mensaje === 'success' ? 'alert-success' : 'alert-error'; ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2>Presentar nuevo certificado</h2>
            <?php if (count($inasistencias) === 0): ?>
                <p>No tenés inasistencias pendientes de justificar en este momento.</p>
            <?php else: ?>
                <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('¿Confirmás enviar este certificado para su validación?');">
                    <?php echo csrfField(); ?>
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="asistencia_id">Inasistencia a justificar *</label>
                            <select id="asistencia_id" name="asistencia_id" required>
                                <option value="">Seleccioná una inasistencia...</option>
                                <?php foreach ($inasistencias as $in): ?>
                                    <option value="<?php echo (int)$in['id']; ?>">
                                        <?php echo date('d/m/Y', strtotime($in['fecha'])) . ' — ' . htmlspecialchars($in['materia'] ?? 'Materia', ENT_QUOTES, 'UTF-8') . ' (' . htmlspecialchars($in['estado'], ENT_QUOTES, 'UTF-8') . ' · ' . number_format((float)$in['valor_falta'], 2) . ')'; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label for="archivo">Archivo del certificado (PDF, JPG, PNG · máx. 5 MB) *</label>
                            <input type="file" id="archivo" name="archivo" accept=".pdf,.jpg,.jpeg,.png,.webp" required>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="observaciones">Observaciones (opcional)</label>
                        <textarea id="observaciones" name="observaciones" maxlength="500" placeholder="Ej: Certificado médico emitido por hospital / clínica..."></textarea>
                    </div>
                    <button type="submit" name="presentar_certificado" class="btn">Enviar certificado</button>
                </form>
            <?php endif; ?>
        </div>

        <div class="card" id="mis-certificados">
            <h2 style="margin-bottom:14px;">Mis certificados presentados</h2>
            <form method="GET" action="certificados.php#mis-certificados" class="filter-grid" style="margin-bottom:14px;">
                <div>
                    <label for="buscarCertAlu">Buscar materia o archivo</label>
                    <input type="text" id="buscarCertAlu" name="buscar_cert" placeholder="Buscar..." value="<?php echo htmlspecialchars($buscarCertAlu, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                </div>
                <div>
                    <label for="estadoCertAlu">Estado</label>
                    <select id="estadoCertAlu" name="estado_cert" style="margin-bottom:0;">
                        <option value="">Seleccionar estado...</option>
                        <?php foreach (['Pendiente', 'Aprobado', 'Rechazado', 'Todos'] as $estA): ?>
                            <option value="<?php echo $estA; ?>" <?php echo $estadoCertAlu === $estA ? 'selected' : ''; ?>><?php echo $estA; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-buttons">
                    <button type="submit" class="btn">Buscar</button>
                    <a href="certificados.php?estado_cert=Todos#mis-certificados" class="btn-secondary">Ver todos</a>
                    <?php if ($debeCargarCertAlu): ?>
                        <a href="certificados.php" class="btn-secondary">Ocultar</a>
                    <?php endif; ?>
                </div>
            </form>
            <?php if (!$debeCargarCertAlu): ?>
                <p style="margin:6px 0 0; color:var(--muted); text-align:center;">Buscá o elegí un estado para ver tus certificados presentados.</p>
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
    </div>
</div>
</body>
</html>
