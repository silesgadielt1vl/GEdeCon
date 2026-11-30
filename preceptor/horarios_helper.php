<?php
/**
 * Helper de horarios por bloque de materia (una toma por materia, no por cada hora cátedra).
 * Lee los horarios reales desde `horarios_materia` y provee respaldo automático si una materia
 * todavía no tiene horarios cargados en la base de datos.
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
        1 => ['inicio' => '07:30', 'fin' => '08:15'],
        2 => ['inicio' => '08:15', 'fin' => '09:00'],
        3 => ['inicio' => '09:10', 'fin' => '09:55'],
        4 => ['inicio' => '09:55', 'fin' => '10:40'],
        5 => ['inicio' => '10:50', 'fin' => '11:35'],
        6 => ['inicio' => '11:35', 'fin' => '12:20'],
    ];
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
 * Devuelve el rango horario completo de un bloque de materia (ej: 1ª a 2ª => "07:30 - 09:00").
 */
function obtenerRangoBloque(int $horaInicio, int $horaFin): string
{
    $mapa = obtenerHorasCatedraMapa();
    $ini = $mapa[$horaInicio]['inicio'] ?? '07:30';
    $fin = $mapa[$horaFin]['fin'] ?? ($mapa[$horaInicio]['fin'] ?? '09:00');
    return $ini . ' - ' . $fin;
}

/**
 * Obtiene los bloques semanales de una asignación `curso_materia`.
 * Cada elemento representa UNA sesión de la materia en un día determinado:
 * ['dia' => 1..5, 'hora_inicio' => 1..6, 'hora_fin' => 1..6, 'aula' => string]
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
