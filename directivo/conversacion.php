<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/mensajeria_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'mensajeria');
asegurarTablaMensajesEliminados($conn);

$usuario_id = (int)($_SESSION["usuario_id"] ?? $_SESSION["id"] ?? 0);

$conversacion_id = (int)($_GET["id"] ?? 0);

$mensaje = "";
$tipo_mensaje = "";


/*
 * ---------------------------------------------------------
 * VALIDAR CONVERSACIÓN
 * ---------------------------------------------------------
 */

if ($conversacion_id <= 0) {
    gedeconMostrarError('Conversación no válida', 'El identificador de conversación solicitado no es válido.', 400, 'mensajes.php', 'Volver a Mensajes');
}


/*
 * ---------------------------------------------------------
 * COMPROBAR QUE EL USUARIO PARTICIPE
 * ---------------------------------------------------------
 */

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        c.id,
        c.curso_id,
        c.asunto,
        c.creada_at,
        c.activa
     FROM conversaciones c
     INNER JOIN conversacion_participantes cp
        ON cp.conversacion_id = c.id
     WHERE c.id = ?
       AND cp.usuario_id = ?
     LIMIT 1"
);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $conversacion_id,
    $usuario_id
);

mysqli_stmt_execute($stmt);

$resultadoConversacion = mysqli_stmt_get_result($stmt);

if (mysqli_num_rows($resultadoConversacion) === 0) {
    mysqli_stmt_close($stmt);
    gedeconMostrarError('Acceso denegado', 'No tenés permiso para acceder a esta conversación.', 403, 'mensajes.php', 'Volver a Mensajes');
}

$conversacion = mysqli_fetch_assoc($resultadoConversacion);

mysqli_stmt_close($stmt);

$permiteRespuestas = conversacionPermiteRespuestas(
    $conn,
    $conversacion_id,
    $usuario_id,
    $conversacion["curso_id"] !== null ? (int)$conversacion["curso_id"] : null
);


/*
 * ---------------------------------------------------------
 * ELIMINAR MENSAJE SOLO PARA MÍ
 * ---------------------------------------------------------
 */
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["eliminar_mensaje_id"])) {
    $msgDelId = (int)$_POST["eliminar_mensaje_id"];
    if (eliminarMensajeParaUsuario($conn, $msgDelId, $conversacion_id, $usuario_id)) {
        header("Location: conversacion.php?id=" . $conversacion_id . "&del=1");
        exit;
    }
    $mensaje = "No se pudo eliminar el mensaje seleccionado.";
    $tipo_mensaje = "error";
}

if (isset($_GET["del"]) && $_GET["del"] === "1" && $mensaje === "") {
    $mensaje = "Mensaje eliminado solo para vos. El otro participante lo sigue conservando.";
    $tipo_mensaje = "success";
}

/*
 * ---------------------------------------------------------
 * ENVIAR RESPUESTA
 * ---------------------------------------------------------
 */

if (isset($_POST["enviar_respuesta"])) {

    $contenido = trim(
        $_POST["contenido"] ?? ""
    );


    if ($contenido === "") {

        $mensaje = "El mensaje no puede estar vacío.";
        $tipo_mensaje = "error";

    } elseif (!$conversacion["activa"]) {

        $mensaje = "Esta conversación está cerrada.";
        $tipo_mensaje = "error";

    } elseif (!$permiteRespuestas) {

        $mensaje = "No se pueden enviar respuestas porque el destinatario no tiene acceso a mensajería.";
        $tipo_mensaje = "error";

    } else {

        /*
         * Insertar nuevo mensaje.
         */
        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO mensajes
            (
                conversacion_id,
                remitente_id,
                contenido
            )
            VALUES (?, ?, ?)"
        );

        mysqli_stmt_bind_param(
            $stmt,
            "iis",
            $conversacion_id,
            $usuario_id,
            $contenido
        );


        if (mysqli_stmt_execute($stmt)) {

            mysqli_stmt_close($stmt);

            /*
             * Recargar la página para evitar
             * reenviar el formulario al actualizar.
             */
            header(
                "Location: conversacion.php?id=" .
                $conversacion_id
            );

            exit;

        } else {

            $mensaje =
                "Error al enviar el mensaje: " .
                mysqli_stmt_error($stmt);

            $tipo_mensaje = "error";

            mysqli_stmt_close($stmt);
        }
    }
}


