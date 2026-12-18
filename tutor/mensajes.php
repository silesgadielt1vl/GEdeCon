<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/mensajeria_helper.php");

protegerRol(["Tutor"]);

$usuario_id = (int)$_SESSION["usuario_id"];
$mensaje = "";
$tipo_mensaje = "";

// Buscar ID de tutor
$stmtTut = mysqli_prepare($conn, "SELECT id FROM tutores WHERE usuario_id = ? LIMIT 1");
mysqli_stmt_bind_param($stmtTut, "i", $usuario_id);
mysqli_stmt_execute($stmtTut);
$resTut = mysqli_stmt_get_result($stmtTut);
$tutorRow = mysqli_fetch_assoc($resTut);
mysqli_stmt_close($stmtTut);
$tutor_id = $tutorRow ? (int)$tutorRow['id'] : 0;

// Destinatarios institucionales permitidos para el tutor:
// Preceptores de los cursos de sus hijos + Directivos activos (excluye Profesor, Alumno y al propio usuario)
$destinatarios = obtenerDestinatariosParaTutor($conn, $tutor_id, $usuario_id);

$destinatarios_ids = array_map(fn($d) => (int)$d['id'], $destinatarios);

// Procesar creación de nueva conversación hacia Preceptor o Directivo
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["nuevo_mensaje"])) {
    $dest_id = (int)($_POST["destinatario_id"] ?? 0);
    $asunto = trim($_POST["asunto"] ?? "");
    $contenido = trim($_POST["contenido"] ?? "");

    if ($dest_id <= 0) {
        $mensaje = "Seleccione un destinatario institucional válido.";
        $tipo_mensaje = "error";
    } elseif ($dest_id === $usuario_id) {
        $mensaje = "No podés enviarte un mensaje a vos mismo.";
        $tipo_mensaje = "error";
    } elseif (!in_array($dest_id, $destinatarios_ids, true) || !esDestinatarioMensajeriaValido($conn, $usuario_id, $dest_id)) {
        $mensaje = "Seleccione un destinatario institucional válido.";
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
    } else {
        mysqli_begin_transaction($conn);
        try {
            $asuntoFinal = $asunto;

            $stmtConv = mysqli_prepare(
                $conn,
                "INSERT INTO conversaciones (creada_por_usuario_id, curso_id, asunto, activa) VALUES (?, NULL, ?, 1)"
            );
            mysqli_stmt_bind_param($stmtConv, "is", $usuario_id, $asuntoFinal);
            if (!mysqli_stmt_execute($stmtConv)) {
                throw new Exception("No se pudo iniciar la conversación.");
            }
            $conv_id = mysqli_insert_id($conn);
            mysqli_stmt_close($stmtConv);

            $stmtPart = mysqli_prepare(
                $conn,
                "INSERT INTO conversacion_participantes (conversacion_id, usuario_id) VALUES (?, ?)"
            );
            foreach ([$usuario_id, $dest_id] as $uid) {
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
            mysqli_stmt_bind_param($stmtMsg, "iis", $conv_id, $usuario_id, $contenido);
            if (!mysqli_stmt_execute($stmtMsg)) {
                throw new Exception("No se pudo enviar el mensaje.");
            }
            mysqli_stmt_close($stmtMsg);

            registrarAuditoria($conn, 'MENSAJE_TUTOR', 'conversaciones', $conv_id, "Tutor inició conversación con usuario #$dest_id");
            mysqli_commit($conn);
            header("Location: mensajes.php?ok=1");
            exit;
        } catch (Exception $e) {
            mysqli_rollback($conn);
            $mensaje = $e->getMessage();
            $tipo_mensaje = "error";
        }
    }
}

if ($_SERVER["REQUEST_METHOD"] !== "POST" && $mensaje === "" && isset($_GET["ok"]) && $_GET["ok"] === "1") {
    $mensaje = "Mensaje enviado correctamente a la institución.";
    $tipo_mensaje = "success";
}

// Obtener conversaciones del tutor (excluyendo mensajes eliminados solo para este usuario)
asegurarTablaMensajesEliminados($conn);
$sql = "
    SELECT
        c.id,
        c.curso_id,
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
        ) AS fecha_ultimo_mensaje,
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
    ORDER BY (mensajes_no_leidos > 0) DESC, COALESCE(fecha_ultimo_mensaje, c.creada_at) DESC
";

