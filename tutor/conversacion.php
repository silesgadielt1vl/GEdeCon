<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/mensajeria_helper.php");

protegerRol(["Tutor"]);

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
 * Obtener todos los mensajes.
 */
$sqlMensajes = "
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
    ORDER BY m.fecha_envio ASC, m.id ASC
";

$stmt = mysqli_prepare(
    $conn,
    $sqlMensajes
);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $conversacion_id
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
        href="../css/style.css?v=20261130b"
    >

    <style>

        .conversacion-container {
            max-width: 1000px;
        }

        .conversacion-header {
            background: #ffffff;
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 20px;
            margin-bottom: 15px;
        }

        .conversacion-header h1 {
            margin: 0 0 8px 0;
        }

        .conversacion-fecha {
            color: #777;
            font-size: 13px;
        }

        .mensajes-lista {
            background: #f5f5f5;
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 20px;
            min-height: 350px;
            max-height: 550px;
            overflow-y: auto;
        }

        .mensaje {
            margin-bottom: 15px;
            display: flex;
        }

        .mensaje-propio {
            justify-content: flex-end;
        }

        .mensaje-otro {
            justify-content: flex-start;
        }

        .mensaje-contenido {
            max-width: 70%;
            padding: 12px 15px;
            border-radius: 10px;
        }

        .mensaje-propio .mensaje-contenido {
            background: #d9edf7;
        }

        .mensaje-otro .mensaje-contenido {
            background: #ffffff;
            border: 1px solid #ddd;
        }

        .mensaje-remitente {
            font-size: 12px;
            font-weight: bold;
            margin-bottom: 5px;
        }

        .mensaje-texto {
            white-space: pre-wrap;
            word-wrap: break-word;
        }

        .mensaje-fecha {
            font-size: 11px;
            color: #777;
            margin-top: 6px;
        }

        .sin-mensajes {
            text-align: center;
            color: #777;
            padding: 80px 20px;
        }

        .respuesta {
            margin-top: 15px;
            background: #ffffff;
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 15px;
        }

        .respuesta textarea {
            width: 100%;
            min-height: 100px;
            resize: vertical;
            box-sizing: border-box;
            padding: 10px;
            font-family: inherit;
            border: 1px solid #ccc;
            border-radius: 6px;
        }

        .respuesta-footer {
            margin-top: 10px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .btn-enviar {
            border: none;
            padding: 10px 18px;
            border-radius: 6px;
            cursor: pointer;
        }

        .btn-volver {
            text-decoration: none;
            padding: 9px 15px;
            border-radius: 6px;
            background: #eee;
            color: #333;
        }

        .conversacion-cerrada {
            margin-top: 15px;
            background: #f8d7da;
            color: #721c24;
            padding: 12px;
            border-radius: 6px;
            border: 1px solid #f5c6cb;
        }

    </style>

</head>

<body>

<div class="container">

    <?php include("../includes/sidebar_tutor.php"); ?>


    <main class="main conversacion-container">


        <div class="conversacion-header">

            <h1>

                <?php

                $asunto =
                    $conversacion["asunto"];

                if (
                    $asunto === null ||
                    trim($asunto) === ""
                ) {
                    $asunto = "Sin asunto";
                }

                echo htmlspecialchars(
                    $asunto,
                    ENT_QUOTES,
                    "UTF-8"
                );

                ?>

            </h1>


            <div class="conversacion-fecha">

                Creada el

                <?php
                echo htmlspecialchars(
                    $conversacion["creada_at"],
                    ENT_QUOTES,
                    "UTF-8"
                );
                ?>

            </div>

        </div>


        <?php if ($mensaje !== ""): ?>

            <div class="alert-<?php echo htmlspecialchars(
                $tipo_mensaje,
                ENT_QUOTES,
                "UTF-8"
            ); ?>">

                <?php
                echo htmlspecialchars(
                    $mensaje,
                    ENT_QUOTES,
                    "UTF-8"
                );
                ?>

            </div>

        <?php endif; ?>


        <div class="mensajes-lista">


            <?php if (
                mysqli_num_rows($resultadoMensajes) > 0
            ): ?>


                <?php while (
                    $fila = mysqli_fetch_assoc(
                        $resultadoMensajes
                    )
                ): ?>


                    <?php
                    $esPropio =
                        (int)$fila["remitente_id"] ===
                        $usuario_id;
                    ?>


                    <div
                        class="mensaje <?php

                        echo $esPropio
                            ? "mensaje-propio"
                            : "mensaje-otro";

                        ?>"
                    >

                        <div class="mensaje-contenido">


                            <div class="mensaje-remitente">

                                <?php

                                if ($esPropio) {

                                    echo "Vos";

                                } else {

                                    echo htmlspecialchars(
                                        $fila["nombre"] .
                                        " " .
                                        $fila["apellido"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );

                                }

                                ?>

                            </div>


                            <div class="mensaje-texto">

                                <?php
                                echo htmlspecialchars(
                                    $fila["contenido"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>

                            </div>


                            <div class="mensaje-fecha">

                                <?php
                                echo htmlspecialchars(
                                    $fila["fecha_envio"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>

                            </div>

                        </div>

                    </div>


                <?php endwhile; ?>


            <?php else: ?>

                <div class="sin-mensajes">

                    Todavía no hay mensajes
                    en esta conversación.

                </div>

            <?php endif; ?>


        </div>


        <?php if ((int)$conversacion["activa"] === 1 && $permiteRespuestas): ?>

            <form
                method="POST"
                class="respuesta"
            >
    <?php echo csrfField(); ?>

                <label for="contenido">

                    Escribir respuesta

                </label>


                <textarea
                    id="contenido"
                    name="contenido"
                    placeholder="Escribí tu mensaje..."
                    required
                ></textarea>


                <div class="respuesta-footer">

                    <a
                        href="mensajes.php"
                        class="btn-volver"
                    >
                        Volver a mensajes
                    </a>


                    <button
                        type="submit"
                        name="enviar"
                        class="btn-enviar"
                    >
                        Enviar mensaje
                    </button>

                </div>

            </form>

        <?php elseif ((int)$conversacion["activa"] !== 1): ?>

            <div class="conversacion-cerrada">

                Esta conversación está cerrada.
                No se pueden enviar nuevos mensajes.

            </div>


            <br>

            <a
                href="mensajes.php"
                class="btn-volver"
            >
                Volver a mensajes
            </a>

        <?php else: ?>

            <div class="conversacion-cerrada">

                Esta conversación no admite nuevas respuestas
                porque el otro participante no tiene acceso a mensajería.

            </div>


            <br>

            <a
                href="mensajes.php"
                class="btn-volver"
            >
                Volver a mensajes
            </a>

        <?php endif; ?>


    </main>

</div>

</body>

</html>