<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");

/*
 * Solo Administradores y Directivos pueden acceder.
 */
protegerRol(["Administrador", "Directivo"]);

$usuario_id = (int)$_SESSION["id"];

$mensaje = "";
$tipo_mensaje = "";


/*
 * ---------------------------------------------------------
 * CREAR UNA NUEVA CONVERSACIÓN
 * ---------------------------------------------------------
 */

if (isset($_POST["enviar_mensaje"])) {

    $destinatario_id = (int)($_POST["destinatario_id"] ?? 0);
    $asunto = trim($_POST["asunto"] ?? "");
    $contenido = trim($_POST["contenido"] ?? "");


    if ($destinatario_id <= 0) {

        $mensaje = "Debe seleccionar un destinatario.";
        $tipo_mensaje = "error";

    } elseif ($contenido === "") {

        $mensaje = "El mensaje no puede estar vacío.";
        $tipo_mensaje = "error";

    } elseif ($destinatario_id === $usuario_id) {

        $mensaje = "No puede enviarse un mensaje a usted mismo.";
        $tipo_mensaje = "error";

    } else {

        /*
         * Comprobar que el destinatario exista, esté activo y NO sea Alumno (regla de privacidad).
         */
        $stmt = mysqli_prepare(
            $conn,
            "SELECT u.id
             FROM usuarios u
             INNER JOIN roles r ON r.id = u.rol_id
             WHERE u.id = ?
               AND u.activo = 1
               AND r.nombre <> 'Alumno'
             LIMIT 1"
        );

        mysqli_stmt_bind_param(
            $stmt,
            "i",
            $destinatario_id
        );

        mysqli_stmt_execute($stmt);

        $resultado = mysqli_stmt_get_result($stmt);

        if (mysqli_num_rows($resultado) === 0) {

            mysqli_stmt_close($stmt);

            $mensaje = "El destinatario seleccionado no existe o está inactivo.";
            $tipo_mensaje = "error";

        } else {

            mysqli_stmt_close($stmt);


            /*
             * Comenzar transacción.
             */
            mysqli_begin_transaction($conn);

            try {

                /*
                 * Crear conversación.
                 */
                $stmt = mysqli_prepare(
                    $conn,
                    "INSERT INTO conversaciones
                    (
                        creada_por_usuario_id,
                        asunto,
                        activa
                    )
                    VALUES (?, ?, 1)"
                );

                if (!$stmt) {
                    throw new Exception(
                        "Error al preparar la conversación."
                    );
                }

                mysqli_stmt_bind_param(
                    $stmt,
                    "is",
                    $usuario_id,
                    $asunto
                );

                if (!mysqli_stmt_execute($stmt)) {

                    throw new Exception(
                        "No se pudo crear la conversación."
                    );
                }

                $conversacion_id = mysqli_insert_id($conn);

                mysqli_stmt_close($stmt);


                /*
                 * Agregar al creador como participante.
                 */
                $stmt = mysqli_prepare(
                    $conn,
                    "INSERT INTO conversacion_participantes
                    (
                        conversacion_id,
                        usuario_id
                    )
                    VALUES (?, ?)"
                );

                mysqli_stmt_bind_param(
                    $stmt,
                    "ii",
                    $conversacion_id,
                    $usuario_id
                );

                if (!mysqli_stmt_execute($stmt)) {

                    throw new Exception(
                        "No se pudo agregar al creador de la conversación."
                    );
                }

                mysqli_stmt_close($stmt);


                /*
                 * Agregar al destinatario.
                 */
                $stmt = mysqli_prepare(
                    $conn,
                    "INSERT INTO conversacion_participantes
                    (
                        conversacion_id,
                        usuario_id
                    )
                    VALUES (?, ?)"
                );

                mysqli_stmt_bind_param(
                    $stmt,
                    "ii",
                    $conversacion_id,
                    $destinatario_id
                );

                if (!mysqli_stmt_execute($stmt)) {

                    throw new Exception(
                        "No se pudo agregar al destinatario."
                    );
                }

                mysqli_stmt_close($stmt);


                /*
                 * Crear el primer mensaje.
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

                if (!mysqli_stmt_execute($stmt)) {

                    throw new Exception(
                        "No se pudo enviar el mensaje."
                    );
                }

                mysqli_stmt_close($stmt);


                /*
                 * Confirmar todas las operaciones.
                 */
                registrarAuditoria($conn, 'ENVIAR_MENSAJE', 'conversaciones', $conversacion_id, "Conversación iniciada con usuario #$destinatario_id");
                mysqli_commit($conn);

                header(
                    "Location: mensajes.php?ok=1"
                );

                exit;


            } catch (Exception $e) {

                mysqli_rollback($conn);

                $mensaje = $e->getMessage();
                $tipo_mensaje = "error";
            }
        }
    }
}


