<?php
/**
 * Helper centralizado de validación y normalización de fechas, horas y ciclos lectivos.
 * Previene años fuera de rango (ej. año 1000000), fechas inexistentes (ej. 2026-02-31)
 * y valores incoherentes según el dominio escolar (creación de cursos, nacimientos de alumnos,
 * asistencias, reportes y reemplazos).
 */

const GEDEC_ANIO_ESCOLAR_MIN = 2020;
const GEDEC_CURSO_CICLO_MAX_OFFSET = 4;
const GEDEC_ANIO_ESCOLAR_MAX_OFFSET = GEDEC_CURSO_CICLO_MAX_OFFSET;
const GEDEC_ANIO_NACIMIENTO_MIN = 1940;
const GEDEC_ALUMNO_EDAD_MIN = 10;
const GEDEC_ALUMNO_EDAD_MAX = 30;
const GEDEC_REEMPLAZO_DIAS_ATRAS_MAX = 30;
const GEDEC_REEMPLAZO_DIAS_ADELANTE_MAX = 365;

function fechaHoy(): string
{
    return date('Y-m-d');
}

function anioEscolarMin(): int
{
    return GEDEC_ANIO_ESCOLAR_MIN;
}

function anioEscolarMax(): int
{
    return (int)date('Y') + GEDEC_ANIO_ESCOLAR_MAX_OFFSET;
}

function cicloLectivoCreacionMin(): int
{
    return (int)date('Y');
}

function cicloLectivoCreacionMax(): int
{
    return (int)date('Y') + GEDEC_CURSO_CICLO_MAX_OFFSET;
}

function esCicloLectivoCreacionValido(int $anio): bool
{
    return $anio >= cicloLectivoCreacionMin() && $anio <= cicloLectivoCreacionMax();
}

function esCicloLectivoEdicionValido(int $anio, ?int $cicloActual = null): bool
{
    if (esCicloLectivoCreacionValido($anio)) {
        return true;
    }

    return $cicloActual !== null && $anio === $cicloActual && esCicloLectivoValido($anio);
}

function fechaMinEscolar(): string
{
    return anioEscolarMin() . '-01-01';
}

function fechaMaxEscolar(): string
{
    return anioEscolarMax() . '-12-31';
}

function fechaHoraMinEscolar(): string
{
    return anioEscolarMin() . '-01-01T00:00';
}

function fechaHoraMaxEscolar(): string
{
    return anioEscolarMax() . '-12-31T23:59';
}

function fechaHoraMinReemplazo(): string
{
    return date('Y-m-d\T00:00', strtotime('-' . GEDEC_REEMPLAZO_DIAS_ATRAS_MAX . ' days'));
}

function fechaHoraMaxReemplazo(): string
{
    return date('Y-m-d\T23:59', strtotime('+' . GEDEC_REEMPLAZO_DIAS_ADELANTE_MAX . ' days'));
}

function esFechaHoraReemplazoValida(string $fechaHoraSql): bool
{
    $ts = strtotime($fechaHoraSql);
    if ($ts === false) {
        return false;
    }
    $minTs = strtotime(date('Y-m-d 00:00:00', strtotime('-' . GEDEC_REEMPLAZO_DIAS_ATRAS_MAX . ' days')));
    $maxTs = strtotime(date('Y-m-d 23:59:59', strtotime('+' . GEDEC_REEMPLAZO_DIAS_ADELANTE_MAX . ' days')));

    return $ts >= $minTs && $ts <= $maxTs;
}

function fechaMinNacimiento(): string
{
    return GEDEC_ANIO_NACIMIENTO_MIN . '-01-01';
}

function fechaMaxNacimiento(): string
{
    return date('Y-m-d');
}

function fechaMinNacimientoAlumno(): string
{
    return date('Y-m-d', strtotime('-' . GEDEC_ALUMNO_EDAD_MAX . ' years'));
}

function fechaMaxNacimientoAlumno(): string
{
    return date('Y-m-d', strtotime('-' . GEDEC_ALUMNO_EDAD_MIN . ' years'));
}

