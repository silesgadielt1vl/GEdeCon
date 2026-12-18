<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/mensajeria_helper.php");
require_once("../includes/permisos_helper.php");

/*
 * Solo Administradores y Directivos pueden acceder.
 */
protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'mensajeria');

$usuario_id = (int)($_SESSION["usuario_id"] ?? $_SESSION["id"] ?? 0);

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

    } elseif ($asunto === "") {

        $mensaje = "El asunto es obligatorio.";
        $tipo_mensaje = "error";

    } elseif (mb_strlen($asunto, "UTF-8") > 150) {

        $mensaje = "El asunto no puede superar los 150 caracteres.";
        $tipo_mensaje = "error";

    } elseif ($contenido === "") {

        $mensaje = "El mensaje no puede estar vacío.";
        $tipo_mensaje = "error";

    } elseif (mb_strlen($contenido, "UTF-8") > 2000) {

        $mensaje = "El mensaje no puede superar los 2000 caracteres.";
        $tipo_mensaje = "error";

    } elseif ($destinatario_id === $usuario_id) {

        $mensaje = "No puede enviarse un mensaje a usted mismo.";
        $tipo_mensaje = "error";

    } else {

        /*
         * Comprobar que el destinatario exista, esté activo, no sea el propio usuario
         * y tenga un rol con módulo de mensajería (Administrador, Directivo, Preceptor o Tutor).
         */
        if (!esDestinatarioMensajeriaValido($conn, $usuario_id, $destinatario_id)) {

            $mensaje = "El destinatario seleccionado no está disponible para mensajería o está inactivo (solo Administrador, Directivo, Preceptor y Padre / Tutor).";
            $tipo_mensaje = "error";

        } else {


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

if ($_SERVER["REQUEST_METHOD"] !== "POST" && $mensaje === "" && isset($_GET["ok"]) && $_GET["ok"] == "1") {

    $mensaje = "Mensaje enviado correctamente.";
    $tipo_mensaje = "success";
}


/*
 * ---------------------------------------------------------
 * OBTENER USUARIOS DISPONIBLES
 * ---------------------------------------------------------
 *
 * Solo roles con módulo de mensajería activos (Administrador,
 * Directivo, Preceptor y Padre / Tutor), excluyendo al usuario actual.
 */

$usuariosDisponibles = obtenerDestinatariosMensajeria($conn, $usuario_id);


/*
 * ---------------------------------------------------------
 * OBTENER CONVERSACIONES DEL USUARIO
 * ---------------------------------------------------------
 */
asegurarTablaMensajesEliminados($conn);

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
              AND NOT EXISTS (
                  SELECT 1 FROM mensaje_eliminados_usuario meu
                  WHERE meu.mensaje_id = m.id AND meu.usuario_id = ?
              )
            ORDER BY m.fecha_envio DESC, m.id DESC
            LIMIT 1
        ) AS ultimo_mensaje,

        (
            SELECT m.fecha_envio
            FROM mensajes m
            WHERE m.conversacion_id = c.id
              AND NOT EXISTS (
                  SELECT 1 FROM mensaje_eliminados_usuario meu
                  WHERE meu.mensaje_id = m.id AND meu.usuario_id = ?
              )
            ORDER BY m.fecha_envio DESC, m.id DESC
            LIMIT 1
        ) AS ultima_fecha,

        (
            SELECT CONCAT(
                u.nombre,
                ' ',
                u.apellido,
                ' (',
                CASE WHEN r.nombre = 'Tutor' THEN 'Padre / Tutor' ELSE r.nombre END,
                ')'
            )
            FROM conversacion_participantes cp2
            INNER JOIN usuarios u
                ON u.id = cp2.usuario_id
            INNER JOIN roles r
                ON r.id = u.rol_id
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
              AND NOT EXISTS (
                  SELECT 1 FROM mensaje_eliminados_usuario meu
                  WHERE meu.mensaje_id = m.id AND meu.usuario_id = ?
              )
        ) AS mensajes_no_leidos

     FROM conversaciones c

     INNER JOIN conversacion_participantes cp
        ON cp.conversacion_id = c.id

     WHERE cp.usuario_id = ?

     ORDER BY
        (mensajes_no_leidos > 0) DESC,
        COALESCE(ultima_fecha, c.creada_at) DESC"
);

