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

    $sql = "
        SELECT u.id
        FROM usuarios u
        INNER JOIN roles r ON r.id = u.rol_id
        WHERE u.id = ?
          AND u.id <> ?
          AND u.activo = 1
          AND u.estado_cuenta = 'activo'
          AND r.nombre IN ('Administrador', 'Directivo', 'Preceptor', 'Tutor')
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
