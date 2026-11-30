<?php
/**
 * Helper de reglas de negocio para asistencias, alertas, bloqueo automático a 28 faltas,
 * recálculo tras justificación y permisos de cursos (Preceptor / Profesor / Directivo).
 */

require_once __DIR__ . '/auditoria_helper.php';
require_once __DIR__ . '/notificaciones_helper.php';
require_once __DIR__ . '/mail_helper.php';

function calcularValorFalta(string $estado, bool $esMediaJornada = false): float
{
    switch ($estado) {
        case 'Llegada Tarde':
            return 0.25;
        case 'Ausente con Presente':
            return 0.50;
        case 'Ausente':
            return $esMediaJornada ? 0.50 : 1.00;
        case 'Presente':
        default:
            return 0.00;
    }
}

/**
 * Verifica si una fecha es feriado registrado en `dias_no_laborables` o fin de semana.
 */
function obtenerAvisoFechaNoLaborable(mysqli $conn, string $fecha): ?string
{
    $ts = strtotime($fecha);
    if ($ts === false) {
        return null;
    }

    $stmt = @mysqli_prepare($conn, "SELECT descripcion FROM dias_no_laborables WHERE fecha = ? LIMIT 1");
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "s", $fecha);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $row = $res ? mysqli_fetch_assoc($res) : null;
        mysqli_stmt_close($stmt);
        if ($row) {
            return "Feriado / Día no laborable: " . $row['descripcion'];
        }
    }

    $diaSemana = (int)date('N', $ts);
    if ($diaSemana >= 6) {
        return "La fecha seleccionada corresponde a un fin de semana (" . ($diaSemana === 6 ? 'Sábado' : 'Domingo') . ").";
    }

    return null;
}

function resolverEstadoPorDemora(string $estadoSolicitado, ?int $minutosTarde): string
{
    if ($minutosTarde !== null && $minutosTarde > 0) {
        return ($minutosTarde <= 15) ? 'Llegada Tarde' : 'Ausente con Presente';
    }
    return $estadoSolicitado;
}

function esFechaEditableMesActual(string $fecha): bool
{
    $ts = strtotime($fecha);
    if ($ts === false) {
        return false;
    }
    return date('Y-m', $ts) === date('Y-m');
}

function obtenerCursosDePreceptor(mysqli $conn, int $preceptorId): array
{
    $sql = "
        SELECT
            c.id,
            c.anio,
            c.division,
            c.especialidad,
            c.ciclo_lectivo,
            c.turno,
            'Titular' AS tipo_cobertura,
            NULL AS reemplazo_id,
            NULL AS titular_ausente
        FROM asignaciones_preceptores ap
        INNER JOIN cursos c ON c.id = ap.curso_id
        WHERE ap.preceptor_id = ?
          AND ap.activo = 1
          AND c.activo = 1

        UNION

        SELECT
            c.id,
            c.anio,
            c.division,
            c.especialidad,
            c.ciclo_lectivo,
            c.turno,
            'Reemplazo' AS tipo_cobertura,
            rp.id AS reemplazo_id,
            CONCAT(u_aus.apellido, ', ', u_aus.nombre) AS titular_ausente
        FROM reemplazos_preceptores rp
        INNER JOIN cursos c ON c.id = rp.curso_id
        INNER JOIN usuarios u_aus ON u_aus.id = rp.preceptor_ausente_id
        WHERE rp.preceptor_reemplazante_id = ?
          AND rp.activo = 1
          AND c.activo = 1
          AND rp.fecha_inicio <= NOW()
          AND (rp.fecha_fin IS NULL OR rp.fecha_fin >= NOW())
        ORDER BY anio ASC, division ASC
    ";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return [];
    }

    mysqli_stmt_bind_param($stmt, "ii", $preceptorId, $preceptorId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);

    $cursos = [];
    $vistos = [];
    while ($row = mysqli_fetch_assoc($res)) {
        $cid = (int)$row['id'];
        if (!isset($vistos[$cid])) {
            $vistos[$cid] = true;
            $cursos[] = $row;
        }
    }
    mysqli_stmt_close($stmt);

    return $cursos;
}