function esFechaValida(string $fecha, ?int $anioMin = null, ?int $anioMax = null): bool
{
    $fecha = trim($fecha);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fecha, $m)) {
        return false;
    }

    $anio = (int)$m[1];
    $mes = (int)$m[2];
    $dia = (int)$m[3];

    $min = $anioMin ?? anioEscolarMin();
    $max = $anioMax ?? anioEscolarMax();

    if ($anio < $min || $anio > $max) {
        return false;
    }

    return checkdate($mes, $dia, $anio);
}

function esFechaHastaHoyValida(string $fecha, ?int $anioMin = null): bool
{
    $fecha = trim($fecha);
    if (!esFechaValida($fecha, $anioMin ?? anioEscolarMin(), (int)date('Y'))) {
        return false;
    }

    return $fecha <= fechaHoy();
}

function normalizarFecha(?string $fecha, string $fallback, ?int $anioMin = null, ?int $anioMax = null): string
{
    if ($fecha === null) {
        return $fallback;
    }

    $fecha = trim($fecha);
    return esFechaValida($fecha, $anioMin, $anioMax) ? $fecha : $fallback;
}

function normalizarFechaHastaHoy(?string $fecha, string $fallback, ?int $anioMin = null): string
{
    if ($fecha === null) {
        return $fallback;
    }

    $fecha = trim($fecha);
    return esFechaHastaHoyValida($fecha, $anioMin) ? $fecha : $fallback;
}

function esFechaNacimientoValida(string $fecha): bool
{
    $fecha = trim($fecha);
    if (!esFechaValida($fecha, GEDEC_ANIO_NACIMIENTO_MIN, (int)date('Y'))) {
        return false;
    }

    return $fecha <= date('Y-m-d');
}

function esFechaNacimientoAlumnoValida(string $fecha): bool
{
    $fecha = trim($fecha);
    $minFecha = fechaMinNacimientoAlumno();
    $maxFecha = fechaMaxNacimientoAlumno();
    $minAnio = (int)substr($minFecha, 0, 4);
    $maxAnio = (int)substr($maxFecha, 0, 4);

    if (!esFechaValida($fecha, $minAnio, $maxAnio)) {
        return false;
    }

    return $fecha >= $minFecha && $fecha <= $maxFecha;
}

function esFechaHoraValida(string $fechaHora, ?int $anioMin = null, ?int $anioMax = null): bool
{
    $fechaHora = trim($fechaHora);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?$/', $fechaHora, $m)) {
        return false;
    }

    $anio = (int)$m[1];
    $mes = (int)$m[2];
    $dia = (int)$m[3];
    $hora = (int)$m[4];
    $minuto = (int)$m[5];
    $segundo = isset($m[6]) ? (int)$m[6] : 0;

    $min = $anioMin ?? anioEscolarMin();
    $max = $anioMax ?? anioEscolarMax();

    if ($anio < $min || $anio > $max) {
        return false;
    }

    if (!checkdate($mes, $dia, $anio)) {
        return false;
    }

    if ($hora < 0 || $hora > 23 || $minuto < 0 || $minuto > 59 || $segundo < 0 || $segundo > 59) {
        return false;
    }

    return true;
}

function normalizarFechaHoraSql(string $fechaHora, ?int $anioMin = null, ?int $anioMax = null): ?string
{
    $fechaHora = trim($fechaHora);
    if (!esFechaHoraValida($fechaHora, $anioMin, $anioMax)) {
        return null;
    }

    $norm = str_replace('T', ' ', $fechaHora);
    if (strlen($norm) === 16) {
        $norm .= ':00';
    }

    return $norm;
}

function esHoraValida(string $hora): bool
{
    $hora = trim($hora);
    if (!preg_match('/^(\d{2}):(\d{2})$/', $hora, $m)) {
        return false;
    }

    $h = (int)$m[1];
    $min = (int)$m[2];

    return $h >= 0 && $h <= 23 && $min >= 0 && $min <= 59;
}

function esCicloLectivoValido(int $anio): bool
{
    return $anio >= anioEscolarMin() && $anio <= anioEscolarMax();
}
