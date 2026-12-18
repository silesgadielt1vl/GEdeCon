<?php
/**
 * Helper genérico para cursos y divisiones (numéricas o alfanuméricas: 1, 2, A, B, C, Única, etc.).
 * Permite que GEdeCon funcione en cualquier escuela (técnica, secundaria común, primaria, etc.).
 */

function normalizarDivision($division): string
{
    $d = preg_replace('/\s+/u', ' ', trim((string)($division ?? '')));
    if ($d === null) {
        return '';
    }
    // Si escribieron "1ª", "2°" o "3º", almacenar el número limpio para evitar duplicados "1" vs "1ª"
    if (preg_match('/^(\d+)[ªº°]$/u', $d, $m)) {
        $d = $m[1];
    }
    // Para divisiones cortas (ej. "a", "b", "c", "1a"), unificar a mayúsculas
    if ($d !== '' && mb_strlen($d, 'UTF-8') <= 3) {
        $d = mb_strtoupper($d, 'UTF-8');
    }
    return $d;
}

function esDivisionValida($division): bool
{
    $d = normalizarDivision($division);
    $len = mb_strlen($d, 'UTF-8');
    if ($len < 1 || $len > 20) {
        return false;
    }
    if (preg_match('/^[\p{L}\p{N}\s\-\/]+$/u', $d) !== 1) {
        return false;
    }
    if (preg_match('/[\p{L}\p{N}]/u', $d) !== 1) {
        return false;
    }
    if (ctype_digit($d) && (int)$d < 1) {
        return false;
    }
    return true;
}

/**
 * Formatea la división para mostrarla de forma natural:
 * - Si es numérica ("1", "2") => "1ª", "2ª"
 * - Si contiene letras ("A", "B", "C", "Única") => "A", "B", "C", "Única"
 */
function formatearDivision($division): string
{
    $d = trim((string)($division ?? ''));
    if ($d === '') {
        return '';
    }
    if (ctype_digit($d)) {
        return $d . 'ª';
    }
    return $d;
}

function formatearDivisionHtml($division): string
{
    return htmlspecialchars(formatearDivision($division), ENT_QUOTES, 'UTF-8');
}

function formatearCurso($anio, $division, bool $espacio = true): string
{
    $sep = $espacio ? ' ' : '';
    return (int)$anio . '°' . $sep . formatearDivision($division);
}

function formatearCursoHtml($anio, $division, bool $espacio = true): string
{
    return htmlspecialchars(formatearCurso($anio, $division, $espacio), ENT_QUOTES, 'UTF-8');
}

/**
 * Asegura que `cursos.division` sea VARCHAR(20) en instalaciones previas
 * donde la columna había sido creada como TINYINT con CHECK (division >= 1).
 */
function asegurarColumnaDivisionCursos(mysqli $conn): void
{
    static $verificado = false;
    if ($verificado) {
        return;
    }
    $verificado = true;

    $res = @mysqli_query($conn, "SHOW COLUMNS FROM cursos LIKE 'division'");
    if ($res && ($col = mysqli_fetch_assoc($res))) {
        $tipo = strtolower((string)($col['Type'] ?? ''));
        if (strpos($tipo, 'varchar(') !== 0) {
            // Eliminar posibles CHECK constraints sobre `division` (MariaDB y MySQL 8+)
            $resChk = @mysqli_query(
                $conn,
                "SELECT CONSTRAINT_NAME
                 FROM INFORMATION_SCHEMA.CHECK_CONSTRAINTS
                 WHERE CONSTRAINT_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'cursos'
                   AND CHECK_CLAUSE LIKE '%division%'"
            );
            if ($resChk) {
                while ($chk = mysqli_fetch_assoc($resChk)) {
                    $cname = preg_replace('/[^A-Za-z0-9_]/', '', (string)($chk['CONSTRAINT_NAME'] ?? ''));
                    if ($cname !== '') {
                        @mysqli_query($conn, "ALTER TABLE cursos DROP CONSTRAINT `{$cname}`");
                        @mysqli_query($conn, "ALTER TABLE cursos DROP CHECK `{$cname}`");
                    }
                }
            }
            @mysqli_query($conn, "ALTER TABLE cursos DROP CONSTRAINT chk_curso_division");
            @mysqli_query($conn, "ALTER TABLE cursos DROP CHECK chk_curso_division");
            @mysqli_query($conn, "ALTER TABLE cursos MODIFY COLUMN division VARCHAR(20) NOT NULL");
        }
    }
}

