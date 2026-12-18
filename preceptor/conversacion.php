<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/mensajeria_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Preceptor"]);
requerirPermiso($conn, 'mensajeria');
asegurarTablaMensajesEliminados($conn);

$usuario_id = (int)$_SESSION['usuario_id'];
$conversacion_id = (int)($_GET['id'] ?? 0);

if ($conversacion_id <= 0) {
    header("Location: mensajeria.php");
    exit;
}

$mensaje = "";
$tipo_mensaje = "";

// Verificar pertenencia a la conversación
$stmt = mysqli_prepare(
    $conn,
    "SELECT c.id, c.asunto, c.creada_at, c.activa, c.curso_id, cur.anio, cur.division, cur.especialidad
     FROM conversaciones c
     INNER JOIN conversacion_participantes cp ON cp.conversacion_id = c.id
     LEFT JOIN cursos cur ON cur.id = c.curso_id
     WHERE c.id = ? AND cp.usuario_id = ?
     LIMIT 1"
);
mysqli_stmt_bind_param($stmt, "ii", $conversacion_id, $usuario_id);
mysqli_stmt_execute($stmt);
$resConv = mysqli_stmt_get_result($stmt);
$conversacion = mysqli_fetch_assoc($resConv);
mysqli_stmt_close($stmt);

if (!$conversacion) {
    header("Location: mensajeria.php");
    exit;
}

$permiteRespuestas = conversacionPermiteRespuestas(
    $conn,
    $conversacion_id,
    $usuario_id,
    $conversacion['curso_id'] !== null ? (int)$conversacion['curso_id'] : null
);

// Eliminar mensaje solo para mí
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['eliminar_mensaje_id'])) {
    $msgDelId = (int)$_POST['eliminar_mensaje_id'];
    if (eliminarMensajeParaUsuario($conn, $msgDelId, $conversacion_id, $usuario_id)) {
        header("Location: conversacion.php?id=" . $conversacion_id . "&del=1");
        exit;
    }
    $mensaje = "No se pudo eliminar el mensaje seleccionado.";
    $tipo_mensaje = "error";
}

if (isset($_GET['del']) && $_GET['del'] === '1' && $mensaje === '') {
    $mensaje = "Mensaje eliminado solo para vos. El otro participante lo sigue conservando.";
    $tipo_mensaje = "success";
}

// Enviar respuesta
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['enviar_respuesta'])) {
    $contenido = trim($_POST['contenido'] ?? '');
    if ($contenido === '') {
        $mensaje = "El mensaje no puede estar vacío.";
        $tipo_mensaje = "error";
    } elseif (!(int)$conversacion['activa']) {
        $mensaje = "Esta conversación está cerrada.";
        $tipo_mensaje = "error";
    } elseif (!$permiteRespuestas) {
        $mensaje = "No se pueden enviar respuestas porque el destinatario no tiene acceso a mensajería.";
        $tipo_mensaje = "error";
    } else {
        $stmtIns = mysqli_prepare(
            $conn,
            "INSERT INTO mensajes (conversacion_id, remitente_id, contenido) VALUES (?, ?, ?)"
        );
        mysqli_stmt_bind_param($stmtIns, "iis", $conversacion_id, $usuario_id, $contenido);
        if (mysqli_stmt_execute($stmtIns)) {
            mysqli_stmt_close($stmtIns);
            header("Location: conversacion.php?id=" . $conversacion_id);
            exit;
        }
        $mensaje = "Error al enviar la respuesta.";
        $tipo_mensaje = "error";
        mysqli_stmt_close($stmtIns);
    }
}

// Marcar mensajes recibidos como leídos
$stmtRead = mysqli_prepare(
    $conn,
    "INSERT IGNORE INTO mensaje_lecturas (mensaje_id, usuario_id)
     SELECT m.id, ?
     FROM mensajes m
     WHERE m.conversacion_id = ?
       AND m.remitente_id <> ?"
);
if ($stmtRead) {
    mysqli_stmt_bind_param($stmtRead, "iii", $usuario_id, $conversacion_id, $usuario_id);
    mysqli_stmt_execute($stmtRead);
    mysqli_stmt_close($stmtRead);
}

