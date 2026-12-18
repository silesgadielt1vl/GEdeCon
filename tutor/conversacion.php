<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/mensajeria_helper.php");

protegerRol(["Tutor"]);
asegurarTablaMensajesEliminados($conn);

$usuario_id = (int)$_SESSION["usuario_id"];

$conversacion_id = (int)($_GET["id"] ?? 0);

$mensaje = "";
$tipo_mensaje = "";


/*
 * La conversación debe existir y el tutor
 * debe ser participante de ella.
 */
if ($conversacion_id <= 0) {

    header("Location: mensajes.php");
    exit;
}


/*
 * Procesar eliminación de mensaje solo para mí.
 */
if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    isset($_POST["eliminar_mensaje_id"])
) {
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
 * Procesar envío de mensaje.
 */
if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    isset($_POST["enviar"])
) {

    $contenido = trim($_POST["contenido"] ?? "");

    if ($contenido === "") {

        $mensaje = "El mensaje no puede estar vacío.";
        $tipo_mensaje = "error";

    } else {

        /*
         * Verificar que el tutor pertenezca
         * a la conversación.
         */
        $stmt = mysqli_prepare(
            $conn,
            "SELECT id
             FROM conversacion_participantes
             WHERE conversacion_id = ?
             AND usuario_id = ?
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

        mysqli_stmt_close($stmt);


        if (
            mysqli_num_rows($resultadoParticipante) === 0
        ) {

            $mensaje =
                "No tenés acceso a esta conversación.";

            $tipo_mensaje = "error";

        } else {

            /*
             * Comprobar que la conversación
             * siga activa.
             */
            $stmt = mysqli_prepare(
                $conn,
                "SELECT activa, curso_id
                 FROM conversaciones
                 WHERE id = ?
                 LIMIT 1"
            );

            mysqli_stmt_bind_param(
                $stmt,
                "i",
                $conversacion_id
            );

            mysqli_stmt_execute($stmt);

            $resultadoEstado =
                mysqli_stmt_get_result($stmt);

            $conversacion =
                mysqli_fetch_assoc($resultadoEstado);

            mysqli_stmt_close($stmt);


            if (!$conversacion) {

                $mensaje =
                    "La conversación no existe.";

                $tipo_mensaje = "error";

            } elseif (!(int)$conversacion["activa"]) {

                $mensaje =
                    "Esta conversación está cerrada.";

                $tipo_mensaje = "error";

            } elseif (!conversacionPermiteRespuestas(
                $conn,
                $conversacion_id,
                $usuario_id,
                $conversacion["curso_id"] !== null ? (int)$conversacion["curso_id"] : null
            )) {

                $mensaje =
                    "No se pueden enviar respuestas porque el otro participante no tiene acceso a mensajería.";

                $tipo_mensaje = "error";

            } else {

                /*
                 * Insertar mensaje.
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
                     * Volvemos a cargar la conversación
                     * para evitar reenviar el formulario
                     * al actualizar la página.
                     */
                    header(
                        "Location: conversacion.php?id=" .
                        $conversacion_id
                    );

                    exit;

                } else {

                    $mensaje =
                        "No se pudo enviar el mensaje.";

                    $tipo_mensaje = "error";

                    mysqli_stmt_close($stmt);
                }
            }
        }
    }
}


/*
 * Obtener información de la conversación.
 *
 * También verificamos que el tutor sea participante.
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

$resultadoConversacion =
    mysqli_stmt_get_result($stmt);

$conversacion =
    mysqli_fetch_assoc($resultadoConversacion);

mysqli_stmt_close($stmt);


if (!$conversacion) {

    header("Location: mensajes.php");
    exit;
}

$permiteRespuestas = conversacionPermiteRespuestas(
    $conn,
    $conversacion_id,
    $usuario_id,
    $conversacion["curso_id"] !== null ? (int)$conversacion["curso_id"] : null
);


/*
 * Marcar como leídos los mensajes recibidos
 * por el tutor.
 *
 * Solamente se insertan lecturas que todavía
 * no existen.
 */
$sqlLecturas = "
    INSERT INTO mensaje_lecturas
    (
        mensaje_id,
        usuario_id
    )
    SELECT
        m.id,
        ?
    FROM mensajes m
    LEFT JOIN mensaje_lecturas ml
        ON ml.mensaje_id = m.id
        AND ml.usuario_id = ?
    WHERE m.conversacion_id = ?
    AND m.remitente_id <> ?
    AND ml.id IS NULL
";

$stmt = mysqli_prepare($conn, $sqlLecturas);

mysqli_stmt_bind_param(
    $stmt,
    "iiii",
    $usuario_id,
    $usuario_id,
    $conversacion_id,
    $usuario_id
);

mysqli_stmt_execute($stmt);

mysqli_stmt_close($stmt);


/*
 * Obtener mensajes con carga progresiva (últimos N mensajes).
 */
$limiteMensajesTut = max(40, min(500, (int)($_GET["limit"] ?? 40)));
$totalMensajesTut = 0;
$stmtCntMT = mysqli_prepare(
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
if ($stmtCntMT) {
    mysqli_stmt_bind_param($stmtCntMT, "ii", $conversacion_id, $usuario_id);
    mysqli_stmt_execute($stmtCntMT);
    $totalMensajesTut = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCntMT))['total'] ?? 0);
    mysqli_stmt_close($stmtCntMT);
}

