<?php
/**
 * Helper de horarios por bloque de materia y rangos de cursada por turno
 * (Mañana, Tarde, Vespertino, Mañana y Tarde, Tarde y Noche).
 *
 * Mapa de horas cátedra compatible con `horarios_materia` (TINYINT >= 1):
 *   - 1..6   => Turno Mañana     (07:30 - 12:20)
 *   - 7..12  => Turno Tarde      (13:00 - 17:50)
 *   - 13..18 => Turno Vespertino (18:00 - 22:20)
 */

function obtenerNombreDia(int $dia): string
{
    $dias = [
        1 => 'Lunes',
        2 => 'Martes',
        3 => 'Miércoles',
        4 => 'Jueves',
        5 => 'Viernes',
        6 => 'Sábado',
        7 => 'Domingo'
    ];
    return $dias[$dia] ?? '';
}

function obtenerHorasCatedraMapa(): array
{
    return [
        // Turno Mañana (1ª a 6ª hora)
        1  => ['inicio' => '07:30', 'fin' => '08:15', 'turno' => 'Mañana',     'num_turno' => 1],
        2  => ['inicio' => '08:15', 'fin' => '09:00', 'turno' => 'Mañana',     'num_turno' => 2],
        3  => ['inicio' => '09:10', 'fin' => '09:55', 'turno' => 'Mañana',     'num_turno' => 3],
        4  => ['inicio' => '09:55', 'fin' => '10:40', 'turno' => 'Mañana',     'num_turno' => 4],
        5  => ['inicio' => '10:50', 'fin' => '11:35', 'turno' => 'Mañana',     'num_turno' => 5],
        6  => ['inicio' => '11:35', 'fin' => '12:20', 'turno' => 'Mañana',     'num_turno' => 6],
        // Turno Tarde (1ª a 6ª hora)
        7  => ['inicio' => '13:00', 'fin' => '13:45', 'turno' => 'Tarde',      'num_turno' => 1],
        8  => ['inicio' => '13:45', 'fin' => '14:30', 'turno' => 'Tarde',      'num_turno' => 2],
        9  => ['inicio' => '14:40', 'fin' => '15:25', 'turno' => 'Tarde',      'num_turno' => 3],
        10 => ['inicio' => '15:25', 'fin' => '16:10', 'turno' => 'Tarde',      'num_turno' => 4],
        11 => ['inicio' => '16:20', 'fin' => '17:05', 'turno' => 'Tarde',      'num_turno' => 5],
        12 => ['inicio' => '17:05', 'fin' => '17:50', 'turno' => 'Tarde',      'num_turno' => 6],
        // Turno Vespertino (1ª a 6ª hora)
        13 => ['inicio' => '18:00', 'fin' => '18:40', 'turno' => 'Vespertino', 'num_turno' => 1],
        14 => ['inicio' => '18:40', 'fin' => '19:20', 'turno' => 'Vespertino', 'num_turno' => 2],
        15 => ['inicio' => '19:30', 'fin' => '20:10', 'turno' => 'Vespertino', 'num_turno' => 3],
        16 => ['inicio' => '20:10', 'fin' => '20:50', 'turno' => 'Vespertino', 'num_turno' => 4],
        17 => ['inicio' => '21:00', 'fin' => '21:40', 'turno' => 'Vespertino', 'num_turno' => 5],
        18 => ['inicio' => '21:40', 'fin' => '22:20', 'turno' => 'Vespertino', 'num_turno' => 6],
    ];
}

function obtenerTurnoPorHora(int $hora): string
{
    $mapa = obtenerHorasCatedraMapa();
    return $mapa[$hora]['turno'] ?? '';
}

function esTurnoDobleJornada(?string $turno): bool
{
    return in_array($turno, ['Mañana y Tarde', 'Tarde y Noche', 'Doble Jornada'], true);
}

/**
 * Asegura que `cursos.turno` soporte los turnos detallados
 * ('Mañana', 'Tarde', 'Vespertino', 'Mañana y Tarde', 'Tarde y Noche')
 * y migra cualquier valor legado 'Doble Jornada' a 'Mañana y Tarde'.
 */
function asegurarColumnaTurnoCursos(mysqli $conn): void
{
    static $verificado = false;
    if ($verificado) {
        return;
    }
    $verificado = true;

    $res = @mysqli_query($conn, "SHOW COLUMNS FROM cursos LIKE 'turno'");
    if ($res && ($col = mysqli_fetch_assoc($res))) {
        $tipo = strtolower((string)($col['Type'] ?? ''));
        if (strpos($tipo, 'enum(') === 0) {
            @mysqli_query($conn, "ALTER TABLE cursos MODIFY COLUMN turno VARCHAR(40) NOT NULL DEFAULT 'Mañana'");
            @mysqli_query($conn, "UPDATE cursos SET turno = 'Mañana y Tarde' WHERE turno = 'Doble Jornada'");
        }
    }
}

function obtenerHorasPorTurno(string $turno): array
{
    $mapa = obtenerHorasCatedraMapa();
    $res = [];
    foreach ($mapa as $id => $info) {
        if ($turno === 'Mañana y Tarde' || $turno === 'Doble Jornada') {
            if ($info['turno'] === 'Mañana' || $info['turno'] === 'Tarde') {
                $res[$id] = $info;
            }
        } elseif ($turno === 'Tarde y Noche') {
            if ($info['turno'] === 'Tarde' || $info['turno'] === 'Vespertino') {
                $res[$id] = $info;
            }
        } elseif ($info['turno'] === $turno) {
            $res[$id] = $info;
        }
    }
    return $res;
}

