<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");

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
// Preceptores de los cursos de sus hijos + Directivos activos
$destinatarios = [];
if ($tutor_id > 0) {
    $stmtDest = mysqli_prepare(
        $conn,
        "SELECT DISTINCT u.id, u.nombre, u.apellido, r.nombre AS rol
         FROM usuarios u
         INNER JOIN roles r ON r.id = u.rol_id
         WHERE u.activo = 1
           AND (
               r.nombre = 'Directivo'
               OR u.id IN (
                   SELECT ap.preceptor_id
                   FROM alumno_tutor at
                   INNER JOIN alumno_curso ac ON ac.alumno_id = at.alumno_id AND ac.es_actual = 1
                   INNER JOIN asignaciones_preceptores ap ON ap.curso_id = ac.curso_id AND ap.activo = 1
                   WHERE at.tutor_id = ?
               )
               OR u.id IN (
                   SELECT rp.preceptor_reemplazante_id
                   FROM alumno_tutor at
                   INNER JOIN alumno_curso ac ON ac.alumno_id = at.alumno_id AND ac.es_actual = 1
                   INNER JOIN reemplazos_preceptores rp ON rp.curso_id = ac.curso_id AND rp.activo = 1
                   WHERE at.tutor_id = ?
               )
           )
         ORDER BY r.nombre DESC, u.apellido ASC, u.nombre ASC"
    );
    if ($stmtDest) {
        mysqli_stmt_bind_param($stmtDest, "ii", $tutor_id, $tutor_id);
        mysqli_stmt_execute($stmtDest);
        $resDest = mysqli_stmt_get_result($stmtDest);
        while ($row = mysqli_fetch_assoc($resDest)) {
            $destinatarios[] = $row;
        }
        mysqli_stmt_close($stmtDest);
    }
}

$destinatarios_ids = array_map(fn($d) => (int)$d['id'], $destinatarios);