/*
 * ---------------------------------------------------------
 * MARCAR MENSAJES RECIBIDOS COMO LEÍDOS
 * ---------------------------------------------------------
 *
 * Solo se marcan como leídos los mensajes enviados
 * por otros usuarios.
 */

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        m.id
     FROM mensajes m
     WHERE m.conversacion_id = ?
       AND m.remitente_id != ?"
);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $conversacion_id,
    $usuario_id
);

mysqli_stmt_execute($stmt);

$resultadoMensajesParaLeer =
    mysqli_stmt_get_result($stmt);

mysqli_stmt_close($stmt);


while (
    $mensajeLeer =
    mysqli_fetch_assoc(
        $resultadoMensajesParaLeer
    )
) {

    $mensaje_id =
        (int)$mensajeLeer["id"];


    /*
     * Verificar si ya existe una lectura.
     */
    $stmt = mysqli_prepare(
        $conn,
        "SELECT id
         FROM mensaje_lecturas
         WHERE mensaje_id = ?
           AND usuario_id = ?
         LIMIT 1"
    );

    mysqli_stmt_bind_param(
        $stmt,
        "ii",
        $mensaje_id,
        $usuario_id
    );

    mysqli_stmt_execute($stmt);

    $resultadoLectura =
        mysqli_stmt_get_result($stmt);

    $yaLeido =
        mysqli_num_rows(
            $resultadoLectura
        ) > 0;

    mysqli_stmt_close($stmt);


    /*
     * Si todavía no está leído, registramos
     * la lectura.
     */
    if (!$yaLeido) {

        $stmt = mysqli_prepare(
            $conn,
            "INSERT INTO mensaje_lecturas
            (
                mensaje_id,
                usuario_id
            )
            VALUES (?, ?)"
        );

        mysqli_stmt_bind_param(
            $stmt,
            "ii",
            $mensaje_id,
            $usuario_id
        );

        mysqli_stmt_execute($stmt);

        mysqli_stmt_close($stmt);
    }
}


/*
 * ---------------------------------------------------------
 * OBTENER PARTICIPANTE
 * ---------------------------------------------------------
 */

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        u.id,
        u.nombre,
        u.apellido,
        u.username,
        r.nombre AS rol
     FROM conversacion_participantes cp
     INNER JOIN usuarios u
        ON u.id = cp.usuario_id
     INNER JOIN roles r
        ON r.id = u.rol_id
     WHERE cp.conversacion_id = ?
       AND cp.usuario_id != ?
     LIMIT 1"
);

mysqli_stmt_bind_param(
    $stmt,
    "ii",
    $conversacion_id,
    $usuario_id
);

mysqli_stmt_execute($stmt);

$resultadoParticipante =
    mysqli_stmt_get_result($stmt);

$participante =
    mysqli_fetch_assoc(
        $resultadoParticipante
    );

mysqli_stmt_close($stmt);


/*
 * ---------------------------------------------------------
 * OBTENER TODOS LOS MENSAJES
 * ---------------------------------------------------------
 */

$limiteMensajesDir = max(40, min(500, (int)($_GET["limit"] ?? 40)));
$totalMensajesDir = 0;
$stmtCntMD = mysqli_prepare(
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
if ($stmtCntMD) {
    mysqli_stmt_bind_param($stmtCntMD, "ii", $conversacion_id, $usuario_id);
    mysqli_stmt_execute($stmtCntMD);
    $totalMensajesDir = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCntMD))['total'] ?? 0);
    mysqli_stmt_close($stmtCntMD);
}