mysqli_stmt_bind_param(
    $stmt,
    "iiiiiii",
    $usuario_id,
    $usuario_id,
    $usuario_id,
    $usuario_id,
    $usuario_id,
    $usuario_id,
    $usuario_id
);

mysqli_stmt_execute($stmt);

$resultadoConversaciones = mysqli_stmt_get_result($stmt);
$listaConversaciones = [];
$convsNoLeidasDir = 0;
while ($resultadoConversaciones && ($filaConv = mysqli_fetch_assoc($resultadoConversaciones))) {
    $listaConversaciones[] = $filaConv;
    if ((int)($filaConv['mensajes_no_leidos'] ?? 0) > 0) {
        $convsNoLeidasDir++;
    }
}
mysqli_stmt_close($stmt);
$abrirModalError = ($tipo_mensaje === 'error');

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
    ?>


    <div class="main">

        <div class="msg-top-bar">
            <div>
                <h1>Mensajes</h1>
                <p style="margin:0; color:var(--muted); font-size:0.9rem;">
                    Tus conversaciones aparecen primero con los mensajes nuevos arriba.
                </p>
            </div>
            <div class="msg-top-actions">
                <button type="button" id="btnAbrirNuevoMensaje" class="btn">+ Nuevo mensaje</button>
            </div>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="alert-<?php echo htmlspecialchars($tipo_mensaje, ENT_QUOTES, "UTF-8"); ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, "UTF-8"); ?>
            </div>
        <?php endif; ?>

        <!-- BANDEJA DE CONVERSACIONES (PRIMERO, ESTILO WHATSAPP / INSTAGRAM) -->
        <div class="msg-inbox-shell">
            <div class="msg-inbox-toolbar">
                <div class="msg-search-wrap">
                    <input type="text" id="buscarChatInput" aria-label="Buscar conversación" placeholder="Buscar conversación, persona o asunto..." autocomplete="off">
                </div>
                <div class="msg-filter-pills">
                    <button type="button" class="msg-pill-btn active" data-chat-filter="all">
                        Todos (<?php echo count($listaConversaciones); ?>)
                    </button>
                    <button type="button" class="msg-pill-btn" data-chat-filter="unread">
                        No leídos (<?php echo $convsNoLeidasDir; ?>)
                    </button>
                </div>
            </div>

            <div class="msg-conv-list" id="listaChats">
                <?php if (count($listaConversaciones) > 0): ?>
                    <?php foreach ($listaConversaciones as $conversacion):
                        $noLeidos = (int)($conversacion["mensajes_no_leidos"] ?? 0);
                        $otro = (string)($conversacion["otro_usuario"] ?? "Usuario");
                        $asuntoC = (string)($conversacion["asunto"] ?: "Sin asunto");
                        $ultimo = (string)($conversacion["ultimo_mensaje"] ?? "Sin mensajes todavía.");
                        $fechaC = $conversacion["ultima_fecha"] ?: $conversacion["creada_at"];
                        $searchStr = mb_strtolower($otro . ' ' . $asuntoC . ' ' . $ultimo, 'UTF-8');
                    ?>
                        <a href="conversacion.php?id=<?php echo (int)$conversacion["id"]; ?>"
                           class="msg-conv-row <?php echo $noLeidos > 0 ? 'is-unread' : ''; ?>"
                           data-unread="<?php echo $noLeidos > 0 ? '1' : '0'; ?>"
                           data-search="<?php echo htmlspecialchars($searchStr, ENT_QUOTES, 'UTF-8'); ?>">
                            <span class="msg-avatar" aria-hidden="true"><?php echo htmlspecialchars(inicialesChat($otro), ENT_QUOTES, 'UTF-8'); ?></span>
                            <div class="msg-conv-body">
                                <div class="msg-conv-head">
                                    <div class="msg-conv-name">
                                        <span><?php echo htmlspecialchars($otro, ENT_QUOTES, 'UTF-8'); ?></span>
                                        <?php if (!(int)$conversacion["activa"]): ?>
                                            <span class="msg-role-tag">Cerrada</span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="msg-conv-time"><?php echo htmlspecialchars(formatearHoraChat($fechaC), ENT_QUOTES, 'UTF-8'); ?></span>
                                </div>
                                <div class="msg-conv-subject"><?php echo htmlspecialchars($asuntoC, ENT_QUOTES, 'UTF-8'); ?></div>
                                <div class="msg-conv-preview-line">
                                    <span class="msg-conv-preview"><?php echo htmlspecialchars($ultimo, ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php if ($noLeidos > 0): ?>
                                        <span class="msg-unread-count"><?php echo $noLeidos > 99 ? '99+' : $noLeidos; ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                    <div class="msg-empty-inbox" id="sinCoincidenciasChats" style="display:none;">
                        <p style="margin:0;">No se encontraron conversaciones que coincidan con el filtro.</p>
                    </div>
                    <div id="wrapMasChats" style="display:none; text-align:center; padding:14px; border-top:1px solid var(--border);">
                        <button type="button" id="btnMasChats" class="btn-secondary">Cargar más conversaciones</button>
                    </div>
                <?php else: ?>
                    <div class="msg-empty-inbox">
                        <h3 style="margin-bottom:6px;">Todavía no tenés conversaciones</h3>
                        <p style="margin:0;">Usá el botón <strong>+ Nuevo mensaje</strong> de arriba para iniciar un chat con personal o tutores.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- MODAL NUEVO MENSAJE (NO ESTORBA AL ENTRAR) -->
        <div class="msg-modal-backdrop <?php echo $abrirModalError ? 'open' : ''; ?>" id="modalNuevoMensaje" role="dialog" aria-modal="true" aria-labelledby="tituloModalMensaje">
            <div class="msg-modal-card">
                <div class="msg-modal-head">
                    <h2 id="tituloModalMensaje">Nuevo mensaje</h2>
                    <button type="button" class="msg-modal-close" id="btnCerrarModalMensaje" aria-label="Cerrar">&times;</button>
                </div>

                <form method="POST">
                    <?php echo csrfField(); ?>

                    <div class="form-group">
                        <label for="dir_destinatario_id">Destinatario *</label>
                        <select id="dir_destinatario_id" name="destinatario_id" required>
                            <option value="">Seleccionar destinatario...</option>
                            <?php
                            $rolActualOpt = "";
                            foreach ($usuariosDisponibles as $usuario):
                                if ($rolActualOpt !== $usuario["rol"]) {
                                    if ($rolActualOpt !== "") {
                                        echo "</optgroup>";
                                    }
                                    $rolActualOpt = $usuario["rol"];
                                    echo '<optgroup label="' . htmlspecialchars(etiquetaRolMensajeria($rolActualOpt), ENT_QUOTES, "UTF-8") . '">';
                                }
                            ?>
                                <option value="<?php echo (int)$usuario["id"]; ?>">
                                    <?php echo htmlspecialchars($usuario["apellido"] . ", " . $usuario["nombre"], ENT_QUOTES, "UTF-8"); ?>
                                </option>
                            <?php endforeach;
                            if ($rolActualOpt !== "") {
                                echo "</optgroup>";
                            }
                            ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="dir_asunto">Asunto *</label>
                        <input type="text" id="dir_asunto" name="asunto" maxlength="150" required placeholder="Ej: Reunión, aviso de asistencia..." value="<?php echo htmlspecialchars($_POST['asunto'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>

                    <div class="form-group">
                        <label for="dir_contenido">Mensaje *</label>
                        <textarea id="dir_contenido" name="contenido" rows="5" maxlength="2000" required placeholder="Escribí tu mensaje..."><?php echo htmlspecialchars($_POST['contenido'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                    </div>

                    <div style="display:flex; gap:10px; justify-content:flex-end; flex-wrap:wrap;">
                        <button type="button" class="btn-secondary" id="btnCancelarModalMensaje">Cancelar</button>
                        <button type="submit" name="enviar_mensaje" class="btn">Enviar mensaje</button>
                    </div>
                </form>
            </div>
        </div>

    </div>

</div>

<script>
(function () {
    var modal = document.getElementById('modalNuevoMensaje');
    var btnAbrir = document.getElementById('btnAbrirNuevoMensaje');
    var btnCerrar = document.getElementById('btnCerrarModalMensaje');
    var btnCancelar = document.getElementById('btnCancelarModalMensaje');

    function abrirModal() {
        if (!modal) return;
        modal.classList.add('open');
        document.body.classList.add('ged-modal-open');
        var firstCtrl = modal.querySelector('select, input, textarea, button');
        if (firstCtrl) firstCtrl.focus();
    }
    function cerrarModal() {
        if (!modal) return;
        modal.classList.remove('open');
        document.body.classList.remove('ged-modal-open');
        if (btnAbrir) btnAbrir.focus();
    }

    if (modal && modal.classList.contains('open')) {
        document.body.classList.add('ged-modal-open');
    }
    if (btnAbrir) btnAbrir.addEventListener('click', abrirModal);
    if (btnCerrar) btnCerrar.addEventListener('click', cerrarModal);
    if (btnCancelar) btnCancelar.addEventListener('click', cerrarModal);
    if (modal) {
        modal.addEventListener('click', function (ev) {
            if (ev.target === modal) cerrarModal();
        });
        modal.addEventListener('keydown', function (ev) {
            if (ev.key === 'Tab') {
                var focusables = modal.querySelectorAll('a, button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled)');
                if (focusables.length >= 2) {
                    var first = focusables[0];
                    var last = focusables[focusables.length - 1];
                    if (ev.shiftKey && document.activeElement === first) { ev.preventDefault(); last.focus(); }
                    else if (!ev.shiftKey && document.activeElement === last) { ev.preventDefault(); first.focus(); }
                }
            }
        });
    }
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && modal && modal.classList.contains('open')) cerrarModal();
    });

    var filtroActual = 'all';
    var limiteChats = 20;
    var inputBuscar = document.getElementById('buscarChatInput');
    var emptyChats = document.getElementById('sinCoincidenciasChats');
    var wrapMas = document.getElementById('wrapMasChats');
    var btnMas = document.getElementById('btnMasChats');
    function aplicarFiltros() {
        var q = inputBuscar ? inputBuscar.value.trim().toLowerCase() : '';
        var rows = document.querySelectorAll('#listaChats .msg-conv-row');
        var coincidencias = 0;
        rows.forEach(function (row) {
            var matchTxt = (row.getAttribute('data-search') || '').indexOf(q) !== -1;
            var matchUnread = filtroActual !== 'unread' || row.getAttribute('data-unread') === '1';
            var ok = matchTxt && matchUnread;
            if (ok) {
                coincidencias++;
                row.style.display = (coincidencias <= limiteChats) ? '' : 'none';
            } else {
                row.style.display = 'none';
            }
        });
        if (emptyChats && rows.length > 0) {
            emptyChats.style.display = coincidencias === 0 ? '' : 'none';
        }
        if (wrapMas && btnMas) {
            var restantes = Math.max(0, coincidencias - limiteChats);
            wrapMas.style.display = restantes > 0 ? '' : 'none';
            btnMas.textContent = 'Cargar más conversaciones (' + restantes + ' más)';
        }
    }
    if (btnMas) btnMas.addEventListener('click', function () { limiteChats += 20; aplicarFiltros(); });
    if (inputBuscar) inputBuscar.addEventListener('input', function () { limiteChats = 20; aplicarFiltros(); });
    document.querySelectorAll('[data-chat-filter]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.querySelectorAll('[data-chat-filter]').forEach(function (b) { b.classList.remove('active'); });
            btn.classList.add('active');
            filtroActual = btn.getAttribute('data-chat-filter') || 'all';
            limiteChats = 20;
            aplicarFiltros();
        });
    });
    aplicarFiltros();
})();
</script>

</body>

</html>