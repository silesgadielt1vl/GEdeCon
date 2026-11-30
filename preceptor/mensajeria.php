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
$mis_cursos = obtenerCursosDePreceptor($conn, $preceptor_id);
$mis_cursos_ids = array_map(fn($c) => (int)$c['id'], $mis_cursos);

// Procesar envío de nuevo mensaje (privado o grupal a todos los tutores de un curso)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['enviar_mensaje'])) {
    $tipo_destino = $_POST['tipo_destino'] ?? '';
    $asunto = trim($_POST['asunto'] ?? '');
    $contenido = trim($_POST['contenido'] ?? '');

    if ($contenido === '') {
        $mensaje_resultado = "El contenido del mensaje no puede estar vacío.";
        $tipo_resultado = "error";
    } elseif ($tipo_destino === 'usuario') {
        $dest_id = (int)($_POST['destinatario_id'] ?? 0);
        if ($dest_id <= 0 || $dest_id === $preceptor_id) {
            $mensaje_resultado = "Por favor selecciona un destinatario válido.";
            $tipo_resultado = "error";
        } else {
            // Validar que el destinatario exista, esté activo y NO sea Alumno (regla de privacidad)
            $stmtVal = mysqli_prepare(
                $conn,
                "SELECT u.id, r.nombre AS rol
                 FROM usuarios u
                 INNER JOIN roles r ON r.id = u.rol_id
                 WHERE u.id = ? AND u.activo = 1 AND r.nombre <> 'Alumno'
                 LIMIT 1"
            );
            $destValido = false;
            if ($stmtVal) {
                mysqli_stmt_bind_param($stmtVal, "i", $dest_id);
                mysqli_stmt_execute($stmtVal);
                $resVal = mysqli_stmt_get_result($stmtVal);
                $destValido = ($resVal && mysqli_num_rows($resVal) > 0);
                mysqli_stmt_close($stmtVal);
            }

            if (!$destValido) {
                $mensaje_resultado = "Destinatario no permitido o inactivo (los alumnos no tienen acceso a mensajería).";
                $tipo_resultado = "error";
            } else {
                mysqli_begin_transaction($conn);
                try {
                    $asuntoFinal = $asunto !== '' ? $asunto : 'Mensaje privado de Preceptoría';

                    $stmtConv = mysqli_prepare(
                        $conn,
                        "INSERT INTO conversaciones (creada_por_usuario_id, curso_id, asunto, activa)
                         VALUES (?, NULL, ?, 1)"
                    );
                    mysqli_stmt_bind_param($stmtConv, "is", $preceptor_id, $asuntoFinal);
                    if (!mysqli_stmt_execute($stmtConv)) {
                        throw new Exception("No se pudo crear la conversación.");
                    }
                    $conv_id = mysqli_insert_id($conn);
                    mysqli_stmt_close($stmtConv);

                    $stmtPart = mysqli_prepare(
                        $conn,
                        "INSERT INTO conversacion_participantes (conversacion_id, usuario_id) VALUES (?, ?)"
                    );
                    foreach ([$preceptor_id, $dest_id] as $uid) {
                        mysqli_stmt_bind_param($stmtPart, "ii", $conv_id, $uid);
                        if (!mysqli_stmt_execute($stmtPart)) {
                            throw new Exception("No se pudo agregar participante.");
                        }
                    }
                    mysqli_stmt_close($stmtPart);

                    $stmtMsg = mysqli_prepare(
                        $conn,
                        "INSERT INTO mensajes (conversacion_id, remitente_id, contenido) VALUES (?, ?, ?)"
                    );
                    mysqli_stmt_bind_param($stmtMsg, "iis", $conv_id, $preceptor_id, $contenido);
                    if (!mysqli_stmt_execute($stmtMsg)) {
                        throw new Exception("No se pudo guardar el mensaje.");
                    }
                    mysqli_stmt_close($stmtMsg);

                    registrarAuditoria($conn, 'ENVIAR_MENSAJE', 'mensajes', $conv_id, "Mensaje privado enviado a usuario #$dest_id");
                    mysqli_commit($conn);
                    header("Location: mensajeria.php?ok=1");
                    exit;
                } catch (Exception $e) {
                    mysqli_rollback($conn);
                    $mensaje_resultado = "Error al enviar el mensaje: " . $e->getMessage();
                    $tipo_resultado = "error";
                }
            }
        }
    } elseif ($tipo_destino === 'curso') {
        $cur_id = (int)($_POST['curso_destino_id'] ?? 0);
        if ($cur_id <= 0 || !in_array($cur_id, $mis_cursos_ids, true)) {
            $mensaje_resultado = "Por favor selecciona un curso destino válido a tu cargo.";
            $tipo_resultado = "error";
        } else {
            // Obtener todos los usuarios tutores activos de los alumnos actuales del curso
            $tutores_usuarios = [];
            $stmtTut = mysqli_prepare(
                $conn,
                "SELECT DISTINCT t.usuario_id
                 FROM alumno_curso ac
                 INNER JOIN alumnos a ON a.id = ac.alumno_id AND a.estado = 'Activo'
                 INNER JOIN alumno_tutor at ON at.alumno_id = a.id
                 INNER JOIN tutores t ON t.id = at.tutor_id
                 INNER JOIN usuarios u ON u.id = t.usuario_id AND u.activo = 1
                 WHERE ac.curso_id = ?
                   AND ac.es_actual = 1"
            );
            if ($stmtTut) {
                mysqli_stmt_bind_param($stmtTut, "i", $cur_id);
                mysqli_stmt_execute($stmtTut);
                $resTut = mysqli_stmt_get_result($stmtTut);
                while ($rt = mysqli_fetch_assoc($resTut)) {
                    $tutores_usuarios[] = (int)$rt['usuario_id'];
                }
                mysqli_stmt_close($stmtTut);
            }

            $cursoLabel = '';
            foreach ($mis_cursos as $mc) {
                if ((int)$mc['id'] === $cur_id) {
                    $cursoLabel = $mc['anio'] . '° ' . $mc['division'] . 'ª ' . $mc['especialidad'];
                    break;
                }
            }

            mysqli_begin_transaction($conn);
            try {
                $asuntoFinal = $asunto !== '' ? "[Aviso $cursoLabel] $asunto" : "Aviso general - $cursoLabel";

                $stmtConv = mysqli_prepare(
                    $conn,
                    "INSERT INTO conversaciones (creada_por_usuario_id, curso_id, asunto, activa)
                     VALUES (?, ?, ?, 1)"
                );
                mysqli_stmt_bind_param($stmtConv, "iis", $preceptor_id, $cur_id, $asuntoFinal);
                if (!mysqli_stmt_execute($stmtConv)) {
                    throw new Exception("No se pudo crear el aviso grupal.");
                }
                $conv_id = mysqli_insert_id($conn);
                mysqli_stmt_close($stmtConv);

                $participantes = array_unique(array_merge([$preceptor_id], $tutores_usuarios));
                $stmtPart = mysqli_prepare(
                    $conn,
                    "INSERT INTO conversacion_participantes (conversacion_id, usuario_id) VALUES (?, ?)"
                );
                foreach ($participantes as $uid) {
                    mysqli_stmt_bind_param($stmtPart, "ii", $conv_id, $uid);
                    if (!mysqli_stmt_execute($stmtPart)) {
                        throw new Exception("No se pudo asociar un participante al aviso grupal.");
                    }
                }
                mysqli_stmt_close($stmtPart);

                $stmtMsg = mysqli_prepare(
                    $conn,
                    "INSERT INTO mensajes (conversacion_id, remitente_id, contenido) VALUES (?, ?, ?)"
                );
                mysqli_stmt_bind_param($stmtMsg, "iis", $conv_id, $preceptor_id, $contenido);
                if (!mysqli_stmt_execute($stmtMsg)) {
                    throw new Exception("No se pudo enviar el aviso.");
                }
                mysqli_stmt_close($stmtMsg);

                $totalTutoresNotif = count($tutores_usuarios);
                registrarAuditoria($conn, 'AVISO_GRUPAL', 'conversaciones', $conv_id, "Aviso grupal a $cursoLabel ($totalTutoresNotif tutor/es)");
                mysqli_commit($conn);
                header("Location: mensajeria.php?ok=2&tutores=" . $totalTutoresNotif);
                exit;
            } catch (Exception $e) {
                mysqli_rollback($conn);
                $mensaje_resultado = "Error al enviar el aviso grupal: " . $e->getMessage();
                $tipo_resultado = "error";
            }
        }
    } else {
        $mensaje_resultado = "Seleccione un tipo de destinatario válido.";
        $tipo_resultado = "error";
    }
}

