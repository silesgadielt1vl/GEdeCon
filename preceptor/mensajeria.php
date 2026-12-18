<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/mensajeria_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Preceptor"]);
requerirPermiso($conn, 'mensajeria');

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

    if ($asunto === '' || $contenido === '') {
        $mensaje_resultado = "El asunto y el contenido del mensaje son obligatorios.";
        $tipo_resultado = "error";
    } elseif (mb_strlen($asunto, 'UTF-8') > 150) {
        $mensaje_resultado = "El asunto no puede superar los 150 caracteres.";
        $tipo_resultado = "error";
    } elseif (mb_strlen($contenido, 'UTF-8') > 2000) {
        $mensaje_resultado = "El contenido del mensaje no puede superar los 2000 caracteres.";
        $tipo_resultado = "error";
    } elseif ($tipo_destino === 'usuario') {
        $dest_id = (int)($_POST['destinatario_id'] ?? 0);
        if ($dest_id <= 0) {
            $mensaje_resultado = "Por favor selecciona un destinatario válido.";
            $tipo_resultado = "error";
        } elseif ($dest_id === $preceptor_id) {
            $mensaje_resultado = "No podés enviarte un mensaje a vos mismo.";
            $tipo_resultado = "error";
        } else {
            // Validar que el destinatario exista, esté activo y tenga rol con mensajería habilitada
            $destValido = esDestinatarioMensajeriaValido($conn, $preceptor_id, $dest_id);

            if (!$destValido) {
                $mensaje_resultado = "Destinatario no permitido o inactivo. Solo podés enviar mensajes a Administradores, Directivos, Preceptores y Padres / Tutores activos (los alumnos y profesores no tienen acceso a mensajería).";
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
                 INNER JOIN usuarios u ON u.id = t.usuario_id AND u.activo = 1 AND u.estado_cuenta = 'activo'
                 INNER JOIN roles r ON r.id = u.rol_id AND r.nombre = 'Tutor'
                 WHERE ac.curso_id = ?
                   AND ac.es_actual = 1
                   AND u.id <> ?"
            );
            if ($stmtTut) {
                mysqli_stmt_bind_param($stmtTut, "ii", $cur_id, $preceptor_id);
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
                    $cursoLabel = formatearCurso($mc['anio'], $mc['division']) . ' ' . $mc['especialidad'];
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

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $mensaje_resultado === '' && isset($_GET['ok'])) {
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
asegurarTablaMensajesEliminados($conn);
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
            SELECT CONCAT(u2.apellido, ', ', u2.nombre, ' (', CASE WHEN r2.nombre = 'Tutor' THEN 'Padre / Tutor' ELSE r2.nombre END, ')')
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
              AND NOT EXISTS (
                  SELECT 1 FROM mensaje_eliminados_usuario meu
                  WHERE meu.mensaje_id = m.id AND meu.usuario_id = ?
              )
        ) AS no_leidos
     FROM conversaciones c
     INNER JOIN conversacion_participantes cp
        ON cp.conversacion_id = c.id
     LEFT JOIN cursos cur
        ON cur.id = c.curso_id
     WHERE cp.usuario_id = ?
     ORDER BY (no_leidos > 0) DESC, COALESCE(ultima_fecha, c.creada_at) DESC"
);

$todas_conversaciones = [];
$convsNoLeidasPrec = 0;
if ($stmtConvs) {
    mysqli_stmt_bind_param($stmtConvs, "iiiiiii", $preceptor_id, $preceptor_id, $preceptor_id, $preceptor_id, $preceptor_id, $preceptor_id, $preceptor_id);
    mysqli_stmt_execute($stmtConvs);
    $resConvs = mysqli_stmt_get_result($stmtConvs);
    while ($row = mysqli_fetch_assoc($resConvs)) {
        $todas_conversaciones[] = $row;
        if ((int)($row['no_leidos'] ?? 0) > 0) {
            $convsNoLeidasPrec++;
        }
        if ($row['curso_id'] !== null) {
            $conversaciones_grupales[] = $row;
        } else {
            $conversaciones_privadas[] = $row;
        }
    }
    mysqli_stmt_close($stmtConvs);
}
$abrirModalPrecError = ($tipo_resultado === 'error');

// Usuarios disponibles para mensajería privada (solo roles con mensajería activos, excluye Profesor, Alumno y al usuario actual)
$usuarios = obtenerDestinatariosMensajeria($conn, $preceptor_id);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>GEdeCon - Mensajería</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <link rel="stylesheet" href="../css/preceptor_mensajeria.css?v=20261218a">
</head>
<body>
    <div class="container">
        <?php include("../includes/sidebar_preceptor.php"); ?>

        <div class="main">
            <div class="msg-top-bar">
                <div>
                    <h1>Mensajería</h1>
                    <p style="margin:0; color:var(--muted); font-size:0.9rem;">
                        Tus chats y avisos de cursos aparecen primero con los mensajes nuevos arriba.
                    </p>
                </div>
                <div class="msg-top-actions">
                    <button type="button" id="btnAbrirNuevoMensaje" class="btn">+ Nuevo mensaje</button>
                </div>
            </div>

            <?php if (!empty($mensaje_resultado)): ?>
                <div class="alert-<?php echo htmlspecialchars($tipo_resultado, ENT_QUOTES, 'UTF-8'); ?>">
                    <?php echo htmlspecialchars($mensaje_resultado, ENT_QUOTES, 'UTF-8'); ?>
                </div>
            <?php endif; ?>

            <div class="msg-inbox-shell">
                <div class="msg-inbox-toolbar">
                    <div class="msg-search-wrap">
                        <input type="text" id="buscarChatInput" aria-label="Buscar conversación" placeholder="Buscar conversación, persona, curso o asunto..." autocomplete="off">
                    </div>
                    <div class="msg-filter-pills">
                        <button type="button" class="msg-pill-btn active" data-chat-filter="all">
                            Todos (<?php echo count($todas_conversaciones); ?>)
                        </button>
                        <button type="button" class="msg-pill-btn" data-chat-filter="privada">
                            Privadas (<?php echo count($conversaciones_privadas); ?>)
                        </button>
                        <button type="button" class="msg-pill-btn" data-chat-filter="grupal">
                            Cursos (<?php echo count($conversaciones_grupales); ?>)
                        </button>
                        <button type="button" class="msg-pill-btn" data-chat-filter="unread">
                            No leídos (<?php echo $convsNoLeidasPrec; ?>)
                        </button>
                    </div>
                </div>

                <div class="msg-conv-list" id="listaChats">
                    <?php if (count($todas_conversaciones) > 0): ?>
                        <?php foreach ($todas_conversaciones as $c):
                            $esGrupo = ($c['curso_id'] !== null);
                            $noLeidos = (int)($c['no_leidos'] ?? 0);
                            $nombreMostrado = $esGrupo
                                ? (formatearCurso($c['anio'], $c['division']) . ' — ' . ($c['especialidad'] ?? ''))
                                : (string)($c['otro_participante'] ?? 'Usuario');
                            $asuntoC = (string)($c['asunto'] ?: ($esGrupo ? 'Aviso general' : 'Sin asunto'));
                            $ultimo = (string)($c['ultimo_mensaje'] ?? 'Sin mensajes aún.');
                            $fechaC = $c['ultima_fecha'] ?: $c['creada_at'];
                            $searchStr = mb_strtolower($nombreMostrado . ' ' . $asuntoC . ' ' . $ultimo, 'UTF-8');
                        ?>
                            <a href="conversacion.php?id=<?php echo (int)$c['id']; ?>"
                               class="msg-conv-row <?php echo $noLeidos > 0 ? 'is-unread' : ''; ?>"
                               data-kind="<?php echo $esGrupo ? 'grupal' : 'privada'; ?>"
                               data-unread="<?php echo $noLeidos > 0 ? '1' : '0'; ?>"
                               data-search="<?php echo htmlspecialchars($searchStr, ENT_QUOTES, 'UTF-8'); ?>">
                                <span class="msg-avatar <?php echo $esGrupo ? 'is-group' : ''; ?>" aria-hidden="true">
                                    <?php echo $esGrupo ? ((int)$c['anio'] . '°') : htmlspecialchars(inicialesChat($nombreMostrado), ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                                <div class="msg-conv-body">
                                    <div class="msg-conv-head">
                                        <div class="msg-conv-name">
                                            <span><?php echo htmlspecialchars($nombreMostrado, ENT_QUOTES, 'UTF-8'); ?></span>
                                            <?php if ($esGrupo): ?>
                                                <span class="msg-role-tag">Aviso de curso</span>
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
                            <p style="margin:0;">Usá el botón <strong>+ Nuevo mensaje</strong> de arriba para enviar un mensaje privado o un aviso general a un curso.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Modal para redactar mensaje nuevo -->
            <div class="msg-modal-backdrop <?php echo $abrirModalPrecError ? 'open' : ''; ?>" id="modalNuevoMensaje" role="dialog" aria-modal="true" aria-labelledby="tituloModalPrec">
                <div class="msg-modal-card">
                    <div class="msg-modal-head">
                        <h2 id="tituloModalPrec">Enviar mensaje nuevo</h2>
                        <button type="button" class="msg-modal-close" id="btnCerrarModalMensaje" aria-label="Cerrar">&times;</button>
                    </div>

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
                                            echo "<optgroup label='" . htmlspecialchars(etiquetaRolMensajeria($current_role), ENT_QUOTES, 'UTF-8') . "'>";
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
                                        <?php echo formatearCursoHtml($c['anio'], $c['division']); ?> - <?php echo htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="asunto">Asunto: *</label>
                            <input type="text" name="asunto" id="asunto" maxlength="150" placeholder="Ej: Reunión de padres, Aviso de inasistencias..." required>
                        </div>

                        <div class="form-group">
                            <label for="contenido">Mensaje: *</label>
                            <textarea name="contenido" id="contenido" rows="5" maxlength="2000" placeholder="Escribí tu mensaje aquí..." required></textarea>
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

    document.addEventListener('DOMContentLoaded', () => {
        toggleDestino('usuario');

        const modal = document.getElementById('modalNuevoMensaje');
        const btnAbrir = document.getElementById('btnAbrirNuevoMensaje');
        const btnCerrar = document.getElementById('btnCerrarModalMensaje');
        const btnCancelar = document.getElementById('btnCancelarModalMensaje');
        const abrir = () => {
            if (!modal) return;
            modal.classList.add('open');
            document.body.classList.add('ged-modal-open');
            const firstCtrl = modal.querySelector('select, input, textarea, button');
            if (firstCtrl) firstCtrl.focus();
        };
        const cerrar = () => {
            if (!modal) return;
            modal.classList.remove('open');
            document.body.classList.remove('ged-modal-open');
            if (btnAbrir) btnAbrir.focus();
        };

        if (modal && modal.classList.contains('open')) {
            document.body.classList.add('ged-modal-open');
        }
        if (btnAbrir) btnAbrir.addEventListener('click', abrir);
        if (btnCerrar) btnCerrar.addEventListener('click', cerrar);
        if (btnCancelar) btnCancelar.addEventListener('click', cerrar);
        if (modal) {
            modal.addEventListener('click', (e) => { if (e.target === modal) cerrar(); });
            modal.addEventListener('keydown', (e) => {
                if (e.key === 'Tab') {
                    const focusables = modal.querySelectorAll('a, button:not(:disabled), input:not(:disabled), select:not(:disabled), textarea:not(:disabled)');
                    if (focusables.length >= 2) {
                        const first = focusables[0];
                        const last = focusables[focusables.length - 1];
                        if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                        else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
                    }
                }
            });
        }
        document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && modal && modal.classList.contains('open')) cerrar(); });

        let filtroActual = 'all';
        let limiteChats = 20;
        const inputBuscar = document.getElementById('buscarChatInput');
        const emptyChats = document.getElementById('sinCoincidenciasChats');
        const wrapMas = document.getElementById('wrapMasChats');
        const btnMas = document.getElementById('btnMasChats');
        function aplicarFiltros() {
            const q = inputBuscar ? inputBuscar.value.trim().toLowerCase() : '';
            const rows = document.querySelectorAll('#listaChats .msg-conv-row');
            let coincidencias = 0;
            rows.forEach((row) => {
                const okTxt = (row.getAttribute('data-search') || '').includes(q);
                const kind = row.getAttribute('data-kind');
                const unread = row.getAttribute('data-unread') === '1';
                let okFilter = true;
                if (filtroActual === 'privada') okFilter = (kind === 'privada');
                else if (filtroActual === 'grupal') okFilter = (kind === 'grupal');
                else if (filtroActual === 'unread') okFilter = unread;
                const ok = okTxt && okFilter;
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
                const restantes = Math.max(0, coincidencias - limiteChats);
                wrapMas.style.display = restantes > 0 ? '' : 'none';
                btnMas.textContent = 'Cargar más conversaciones (' + restantes + ' más)';
            }
        }
        if (btnMas) btnMas.addEventListener('click', () => { limiteChats += 20; aplicarFiltros(); });
        if (inputBuscar) inputBuscar.addEventListener('input', () => { limiteChats = 20; aplicarFiltros(); });
        document.querySelectorAll('[data-chat-filter]').forEach((btn) => {
            btn.addEventListener('click', () => {
                document.querySelectorAll('[data-chat-filter]').forEach((b) => b.classList.remove('active'));
                btn.classList.add('active');
                filtroActual = btn.getAttribute('data-chat-filter') || 'all';
                limiteChats = 20;
                aplicarFiltros();
            });
        });
        aplicarFiltros();
    });
    </script>
</body>
</html>
