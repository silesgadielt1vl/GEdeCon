<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/mensajeria_helper.php");

protegerRol(["Preceptor"]);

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

// Obtener mensajes del hilo
$mensajes = [];
$stmtMsgs = mysqli_prepare(
    $conn,
    "SELECT m.id, m.remitente_id, m.contenido, m.fecha_envio, u.nombre, u.apellido, r.nombre AS rol
     FROM mensajes m
     INNER JOIN usuarios u ON u.id = m.remitente_id
     INNER JOIN roles r ON r.id = u.rol_id
     WHERE m.conversacion_id = ?
     ORDER BY m.fecha_envio ASC, m.id ASC"
);
mysqli_stmt_bind_param($stmtMsgs, "i", $conversacion_id);
mysqli_stmt_execute($stmtMsgs);
$resMsgs = mysqli_stmt_get_result($stmtMsgs);
while ($row = mysqli_fetch_assoc($resMsgs)) {
    $mensajes[] = $row;
}
mysqli_stmt_close($stmtMsgs);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Conversación - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261130b">
    <style>
        .chat-wrap { max-width: 900px; }
        .chat-box { display: flex; flex-direction: column; gap: 12px; margin: 20px 0; }
        .chat-msg { max-width: 72%; padding: 12px 16px; border-radius: 10px; }
        .chat-msg.own { align-self: flex-end; background: #dbeafe; }
        .chat-msg.other { align-self: flex-start; background: #ffffff; border: 1px solid #e2e8f0; }
        .chat-meta { font-size: 12px; font-weight: 700; margin-bottom: 4px; color: #334155; }
        .chat-date { font-size: 11px; color: #64748b; margin-top: 6px; }
    </style>
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_preceptor.php"); ?>

    <div class="main">
        <div class="chat-wrap">
            <p style="margin-bottom: 14px;">
                <a href="mensajeria.php" style="color: var(--primary); text-decoration: none; font-weight: 600;">← Volver a Mensajería</a>
            </p>

            <div class="card">
                <h2><?php echo htmlspecialchars($conversacion['asunto'] ?: 'Sin asunto', ENT_QUOTES, 'UTF-8'); ?></h2>
                <p style="color:#666; font-size:13px; margin-top:6px;">
                    <?php if ($conversacion['curso_id'] !== null): ?>
                        Canal General — Curso <?php echo (int)$conversacion['anio']; ?>° <?php echo (int)$conversacion['division']; ?>ª (<?php echo htmlspecialchars($conversacion['especialidad'] ?? '', ENT_QUOTES, 'UTF-8'); ?>)
                    <?php else: ?>
                        Conversación privada
                    <?php endif; ?>
                    · Creada el <?php echo date('d/m/Y H:i', strtotime($conversacion['creada_at'])); ?>
                </p>
            </div>

            <?php if ($mensaje !== ""): ?>
                <div class="alert-<?php echo htmlspecialchars($tipo_mensaje, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <div class="chat-box">
                <?php foreach ($mensajes as $m):
                    $esPropio = ((int)$m['remitente_id'] === $usuario_id);
                ?>
                    <div class="chat-msg <?php echo $esPropio ? 'own' : 'other'; ?>">
                        <div class="chat-meta">
                            <?php echo $esPropio ? 'Tú' : htmlspecialchars($m['nombre'] . ' ' . $m['apellido'] . ' (' . etiquetaRolMensajeria($m['rol']) . ')', ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                        <div style="white-space: pre-wrap;"><?php echo htmlspecialchars($m['contenido'], ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="chat-date"><?php echo date('d/m/Y H:i', strtotime($m['fecha_envio'])); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>

            <?php if ((int)$conversacion['activa'] === 1 && $permiteRespuestas): ?>
                <div class="card">
                    <h3 style="margin-bottom:10px;">Responder</h3>
                    <form method="POST">
    <?php echo csrfField(); ?>
                        <textarea name="contenido" rows="4" placeholder="Escribí tu respuesta..." required></textarea>
                        <button type="submit" name="enviar_respuesta" class="btn">Enviar respuesta</button>
                    </form>
                </div>
            <?php elseif ((int)$conversacion['activa'] !== 1): ?>
                <div class="card">
                    <p style="margin:0; color:#64748b;">Esta conversación está cerrada y no permite nuevas respuestas.</p>
                </div>
            <?php else: ?>
                <div class="card">
                    <p style="margin:0; color:#64748b;">Esta conversación no admite nuevas respuestas porque el otro participante no tiene acceso a mensajería.</p>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
