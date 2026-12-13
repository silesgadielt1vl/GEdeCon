<?php
/**
 * Helper centralizado de reglas de negocio y destinatarios de mensajería interna.
 *
 * ÚNICAMENTE los roles que cuentan con módulo de mensajería pueden enviar y recibir mensajes:
 *   - Administrador
 *   - Directivo
 *   - Preceptor
 *   - Tutor (Padre / Tutor)
 *
 * Los roles Profesor y Alumno NO tienen acceso a mensajería y nunca pueden figurar
 * como destinatarios ni recibir mensajes. Tampoco se permite enviarse mensajes a uno mismo.
 */

require_once __DIR__ . '/permisos_helper.php';

const GEDEC_ROLES_MENSAJERIA = [
    'Administrador',
    'Directivo',
    'Preceptor',
    'Tutor',
];

/**
 * Devuelve la lista de roles habilitados para mensajería.
 */
function rolesHabilitadosMensajeria(): array
{
    return GEDEC_ROLES_MENSAJERIA;
}

/**
 * Indica si el rol indicado dispone de módulo de mensajería.
 */
function rolTieneMensajeria(?string $rol): bool
{
    if ($rol === null || $rol === '') {
        return false;
    }

    return in_array($rol, GEDEC_ROLES_MENSAJERIA, true);
}

/**
 * Devuelve una etiqueta legible para mostrar el rol en selectores y conversaciones.
 */
function etiquetaRolMensajeria(?string $rol): string
{
    if ($rol === 'Tutor') {
        return 'Padre / Tutor';
    }

    return (string)($rol ?? '');
}

/**
 * Obtiene los destinatarios disponibles para mensajería directa (Administrador, Directivo, Preceptor):
 *   - Usuarios activos (activo = 1 y estado_cuenta = 'activo')
 *   - Solo roles con mensajería habilitada (Administrador, Directivo, Preceptor, Tutor)
 *   - Excluye siempre al usuario actual ($usuarioActualId) para impedir auto-envíos
 */
function obtenerDestinatariosMensajeria(mysqli $conn, int $usuarioActualId): array
{
    if ($usuarioActualId <= 0) {
        return [];
    }

    asegurarEsquemaPermisos($conn);

    $sql = "
        SELECT
            u.id,
            u.nombre,
            u.apellido,
            r.nombre AS rol
        FROM usuarios u
        INNER JOIN roles r ON r.id = u.rol_id
        WHERE u.activo = 1
          AND u.estado_cuenta = 'activo'
          AND u.id <> ?
          AND r.nombre IN ('Administrador', 'Directivo', 'Preceptor', 'Tutor')
          AND (
              r.nombre = 'Administrador'
              OR NOT EXISTS (
                  SELECT 1 FROM usuario_permisos up
                  WHERE up.usuario_id = u.id AND up.permiso = 'mensajeria' AND up.habilitado = 0
              )
          )
        ORDER BY
            FIELD(r.nombre, 'Administrador', 'Directivo', 'Preceptor', 'Tutor'),
            u.apellido ASC,
            u.nombre ASC
    ";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return [];
    }

    mysqli_stmt_bind_param($stmt, "i", $usuarioActualId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $lista = [];
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $lista[] = $row;
    }
    mysqli_stmt_close($stmt);

    return $lista;
}

/**
 * Valida en servidor si un destinatario puede recibir un mensaje directo de $remitenteId:
 *   - IDs válidos y distintos (impide enviarse mensajes a uno mismo)
 *   - Destinatario existente y activo (activo = 1 y estado_cuenta = 'activo')
 *   - Rol perteneciente a GEDEC_ROLES_MENSAJERIA (excluye Profesor y Alumno)
 */
function esDestinatarioMensajeriaValido(mysqli $conn, int $remitenteId, int $destinatarioId): bool
{
    if ($remitenteId <= 0 || $destinatarioId <= 0 || $destinatarioId === $remitenteId) {
        return false;
    }

    asegurarEsquemaPermisos($conn);

    $sql = "
        SELECT u.id
        FROM usuarios u
        INNER JOIN roles r ON r.id = u.rol_id
        WHERE u.id = ?
          AND u.id <> ?
          AND u.activo = 1
          AND u.estado_cuenta = 'activo'
          AND r.nombre IN ('Administrador', 'Directivo', 'Preceptor', 'Tutor')
          AND (
              r.nombre = 'Administrador'
              OR NOT EXISTS (
                  SELECT 1 FROM usuario_permisos up
                  WHERE up.usuario_id = u.id AND up.permiso = 'mensajeria' AND up.habilitado = 0
              )
          )
        LIMIT 1
    ";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return false;
    }

    mysqli_stmt_bind_param($stmt, "ii", $destinatarioId, $remitenteId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $valido = ($res && mysqli_num_rows($res) > 0);
    mysqli_stmt_close($stmt);

    return $valido;
}

