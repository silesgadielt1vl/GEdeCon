<?php
/**
 * Helper centralizado para el registro en logs_auditoria.
 */

function registrarAuditoria(
    mysqli $conn,
    string $accion,
    string $tablaAfectada,
    ?int $registroId = null,
    ?string $detalles = null,
    ?string $valorAnterior = null,
    ?string $valorNuevo = null,
    ?int $usuarioId = null
): void {
    if ($usuarioId === null && isset($_SESSION['usuario_id'])) {
        $usuarioId = (int)$_SESSION['usuario_id'];
    } elseif ($usuarioId === null && isset($_SESSION['id'])) {
        $usuarioId = (int)$_SESSION['id'];
    }

    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    if ($ip === '::1') {
        $ip = '127.0.0.1';
    }

    $stmt = mysqli_prepare(
        $conn,
        "INSERT INTO logs_auditoria
            (usuario_id, accion, tabla_afectada, registro_id, valor_anterior, valor_nuevo, detalles, ip_address)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
    );

    if (!$stmt) {
        return;
    }

    mysqli_stmt_bind_param(
        $stmt,
        "ississss",
        $usuarioId,
        $accion,
        $tablaAfectada,
        $registroId,
        $valorAnterior,
        $valorNuevo,
        $detalles,
        $ip
    );

    @mysqli_stmt_execute($stmt);
    mysqli_stmt_close($stmt);
}