if (isset($_GET['ok'])) {
    if ($_GET['ok'] === '1') {
        $mensaje_resultado = "Mensaje enviado con éxito.";
        $tipo_resultado = "success";
    } elseif ($_GET['ok'] === '2') {
        $nTut = (int)($_GET['tutores'] ?? 0);
        $mensaje_resultado = "Aviso grupal enviado con éxito ($nTut tutor/es vinculados al curso).";
        $tipo_resultado = "success";
    }
}

// Obtener conversaciones en las que participa el preceptor
$conversaciones_privadas = [];
$conversaciones_grupales = [];

$stmtConvs = mysqli_prepare(
    $conn,
    "SELECT
        c.id,
        c.curso_id,
        c.asunto,
        c.creada_at,
        c.activa,
        cur.anio,
        cur.division,
        cur.especialidad,
        (
            SELECT m.contenido
            FROM mensajes m
            WHERE m.conversacion_id = c.id
            ORDER BY m.fecha_envio DESC, m.id DESC
            LIMIT 1
        ) AS ultimo_mensaje,
        (
            SELECT m.fecha_envio
            FROM mensajes m
            WHERE m.conversacion_id = c.id
            ORDER BY m.fecha_envio DESC, m.id DESC
            LIMIT 1
        ) AS ultima_fecha,
        (
            SELECT CONCAT(u2.apellido, ', ', u2.nombre, ' (', r2.nombre, ')')
            FROM conversacion_participantes cp2
            INNER JOIN usuarios u2 ON u2.id = cp2.usuario_id
            INNER JOIN roles r2 ON r2.id = u2.rol_id
            WHERE cp2.conversacion_id = c.id
              AND cp2.usuario_id <> ?
            LIMIT 1
        ) AS otro_participante,
        (
            SELECT COUNT(*)
            FROM mensajes m
            LEFT JOIN mensaje_lecturas ml
                ON ml.mensaje_id = m.id
               AND ml.usuario_id = ?
            WHERE m.conversacion_id = c.id
              AND m.remitente_id <> ?
              AND ml.id IS NULL
        ) AS no_leidos
     FROM conversaciones c
     INNER JOIN conversacion_participantes cp
        ON cp.conversacion_id = c.id
     LEFT JOIN cursos cur
        ON cur.id = c.curso_id
     WHERE cp.usuario_id = ?
     ORDER BY COALESCE(ultima_fecha, c.creada_at) DESC"
);