$sqlMensajes = "
    SELECT * FROM (
        SELECT
            m.id,
            m.remitente_id,
            m.contenido,
            m.fecha_envio,
            u.nombre,
            u.apellido
        FROM mensajes m
        INNER JOIN usuarios u
            ON u.id = m.remitente_id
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
    ORDER BY sub.fecha_envio ASC, sub.id ASC
";

$stmt = mysqli_prepare(
    $conn,
    $sqlMensajes
);

mysqli_stmt_bind_param(
    $stmt,
    "iii",
    $conversacion_id,
    $usuario_id,
    $limiteMensajesTut
);

mysqli_stmt_execute($stmt);

$resultadoMensajes =
    mysqli_stmt_get_result($stmt);

mysqli_stmt_close($stmt);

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
        <?php
        echo htmlspecialchars(
            $conversacion["asunto"] ?: "Conversación",
            ENT_QUOTES,
            "UTF-8"
        );
        ?>
    </title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261218a"
    >
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_tutor.php"); ?>

    <?php
    $asuntoT = trim((string)($conversacion["asunto"] ?? ""));
    if ($asuntoT === "") {
        $asuntoT = "Sin asunto";
    }
    $esGrupalT = ($conversacion["curso_id"] !== null);
    $mensajesTutor = [];
    while ($resultadoMensajes && ($filaM = mysqli_fetch_assoc($resultadoMensajes))) {
        $mensajesTutor[] = $filaM;
    }
    ?>

    <main class="main">
        <?php if ($mensaje !== ""): ?>
            <div class="alert-<?php echo htmlspecialchars($tipo_mensaje, ENT_QUOTES, "UTF-8"); ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, "UTF-8"); ?>
            </div>
        <?php endif; ?>

        <div class="chat-shell">
            <div class="chat-shell-head">
                <div class="chat-head-left">
                    <span class="msg-avatar <?php echo $esGrupalT ? 'is-group' : ''; ?>" aria-hidden="true">
                        <?php echo htmlspecialchars(inicialesChat($asuntoT), ENT_QUOTES, 'UTF-8'); ?>
                    </span>
                    <div class="chat-head-info">
                        <h2><?php echo htmlspecialchars($asuntoT, ENT_QUOTES, "UTF-8"); ?></h2>
                        <div class="chat-head-sub">
                            <?php echo $esGrupalT ? 'Aviso grupal del curso' : 'Conversación con la Institución'; ?>
                            · Creada el <?php echo date('d/m/Y H:i', strtotime($conversacion["creada_at"])); ?>
                        </div>
                    </div>
                </div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <span class="msg-role-tag">
                        <?php echo (int)$conversacion["activa"] === 1 ? "Activa" : "Cerrada"; ?>
                    </span>
                    <a href="mensajes.php" class="btn-small btn-secondary">Bandeja</a>
                </div>
            </div>

            <div class="chat-thread" id="chatThread">
                <?php if ($totalMensajesTut > count($mensajesTutor)): ?>
                    <div style="text-align:center; margin-bottom:6px;">
                        <a href="conversacion.php?id=<?php echo (int)$conversacion_id; ?>&limit=<?php echo $limiteMensajesTut + 40; ?>" class="btn-small btn-secondary">
                            Cargar mensajes anteriores (<?php echo $totalMensajesTut - count($mensajesTutor); ?> más)
                        </a>
                    </div>
                <?php endif; ?>
                <?php if (count($mensajesTutor) > 0):
                    $ultimoDiaT = '';
                    foreach ($mensajesTutor as $fila):
                        $esPropio = ((int)$fila["remitente_id"] === $usuario_id);
                        $diaT = etiquetaDiaChat($fila["fecha_envio"]);
                        if ($diaT !== '' && $diaT !== $ultimoDiaT):
                            $ultimoDiaT = $diaT;
                ?>
                            <div class="chat-day-sep"><?php echo htmlspecialchars($diaT, ENT_QUOTES, 'UTF-8'); ?></div>
                        <?php endif; ?>
                        <div class="chat-bubble <?php echo $esPropio ? 'own' : 'other'; ?>">
                            <?php if (!$esPropio): ?>
                                <div class="chat-bubble-author">
                                    <?php echo htmlspecialchars($fila["nombre"] . " " . $fila["apellido"], ENT_QUOTES, "UTF-8"); ?>
                                </div>
                            <?php endif; ?>
                            <div class="chat-bubble-text"><?php echo htmlspecialchars($fila["contenido"], ENT_QUOTES, "UTF-8"); ?></div>
                            <div class="chat-bubble-footer">
                                <span class="chat-bubble-time"><?php echo date("H:i", strtotime($fila["fecha_envio"])); ?></span>
                                <form method="POST" class="chat-del-form" onsubmit="return confirm('¿Eliminar este mensaje solo para vos? El otro participante lo seguirá viendo.');">
                                    <?php echo csrfField(); ?>
                                    <input type="hidden" name="eliminar_mensaje_id" value="<?php echo (int)$fila["id"]; ?>">
                                    <button type="submit" class="chat-del-btn" title="Eliminar este mensaje solo para mí">Eliminar para mí</button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="msg-empty-inbox">Todavía no hay mensajes en esta conversación.</div>
                <?php endif; ?>
            </div>

            <?php if ((int)$conversacion["activa"] === 1 && $permiteRespuestas): ?>
                <form method="POST" class="chat-composer" id="chatComposerForm">
                    <?php echo csrfField(); ?>
                    <textarea id="chatComposerInput" name="contenido" rows="1" maxlength="2000" placeholder="Escribí un mensaje..." required></textarea>
                    <button type="submit" name="enviar" value="1" class="btn">Enviar</button>
                </form>
            <?php elseif ((int)$conversacion["activa"] !== 1): ?>
                <div class="chat-closed-bar">Esta conversación está cerrada. No se pueden enviar nuevos mensajes.</div>
            <?php else: ?>
                <div class="chat-closed-bar">Esta conversación no admite nuevas respuestas porque el otro participante no tiene acceso a mensajería.</div>
            <?php endif; ?>
        </div>
    </main>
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