// Procesar creación de nueva conversación hacia Preceptor o Directivo
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["nuevo_mensaje"])) {
    $dest_id = (int)($_POST["destinatario_id"] ?? 0);
    $asunto = trim($_POST["asunto"] ?? "");
    $contenido = trim($_POST["contenido"] ?? "");

    if ($dest_id <= 0 || !in_array($dest_id, $destinatarios_ids, true)) {
        $mensaje = "Seleccione un destinatario institucional válido.";
        $tipo_mensaje = "error";
    } elseif ($contenido === "") {
        $mensaje = "El mensaje no puede estar vacío.";
        $tipo_mensaje = "error";
    } else {
        mysqli_begin_transaction($conn);
        try {
            $asuntoFinal = $asunto !== "" ? $asunto : "Consulta de Tutor";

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

if (isset($_GET["ok"]) && $_GET["ok"] === "1") {
    $mensaje = "Mensaje enviado correctamente a la institución.";
    $tipo_mensaje = "success";
}

// Obtener conversaciones del tutor (CORREGIDO: LEFT JOIN en mensaje_lecturas para contar no leídos correctamente)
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
            ORDER BY m.fecha_envio DESC, m.id DESC
            LIMIT 1
        ) AS ultimo_mensaje,
        (
            SELECT m.fecha_envio
            FROM mensajes m
            WHERE m.conversacion_id = c.id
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
        ) AS mensajes_no_leidos
    FROM conversaciones c
    INNER JOIN conversacion_participantes cp
        ON cp.conversacion_id = c.id
    WHERE cp.usuario_id = ?
    ORDER BY COALESCE(fecha_ultimo_mensaje, c.creada_at) DESC
";

$resultado = null;
$stmt = mysqli_prepare($conn, $sql);
if ($stmt) {
    mysqli_stmt_bind_param($stmt, "iii", $usuario_id, $usuario_id, $usuario_id);
    mysqli_stmt_execute($stmt);
    $resultado = mysqli_stmt_get_result($stmt);
    mysqli_stmt_close($stmt);
} else {
    $mensaje = "Error al cargar las conversaciones.";
    $tipo_mensaje = "error";
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Mensajes - Tutor | GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261130b">
    <style>
        .mensajes-layout { display: grid; grid-template-columns: 1.4fr 1fr; gap: 24px; align-items: start; }
        .conversaciones { display: flex; flex-direction: column; gap: 12px; }
        .conversacion { display: block; text-decoration: none; color: inherit; background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px; transition: 0.2s; }
        .conversacion:hover { border-color: var(--primary); transform: translateY(-1px); }
        .conversacion-top { display: flex; justify-content: space-between; align-items: center; gap: 12px; }
        .asunto { font-size: 16px; font-weight: 700; }
        .fecha { font-size: 12px; color: #777; white-space: nowrap; }
        .ultimo-mensaje { margin-top: 8px; color: #555; font-size: 14px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .badge { display: inline-block; background: #dc3545; color: #fff; font-size: 11px; font-weight: 700; border-radius: 20px; padding: 3px 8px; margin-left: 6px; }
        .badge-grupal { display: inline-block; background: #e8f0fe; color: #0067B8; font-size: 11px; font-weight: 600; border-radius: 12px; padding: 2px 8px; margin-left: 6px; }
        .sin-mensajes { background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 30px; text-align: center; color: #777; }
        @media (max-width: 900px) { .mensajes-layout { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_tutor.php"); ?>

    <main class="main">
        <h1>Mensajes</h1>
        <p style="color:#666; margin-top:4px; margin-bottom:20px;">Comunicación directa con Preceptoría y Dirección, y avisos generales del curso.</p>

        <?php if ($mensaje !== ""): ?>
            <div class="alert-<?php echo htmlspecialchars($tipo_mensaje, ENT_QUOTES, "UTF-8"); ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, "UTF-8"); ?>
            </div>
        <?php endif; ?>

        <div class="mensajes-layout">
            <!-- Lista de conversaciones -->
            <div>
                <h2 style="margin-bottom:14px; font-size:18px;">Mis conversaciones</h2>
                <div class="conversaciones">
                    <?php if ($resultado && mysqli_num_rows($resultado) > 0): ?>
                        <?php while ($conversacion = mysqli_fetch_assoc($resultado)): ?>
                            <a class="conversacion" href="conversacion.php?id=<?php echo (int)$conversacion["id"]; ?>">
                                <div class="conversacion-top">
                                    <div class="asunto">
                                        <?php echo htmlspecialchars($conversacion["asunto"] ?: "Sin asunto", ENT_QUOTES, "UTF-8"); ?>
                                        <?php if ($conversacion["curso_id"] !== null): ?>
                                            <span class="badge-grupal">Aviso grupal</span>
                                        <?php endif; ?>
                                        <?php if ((int)$conversacion["mensajes_no_leidos"] > 0): ?>
                                            <span class="badge"><?php echo (int)$conversacion["mensajes_no_leidos"]; ?> nuevo(s)</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="fecha">
                                        <?php
                                        $f = $conversacion["fecha_ultimo_mensaje"] ?: $conversacion["creada_at"];
                                        echo date("d/m/Y H:i", strtotime($f));
                                        ?>
                                    </div>
                                </div>
                                <div class="ultimo-mensaje">
                                    <?php echo htmlspecialchars($conversacion["ultimo_mensaje"] ?: "Todavía no hay mensajes.", ENT_QUOTES, "UTF-8"); ?>
                                </div>
                            </a>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <div class="sin-mensajes">
                            <h3>No tenés conversaciones</h3>
                            <p style="margin-top:6px;">Podés iniciar una consulta a Preceptoría o Dirección usando el formulario.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Nuevo mensaje a la institución -->
            <div class="card">
                <h2 style="margin-bottom:14px; font-size:18px;">Escribir a la Institución</h2>
                <form method="POST">
    <?php echo csrfField(); ?>
                    <label>Destinatario (Preceptor / Directivo)</label>
                    <select name="destinatario_id" required>
                        <option value="">Seleccionar destinatario...</option>
                        <?php foreach ($destinatarios as $d): ?>
                            <option value="<?php echo (int)$d['id']; ?>">
                                <?php echo htmlspecialchars($d['apellido'] . ', ' . $d['nombre'] . ' (' . $d['rol'] . ')', ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>

                    <label>Asunto</label>
                    <input type="text" name="asunto" maxlength="150" placeholder="Ej: Justificación de inasistencia, consulta...">

                    <label>Mensaje</label>
                    <textarea name="contenido" rows="5" required placeholder="Escribí tu mensaje para el preceptor o directivo..."></textarea>

                    <button type="submit" name="nuevo_mensaje" class="btn">Enviar mensaje</button>
                </form>
            </div>
        </div>
    </main>
</div>
</body>
</html>