// Obtener mensajes del hilo con carga progresiva (últimos N mensajes)
$limiteMensajes = max(40, min(500, (int)($_GET['limit'] ?? 40)));
$totalMensajesHilo = 0;
$stmtCntM = mysqli_prepare(
    $conn,
    "SELECT COUNT(*) AS total
     FROM mensajes m
     WHERE m.conversacion_id = ?
       AND NOT EXISTS (
           SELECT 1
           FROM mensaje_eliminados_usuario meu
           WHERE meu.mensaje_id = m.id
             AND meu.usuario_id = ?
       )"
);
if ($stmtCntM) {
    mysqli_stmt_bind_param($stmtCntM, "ii", $conversacion_id, $usuario_id);
    mysqli_stmt_execute($stmtCntM);
    $totalMensajesHilo = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCntM))['total'] ?? 0);
    mysqli_stmt_close($stmtCntM);
}

$mensajes = [];
$stmtMsgs = mysqli_prepare(
    $conn,
    "SELECT * FROM (
         SELECT m.id, m.remitente_id, m.contenido, m.fecha_envio, u.nombre, u.apellido, r.nombre AS rol
         FROM mensajes m
         INNER JOIN usuarios u ON u.id = m.remitente_id
         INNER JOIN roles r ON r.id = u.rol_id
         WHERE m.conversacion_id = ?
           AND NOT EXISTS (
               SELECT 1
               FROM mensaje_eliminados_usuario meu
               WHERE meu.mensaje_id = m.id
                 AND meu.usuario_id = ?
           )
         ORDER BY m.fecha_envio DESC, m.id DESC
         LIMIT ?
     ) AS sub
     ORDER BY sub.fecha_envio ASC, sub.id ASC"
);
mysqli_stmt_bind_param($stmtMsgs, "iii", $conversacion_id, $usuario_id, $limiteMensajes);
mysqli_stmt_execute($stmtMsgs);
$resMsgs = mysqli_stmt_get_result($stmtMsgs);
while ($row = mysqli_fetch_assoc($resMsgs)) {
    $mensajes[] = $row;
}
mysqli_stmt_close($stmtMsgs);
$hayMensajesAnteriores = ($totalMensajesHilo > count($mensajes));
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Conversación - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_preceptor.php"); ?>

    <?php
    $esGrupoConv = ($conversacion['curso_id'] !== null);
    $tituloConv = $conversacion['asunto'] ?: ($esGrupoConv ? 'Aviso general' : 'Sin asunto');
    $subtituloConv = $esGrupoConv
        ? ('Canal General · ' . formatearCurso($conversacion['anio'], $conversacion['division']) . ' ' . ($conversacion['especialidad'] ?? ''))
        : ('Conversación privada · Creada el ' . date('d/m/Y H:i', strtotime($conversacion['creada_at'])));
    ?>

    <div class="main">
        <?php if ($mensaje !== ""): ?>
            <div class="alert-<?php echo htmlspecialchars($tipo_mensaje, ENT_QUOTES, 'UTF-8'); ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <div class="chat-shell">
            <div class="chat-shell-head">
                <div class="chat-head-left">
                    <span class="msg-avatar <?php echo $esGrupoConv ? 'is-group' : ''; ?>" aria-hidden="true">
                        <?php echo $esGrupoConv ? ((int)$conversacion['anio'] . '°') : htmlspecialchars(inicialesChat($tituloConv), ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                    <div class="chat-head-info">
                        <h2><?php echo htmlspecialchars($tituloConv, ENT_QUOTES, 'UTF-8'); ?></h2>
                        <div class="chat-head-sub"><?php echo htmlspecialchars($subtituloConv, ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                </div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span class="msg-role-tag">
                        <?php echo (int)$conversacion['activa'] === 1 ? 'Activa' : 'Cerrada'; ?>
                    </span>
                    <a href="mensajeria.php" class="btn-small btn-secondary">Bandeja</a>
                </div>
            </div>

            <div class="chat-thread" id="chatThread">
                <?php if ($hayMensajesAnteriores): ?>
                    <div style="text-align:center; margin-bottom:6px;">
                        <a href="conversacion.php?id=<?php echo (int)$conversacion_id; ?>&limit=<?php echo $limiteMensajes + 40; ?>" class="btn-small btn-secondary">
                            Cargar mensajes anteriores (<?php echo $totalMensajesHilo - count($mensajes); ?> más)
                        </a>
                    </div>
                <?php endif; ?>
                <?php if (count($mensajes) > 0):
                    $ultimoDiaP = '';
                    foreach ($mensajes as $m):
                        $esPropio = ((int)$m['remitente_id'] === $usuario_id);
                        $diaP = etiquetaDiaChat($m['fecha_envio']);
                        if ($diaP !== '' && $diaP !== $ultimoDiaP):
                            $ultimoDiaP = $diaP;
                ?>
                            <div class="chat-day-sep"><?php echo htmlspecialchars($diaP, ENT_QUOTES, 'UTF-8'); ?></div>
                        <?php endif; ?>
                        <div class="chat-bubble <?php echo $esPropio ? 'own' : 'other'; ?>">
                            <?php if (!$esPropio): ?>
                                <div class="chat-bubble-author">
                                    <?php echo htmlspecialchars($m['nombre'] . ' ' . $m['apellido'] . ' · ' . etiquetaRolMensajeria($m['rol']), ENT_QUOTES, 'UTF-8'); ?>
                                </div>
                            <?php endif; ?>
                            <div class="chat-bubble-text"><?php echo htmlspecialchars($m['contenido'], ENT_QUOTES, 'UTF-8'); ?></div>
                            <div class="chat-bubble-footer">
                                <span class="chat-bubble-time"><?php echo date('H:i', strtotime($m['fecha_envio'])); ?></span>
                                <form method="POST" class="chat-del-form" onsubmit="return confirm('¿Eliminar este mensaje solo para vos? El otro participante lo seguirá viendo.');">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="eliminar_mensaje_id" value="<?php echo (int)$m['id']; ?>">
                                    <button type="submit" class="chat-del-btn" title="Eliminar este mensaje solo para mí">Eliminar para mí</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="msg-empty-inbox">Todavía no hay mensajes en esta conversación.</div>
                <?php endif; ?>
            </div>

            <?php if ((int)$conversacion['activa'] === 1 && $permiteRespuestas): ?>
                <form method="POST" class="chat-composer" id="chatComposerForm">
                    <?php echo csrfField(); ?>
                    <textarea name="contenido" id="chatComposerInput" rows="1" maxlength="2000" placeholder="Escribí un mensaje..." required></textarea>
                    <button type="submit" name="enviar_respuesta" value="1" class="btn">Enviar</button>
                </form>
            <?php elseif ((int)$conversacion['activa'] !== 1): ?>
                <div class="chat-closed-bar">Esta conversación está cerrada y no permite nuevas respuestas.</div>
            <?php else: ?>
                <div class="chat-closed-bar">Esta conversación no admite nuevas respuestas porque el otro participante no tiene acceso a mensajería.</div>
            <?php endif; ?>
        </div>
    </div>
</div>
<script>
(function () {
    var thread = document.getElementById('chatThread');
    if (thread) { thread.scrollTop = thread.scrollHeight; }
    var ta = document.getElementById('chatComposerInput');
    if (ta) {
        ta.addEventListener('input', function () {
            ta.style.height = 'auto';
            ta.style.height = Math.min(ta.scrollHeight, 130) + 'px';
        });
        ta.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' && (ev.ctrlKey || ev.metaKey)) {
                var btn = document.querySelector('#chatComposerForm button[type="submit"]');
                if (btn) btn.click();
            }
        });
    }
})();
</script>
</body>
</html>
