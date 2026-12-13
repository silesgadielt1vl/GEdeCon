<?php
/**
 * Helper centralizado de notificaciones internas y conteo de mensajes/certificados pendientes.
 */

require_once __DIR__ . '/mensajeria_helper.php';

function contarMensajesNoLeidos($conn = null, ?int $usuarioId = null): int
{
    if (!($conn instanceof mysqli)) {
        return 0;
    }

    if ($usuarioId === null) {
        if (isset($_SESSION['rol']) && !rolTieneMensajeria((string)$_SESSION['rol'])) {
            return 0;
        }
        if (isset($_SESSION['usuario_id'])) {
            $usuarioId = (int)$_SESSION['usuario_id'];
        } elseif (isset($_SESSION['id'])) {
            $usuarioId = (int)$_SESSION['id'];
        } else {
            return 0;
        }
    }

    if ($usuarioId <= 0) {
        return 0;
    }

    asegurarTablaMensajesEliminados($conn);

    $stmt = @mysqli_prepare(
        $conn,
        "SELECT COUNT(*) AS total
         FROM mensajes m
         INNER JOIN conversacion_participantes cp
             ON cp.conversacion_id = m.conversacion_id
            AND cp.usuario_id = ?
         LEFT JOIN mensaje_lecturas ml
             ON ml.mensaje_id = m.id
            AND ml.usuario_id = ?
         WHERE m.remitente_id <> ?
           AND ml.id IS NULL
           AND NOT EXISTS (
               SELECT 1
               FROM mensaje_eliminados_usuario meu
               WHERE meu.mensaje_id = m.id
                 AND meu.usuario_id = ?
           )"
    );

    if (!$stmt) {
        return 0;
    }

    mysqli_stmt_bind_param($stmt, "iiii", $usuarioId, $usuarioId, $usuarioId, $usuarioId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return (int)($row['total'] ?? 0);
}

function crearNotificacion(
    mysqli $conn,
    int $usuarioId,
    string $tipo,
    string $titulo,
    string $mensaje,
    ?string $url = null
): bool {
    $tiposValidos = ['REEMPLAZO', 'CERTIFICADO', 'ALERTA', 'SISTEMA'];
    if (!in_array($tipo, $tiposValidos, true)) {
        $tipo = 'SISTEMA';
    }

    $stmt = @mysqli_prepare(
        $conn,
        "INSERT INTO notificaciones (usuario_id, tipo, titulo, mensaje, url, leida)
         VALUES (?, ?, ?, ?, ?, 0)"
    );
    if (!$stmt) {
        return false;
    }

    mysqli_stmt_bind_param($stmt, "issss", $usuarioId, $tipo, $titulo, $mensaje, $url);
    $ok = @mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);

    return (bool)$ok;
}

function contarCertificadosPendientes($conn = null, ?int $preceptorId = null): int
{
    if (!($conn instanceof mysqli)) {
        return 0;
    }

    if ($preceptorId === null) {
        $preceptorId = (int)($_SESSION['usuario_id'] ?? $_SESSION['id'] ?? 0);
    }
    if ($preceptorId <= 0) {
        return 0;
    }

    $sql = "
        SELECT COUNT(DISTINCT cert.id) AS total
        FROM certificados cert
        INNER JOIN alumno_curso ac ON ac.alumno_id = cert.alumno_id AND ac.es_actual = 1
        WHERE cert.estado = 'Pendiente'
          AND ac.curso_id IN (
              SELECT ap.curso_id
              FROM asignaciones_preceptores ap
              WHERE ap.preceptor_id = ? AND ap.activo = 1
              UNION
              SELECT rp.curso_id
              FROM reemplazos_preceptores rp
              WHERE rp.preceptor_reemplazante_id = ?
                AND rp.activo = 1
                AND rp.fecha_inicio <= NOW()
                AND (rp.fecha_fin IS NULL OR rp.fecha_fin >= NOW())
          )
    ";
    $stmt = @mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return 0;
    }
    mysqli_stmt_bind_param($stmt, "ii", $preceptorId, $preceptorId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);

    return (int)($row['total'] ?? 0);
}

function obtenerNotificacionesRecientes(mysqli $conn, int $usuarioId, int $limite = 8): array
{
    $lista = [];
    $stmt = @mysqli_prepare(
        $conn,
        "SELECT id, tipo, titulo, mensaje, url, leida, creada_at
         FROM notificaciones
         WHERE usuario_id = ?
         ORDER BY leida ASC, creada_at DESC
         LIMIT ?"
    );
    if (!$stmt) {
        return $lista;
    }
    mysqli_stmt_bind_param($stmt, "ii", $usuarioId, $limite);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $lista[] = $row;
    }
    mysqli_stmt_close($stmt);
    return $lista;
}

function contarNotificacionesNoLeidas(mysqli $conn, int $usuarioId): int
{
    $stmt = @mysqli_prepare(
        $conn,
        "SELECT COUNT(*) AS total FROM notificaciones WHERE usuario_id = ? AND leida = 0"
    );
    if (!$stmt) {
        return 0;
    }
    mysqli_stmt_bind_param($stmt, "i", $usuarioId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $row = $res ? mysqli_fetch_assoc($res) : null;
    mysqli_stmt_close($stmt);
    return (int)($row['total'] ?? 0);
}

function marcarNotificacionesLeidas(mysqli $conn, int $usuarioId): bool
{
    $stmt = @mysqli_prepare(
        $conn,
        "UPDATE notificaciones SET leida = 1 WHERE usuario_id = ? AND leida = 0"
    );
    if (!$stmt) {
        return false;
    }
    mysqli_stmt_bind_param($stmt, "i", $usuarioId);
    $ok = @mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
    return (bool)$ok;
}