$listaConvsTutor = [];
$convsNoLeidasTutor = 0;
$stmt = mysqli_prepare($conn, $sql);
if ($stmt) {
    mysqli_stmt_bind_param($stmt, "iiiiii", $usuario_id, $usuario_id, $usuario_id, $usuario_id, $usuario_id, $usuario_id);
    mysqli_stmt_execute($stmt);
    $resultado = mysqli_stmt_get_result($stmt);
    while ($resultado && ($rowT = mysqli_fetch_assoc($resultado))) {
        $listaConvsTutor[] = $rowT;
        if ((int)($rowT['mensajes_no_leidos'] ?? 0) > 0) {
            $convsNoLeidasTutor++;
        }
    }
    mysqli_stmt_close($stmt);
} else {
    $mensaje = "Error al cargar las conversaciones.";
    $tipo_mensaje = "error";
}
$abrirModalTutorErr = ($tipo_mensaje === 'error');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Mensajes - Tutor | GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_tutor.php"); ?>

    <main class="main">
        <div class="msg-top-bar">
            <div>
                <h1>Mensajes</h1>
                <p style="margin:0; color:var(--muted); font-size:0.9rem;">Comunicación con Preceptoría y Dirección, y avisos generales del curso.</p>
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

        <div class="msg-inbox-shell">
            <div class="msg-inbox-toolbar">
                <div class="msg-search-wrap">
                    <input type="text" id="buscarChatInput" aria-label="Buscar conversación" placeholder="Buscar por asunto o mensaje..." autocomplete="off">
                </div>
                <div class="msg-filter-pills">
                    <button type="button" class="msg-pill-btn active" data-chat-filter="all">
                        Todos (<?php echo count($listaConvsTutor); ?>)
                    </button>
                    <button type="button" class="msg-pill-btn" data-chat-filter="unread">
                        No leídos (<?php echo $convsNoLeidasTutor; ?>)
                    </button>
                </div>
            </div>

            <div class="msg-conv-list" id="listaChats">
                <?php if (count($listaConvsTutor) > 0): ?>
                    <?php foreach ($listaConvsTutor as $conversacion):
                        $noLeidos = (int)($conversacion["mensajes_no_leidos"] ?? 0);
                        $esGrupal = ($conversacion["curso_id"] !== null);
                        $asuntoC = (string)($conversacion["asunto"] ?: "Sin asunto");
                        $ultimo = (string)($conversacion["ultimo_mensaje"] ?: "Todavía no hay mensajes.");
                        $fechaC = $conversacion["fecha_ultimo_mensaje"] ?: $conversacion["creada_at"];
                        $searchStr = mb_strtolower($asuntoC . ' ' . $ultimo, 'UTF-8');
                    ?>
                        <a class="msg-conv-row <?php echo $noLeidos > 0 ? 'is-unread' : ''; ?>"
                           href="conversacion.php?id=<?php echo (int)$conversacion["id"]; ?>"
                           data-unread="<?php echo $noLeidos > 0 ? '1' : '0'; ?>"
                           data-search="<?php echo htmlspecialchars($searchStr, ENT_QUOTES, 'UTF-8'); ?>">
                            <span class="msg-avatar <?php echo $esGrupal ? 'is-group' : ''; ?>" aria-hidden="true">
                                <?php echo htmlspecialchars(inicialesChat($asuntoC), ENT_QUOTES, 'UTF-8'); ?>
                            </span>
                            <div class="msg-conv-body">
                                <div class="msg-conv-head">
                                    <div class="msg-conv-name">
                                        <span><?php echo htmlspecialchars($asuntoC, ENT_QUOTES, "UTF-8"); ?></span>
                                        <?php if ($esGrupal): ?>
                                            <span class="msg-role-tag">Aviso grupal</span>
                                        <?php endif; ?>
                                    </div>
                                    <span class="msg-conv-time"><?php echo htmlspecialchars(formatearHoraChat($fechaC), ENT_QUOTES, "UTF-8"); ?></span>
                                </div>
                                <div class="msg-conv-preview-line">
                                    <span class="msg-conv-preview"><?php echo htmlspecialchars($ultimo, ENT_QUOTES, "UTF-8"); ?></span>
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
                        <h3 style="margin-bottom:6px;">No tenés conversaciones todavía</h3>
                        <p style="margin:0;">Usá el botón <strong>+ Nuevo mensaje</strong> de arriba para escribir a Preceptoría o Dirección.</p>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Modal escribir a la Institución -->
        <div class="msg-modal-backdrop <?php echo $abrirModalTutorErr ? 'open' : ''; ?>" id="modalNuevoMensaje" role="dialog" aria-modal="true" aria-labelledby="tituloModalTutor">
            <div class="msg-modal-card">
                <div class="msg-modal-head">
                    <h2 id="tituloModalTutor">Escribir a la Institución</h2>
                    <button type="button" class="msg-modal-close" id="btnCerrarModalMensaje" aria-label="Cerrar">&times;</button>
                </div>
                <form method="POST">
                    <?php echo csrfField(); ?>
                    <div class="form-group">
                        <label for="tut_destinatario_id">Destinatario (Preceptor / Directivo) *</label>
                        <select id="tut_destinatario_id" name="destinatario_id" required>
                            <option value="">Seleccionar destinatario...</option>
                            <?php
                            $rolActualDest = "";
                            foreach ($destinatarios as $d):
                                if ($rolActualDest !== $d['rol']) {
                                    if ($rolActualDest !== "") {
                                        echo "</optgroup>";
                                    }
                                    $rolActualDest = $d['rol'];
                                    echo '<optgroup label="' . htmlspecialchars(etiquetaRolMensajeria($rolActualDest), ENT_QUOTES, 'UTF-8') . '">';
                                }
                            ?>
                                <option value="<?php echo (int)$d['id']; ?>">
                                    <?php echo htmlspecialchars($d['apellido'] . ', ' . $d['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php
                            endforeach;
                            if ($rolActualDest !== "") {
                                echo "</optgroup>";
                            }
                            ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label for="tut_asunto">Asunto *</label>
                        <input type="text" id="tut_asunto" name="asunto" maxlength="150" required placeholder="Ej: Justificación de inasistencia, consulta...">
                    </div>

                    <div class="form-group">
                        <label for="tut_contenido">Mensaje *</label>
                        <textarea id="tut_contenido" name="contenido" rows="5" maxlength="2000" required placeholder="Escribí tu mensaje para el preceptor o directivo..."></textarea>
                    </div>

                    <div style="display:flex; gap:10px; justify-content:flex-end; flex-wrap:wrap;">
                        <button type="button" class="btn-secondary" id="btnCancelarModalMensaje">Cancelar</button>
                        <button type="submit" name="nuevo_mensaje" class="btn">Enviar mensaje</button>
                    </div>
                </form>
            </div>
        </div>
    </main>
</div>

<script>
(function () {
    var modal = document.getElementById('modalNuevoMensaje');
    var btnAbrir = document.getElementById('btnAbrirNuevoMensaje');
    var btnCerrar = document.getElementById('btnCerrarModalMensaje');
    var btnCancelar = document.getElementById('btnCancelarModalMensaje');
    function abrir() {
        if (!modal) return;
        modal.classList.add('open');
        document.body.classList.add('ged-modal-open');
        var firstCtrl = modal.querySelector('select, input, textarea, button');
        if (firstCtrl) firstCtrl.focus();
    }
    function cerrar() {
        if (!modal) return;
        modal.classList.remove('open');
        document.body.classList.remove('ged-modal-open');
        if (btnAbrir) btnAbrir.focus();
    }
    if (modal && modal.classList.contains('open')) {
        document.body.classList.add('ged-modal-open');
    }
    if (btnAbrir) btnAbrir.addEventListener('click', abrir);
    if (btnCerrar) btnCerrar.addEventListener('click', cerrar);
    if (btnCancelar) btnCancelar.addEventListener('click', cerrar);
    if (modal) {
        modal.addEventListener('click', function (e) { if (e.target === modal) cerrar(); });
        modal.addEventListener('keydown', function (e) {
            if (e.key === 'Tab') {
                var focusables = modal.querySelectorAll('a, button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled)');
                if (focusables.length >= 2) {
                    var first = focusables[0];
                    var last = focusables[focusables.length - 1];
                    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
                }
            }
        });
    }
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && modal && modal.classList.contains('open')) cerrar(); });

    var filtro = 'all';
    var limiteChats = 20;
    var inp = document.getElementById('buscarChatInput');
    var emptyChats = document.getElementById('sinCoincidenciasChats');
    var wrapMas = document.getElementById('wrapMasChats');
    var btnMas = document.getElementById('btnMasChats');
    function filtrar() {
        var q = inp ? inp.value.trim().toLowerCase() : '';
        var rows = document.querySelectorAll('#listaChats .msg-conv-row');
        var coincidencias = 0;
        rows.forEach(function (row) {
            var okT = (row.getAttribute('data-search') || '').indexOf(q) !== -1;
            var okU = filtro !== 'unread' || row.getAttribute('data-unread') === '1';
            var ok = okT && okU;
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
    if (btnMas) btnMas.addEventListener('click', function () { limiteChats += 20; filtrar(); });
    if (inp) inp.addEventListener('input', function () { limiteChats = 20; filtrar(); });
    document.querySelectorAll('[data-chat-filter]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.querySelectorAll('[data-chat-filter]').forEach(function (b) { b.classList.remove('active'); });
            btn.classList.add('active');
            filtro = btn.getAttribute('data-chat-filter') || 'all';
            limiteChats = 20;
            filtrar();
        });
    });
    filtrar();
})();
</script>
</body>
</html>
