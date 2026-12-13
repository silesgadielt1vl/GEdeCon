<?php
/**
 * Helper de reglas de negocio para asistencias, alertas, bloqueo automático a 28 faltas,
 * recálculo tras justificación y permisos de cursos (Preceptor / Profesor / Directivo).
 */

require_once __DIR__ . '/auditoria_helper.php';
require_once __DIR__ . '/notificaciones_helper.php';
require_once __DIR__ . '/mail_helper.php';
require_once __DIR__ . '/fecha_helper.php';
require_once __DIR__ . '/config_institucional_helper.php';

/**
 * Garantiza que la tabla `asistencias` cuente con las columnas modernas usadas por
 * Directivo, Profesor y Preceptor (evita fallos de mysqli_prepare en BD antiguas).
 */
function asegurarEsquemaAsistencias(mysqli $conn): void
{
    static $verificado = false;
    if ($verificado) {
        return;
    }
    $verificado = true;

    $cols = [];
    $res = @mysqli_query($conn, "SHOW COLUMNS FROM asistencias");
    if (!$res) {
        return;
    }
    while ($row = mysqli_fetch_assoc($res)) {
        $cols[(string)$row['Field']] = true;
    }

    if (!isset($cols['hora_catedra'])) {
        @mysqli_query($conn, "ALTER TABLE asistencias ADD COLUMN hora_catedra TINYINT NOT NULL DEFAULT 1 AFTER fecha");
    }
    if (!isset($cols['es_media_jornada'])) {
        @mysqli_query($conn, "ALTER TABLE asistencias ADD COLUMN es_media_jornada TINYINT(1) NOT NULL DEFAULT 0 AFTER valor_falta");
    }
    if (!isset($cols['minutos_tarde'])) {
        @mysqli_query($conn, "ALTER TABLE asistencias ADD COLUMN minutos_tarde SMALLINT DEFAULT NULL AFTER es_media_jornada");
    }
    if (!isset($cols['observaciones'])) {
        @mysqli_query($conn, "ALTER TABLE asistencias ADD COLUMN observaciones VARCHAR(255) DEFAULT NULL");
    }
    if (!isset($cols['reemplazo_id'])) {
        @mysqli_query($conn, "ALTER TABLE asistencias ADD COLUMN reemplazo_id INT DEFAULT NULL");
    }
}

function calcularValorFalta(string $estado, bool $esMediaJornada = false, ?array $cfg = null): float
{
    $c = $cfg ?? obtenerConfigInstitucional();
    switch ($estado) {
        case 'Llegada Tarde':
            return (float)$c['valor_falta_tarde'];
        case 'Ausente con Presente':
            return (float)$c['valor_falta_ausente_presente'];
        case 'Ausente':
            return $esMediaJornada ? (float)$c['valor_falta_media_jornada'] : (float)$c['valor_falta_ausente'];
        case 'Presente':
        default:
            return 0.00;
    }
}

/**
 * Verifica si una fecha corresponde a un fin de semana (sábado o domingo).
 */
function obtenerAvisoFechaNoLaborable(mysqli $conn, string $fecha): ?string
{
    if (!esFechaValida($fecha)) {
        return null;
    }

    $ts = strtotime($fecha);
    if ($ts === false) {
        return null;
    }

    $diaSemana = (int)date('N', $ts);
    if ($diaSemana >= 6) {
        return "La fecha seleccionada corresponde a un fin de semana (" . ($diaSemana === 6 ? 'Sábado' : 'Domingo') . ").";
    }

    return null;
}

function resolverEstadoPorDemora(string $estadoSolicitado, ?int $minutosTarde, ?array $cfg = null): string
{
    $c = $cfg ?? obtenerConfigInstitucional();
    $tolerancia = max(1, (int)$c['minutos_tolerancia_tarde']);
    if ($minutosTarde !== null && $minutosTarde > 0) {
        return ($minutosTarde <= $tolerancia) ? 'Llegada Tarde' : 'Ausente con Presente';
    }
    return $estadoSolicitado;
}

function esFechaFutura(string $fecha): bool
{
    $fecha = trim($fecha);
    if (!esFechaValida($fecha)) {
        return false;
    }
    return $fecha > fechaHoy();
}