/*
 * ---------------------------------------------------------
 * MENSAJE DE ÉXITO
 * ---------------------------------------------------------
 */

if (isset($_GET["ok"]) && $_GET["ok"] == "1") {

    $mensaje = "Mensaje enviado correctamente.";
    $tipo_mensaje = "success";
}


/*
 * ---------------------------------------------------------
 * OBTENER USUARIOS DISPONIBLES
 * ---------------------------------------------------------
 *
 * El Directivo puede comunicarse con los usuarios activos.
 */

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        u.id,
        u.nombre,
        u.apellido,
        r.nombre AS rol
     FROM usuarios u
     INNER JOIN roles r
        ON r.id = u.rol_id
     WHERE u.activo = 1
       AND u.id != ?
       AND r.nombre <> 'Alumno'
     ORDER BY r.nombre, u.apellido, u.nombre"
);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $usuario_id
);

mysqli_stmt_execute($stmt);

$resultadoUsuarios = mysqli_stmt_get_result($stmt);


/*
 * ---------------------------------------------------------
 * OBTENER CONVERSACIONES DEL USUARIO
 * ---------------------------------------------------------
 */

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        c.id,
        c.asunto,
        c.creada_at,
        c.activa,

        (
            SELECT m.contenido
            FROM mensajes m
            WHERE m.conversacion_id = c.id
            ORDER BY m.fecha_envio DESC
            LIMIT 1
        ) AS ultimo_mensaje,

        (
            SELECT m.fecha_envio
            FROM mensajes m
            WHERE m.conversacion_id = c.id
            ORDER BY m.fecha_envio DESC
            LIMIT 1
        ) AS ultima_fecha,

        (
            SELECT CONCAT(
                u.nombre,
                ' ',
                u.apellido
            )
            FROM conversacion_participantes cp2
            INNER JOIN usuarios u
                ON u.id = cp2.usuario_id
            WHERE cp2.conversacion_id = c.id
              AND cp2.usuario_id != ?
            LIMIT 1
        ) AS otro_usuario,

        (
            SELECT COUNT(*)
            FROM mensajes m
            LEFT JOIN mensaje_lecturas ml
                ON ml.mensaje_id = m.id
               AND ml.usuario_id = ?
            WHERE m.conversacion_id = c.id
              AND m.remitente_id <> ?
              AND ml.id IS NULL
        ) AS mensajes_no_leidos

     FROM conversaciones c

     INNER JOIN conversacion_participantes cp
        ON cp.conversacion_id = c.id

     WHERE cp.usuario_id = ?

     ORDER BY
        COALESCE(ultima_fecha, c.creada_at) DESC"
);

mysqli_stmt_bind_param(
    $stmt,
    "iiii",
    $usuario_id,
    $usuario_id,
    $usuario_id,
    $usuario_id
);

mysqli_stmt_execute($stmt);

$resultadoConversaciones = mysqli_stmt_get_result($stmt);

?>

<!DOCTYPE html>