if ($stmtConvs) {
    mysqli_stmt_bind_param($stmtConvs, "iiii", $preceptor_id, $preceptor_id, $preceptor_id, $preceptor_id);
    mysqli_stmt_execute($stmtConvs);
    $resConvs = mysqli_stmt_get_result($stmtConvs);
    while ($row = mysqli_fetch_assoc($resConvs)) {
        if ($row['curso_id'] !== null) {
            $conversaciones_grupales[] = $row;
        } else {
            $conversaciones_privadas[] = $row;
        }
    }
    mysqli_stmt_close($stmtConvs);
}

// Usuarios disponibles para mensajería privada (EXCLUYE rol Alumno por normativa institucional)
$usuarios = [];
$stmtUsr = mysqli_prepare(
    $conn,
    "SELECT u.id, u.nombre, u.apellido, r.nombre AS rol
     FROM usuarios u
     INNER JOIN roles r ON u.rol_id = r.id
     WHERE u.id <> ?
       AND u.activo = 1
       AND r.nombre <> 'Alumno'
     ORDER BY r.nombre ASC, u.apellido ASC, u.nombre ASC"
);
if ($stmtUsr) {
    mysqli_stmt_bind_param($stmtUsr, "i", $preceptor_id);
    mysqli_stmt_execute($stmtUsr);
    $resUsr = mysqli_stmt_get_result($stmtUsr);
    while ($row = mysqli_fetch_assoc($resUsr)) {
        $usuarios[] = $row;
    }
    mysqli_stmt_close($stmtUsr);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>GEdeCon - Mensajería</title>
    <link rel="stylesheet" href="../css/style.css?v=20261130b">
    <link rel="stylesheet" href="../css/preceptor_sidebar.css">
    <link rel="stylesheet" href="../css/preceptor_mensajeria.css">
    <style>
        .conv-link {
            display: block;
            text-decoration: none;
            color: inherit;
            background: #fff;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 14px 16px;
            margin-bottom: 10px;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .conv-link:hover {
            border-color: var(--primary);
            box-shadow: 0 2px 8px rgba(0, 103, 184, 0.12);
        }
        .conv-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 6px;
        }
        .conv-badge-unread {
            background: #dc3545;
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            padding: 2px 8px;
            border-radius: 12px;
            margin-left: 6px;
        }
        .conv-preview {
            font-size: 13px;
            color: #555;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
    </style>
</head>
<body>
    <div class="container">
        <?php include("../includes/sidebar_preceptor.php"); ?>

        <div class="main">
            <div class="page-header">
                <h1>Mensajería Interna</h1>
                <p>Comunícate de forma privada con tutores, directivos o profesores, o envía avisos generales a los tutores de un curso.</p>
            </div>

            <?php if (!empty($mensaje_resultado)): ?>
                <div class="alert-box alert-<?php echo htmlspecialchars($tipo_resultado, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo htmlspecialchars($mensaje_resultado, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <div class="mensajeria-layout">
                <!-- Columna Izquierda: Conversaciones -->
                <div class="mensajes-panel-card">
                    <div class="tabs-header">
                        <button type="button" class="tab-btn active" onclick="switchTab(event, 'tab-conversaciones')">
                            Privadas (<?php echo count($conversaciones_privadas); ?>)
                        </button>
                        <button type="button" class="tab-btn" onclick="switchTab(event, 'tab-grupos')">
                            Canal General / Cursos (<?php echo count($conversaciones_grupales); ?>)
                        </button>
                    </div>

                    <div class="tabs-content">
                        <!-- Privadas -->
                        <div id="tab-conversaciones" class="tab-panel active">
                            <div class="chat-list">
                                <?php if (count($conversaciones_privadas) > 0): ?>
                                    <?php foreach ($conversaciones_privadas as $c): ?>
                                        <a href="conversacion.php?id=<?php echo (int)$c['id']; ?>" class="conv-link">
                                            <div class="conv-top">
                                                <div>
                                                    <strong><?php echo htmlspecialchars($c['asunto'] ?: 'Sin asunto', ENT_QUOTES, 'UTF-8'); ?></strong>
                                                    <?php if ((int)$c['no_leidos'] > 0): ?>
                                                        <span class="conv-badge-unread"><?php echo (int)$c['no_leidos']; ?> nuevo(s)</span>
                                                    <?php endif; ?>
                                                </div>
                                                <span class="msg-date"><?php echo date('d/m H:i', strtotime($c['ultima_fecha'] ?: $c['creada_at'])); ?></span>
                                            </div>
                                            <div style="font-size:12px; color:#666; margin-bottom:4px;">
                                                Con: <?php echo htmlspecialchars($c['otro_participante'] ?? 'Usuario', ENT_QUOTES, 'UTF-8'); ?>
                                            </div>
                                            <div class="conv-preview">
                                                <?php echo htmlspecialchars($c['ultimo_mensaje'] ?? 'Sin mensajes aún.', ENT_QUOTES, 'UTF-8'); ?>
                                            </div>
                                        </a>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="empty-state">
                                        <p>No tienes conversaciones privadas registradas.</p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Grupales / Cursos -->
                        <div id="tab-grupos" class="tab-panel">
                            <div class="chat-list">
                                <?php if (count($conversaciones_grupales) > 0): ?>
                                    <?php foreach ($conversaciones_grupales as $c): ?>
                                        <a href="conversacion.php?id=<?php echo (int)$c['id']; ?>" class="conv-link">
                                            <div class="conv-top">
                                                <div>
                                                    <strong><?php echo htmlspecialchars($c['asunto'] ?: 'Aviso general', ENT_QUOTES, 'UTF-8'); ?></strong>
                                                    <?php if ((int)$c['no_leidos'] > 0): ?>
                                                        <span class="conv-badge-unread"><?php echo (int)$c['no_leidos']; ?> nuevo(s)</span>
                                                    <?php endif; ?>
                                                </div>
                                                <span class="msg-date"><?php echo date('d/m H:i', strtotime($c['ultima_fecha'] ?: $c['creada_at'])); ?></span>
                                            </div>
                                            <div style="font-size:12px; color:#0067B8; margin-bottom:4px;">
                                                Curso: <?php echo (int)$c['anio']; ?>° <?php echo (int)$c['division']; ?>ª - <?php echo htmlspecialchars($c['especialidad'] ?? '', ENT_QUOTES, 'UTF-8'); ?>
                                            </div>
                                            <div class="conv-preview">
                                                <?php echo htmlspecialchars($c['ultimo_mensaje'] ?? 'Sin mensajes.', ENT_QUOTES, 'UTF-8'); ?>
                                            </div>
                                        </a>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="empty-state">
                                        <p>No hay avisos grupales enviados a tus cursos.</p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Columna Derecha: Redactar -->
                <div class="card compose-card">
                    <h2>Enviar Mensaje Nuevo</h2>

                    <form method="POST" id="formMensaje">
    <?php echo csrfField(); ?>
                        <div class="form-group-radio">
                            <label>Canal / Tipo de Destinatario:</label>
                            <div class="radio-options">
                                <label class="radio-label">
                                    <input type="radio" name="tipo_destino" value="usuario" checked onclick="toggleDestino('usuario')">
                                    Privado (Usuario)
                                </label>
                                <label class="radio-label">
                                    <input type="radio" name="tipo_destino" value="curso" onclick="toggleDestino('curso')">
                                    General (Tutores del Curso)
                                </label>
                            </div>
                        </div>

                        <div class="form-group" id="group-usuario">
                            <label for="destinatario_id">Seleccionar Destinatario:</label>
                            <select name="destinatario_id" id="destinatario_id">
                                <option value="">Selecciona destinatario...</option>
                                <?php
                                    $current_role = "";
                                    foreach ($usuarios as $u) {
                                        if ($current_role !== $u['rol']) {
                                            if ($current_role !== "") echo "</optgroup>";
                                            $current_role = $u['rol'];
                                            echo "<optgroup label='" . htmlspecialchars($current_role, ENT_QUOTES, 'UTF-8') . "'>";
                                        }
                                        echo "<option value='" . (int)$u['id'] . "'>" . htmlspecialchars($u['apellido'] . ', ' . $u['nombre'], ENT_QUOTES, 'UTF-8') . "</option>";
                                    }
                                    if ($current_role !== "") echo "</optgroup>";
                                ?>
                            </select>
                        </div>

                        <div class="form-group hidden" id="group-curso">
                            <label for="curso_destino_id">Seleccionar Curso de Destino:</label>
                            <select name="curso_destino_id" id="curso_destino_id">
                                <option value="">Selecciona curso...</option>
                                <?php foreach ($mis_cursos as $c): ?>
                                    <option value="<?php echo (int)$c['id']; ?>">
                                        <?php echo (int)$c['anio']; ?>° <?php echo (int)$c['division']; ?>ª - <?php echo htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="asunto">Asunto:</label>
                            <input type="text" name="asunto" id="asunto" maxlength="150" placeholder="Ej: Reunión de padres, Aviso de inasistencias...">
                        </div>

                        <div class="form-group">
                            <label for="contenido">Mensaje:</label>
                            <textarea name="contenido" id="contenido" rows="5" placeholder="Escribe el contenido del mensaje aquí..." required></textarea>
                        </div>

                        <button type="submit" name="enviar_mensaje" class="btn-send">
                            Enviar Mensaje
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <script>
    function switchTab(evt, tabId) {
        document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
        document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
        document.getElementById(tabId).classList.add('active');
        evt.currentTarget.classList.add('active');
    }

    function toggleDestino(tipo) {
        const groupUsuario = document.getElementById('group-usuario');
        const groupCurso = document.getElementById('group-curso');
        const selectUsuario = document.getElementById('destinatario_id');
        const selectCurso = document.getElementById('curso_destino_id');

        if (tipo === 'usuario') {
            groupUsuario.classList.remove('hidden');
            groupCurso.classList.add('hidden');
            selectUsuario.required = true;
            selectCurso.required = false;
            selectCurso.value = '';
        } else {
            groupUsuario.classList.add('hidden');
            groupCurso.classList.remove('hidden');
            selectUsuario.required = false;
            selectCurso.required = true;
            selectUsuario.value = '';
        }
    }

    document.addEventListener('DOMContentLoaded', () => toggleDestino('usuario'));
    </script>
</body>
</html>
