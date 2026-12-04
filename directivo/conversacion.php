<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/mensajeria_helper.php");

protegerRol(["Administrador", "Directivo"]);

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

    die("Conversación no válida.");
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

    die("No tiene permiso para acceder a esta conversación.");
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

$stmt = mysqli_prepare(
    $conn,
    "SELECT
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
     ORDER BY m.fecha_envio ASC"
);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $conversacion_id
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
        href="../css/style.css?v=20261130b"
    >

    <style>

        .chat-container {
            max-width: 900px;
        }

        .chat-header {
            background: #f5f5f5;
            padding: 20px;
            border-radius: 8px;
            margin-bottom: 20px;
        }

        .chat-header h2 {
            margin: 0 0 8px 0;
        }

        .chat-header p {
            margin: 4px 0;
        }

        .chat-messages {
            display: flex;
            flex-direction: column;
            gap: 15px;
            margin-bottom: 20px;
        }

        .chat-message {
            max-width: 70%;
            padding: 12px 16px;
            border-radius: 10px;
        }

        .chat-message.own {
            align-self: flex-end;
            background: #dbeafe;
        }

        .chat-message.other {
            align-self: flex-start;
            background: #eeeeee;
        }

        .message-header {
            font-size: 13px;
            margin-bottom: 6px;
        }

        .message-content {
            white-space: pre-wrap;
            word-break: break-word;
        }

        .message-date {
            font-size: 11px;
            color: #777;
            margin-top: 8px;
        }

        .reply-box {
            background: #f5f5f5;
            padding: 20px;
            border-radius: 8px;
        }

        .reply-box textarea {
            width: 100%;
            min-height: 120px;
            resize: vertical;
            box-sizing: border-box;
            margin-bottom: 12px;
        }

        .conversation-closed {
            padding: 15px;
            background: #eee;
            border-radius: 6px;
            text-align: center;
        }

        .back-link {
            display: inline-block;
            margin-bottom: 20px;
        }

    </style>

</head>


<body>

<div class="container">


    <?php
    if ($_SESSION["rol"] === "Administrador") {
        include("../includes/sidebar_admin.php");
    } else {
        include("../includes/sidebar_directivo.php");
    }
    ?>


    <div class="main">


        <div class="chat-container">


            <a
                href="mensajes.php"
                class="back-link"
            >
                ← Volver a mensajes
            </a>


            <!--
                CABECERA
            -->

            <div class="chat-header">

                <h2>

                    <?php

                    echo htmlspecialchars(
                        $conversacion["asunto"]
                        ?: "Sin asunto",
                        ENT_QUOTES,
                        "UTF-8"
                    );

                    ?>

                </h2>


                <?php if ($participante): ?>

                    <p>

                        <strong>
                            Conversación con:
                        </strong>

                        <?php

                        echo htmlspecialchars(
                            $participante["nombre"] .
                            " " .
                            $participante["apellido"],
                            ENT_QUOTES,
                            "UTF-8"
                        );

                        ?>

                    </p>


                    <p>

                        <strong>
                            Rol:
                        </strong>

                        <?php

                        echo htmlspecialchars(
                            etiquetaRolMensajeria($participante["rol"]),
                            ENT_QUOTES,
                            "UTF-8"
                        );

                        ?>

                    </p>

                <?php endif; ?>


                <p>

                    <strong>
                        Estado:
                    </strong>

                    <?php

                    echo $conversacion["activa"]
                        ? "Activa"
                        : "Cerrada";

                    ?>

                </p>

            </div>


            <!--
                MENSAJE DE RESULTADO
            -->

            <?php if ($mensaje !== ""): ?>

                <div
                    class="alert-<?php
                    echo htmlspecialchars(
                        $tipo_mensaje,
                        ENT_QUOTES,
                        "UTF-8"
                    );
                    ?>"
                >

                    <?php

                    echo htmlspecialchars(
                        $mensaje,
                        ENT_QUOTES,
                        "UTF-8"
                    );

                    ?>

                </div>

                <br>

            <?php endif; ?>


            <!--
                MENSAJES
            -->

            <div class="chat-messages">


                <?php

                if (
                    mysqli_num_rows(
                        $resultadoMensajes
                    ) > 0
                ):

                ?>


                    <?php while (
                        $m =
                        mysqli_fetch_assoc(
                            $resultadoMensajes
                        )
                    ): ?>


                        <?php

                        $esPropio =
                            (
                                (int)$m["remitente_id"]
                                ===
                                $usuario_id
                            );

                        ?>


                        <div
                            class="chat-message
                            <?php
                            echo $esPropio
                                ? "own"
                                : "other";
                            ?>"
                        >


                            <div class="message-header">

                                <strong>

                                    <?php

                                    if ($esPropio) {

                                        echo "Tú";

                                    } else {

                                        echo htmlspecialchars(
                                            $m["nombre"] .
                                            " " .
                                            $m["apellido"],
                                            ENT_QUOTES,
                                            "UTF-8"
                                        );
                                    }

                                    ?>

                                </strong>

                                <?php if (!$esPropio): ?>

                                    <span>

                                        (

                                        <?php

                                        echo htmlspecialchars(
                                            etiquetaRolMensajeria($m["rol"]),
                                            ENT_QUOTES,
                                            "UTF-8"
                                        );

                                        ?>

                                        )

                                    </span>

                                <?php endif; ?>

                            </div>


                            <div class="message-content">

                                <?php

                                echo htmlspecialchars(
                                    $m["contenido"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );

                                ?>

                            </div>


                            <div class="message-date">

                                <?php

                                echo date(
                                    "d/m/Y H:i",
                                    strtotime(
                                        $m["fecha_envio"]
                                    )
                                );

                                ?>

                            </div>


                        </div>


                    <?php endwhile; ?>


                <?php else: ?>


                    <p>
                        Esta conversación todavía no tiene mensajes.
                    </p>


                <?php endif; ?>


            </div>


            <!--
                RESPONDER
            -->

            <?php if (
                $conversacion["activa"] && $permiteRespuestas
            ): ?>


                <div class="reply-box">

                    <h3>
                        Responder
                    </h3>


                    <form method="POST">
    <?php echo csrfField(); ?>


                        <textarea
                            name="contenido"
                            placeholder="Escriba su respuesta..."
                            required
                        ></textarea>


                        <button
                            type="submit"
                            name="enviar_respuesta"
                            class="btn"
                        >
                            Enviar respuesta
                        </button>


                    </form>

                </div>


            <?php elseif (!$conversacion["activa"]): ?>


                <div class="conversation-closed">

                    Esta conversación está cerrada y no
                    permite nuevas respuestas.

                </div>


            <?php else: ?>


                <div class="conversation-closed">

                    Esta conversación no admite nuevas respuestas
                    porque el otro participante no tiene acceso a mensajería.

                </div>


            <?php endif; ?>


        </div>


    </div>

</div>

</body>

</html>