function obtenerMateriasDeProfesor(mysqli $conn, int $profesorId): array
{
    $sql = "
        SELECT
            cm.id AS curso_materia_id,
            cm.curso_id,
            cm.aula,
            m.id AS materia_id,
            m.nombre AS materia_nombre,
            m.codigo AS materia_codigo,
            c.anio,
            c.division,
            c.especialidad,
            c.turno,
            c.ciclo_lectivo
        FROM curso_materia cm
        INNER JOIN cursos c ON c.id = cm.curso_id
        INNER JOIN materias m ON m.id = cm.materia_id
        WHERE cm.profesor_id = ?
          AND cm.activo = 1
          AND c.activo = 1
        ORDER BY c.anio ASC, c.division ASC, m.nombre ASC
    ";
    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        return [];
    }
    mysqli_stmt_bind_param($stmt, "i", $profesorId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $lista = [];
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        $lista[] = $row;
    }
    mysqli_stmt_close($stmt);
    return $lista;
}

function obtenerReemplazoActivoParaCurso(mysqli $conn, int $preceptorId, int $cursoId): ?int
{
    $stmt = mysqli_prepare(
        $conn,
        "SELECT id
         FROM reemplazos_preceptores
         WHERE preceptor_reemplazante_id = ?
           AND curso_id = ?
           AND activo = 1
           AND fecha_inicio <= NOW()
           AND (fecha_fin IS NULL OR fecha_fin >= NOW())
         ORDER BY fecha_inicio DESC
         LIMIT 1"
    );

    if (!$stmt) {
        return null;
    }

    mysqli_stmt_bind_param($stmt, "ii", $preceptorId, $cursoId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    $fila = mysqli_fetch_assoc($res);
    mysqli_stmt_close($stmt);

    return $fila ? (int)$fila['id'] : null;
}

function obtenerTotalFaltasInjustificadasAnio(mysqli $conn, int $alumnoId, int $anio): float
{
    $stmtSum = mysqli_prepare(
        $conn,
        "SELECT COALESCE(SUM(valor_falta), 0.00) AS total_faltas
         FROM asistencias
         WHERE alumno_id = ?
           AND YEAR(fecha) = ?
           AND justificada = 0"
    );
    if (!$stmtSum) {
        return 0.0;
    }
    mysqli_stmt_bind_param($stmtSum, "ii", $alumnoId, $anio);
    mysqli_stmt_execute($stmtSum);
    $resSum = mysqli_stmt_get_result($stmtSum);
    $rowSum = mysqli_fetch_assoc($resSum);
    mysqli_stmt_close($stmtSum);
    return (float)($rowSum['total_faltas'] ?? 0.0);
}

/**
 * Recalcula las faltas injustificadas del año y aplica bloqueo automático (>= 28)
 * o desbloqueo automático (< 28 si estaba bloqueado por faltas tras justificar con certificado).
 */
function sincronizarBloqueoPorFaltas(mysqli $conn, int $alumnoId, int $anio): float
{
    $totalFaltas = obtenerTotalFaltasInjustificadasAnio($conn, $alumnoId, $anio);

    $stmtAl = mysqli_prepare(
        $conn,
        "SELECT a.usuario_id, u.estado_cuenta, u.nombre, u.apellido
         FROM alumnos a
         INNER JOIN usuarios u ON u.id = a.usuario_id
         WHERE a.id = ?
         LIMIT 1"
    );
    if (!$stmtAl) {
        return $totalFaltas;
    }
    mysqli_stmt_bind_param($stmtAl, "i", $alumnoId);
    mysqli_stmt_execute($stmtAl);
    $resAl = mysqli_stmt_get_result($stmtAl);
    $rowAl = $resAl ? mysqli_fetch_assoc($resAl) : null;
    mysqli_stmt_close($stmtAl);

    if (!$rowAl) {
        return $totalFaltas;
    }

    $uid = (int)$rowAl['usuario_id'];
    $estadoActualCuenta = (string)($rowAl['estado_cuenta'] ?? 'activo');
    $nombreCompleto = trim($rowAl['nombre'] . ' ' . $rowAl['apellido']);

    if ($totalFaltas >= 28.00 && $estadoActualCuenta === 'activo') {
        $stmtLock = mysqli_prepare(
            $conn,
            "UPDATE usuarios SET estado_cuenta = 'bloqueado', activo = 0 WHERE id = ?"
        );
        if ($stmtLock) {
            mysqli_stmt_bind_param($stmtLock, "i", $uid);
            mysqli_stmt_execute($stmtLock);
            mysqli_stmt_close($stmtLock);
        }
        registrarAuditoria(
            $conn,
            'BLOQUEO_AUTOMATICO_28_FALTAS',
            'usuarios',
            $uid,
            "Cuenta bloqueada automáticamente para $nombreCompleto al alcanzar " . number_format($totalFaltas, 2) . " faltas injustificadas."
        );
    } elseif ($totalFaltas < 28.00 && $estadoActualCuenta === 'bloqueado') {
        $stmtUnlock = mysqli_prepare(
            $conn,
            "UPDATE usuarios SET estado_cuenta = 'activo', activo = 1 WHERE id = ?"
        );
        if ($stmtUnlock) {
            mysqli_stmt_bind_param($stmtUnlock, "i", $uid);
            mysqli_stmt_execute($stmtUnlock);
            mysqli_stmt_close($stmtUnlock);
        }
        registrarAuditoria(
            $conn,
            'DESBLOQUEO_POR_JUSTIFICACION',
            'usuarios',
            $uid,
            "Cuenta desbloqueada para $nombreCompleto tras recálculo (" . number_format($totalFaltas, 2) . " faltas injustificadas)."
        );
    }

    return $totalFaltas;
}

function notificarTutoresDeAlumno(mysqli $conn, int $alumnoId, string $tipo, string $titulo, string $mensaje, ?string $url = null): void
{
    $stmt = @mysqli_prepare(
        $conn,
        "SELECT t.usuario_id, u.email
         FROM alumno_tutor at
         INNER JOIN tutores t ON t.id = at.tutor_id
         INNER JOIN usuarios u ON u.id = t.usuario_id AND u.activo = 1
         WHERE at.alumno_id = ?"
    );
    if (!$stmt) {
        return;
    }
    mysqli_stmt_bind_param($stmt, "i", $alumnoId);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($res && ($row = mysqli_fetch_assoc($res))) {
        crearNotificacion($conn, (int)$row['usuario_id'], $tipo, $titulo, $mensaje, $url);
        if (!empty($row['email'])) {
            enviarCorreoNotificacion((string)$row['email'], "GEdeCon: $titulo", $mensaje);
        }
    }
    mysqli_stmt_close($stmt);
}

/**
 * Evalúa las faltas injustificadas acumuladas del alumno y genera automáticamente alertas en alertas_asistencia:
 * - Aviso por Llegada Tarde (si ocurrió llegada tarde en esta toma y no se registró hoy)
 * - 10 Faltas -> Telecomunicado
 * - 20 Faltas -> Acta formal
 * - 28 Faltas -> Límite máximo permitido + bloqueo automático de la cuenta del alumno
 */
function evaluarYGenerarAlertas(mysqli $conn, int $alumnoId, string $estadoActual, string $fecha): array
{
    $alertasCreadas = [];
    $anio = (int)date('Y', strtotime($fecha));

    // 1. Recalcular faltas injustificadas y aplicar bloqueo automático a las 28 faltas
    $totalFaltas = sincronizarBloqueoPorFaltas($conn, $alumnoId, $anio);

    // 2. Aviso por evento de Llegada Tarde (evitando duplicar el mismo día)
    if ($estadoActual === 'Llegada Tarde') {
        $stmtCheckLt = mysqli_prepare(
            $conn,
            "SELECT id
             FROM alertas_asistencia
             WHERE alumno_id = ?
               AND nivel_alerta = 'Llegada Tarde'
               AND DATE(fecha_generacion) = ?
             LIMIT 1"
        );
        if ($stmtCheckLt) {
            mysqli_stmt_bind_param($stmtCheckLt, "is", $alumnoId, $fecha);
            mysqli_stmt_execute($stmtCheckLt);
            $resLt = mysqli_stmt_get_result($stmtCheckLt);
            $yaExiste = ($resLt && mysqli_num_rows($resLt) > 0);
            mysqli_stmt_close($stmtCheckLt);

            if (!$yaExiste) {
                $msg = "Aviso de llegada tarde registrada el " . date('d/m/Y', strtotime($fecha)) . " (0,25 falta).";
                $stmtIns = mysqli_prepare(
                    $conn,
                    "INSERT INTO alertas_asistencia (alumno_id, faltas_acumuladas, nivel_alerta, mensaje, notificado)
                     VALUES (?, ?, 'Llegada Tarde', ?, 0)"
                );
                if ($stmtIns) {
                    mysqli_stmt_bind_param($stmtIns, "ids", $alumnoId, $totalFaltas, $msg);
                    if (mysqli_stmt_execute($stmtIns)) {
                        $alertasCreadas[] = 'Llegada Tarde';
                    }
                    mysqli_stmt_close($stmtIns);
                }
            }
        }
    }

    // 3. Umbrales institucionales: 10, 20 y 28 faltas
    $umbrales = [
        10 => [
            'nivel' => '10 Faltas',
            'titulo' => 'Alerta: 10 inasistencias acumuladas',
            'mensaje' => 'El alumno alcanzó las 10 inasistencias acumuladas. Corresponde envío de aviso (Telecomunicado) al tutor.'
        ],
        20 => [
            'nivel' => '20 Faltas',
            'titulo' => 'Alerta crítica: 20 inasistencias acumuladas',
            'mensaje' => 'El alumno alcanzó las 20 inasistencias acumuladas. Corresponde labrar un acta formal con el tutor.'
        ],
        28 => [
            'nivel' => '28 Faltas',
            'titulo' => 'Cuenta bloqueada: límite de 28 inasistencias',
            'mensaje' => 'El alumno alcanzó el límite máximo de 28 inasistencias permitidas. La cuenta del alumno fue bloqueada preventivamente.'
        ],
    ];

    foreach ($umbrales as $limite => $info) {
        if ($totalFaltas >= $limite) {
            $stmtCheck = mysqli_prepare(
                $conn,
                "SELECT id
                 FROM alertas_asistencia
                 WHERE alumno_id = ?
                   AND nivel_alerta = ?
                   AND YEAR(fecha_generacion) = ?
                 LIMIT 1"
            );
            if ($stmtCheck) {
                mysqli_stmt_bind_param($stmtCheck, "isi", $alumnoId, $info['nivel'], $anio);
                mysqli_stmt_execute($stmtCheck);
                $resCheck = mysqli_stmt_get_result($stmtCheck);
                $existe = ($resCheck && mysqli_num_rows($resCheck) > 0);
                mysqli_stmt_close($stmtCheck);

                if (!$existe) {
                    $stmtIns = mysqli_prepare(
                        $conn,
                        "INSERT INTO alertas_asistencia (alumno_id, faltas_acumuladas, nivel_alerta, mensaje, notificado)
                         VALUES (?, ?, ?, ?, 0)"
                    );
                    if ($stmtIns) {
                        mysqli_stmt_bind_param($stmtIns, "idss", $alumnoId, $totalFaltas, $info['nivel'], $info['mensaje']);
                        if (mysqli_stmt_execute($stmtIns)) {
                            $alertasCreadas[] = $info['nivel'];
                            notificarTutoresDeAlumno($conn, $alumnoId, 'ALERTA', $info['titulo'], $info['mensaje'], '../tutor/alertas.php');
                        }
                        mysqli_stmt_close($stmtIns);
                    }
                }
            }
        }
    }

    return $alertasCreadas;
}
