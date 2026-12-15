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