function esBloqueHorarioValido(int $horaInicio, int $horaFin): bool
{
    $mapa = obtenerHorasCatedraMapa();
    if (!isset($mapa[$horaInicio]) || !isset($mapa[$horaFin])) {
        return false;
    }
    if ($horaFin < $horaInicio) {
        return false;
    }
    return $mapa[$horaInicio]['turno'] === $mapa[$horaFin]['turno'];
}

function obtenerRangoHorario(int $hora): string
{
    $mapa = obtenerHorasCatedraMapa();
    if (!isset($mapa[$hora])) {
        return '';
    }
    return $mapa[$hora]['inicio'] . ' - ' . $mapa[$hora]['fin'];
}

/**
 * Devuelve el rango horario completo de un bloque de materia (ej: 7 a 8 => "13:00 - 14:30").
 */
function obtenerRangoBloque(int $horaInicio, int $horaFin): string
{
    $mapa = obtenerHorasCatedraMapa();
    $ini = $mapa[$horaInicio]['inicio'] ?? '07:30';
    $fin = $mapa[$horaFin]['fin'] ?? ($mapa[$horaInicio]['fin'] ?? '09:00');
    return $ini . ' - ' . $fin;
}

/**
 * Devuelve una etiqueta clara del bloque (ej: "1ª a 2ª hora · Tarde").
 */
function formatearEtiquetaBloque(int $horaInicio, int $horaFin): string
{
    $mapa = obtenerHorasCatedraMapa();
    if (!isset($mapa[$horaInicio]) || !isset($mapa[$horaFin])) {
        return $horaInicio === $horaFin ? "{$horaInicio}ª hora" : "{$horaInicio}ª a {$horaFin}ª hora";
    }
    $nIni = (int)$mapa[$horaInicio]['num_turno'];
    $nFin = (int)$mapa[$horaFin]['num_turno'];
    $turno = $mapa[$horaInicio]['turno'];
    $horasTxt = ($nIni === $nFin) ? "{$nIni}ª hora" : "{$nIni}ª a {$nFin}ª hora";
    return "{$horasTxt} ({$turno})";
}

/**
 * Devuelve el horario de cursada (inicio/fin y nombre descriptivo) correspondiente a un turno.
 */
function obtenerDetalleTurno(?string $turno): array
{
    switch ($turno) {
        case 'Mañana':
            return [
                'turno' => 'Mañana',
                'nombre' => 'Turno Mañana',
                'min' => '07:30',
                'max' => '12:20',
                'rango' => '07:30 a 12:20 hs',
            ];
        case 'Tarde':
            return [
                'turno' => 'Tarde',
                'nombre' => 'Turno Tarde',
                'min' => '13:00',
                'max' => '17:50',
                'rango' => '13:00 a 17:50 hs',
            ];
        case 'Vespertino':
            return [
                'turno' => 'Vespertino',
                'nombre' => 'Turno Vespertino',
                'min' => '18:00',
                'max' => '22:20',
                'rango' => '18:00 a 22:20 hs',
            ];
        case 'Mañana y Tarde':
        case 'Doble Jornada':
            return [
                'turno' => 'Mañana y Tarde',
                'nombre' => 'Turno Mañana y Tarde',
                'min' => '07:30',
                'max' => '17:50',
                'rango' => '07:30 a 17:50 hs',
            ];
        case 'Tarde y Noche':
            return [
                'turno' => 'Tarde y Noche',
                'nombre' => 'Turno Tarde y Noche',
                'min' => '13:00',
                'max' => '22:20',
                'rango' => '13:00 a 22:20 hs',
            ];
        default:
            return [
                'turno' => 'General',
                'nombre' => 'Horario de cursada',
                'min' => '07:30',
                'max' => '22:20',
                'rango' => '07:30 a 22:20 hs',
            ];
    }
}

/**
 * Obtiene los bloques semanales de una asignación `curso_materia`.
 * Cada elemento representa UNA sesión de la materia en un día determinado:
 * ['dia' => 1..5, 'hora_inicio' => 1..18, 'hora_fin' => 1..18, 'aula' => string]
 */
function obtenerHorariosCursoMateria(mysqli $conn, int $cursoMateriaId, string $aulaPorDefecto = 'Aula 101'): array
{
    $bloques = [];

    $stmt = mysqli_prepare(
        $conn,
        "SELECT dia_semana, hora_inicio, hora_fin, aula
         FROM horarios_materia
         WHERE curso_materia_id = ?
         ORDER BY dia_semana ASC, hora_inicio ASC"
    );

    if ($stmt) {
        mysqli_stmt_bind_param($stmt, "i", $cursoMateriaId);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($res)) {
            $bloques[] = [
                'dia' => (int)$row['dia_semana'],
                'hora_inicio' => (int)$row['hora_inicio'],
                'hora_fin' => (int)$row['hora_fin'],
                'aula' => !empty($row['aula']) ? $row['aula'] : $aulaPorDefecto,
            ];
        }
        mysqli_stmt_close($stmt);
    }

    // Respaldo determinista si la materia aún no tiene filas en horarios_materia
    if (count($bloques) === 0) {
        $horaBase = (($cursoMateriaId - 1) % 3) * 2 + 1;
        $horaFin = min(6, $horaBase + 1);
        $bloques = [
            ['dia' => 1, 'hora_inicio' => $horaBase, 'hora_fin' => $horaFin, 'aula' => $aulaPorDefecto],
            ['dia' => 3, 'hora_inicio' => $horaBase, 'hora_fin' => $horaFin, 'aula' => $aulaPorDefecto],
            ['dia' => 5, 'hora_inicio' => $horaBase, 'hora_fin' => $horaFin, 'aula' => $aulaPorDefecto],
        ];
    }

    return $bloques;
}
