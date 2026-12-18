<?php
/**
 * Helper centralizado de validación de campos personales y formularios institucionales.
 *
 * Reglas institucionales:
 *  - DNI: exactamente 8 dígitos numéricos (sin letras, puntos ni espacios).
 *  - Teléfono / número: solo dígitos numéricos (8 a 15 dígitos).
 *  - Nombres y apellidos: solo letras (incluyendo acentos y ñ), espacios, apóstrofes y guiones (sin números).
 *  - Usuario (username): 3 a 50 caracteres (letras, números, punto, guion y guion bajo, sin espacios).
 *  - Contraseña nueva: mínimo 6 y máximo 100 caracteres.
 *  - Parentesco: lista cerrada ('Madre', 'Padre', 'Tutor Legal', 'Otro').
 *  - Textos descriptivos (especialidad, materia): deben contener al menos una letra y respetar largo máximo.
 */

const GEDEC_DNI_DIGITOS = 8;
const GEDEC_PASSWORD_MIN = 6;
const GEDEC_PARENTESCOS_VALIDOS = ['Madre', 'Padre', 'Tutor Legal', 'Otro'];

function esDniValido(string $dni): bool
{
    return preg_match('/^\d{' . GEDEC_DNI_DIGITOS . '}$/', trim($dni)) === 1;
}

function esTelefonoValido(string $telefono): bool
{
    $v = trim($telefono);
    if ($v === '' || preg_match('/^[0-9+\-\s()]{8,25}$/', $v) !== 1) {
        return false;
    }
    $soloDigitos = preg_replace('/\D+/', '', $v) ?? '';
    $len = strlen($soloDigitos);
    return $len >= 8 && $len <= 15;
}

function esNombrePersonaValido(string $valor): bool
{
    $v = trim($valor);
    if ($v === '' || mb_strlen($v, 'UTF-8') > 80 || preg_match('/\d/', $v) === 1) {
        return false;
    }

    return preg_match('/^[\p{L}\s\'\-]+$/u', $v) === 1;
}

function esUsernameValido(string $username): bool
{
    return preg_match('/^[A-Za-z0-9._-]{3,50}$/', trim($username)) === 1;
}

function esPasswordNuevaValida(string $password): bool
{
    $len = mb_strlen($password, 'UTF-8');
    return $len >= GEDEC_PASSWORD_MIN && $len <= 100;
}

function esParentescoValido(string $parentesco): bool
{
    return in_array(trim($parentesco), GEDEC_PARENTESCOS_VALIDOS, true);
}

function esTextoConLetrasValido(string $valor, int $maxLen = 100): bool
{
    $v = trim($valor);
    if ($v === '' || mb_strlen($v, 'UTF-8') > $maxLen) {
        return false;
    }

    return preg_match('/\p{L}/u', $v) === 1;
}

function esSoloDigitos(string $valor): bool
{
    return preg_match('/^\d+$/', trim($valor)) === 1;
}