function esFechaEditableMesActual(string $fecha): bool
{
    $fecha = trim($fecha);
    if (!esFechaValida($fecha)) {
        return false;
    }
    if ($fecha > fechaHoy()) {
        return false;
    }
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
 * Recalcula las faltas injustificadas del año y aplica bloqueo automático (>= umbral nivel 3,
 * si el bloqueo automático está activo) o desbloqueo automático (< umbral nivel 3 si estaba
 * bloqueado por faltas tras justificar con certificado o subir el límite institucional).
 */
function sincronizarBloqueoPorFaltas(mysqli $conn, int $alumnoId, int $anio): float
{
    $cfg = obtenerConfigInstitucional($conn);
    $limiteBloqueo = (float)$cfg['alerta_nivel_3_faltas'];
    $bloqueoActivo = ((int)$cfg['bloqueo_automatico_activo'] === 1);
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

    if ($bloqueoActivo && $totalFaltas >= $limiteBloqueo && $estadoActualCuenta === 'activo') {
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
            'BLOQUEO_AUTOMATICO_FALTAS',
            'usuarios',
            $uid,
            "Cuenta bloqueada automáticamente para $nombreCompleto al alcanzar " . number_format($totalFaltas, 2) . " faltas injustificadas (límite institucional: " . formatearNumeroFalta($limiteBloqueo) . ")."
        );
    } elseif ((!$bloqueoActivo || $totalFaltas < $limiteBloqueo) && $estadoActualCuenta === 'bloqueado') {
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
            "Cuenta desbloqueada para $nombreCompleto tras recálculo (" . number_format($totalFaltas, 2) . " faltas injustificadas; límite: " . formatearNumeroFalta($limiteBloqueo) . ")."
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
 * Evalúa las faltas injustificadas acumuladas del alumno y genera automáticamente alertas en alertas_asistencia
 * según la configuración institucional vigente (adaptable a cada escuela):
 * - Aviso por Llegada Tarde (si está activado)
 * - Nivel 1 (por defecto 10 Faltas -> Telecomunicado)
 * - Nivel 2 (por defecto 20 Faltas -> Acta formal)
 * - Nivel 3 (por defecto 28 Faltas -> Límite máximo + bloqueo preventivo opcional)
 */
function evaluarYGenerarAlertas(mysqli $conn, int $alumnoId, string $estadoActual, string $fecha): array
{
    $cfg = obtenerConfigInstitucional($conn);
    $alertasCreadas = [];
    $anio = (int)date('Y', strtotime($fecha));

    // 1. Recalcular faltas injustificadas y aplicar bloqueo automático según el límite institucional
    $totalFaltas = sincronizarBloqueoPorFaltas($conn, $alumnoId, $anio);

    // 2. Aviso por evento de Llegada Tarde (si está habilitado en configuración)
    if ((int)$cfg['alerta_llegada_tarde_activa'] === 1 && $estadoActual === 'Llegada Tarde') {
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
                $vTardeFmt = number_format((float)$cfg['valor_falta_tarde'], 2, ',', '');
                $msg = "Aviso de llegada tarde registrada el " . date('d/m/Y', strtotime($fecha)) . " ({$vTardeFmt} falta).";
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

    // 3. Umbrales institucionales configurables (Nivel 1, Nivel 2 y Nivel 3)
    $n1 = (float)$cfg['alerta_nivel_1_faltas'];
    $n2 = (float)$cfg['alerta_nivel_2_faltas'];
    $n3 = (float)$cfg['alerta_nivel_3_faltas'];
    $n1Txt = formatearNumeroFalta($n1);
    $n2Txt = formatearNumeroFalta($n2);
    $n3Txt = formatearNumeroFalta($n3);
    $et1 = (string)$cfg['alerta_nivel_1_etiqueta'];
    $et2 = (string)$cfg['alerta_nivel_2_etiqueta'];
    $et3 = (string)$cfg['alerta_nivel_3_etiqueta'];
    $bloqueoTxt = ((int)$cfg['bloqueo_automatico_activo'] === 1)
        ? ' La cuenta del alumno fue bloqueada preventivamente.'
        : '';

    $umbrales = [
        [
            'limite' => $n1,
            'nivel' => etiquetaNivelFaltas($n1),
            'titulo' => "Alerta ({$et1}): {$n1Txt} inasistencias acumuladas",
            'mensaje' => "El alumno alcanzó las {$n1Txt} inasistencias acumuladas. Corresponde instancia de {$et1} con el tutor."
        ],
        [
            'limite' => $n2,
            'nivel' => etiquetaNivelFaltas($n2),
            'titulo' => "Alerta alta ({$et2}): {$n2Txt} inasistencias acumuladas",
            'mensaje' => "El alumno alcanzó las {$n2Txt} inasistencias acumuladas. Corresponde instancia de {$et2} con el tutor."
        ],
        [
            'limite' => $n3,
            'nivel' => etiquetaNivelFaltas($n3),
            'titulo' => "Alerta crítica ({$et3}): límite de {$n3Txt} inasistencias",
            'mensaje' => "El alumno alcanzó el umbral de {$et3} ({$n3Txt} inasistencias permitidas).{$bloqueoTxt}"
        ],
    ];

    foreach ($umbrales as $info) {
        if ($totalFaltas >= $info['limite']) {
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