/**
 * Obtiene los destinatarios institucionales permitidos para un Padre / Tutor:
 *   - Preceptores activos (titulares o reemplazos vigentes) de los cursos actuales de sus hijos
 *   - Directivos activos
 *   - Excluye siempre al propio usuario ($usuarioActualId), a Profesores, Alumnos y cuentas inactivas/bloqueadas
 */
function obtenerDestinatariosParaTutor(mysqli $conn, int $tutorId, int $usuarioActualId): array
{
    if ($tutorId <= 0 || $usuarioActualId <= 0) {
        return [];
    }

    asegurarEsquemaPermisos($conn);

    $sql = "
        SELECT DISTINCT
            u.id,
            u.nombre,
            u.apellido,
            r.nombre AS rol
        FROM usuarios u
        INNER JOIN roles r ON r.id = u.rol_id
        WHERE u.activo = 1
          AND u.estado_cuenta = 'activo'
          AND u.id <> ?
          AND NOT EXISTS (
              SELECT 1 FROM usuario_permisos up
              WHERE up.usuario_id = u.id AND up.permiso = 'mensajeria' AND up.habilitado = 0
          )
          AND (
              r.nombre = 'Directivo'
              OR (
                  r.nombre = 'Preceptor'
                  AND (
                      u.id IN (
                          SELECT ap.preceptor_id
                          FROM alumno_tutor at
                          INNER JOIN alumnos a ON a.id = at.alumno_id AND a.estado = 'Activo'
                          INNER JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
                          INNER JOIN cursos c ON c.id = ac.curso_id AND c.activo = 1
                          INNER JOIN asignaciones_preceptores ap ON ap.curso_id = ac.curso_id AND ap.activo = 1
                          WHERE at.tutor_id = ?
                      )
                      OR u.id IN (
                          SELECT rp.preceptor_reemplazante_id
                          FROM alumno_tutor at
                          INNER JOIN alumnos a ON a.id = at.alumno_id AND a.estado = 'Activo'
                          INNER JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
                          INNER JOIN cursos c ON c.id = ac.curso_id AND c.activo = 1
                          INNER JOIN reemplazos_preceptores rp
                              ON rp.curso_id = ac.curso_id
                             AND rp.activo = 1
                             AND rp.fecha_inicio <= NOW()
                             AND (rp.fecha_fin IS NULL OR rp.fecha_fin >= NOW())
                          WHERE at.tutor_id = ?
                      )
                  )
              )
          )
        ORDER BY
            FIELD(r.nombre, 'Preceptor', 'Directivo'),
            u.apellido ASC,
            u.nombre ASC
    ";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return [];
    }

    mysqli_stmt_bind_param($stmt, "iii", $usuarioActualId, $tutorId, $tutorId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $lista = [];
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $lista[] = $row;
    }
    mysqli_stmt_close($stmt);

    return $lista;
}

/**
 * Comprueba si una conversación admite nuevas respuestas del usuario actual.
 * En conversaciones privadas (curso_id === null), exige al menos otro participante
 * con un rol habilitado para mensajería (bloquea respuestas en hilos antiguos con Profesor/Alumno).
 */
function conversacionPermiteRespuestas(mysqli $conn, int $conversacionId, int $usuarioActualId, ?int $cursoId): bool
{
    if ($cursoId !== null) {
        return true;
    }

    $sql = "
        SELECT r.nombre AS rol
        FROM conversacion_participantes cp
        INNER JOIN usuarios u ON u.id = cp.usuario_id
        INNER JOIN roles r ON r.id = u.rol_id
        WHERE cp.conversacion_id = ?
          AND cp.usuario_id <> ?
    ";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return true;
    }

    mysqli_stmt_bind_param($stmt, "ii", $conversacionId, $usuarioActualId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $hayParticipanteValido = false;
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        if (rolTieneMensajeria($row['rol'])) {
            $hayParticipanteValido = true;
            break;
        }
    }
    mysqli_stmt_close($stmt);

    return $hayParticipanteValido;
}

/**
 * Devuelve hasta 2 iniciales en mayúscula para el avatar de chat.
 */
function inicialesChat(string $nombre): string
{
    $limpio = trim(preg_replace('/\([^)]*\)/', '', $nombre) ?? $nombre);
    $limpio = str_replace(',', ' ', $limpio);
    $partes = preg_split('/\s+/u', $limpio, -1, PREG_SPLIT_NO_EMPTY);
    if (!$partes || count($partes) === 0) {
        return 'M';
    }
    $ini = mb_strtoupper(mb_substr($partes[0], 0, 1, 'UTF-8'), 'UTF-8');
    if (count($partes) > 1) {
        $ini .= mb_strtoupper(mb_substr($partes[1], 0, 1, 'UTF-8'), 'UTF-8');
    }
    return $ini;
}