/**
 * Normaliza un texto para comparación insensible a mayúsculas y tildes.
 */
function normalizarClaveTexto(string $texto): string
{
    $t = mb_strtolower(trim($texto), 'UTF-8');
    return strtr($t, [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u',
        'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e', 'ì' => 'i',
        'ò' => 'o', 'ù' => 'u',
    ]);
}

/**
 * Determina si un curso pertenece a Ciclo Básico (1° a 3° o especialidad Ciclo Básico).
 */
function esCursoCicloBasico(array $curso): bool
{
    $anio = (int)($curso['anio'] ?? 0);
    $espNorm = normalizarClaveTexto((string)($curso['especialidad'] ?? ''));
    if (strpos($espNorm, 'ciclo basico') !== false) {
        return true;
    }
    return $anio > 0 && $anio <= 3;
}

/**
 * Devuelve los turnos permitidos según el año del curso:
 * - Ciclo Básico (1° a 3°): Mañana, Tarde y Mañana y Tarde (sin turnos nocturnos).
 * - Ciclo Superior (4° a 7°): todos los turnos habilitados (incluyendo Vespertino y Tarde y Noche).
 */
function turnosPermitidosPorAnio(int $anio): array
{
    if ($anio >= 1 && $anio <= 3) {
        return ['Mañana', 'Tarde', 'Mañana y Tarde'];
    }
    return ['Mañana', 'Tarde', 'Vespertino', 'Mañana y Tarde', 'Tarde y Noche'];
}

/**
 * Valida la coherencia académica entre año, especialidad y turno al crear o editar un curso.
 * En Ciclo Básico (1° a 3°) exige especialidad "Ciclo Básico" (y la normaliza) y prohíbe turnos nocturnos.
 * En Ciclo Superior (4° a 7°) exige una especialidad técnica/orientada (no "Ciclo Básico").
 */
function validarCoherenciaCurso(int $anio, string &$especialidad, string $turno, ?string &$motivoError = null): bool
{
    $espLimpia = preg_replace('/\s+/u', ' ', trim($especialidad));
    if ($espLimpia === null) {
        $espLimpia = trim($especialidad);
    }
    $especialidad = $espLimpia;
    $espNorm = normalizarClaveTexto($especialidad);
    $esCicloBasicoEsp = ($espNorm === 'ciclo basico');

    if ($anio >= 1 && $anio <= 3) {
        if (!in_array($turno, turnosPermitidosPorAnio($anio), true)) {
            $motivoError = "Los cursos de Ciclo Básico (1° a 3° año) no pueden cursarse en turno Vespertino ni Tarde y Noche. Elegí Mañana, Tarde o Mañana y Tarde.";
            return false;
        }
        if (!$esCicloBasicoEsp) {
            $motivoError = "Los cursos de 1° a 3° año corresponden a Ciclo Básico y no llevan especialidad técnica (las especialidades se eligen a partir de 4° año).";
            return false;
        }
        $especialidad = 'Ciclo Básico';
        return true;
    }

    if ($anio >= 4 && $anio <= 7) {
        if ($esCicloBasicoEsp) {
            $motivoError = "A partir de 4° año (Ciclo Superior) debés indicar una especialidad (no Ciclo Básico).";
            return false;
        }
        return true;
    }

    return true;
}

/**
 * Verifica si una materia es compatible con un curso según ciclo (Básico / Superior / Todos)
 * y especialidad objetivo (si fue definida).
 */
