<?php
/**
 * Configuración institucional editable por Administradores y Directivos.
 * Permite adaptar GEdeCon a cualquier escuela: nombre de la institución,
 * umbrales de alertas de inasistencias, tolerancia de llegada tarde,
 * porcentaje mínimo de asistencia por materia y ponderación de faltas.
 */

function obtenerConfigInstitucionalDefaults(): array
{
    return [
        'nombre_escuela'               => 'GEdeCon - Institución Educativa',
        'alerta_nivel_1_faltas'        => 10.0,
        'alerta_nivel_1_etiqueta'      => 'Telecomunicado',
        'alerta_nivel_2_faltas'        => 20.0,
        'alerta_nivel_2_etiqueta'      => 'Acta formal',
        'alerta_nivel_3_faltas'        => 28.0,
        'alerta_nivel_3_etiqueta'      => 'Límite máximo',
        'alerta_llegada_tarde_activa'  => 1,
        'bloqueo_automatico_activo'    => 0,
        'minutos_tolerancia_tarde'     => 15,
        'porcentaje_asistencia_minimo' => 75,
        'valor_falta_tarde'            => 0.25,
        'valor_falta_ausente_presente' => 0.50,
        'valor_falta_media_jornada'    => 0.50,
        'valor_falta_ausente'          => 1.00,
    ];
}

function asegurarEsquemaConfigInstitucional(mysqli $conn): void
{
    static $asegurado = false;
    if ($asegurado) {
        return;
    }
    $asegurado = true;

    @mysqli_query(
        $conn,
        "CREATE TABLE IF NOT EXISTS configuracion_institucional (
            clave VARCHAR(60) NOT NULL,
            valor VARCHAR(255) NOT NULL,
            actualizado_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            actualizado_por_usuario_id INT DEFAULT NULL,
            PRIMARY KEY (clave)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    // Asegurar que `alertas_asistencia.nivel_alerta` soporte umbrales personalizados (VARCHAR en lugar de ENUM fijo)
    $resCol = @mysqli_query($conn, "SHOW COLUMNS FROM alertas_asistencia LIKE 'nivel_alerta'");
    if ($resCol && ($col = mysqli_fetch_assoc($resCol))) {
        if (stripos((string)($col['Type'] ?? ''), 'enum(') === 0) {
            @mysqli_query($conn, "ALTER TABLE alertas_asistencia MODIFY COLUMN nivel_alerta VARCHAR(60) NOT NULL");
        }
    }
}

function obtenerConfigInstitucional(?mysqli $conn = null, bool $forzarRecarga = false): array
{
    static $cache = null;
    $defaults = obtenerConfigInstitucionalDefaults();

    if ($conn === null) {
        return $cache ?? $defaults;
    }

    if ($cache !== null && !$forzarRecarga) {
        return $cache;
    }

    asegurarEsquemaConfigInstitucional($conn);

    $cfg = $defaults;
    $res = @mysqli_query($conn, "SELECT clave, valor FROM configuracion_institucional");
    if ($res) {
        while ($row = mysqli_fetch_assoc($res)) {
            $k = (string)$row['clave'];
            $v = (string)$row['valor'];
            if (!array_key_exists($k, $defaults)) {
                continue;
            }
            if (is_int($defaults[$k])) {
                $cfg[$k] = (int)$v;
            } elseif (is_float($defaults[$k])) {
                $cfg[$k] = (float)$v;
            } else {
                $cfg[$k] = trim($v) !== '' ? trim($v) : $defaults[$k];
            }
        }
    }

    // Resguardo de coherencia por si existiera algún valor alterado manualmente en BD
    if ($cfg['alerta_nivel_1_faltas'] <= 0) $cfg['alerta_nivel_1_faltas'] = $defaults['alerta_nivel_1_faltas'];
    if ($cfg['alerta_nivel_2_faltas'] <= $cfg['alerta_nivel_1_faltas']) $cfg['alerta_nivel_2_faltas'] = $cfg['alerta_nivel_1_faltas'] + 5;
    if ($cfg['alerta_nivel_3_faltas'] <= $cfg['alerta_nivel_2_faltas']) $cfg['alerta_nivel_3_faltas'] = $cfg['alerta_nivel_2_faltas'] + 5;
    if ($cfg['minutos_tolerancia_tarde'] < 1 || $cfg['minutos_tolerancia_tarde'] > 60) $cfg['minutos_tolerancia_tarde'] = $defaults['minutos_tolerancia_tarde'];
    if ($cfg['porcentaje_asistencia_minimo'] < 50 || $cfg['porcentaje_asistencia_minimo'] > 100) $cfg['porcentaje_asistencia_minimo'] = $defaults['porcentaje_asistencia_minimo'];

    $cache = $cfg;
    return $cfg;
}

function guardarConfigInstitucional(mysqli $conn, array $valores, int $usuarioId): bool
{
    asegurarEsquemaConfigInstitucional($conn);
    $defaults = obtenerConfigInstitucionalDefaults();

    $stmt = mysqli_prepare(
        $conn,
        "INSERT INTO configuracion_institucional (clave, valor, actualizado_por_usuario_id)
         VALUES (?, ?, ?)
         ON DUPLICATE KEY UPDATE valor = VALUES(valor), actualizado_por_usuario_id = VALUES(actualizado_por_usuario_id)"
    );
    if (!$stmt) {
        return false;
    }

    foreach ($valores as $clave => $val) {
        if (!array_key_exists($clave, $defaults)) {
            continue;
        }
        $valStr = (string)$val;
        mysqli_stmt_bind_param($stmt, "ssi", $clave, $valStr, $usuarioId);
        if (!mysqli_stmt_execute($stmt)) {
            mysqli_stmt_close($stmt);
            return false;
        }
    }
    mysqli_stmt_close($stmt);

    // Refrescar caché
    obtenerConfigInstitucional($conn, true);
    return true;
}

function formatearNumeroFalta(float $n): string
{
    return (fmod($n, 1.0) == 0.0) ? (string)(int)$n : rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
}

function etiquetaNivelFaltas(float $umbral): string
{
    return formatearNumeroFalta($umbral) . ' Faltas';
}

function extraerUmbralNumericoAlerta(string $nivelAlerta): float
{
    if (preg_match('/(\d+(?:[.,]\d+)?)/', $nivelAlerta, $m)) {
        return (float)str_replace(',', '.', $m[1]);
    }
    return 0.0;
}

/**
 * Clasifica la severidad visual de una alerta (soporta umbrales históricos y personalizados):
 * devuelve 'critical' (Nivel 3), 'high' (Nivel 2), 'medium' (Nivel 1) o 'tarde'.
 */
function clasificarSeveridadAlerta(string $nivelAlerta, array $cfg, float $faltasAcumuladas = 0.0): string
{
    if (stripos($nivelAlerta, 'Llegada Tarde') !== false) {
        return 'tarde';
    }
    $n1 = (float)$cfg['alerta_nivel_1_faltas'];
    $n2 = (float)$cfg['alerta_nivel_2_faltas'];
    $n3 = (float)$cfg['alerta_nivel_3_faltas'];
    $num = extraerUmbralNumericoAlerta($nivelAlerta);
    $ref = $num > 0 ? $num : $faltasAcumuladas;

    if ($ref >= $n3) {
        return 'critical';
    }
    if ($ref >= $n2) {
        return 'high';
    }
    if ($ref >= $n1 || $num > 0) {
        return 'medium';
    }
    return 'tarde';
}
