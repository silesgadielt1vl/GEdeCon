<?php
/**
 * Helper opcional de envío de correo electrónico para alertas y certificados.
 * Activable en hosting definiendo `'mail_enabled' => true` en `config.local.php`.
 */

function enviarCorreoNotificacion(string $destinatarioEmail, string $asunto, string $cuerpoTexto): bool
{
    if (!defined('GEDEC_MAIL_ENABLED') || !GEDEC_MAIL_ENABLED) {
        return false;
    }

    $destinatarioEmail = trim($destinatarioEmail);
    if ($destinatarioEmail === '' || !filter_var($destinatarioEmail, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $from = defined('GEDEC_MAIL_FROM') ? GEDEC_MAIL_FROM : 'notificaciones@gedecon.edu.ar';
    $fromName = defined('GEDEC_MAIL_FROM_NAME') ? GEDEC_MAIL_FROM_NAME : 'GEdeCon';

    $asuntoCod = '=?UTF-8?B?' . base64_encode($asunto) . '?=';
    $html = '<!DOCTYPE html><html lang="es"><body style="font-family:Inter,Arial,sans-serif;background:#F4F6FA;padding:24px;color:#0F172A;">'
        . '<div style="max-width:560px;margin:0 auto;background:#FFFFFF;border:1px solid #E5E7EB;border-radius:12px;padding:24px;">'
        . '<h2 style="margin:0 0 12px;color:#4F46E5;">' . htmlspecialchars($asunto, ENT_QUOTES, 'UTF-8') . '</h2>'
        . '<p style="margin:0 0 16px;line-height:1.6;color:#334155;">' . nl2br(htmlspecialchars($cuerpoTexto, ENT_QUOTES, 'UTF-8')) . '</p>'
        . '<hr style="border:none;border-top:1px solid #E5E7EB;margin:18px 0;">'
        . '<p style="margin:0;font-size:12px;color:#64748B;">Aviso automático generado por GEdeCon — Sistema de Gestión de Asistencias Escolares.</p>'
        . '</div></body></html>';

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/html; charset=UTF-8',
        'From: =?UTF-8?B?' . base64_encode($fromName) . '?= <' . $from . '>',
    ];

    return @mail($destinatarioEmail, $asuntoCod, $html, implode("\r\n", $headers));
}