function esMateriaCompatibleConCurso(array $materia, array $curso, ?string &$motivoError = null): bool
{
    $esBasico = esCursoCicloBasico($curso);
    $cicloMat = trim((string)($materia['ciclo'] ?? 'Todos'));
    $espMat = trim((string)($materia['especialidad_objetivo'] ?? ''));
    $espCurso = trim((string)($curso['especialidad'] ?? ''));
    $nombreMat = trim((string)($materia['nombre'] ?? 'La materia'));
    $cursoLabel = formatearCurso($curso['anio'] ?? 0, $curso['division'] ?? '');

    if ($cicloMat === 'Ciclo Superior' && $esBasico) {
        $motivoError = "La materia \"{$nombreMat}\" corresponde a Ciclo Superior (4° a 7°) y no puede asignarse a {$cursoLabel} ({$espCurso}).";
        return false;
    }

    if ($cicloMat === 'Ciclo Básico' && !$esBasico) {
        $motivoError = "La materia \"{$nombreMat}\" corresponde a Ciclo Básico (1° a 3°) y no puede asignarse a {$cursoLabel} ({$espCurso}).";
        return false;
    }

    if ($espMat !== '') {
        $espCursoNorm = normalizarClaveTexto($espCurso);
        $permitidas = array_filter(array_map('trim', explode(',', $espMat)), static fn($v) => $v !== '');
        $coincide = false;
        foreach ($permitidas as $p) {
            if (normalizarClaveTexto($p) === $espCursoNorm) {
                $coincide = true;
                break;
            }
        }
        if (!$coincide) {
            $motivoError = "La materia \"{$nombreMat}\" corresponde a la especialidad \"{$espMat}\" y no puede asignarse a {$cursoLabel} ({$espCurso}).";
            return false;
        }
    }

    return true;
}

/**
 * Asegura que la tabla `materias` tenga las columnas `ciclo` y `especialidad_objetivo`
 * y clasifica las materias técnicas conocidas (ej. Inglés Técnico => Ciclo Superior).
 */
function asegurarEsquemaMaterias(mysqli $conn): void
{
    static $verificado = false;
    if ($verificado) {
        return;
    }
    $verificado = true;

    $cols = [];
    $res = @mysqli_query($conn, "SHOW COLUMNS FROM materias");
    if (!$res) {
        return;
    }
    while ($row = mysqli_fetch_assoc($res)) {
        $cols[(string)$row['Field']] = true;
    }

    $reciente = false;
    if (!isset($cols['ciclo'])) {
        @mysqli_query($conn, "ALTER TABLE materias ADD COLUMN ciclo VARCHAR(30) NOT NULL DEFAULT 'Todos' AFTER codigo");
        $reciente = true;
    }
    if (!isset($cols['especialidad_objetivo'])) {
        @mysqli_query($conn, "ALTER TABLE materias ADD COLUMN especialidad_objetivo VARCHAR(120) DEFAULT NULL AFTER ciclo");
        $reciente = true;
    }

    // Asegurar clasificación correcta en instalaciones previas (idempotente)
    $clasificacion = [
        'Inglés Técnico'             => ['Ciclo Superior', null],
        'Análisis Matemático'        => ['Ciclo Superior', null],
        'Seguridad e Higiene'        => ['Ciclo Superior', null],
        'Proyecto Tecnológico'       => ['Ciclo Superior', null],
        'Electrónica Digital'        => ['Ciclo Superior', 'Electrónica'],
        'Programación Móvil'         => ['Ciclo Superior', 'Programación'],
        'Bases de Datos'             => ['Ciclo Superior', 'Programación'],
        'Desarrollo Web'             => ['Ciclo Superior', 'Programación'],
        'Sistemas Digitales'         => ['Ciclo Superior', 'Electrónica, Programación'],
        'Redes y Telecomunicaciones' => ['Ciclo Superior', 'Electrónica, Programación'],
        'Taller de Electricidad'     => ['Ciclo Superior', 'Electrónica, Electromecánica'],
    ];

    if ($reciente) {
        $stmtUpd = @mysqli_prepare($conn, "UPDATE materias SET ciclo = ?, especialidad_objetivo = ? WHERE nombre = ?");
        if ($stmtUpd) {
            foreach ($clasificacion as $nom => [$cicloVal, $espVal]) {
                mysqli_stmt_bind_param($stmtUpd, "sss", $cicloVal, $espVal, $nom);
                @mysqli_stmt_execute($stmtUpd);
            }
            mysqli_stmt_close($stmtUpd);
        }
        // Agregar Inglés general para Ciclo Básico si todavía no existe
        @mysqli_query(
            $conn,
            "INSERT IGNORE INTO materias (nombre, codigo, ciclo, especialidad_objetivo, activo)
             VALUES ('Inglés', 'INGB', 'Ciclo Básico', NULL, 1)"
        );
    } else {
        // Garantizar siempre que Inglés Técnico no quede marcado como 'Todos' por error
        @mysqli_query(
            $conn,
            "UPDATE materias SET ciclo = 'Ciclo Superior' WHERE nombre = 'Inglés Técnico' AND ciclo = 'Todos'"
        );
    }
}