<html lang="es">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Mensajes</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261130b"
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
    ?>


    <div class="main">

        <h1>Mensajería</h1>

        <p>
            Envíe y consulte mensajes con otros usuarios del sistema.
        </p>


        <?php if ($mensaje !== ""): ?>

            <div
                class="alert-<?php echo htmlspecialchars(
                    $tipo_mensaje,
                    ENT_QUOTES,
                    "UTF-8"
                ); ?>"
            >

                <?php
                echo htmlspecialchars(
                    $mensaje,
                    ENT_QUOTES,
                    "UTF-8"
                );
                ?>

            </div>

        <?php endif; ?>


        <br>


        <!--
            NUEVO MENSAJE
        -->

        <div class="info-box">

            <h2>Nuevo mensaje</h2>


            <form method="POST">
    <?php echo csrfField(); ?>


                <div class="form-group">

                    <label>
                        Destinatario
                    </label>

                    <select
                        name="destinatario_id"
                        required
                    >

                        <option value="">
                            Seleccionar destinatario
                        </option>


                        <?php

                        $rolActual = "";

                        while (
                            $usuario = mysqli_fetch_assoc(
                                $resultadoUsuarios
                            )
                        ):

                            if (
                                $rolActual !==
                                $usuario["rol"]
                            ) {

                                if ($rolActual !== "") {
                                    echo "</optgroup>";
                                }

                                $rolActual =
                                    $usuario["rol"];

                                echo
                                    "<optgroup label=\"" .
                                    htmlspecialchars(
                                        $rolActual,
                                        ENT_QUOTES,
                                        "UTF-8"
                                    ) .
                                    "\">";
                            }

                        ?>

                            <option
                                value="<?php
                                echo (int)$usuario["id"];
                                ?>"
                            >

                                <?php

                                echo htmlspecialchars(
                                    $usuario["apellido"] .
                                    ", " .
                                    $usuario["nombre"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );

                                ?>

                            </option>

                        <?php endwhile; ?>


                        <?php
                        if ($rolActual !== "") {
                            echo "</optgroup>";
                        }
                        ?>

                    </select>

                </div>


                <div class="form-group">

                    <label>
                        Asunto
                    </label>

                    <input
                        type="text"
                        name="asunto"
                        maxlength="150"
                        placeholder="Asunto del mensaje"
                    >

                </div>


                <div class="form-group">

                    <label>
                        Mensaje
                    </label>

                    <textarea
                        name="contenido"
                        rows="5"
                        required
                        placeholder="Escriba su mensaje..."
                    ></textarea>

                </div>


                <button
                    type="submit"
                    name="enviar_mensaje"
                    class="btn"
                >
                    Enviar mensaje
                </button>


            </form>

        </div>


        <br>
        <br>


        <!--
            CONVERSACIONES
        -->

        <div class="info-box">

            <h2>Mis conversaciones</h2>


            <?php if (
                mysqli_num_rows(
                    $resultadoConversaciones
                ) > 0
            ): ?>


                <div class="table-wrapper">

                    <table>

                        <thead>

                            <tr>

                                <th>Participante</th>

                                <th>Asunto</th>

                                <th>Último mensaje</th>

                                <th>Fecha</th>

                                <th>Estado</th>

                            </tr>

                        </thead>


                        <tbody>


                        <?php while (
                            $conversacion =
                                mysqli_fetch_assoc(
                                    $resultadoConversaciones
                                )
                        ): ?>


                            <tr>


                                <td>

    <a
        href="conversacion.php?id=<?php
        echo (int)$conversacion["id"];
        ?>"
    >

        <?php

        echo htmlspecialchars(
            $conversacion["otro_usuario"] ??
            "Usuario",
            ENT_QUOTES,
            "UTF-8"
        );

        ?>

    </a>
    <?php if ((int)($conversacion["mensajes_no_leidos"] ?? 0) > 0): ?>
        <span style="display:inline-block; background:#EF4444; color:#fff; font-size:11px; font-weight:700; padding:2px 8px; border-radius:999px; margin-left:6px;">
            <?php echo (int)$conversacion["mensajes_no_leidos"]; ?> nuevo(s)
        </span>
    <?php endif; ?>

</td>


                                <td>

                                    <?php

                                    echo htmlspecialchars(
                                        $conversacion[
                                            "asunto"
                                        ] ??
                                        "Sin asunto",
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );

                                    ?>

                                </td>


                                <td>

                                    <?php

                                    $ultimoMensaje =
                                        $conversacion[
                                            "ultimo_mensaje"
                                        ] ?? "";

                                    if (
                                        strlen(
                                            $ultimoMensaje
                                        ) > 80
                                    ) {

                                        $ultimoMensaje =
                                            substr(
                                                $ultimoMensaje,
                                                0,
                                                80
                                            ) . "...";
                                    }

                                    echo htmlspecialchars(
                                        $ultimoMensaje,
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );

                                    ?>

                                </td>


                                <td>

                                    <?php

                                    if (
                                        !empty(
                                            $conversacion[
                                                "ultima_fecha"
                                            ]
                                        )
                                    ) {

                                        echo date(
                                            "d/m/Y H:i",
                                            strtotime(
                                                $conversacion[
                                                    "ultima_fecha"
                                                ]
                                            )
                                        );

                                    } else {

                                        echo date(
                                            "d/m/Y H:i",
                                            strtotime(
                                                $conversacion[
                                                    "creada_at"
                                                ]
                                            )
                                        );
                                    }

                                    ?>

                                </td>


                                <td>

                                    <?php

                                    if (
                                        $conversacion[
                                            "activa"
                                        ]
                                    ) {

                                        echo "Activa";

                                    } else {

                                        echo "Cerrada";
                                    }

                                    ?>

                                </td>


                            </tr>


                        <?php endwhile; ?>


                        </tbody>

                    </table>

                </div>


            <?php else: ?>


                <p>
                    No hay conversaciones todavía.
                </p>


            <?php endif; ?>


        </div>


    </div>

</div>

</body>

</html>