$stmt = mysqli_prepare(
    $conn,
    "SELECT * FROM (
         SELECT
             m.id,
             m.remitente_id,
             m.contenido,
             m.fecha_envio,
             u.nombre,
             u.apellido,
             r.nombre AS rol
          FROM mensajes m
          INNER JOIN usuarios u
             ON u.id = m.remitente_id
          INNER JOIN roles r
             ON r.id = u.rol_id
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

mysqli_stmt_bind_param(
    $stmt,
    "iii",
    $conversacion_id,
    $usuario_id,
    $limiteMensajesDir
);

mysqli_stmt_execute($stmt);

$resultadoMensajes =
    mysqli_stmt_get_result($stmt);

?>

<!DOCTYPE html>

<html lang="es">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>
        Conversación
    </title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261218a"
    >
</head>
<body>
<div class="container">
    <?php
    if ($_SESSION["rol"] === "Administrador") {
        include("../includes/sidebar_admin.php");
    } else {
        include("../includes/sidebar_directivo.php");
    }

    $tituloChat = $participante
        ? trim($participante["nombre"] . " " . $participante["apellido"])
        : "Conversación";
    $subtituloChat = ($conversacion["asunto"] ?: "Sin asunto")
        . ($participante ? " · " . etiquetaRolMensajeria($participante["rol"]) : "");
    $mensajesLista = [];
    while ($resultadoMensajes && ($filaM = mysqli_fetch_assoc($resultadoMensajes))) {
        $mensajesLista[] = $filaM;
    }
    ?>

    <div class="main">
        <?php if ($mensaje !== ""): ?>
            <div class="alert-<?php echo htmlspecialchars($tipo_mensaje, ENT_QUOTES, "UTF-8"); ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, "UTF-8"); ?>
            </div>
        <?php endif; ?>

        <div class="chat-shell">
            <div class="chat-shell-head">
                <div class="chat-head-left">
                    <span class="msg-avatar" aria-hidden="true"><?php echo htmlspecialchars(inicialesChat($tituloChat), ENT_QUOTES, 'UTF-8'); ?></span>
                    <div class="chat-head-info">
                        <h2><?php echo htmlspecialchars($tituloChat, ENT_QUOTES, 'UTF-8'); ?></h2>
                        <div class="chat-head-sub"><?php echo htmlspecialchars($subtituloChat, ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                </div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span class="msg-role-tag">
                        <?php echo $conversacion["activa"] ? "Activa" : "Cerrada"; ?>
                    </span>
                    <a href="mensajes.php" class="btn-small btn-secondary">Bandeja</a>
                </div>
            </div>

            <div class="chat-thread" id="chatThread">
                <?php if ($totalMensajesDir > count($mensajesLista)): ?>
                    <div style="text-align:center; margin-bottom:6px;">
                        <a href="conversacion.php?id=<?php echo (int)$conversacion_id; ?>&limit=<?php echo $limiteMensajesDir + 40; ?>" class="btn-small btn-secondary">
                            Cargar mensajes anteriores (<?php echo $totalMensajesDir - count($mensajesLista); ?> más)
                        </a>
                    </div>
                <?php endif; ?>
                <?php if (count($mensajesLista) > 0):
                    $ultimoDia = '';
                    foreach ($mensajesLista as $m):
                        $esPropio = ((int)$m["remitente_id"] === $usuario_id);
                        $diaActual = etiquetaDiaChat($m["fecha_envio"]);
                        if ($diaActual !== '' && $diaActual !== $ultimoDia):
                            $ultimoDia = $diaActual;
                ?>
                            <div class="chat-day-sep"><?php echo htmlspecialchars($diaActual, ENT_QUOTES, 'UTF-8'); ?></div>
                        <?php endif; ?>
                        <div class="chat-bubble <?php echo $esPropio ? 'own' : 'other'; ?>">
                            <?php if (!$esPropio): ?>
                                <div class="chat-bubble-author">
                                    <?php echo htmlspecialchars($m["nombre"] . " " . $m["apellido"] . " · " . etiquetaRolMensajeria($m["rol"]), ENT_QUOTES, "UTF-8"); ?>
                                </div>
                            <?php endif; ?>
                            <div class="chat-bubble-text"><?php echo htmlspecialchars($m["contenido"], ENT_QUOTES, "UTF-8"); ?></div>
                            <div class="chat-bubble-footer">
                                <span class="chat-bubble-time"><?php echo date("H:i", strtotime($m["fecha_envio"])); ?></span>
                                <form method="POST" class="chat-del-form" onsubmit="return confirm('¿Eliminar este mensaje solo para vos? El otro participante lo seguirá viendo.');">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="eliminar_mensaje_id" value="<?php echo (int)$m["id"]; ?>">
                                    <button type="submit" class="chat-del-btn" title="Eliminar este mensaje solo para mí">Eliminar para mí</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="msg-empty-inbox">Esta conversación todavía no tiene mensajes.</div>
                <?php endif; ?>
            </div>

            <?php if ($conversacion["activa"] && $permiteRespuestas): ?>
                <form method="POST" class="chat-composer" id="chatComposerForm">
                    <?php echo csrfField(); ?>
                    <textarea name="contenido" id="chatComposerInput" rows="1" maxlength="2000" placeholder="Escribí un mensaje..." required></textarea>
                    <button type="submit" name="enviar_respuesta" value="1" class="btn">Enviar</button>
                </form>
            <?php elseif (!$conversacion["activa"]): ?>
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