/**
 * Formatea una marca de tiempo estilo WhatsApp (Hoy HH:MM, Ayer, o dd/mm HH:MM).
 */
function formatearHoraChat(?string $fecha): string
{
    if (!$fecha) {
        return '';
    }
    $ts = strtotime($fecha);
    if ($ts === false) {
        return '';
    }
    $dia = date('Y-m-d', $ts);
    $hoy = date('Y-m-d');
    $ayer = date('Y-m-d', strtotime('-1 day'));
    if ($dia === $hoy) {
        return 'Hoy ' . date('H:i', $ts);
    }
    if ($dia === $ayer) {
        return 'Ayer ' . date('H:i', $ts);
    }
    return date('d/m/Y H:i', $ts);
}

/**
 * Etiqueta de separador de día dentro de un hilo de conversación.
 */
function etiquetaDiaChat(?string $fecha): string
{
    if (!$fecha) {
        return '';
    }
    $ts = strtotime($fecha);
    if ($ts === false) {
        return '';
    }
    $dia = date('Y-m-d', $ts);
    if ($dia === date('Y-m-d')) {
        return 'Hoy';
    }
    if ($dia === date('Y-m-d', strtotime('-1 day'))) {
        return 'Ayer';
    }
    return date('d/m/Y', $ts);
}

/**
 * Crea automáticamente la tabla `mensaje_eliminados_usuario` si aún no existe,
 * permitiendo que cada usuario borre mensajes individualmente solo para sí mismo.
 */
function asegurarTablaMensajesEliminados(mysqli $conn): void
{
    static $asegurada = false;
    if ($asegurada) {
        return;
    }
    $asegurada = true;

    @mysqli_query(
        $conn,
        "CREATE TABLE IF NOT EXISTS `mensaje_eliminados_usuario` (
            `mensaje_id` INT NOT NULL,
            `usuario_id` INT NOT NULL,
            `eliminado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`mensaje_id`, `usuario_id`),
            KEY `idx_meu_usuario` (`usuario_id`),
            CONSTRAINT `fk_meu_mensaje` FOREIGN KEY (`mensaje_id`) REFERENCES `mensajes` (`id`)
                ON UPDATE CASCADE ON DELETE CASCADE,
            CONSTRAINT `fk_meu_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
                ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/**
 * Oculta un mensaje específico únicamente para el usuario actual ("Eliminar para mí").
 * Verifica que el usuario participe de la conversación y que el mensaje pertenezca a ella.
 */
function eliminarMensajeParaUsuario(mysqli $conn, int $mensajeId, int $conversacionId, int $usuarioId): bool
{
    if ($mensajeId <= 0 || $conversacionId <= 0 || $usuarioId <= 0) {
        return false;
    }

    asegurarTablaMensajesEliminados($conn);

    // Verificar pertenencia del mensaje a la conversación y del usuario a la conversación
    $stmtCheck = mysqli_prepare(
        $conn,
        "SELECT m.id
         FROM mensajes m
         INNER JOIN conversacion_participantes cp
             ON cp.conversacion_id = m.conversacion_id
            AND cp.usuario_id = ?
         WHERE m.id = ?
           AND m.conversacion_id = ?
         LIMIT 1"
    );
    if (!$stmtCheck) {
        return false;
    }
    mysqli_stmt_bind_param($stmtCheck, "iii", $usuarioId, $mensajeId, $conversacionId);
    mysqli_stmt_execute($stmtCheck);
    $resCheck = mysqli_stmt_get_result($stmtCheck);
    $valido = ($resCheck && mysqli_num_rows($resCheck) > 0);
    mysqli_stmt_close($stmtCheck);

    if (!$valido) {
        return false;
    }

    $stmtDel = mysqli_prepare(
        $conn,
        "INSERT IGNORE INTO mensaje_eliminados_usuario (mensaje_id, usuario_id) VALUES (?, ?)"
    );
    if (!$stmtDel) {
        return false;
    }
    mysqli_stmt_bind_param($stmtDel, "ii", $mensajeId, $usuarioId);
    $ok = mysqli_stmt_execute($stmtDel);
    mysqli_stmt_close($stmtDel);

    // Asegurar también que no figure como no leído
    $stmtLect = @mysqli_prepare(
        $conn,
        "INSERT IGNORE INTO mensaje_lecturas (mensaje_id, usuario_id) VALUES (?, ?)"
    );
    if ($stmtLect) {
        mysqli_stmt_bind_param($stmtLect, "ii", $mensajeId, $usuarioId);
        @mysqli_stmt_execute($stmtLect);
        mysqli_stmt_close($stmtLect);
    }

    return (bool)$ok;
}
