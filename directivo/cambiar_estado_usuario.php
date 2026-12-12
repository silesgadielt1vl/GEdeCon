<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'usuarios');

$rolActual = $_SESSION["rol"];
$destinoUsuarios = ($rolActual === "Administrador") ? "../admin/usuarios.php" : "usuarios.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    header("Location: " . $destinoUsuarios);
    exit;
}

if (!verificarCsrf()) {
    header("Location: " . $destinoUsuarios . "?err=dependencias&motivo=" . urlencode("Token de seguridad inválido. Volvé a intentarlo."));
    exit;
}

$id = isset($_POST["id"]) ? (int)$_POST["id"] : 0;
$estado = isset($_POST["estado"]) ? (int)$_POST["estado"] : -1;

if ($id <= 0 || !in_array($estado, [0, 1], true)) {
    header("Location: " . $destinoUsuarios);
    exit;
}

// Impedir que un usuario se desactive a sí mismo
if ($id === (int)$_SESSION["usuario_id"]) {
    header("Location: " . $destinoUsuarios);
    exit;
}

// Comprobar que el usuario exista y verificar su rol
$stmt = mysqli_prepare(
    $conn,
    "SELECT u.id, u.username, r.nombre AS rol
     FROM usuarios u
     INNER JOIN roles r ON r.id = u.rol_id
     WHERE u.id = ?
     LIMIT 1"
);

mysqli_stmt_bind_param($stmt, "i", $id);
mysqli_stmt_execute($stmt);
$resultado = mysqli_stmt_get_result($stmt);

if (!$resultado || mysqli_num_rows($resultado) === 0) {
    mysqli_stmt_close($stmt);
    header("Location: " . $destinoUsuarios);
    exit;
}

$objetivo = mysqli_fetch_assoc($resultado);
mysqli_stmt_close($stmt);

// Un Directivo NO puede activar ni desactivar a un Administrador
if ($rolActual === "Directivo" && $objetivo["rol"] === "Administrador") {
    header("Location: " . $destinoUsuarios);
    exit;
}

// Regla Sec_11 / Flujo_06: al dar de baja (estado = 0), verificar dependencias y reemplazos activos
if ($estado === 0) {
    $motivoBloqueo = "";

    if ($objetivo["rol"] === "Preceptor") {
        // 1. Verificar reemplazos activos (como titular ausente o como reemplazante)
        $stmtDep = mysqli_prepare(
            $conn,
            "SELECT COUNT(*) AS total
             FROM reemplazos_preceptores
             WHERE activo = 1
               AND (preceptor_ausente_id = ? OR preceptor_reemplazante_id = ?)"
        );
        if ($stmtDep) {
            mysqli_stmt_bind_param($stmtDep, "ii", $id, $id);
            mysqli_stmt_execute($stmtDep);
            $rDep = mysqli_stmt_get_result($stmtDep);
            $cntReemp = (int)(mysqli_fetch_assoc($rDep)['total'] ?? 0);
            mysqli_stmt_close($stmtDep);
            if ($cntReemp > 0) {
                $motivoBloqueo = "No se puede dar de baja al preceptor porque tiene $cntReemp reemplazo(s) activo(s). Finalizá el reemplazo primero.";
            }
        }

        // 2. Verificar asignaciones activas a cursos
        if ($motivoBloqueo === "") {
            $stmtAsig = mysqli_prepare(
                $conn,
                "SELECT COUNT(*) AS total
                 FROM asignaciones_preceptores ap
                 INNER JOIN cursos c ON c.id = ap.curso_id AND c.activo = 1
                 WHERE ap.preceptor_id = ? AND ap.activo = 1"
            );
            if ($stmtAsig) {
                mysqli_stmt_bind_param($stmtAsig, "i", $id);
                mysqli_stmt_execute($stmtAsig);
                $rAs = mysqli_stmt_get_result($stmtAsig);
                $cntAsig = (int)(mysqli_fetch_assoc($rAs)['total'] ?? 0);
                mysqli_stmt_close($stmtAsig);
                if ($cntAsig > 0) {
                    $motivoBloqueo = "No se puede dar de baja al preceptor porque tiene $cntAsig curso(s) activo(s) asignado(s). Reasigná el curso antes de dar la baja.";
                }
            }
        }
    } elseif ($objetivo["rol"] === "Tutor") {
        // Verificar si es el único tutor autorizado activo de algún alumno activo
        $stmtTut = mysqli_prepare(
            $conn,
            "SELECT COUNT(*) AS total
             FROM alumno_tutor at1
             INNER JOIN tutores t1 ON t1.id = at1.tutor_id
             INNER JOIN alumnos a ON a.id = at1.alumno_id AND a.estado = 'Activo'
             WHERE t1.usuario_id = ?
               AND NOT EXISTS (
                   SELECT 1
                   FROM alumno_tutor at2
                   INNER JOIN tutores t2 ON t2.id = at2.tutor_id
                   INNER JOIN usuarios u2 ON u2.id = t2.usuario_id AND u2.activo = 1
                   WHERE at2.alumno_id = at1.alumno_id
                     AND t2.usuario_id <> ?
               )"
        );
        if ($stmtTut) {
            mysqli_stmt_bind_param($stmtTut, "ii", $id, $id);
            mysqli_stmt_execute($stmtTut);
            $rT = mysqli_stmt_get_result($stmtTut);
            $cntUnico = (int)(mysqli_fetch_assoc($rT)['total'] ?? 0);
            mysqli_stmt_close($stmtTut);
            if ($cntUnico > 0) {
                $motivoBloqueo = "No se puede dar de baja al tutor porque es el único adulto responsable activo de $cntUnico alumno(s). Vinculá otro tutor primero.";
            }
        }
    } elseif ($objetivo["rol"] === "Alumno") {
        $stmtCert = mysqli_prepare(
            $conn,
            "SELECT COUNT(*) AS total
             FROM certificados c
             INNER JOIN alumnos a ON a.id = c.alumno_id
             WHERE a.usuario_id = ? AND c.estado = 'Pendiente'"
        );
        if ($stmtCert) {
            mysqli_stmt_bind_param($stmtCert, "i", $id);
            mysqli_stmt_execute($stmtCert);
            $rC = mysqli_stmt_get_result($stmtCert);
            $cntCert = (int)(mysqli_fetch_assoc($rC)['total'] ?? 0);
            mysqli_stmt_close($stmtCert);
            if ($cntCert > 0) {
                $motivoBloqueo = "No se puede dar de baja al alumno porque tiene $cntCert certificado(s) pendiente(s) de validación.";
            }
        }
    }

    if ($motivoBloqueo !== "") {
        registrarAuditoria($conn, 'BAJA_RECHAZADA_DEPENDENCIAS', 'usuarios', $id, $motivoBloqueo);
        header("Location: " . $destinoUsuarios . "?err=dependencias&motivo=" . urlencode($motivoBloqueo));
        exit;
    }
}

$nuevoEstadoCuenta = $estado === 1 ? 'activo' : 'baja';
$stmt = mysqli_prepare(
    $conn,
    "UPDATE usuarios SET activo = ?, estado_cuenta = ? WHERE id = ?"
);

mysqli_stmt_bind_param($stmt, "isi", $estado, $nuevoEstadoCuenta, $id);

if (mysqli_stmt_execute($stmt)) {
    mysqli_stmt_close($stmt);
    $accion = $estado === 1 ? 'ACTIVAR_USUARIO' : 'DESACTIVAR_USUARIO';
    registrarAuditoria($conn, $accion, 'usuarios', $id, "Estado de {$objetivo['username']} actualizado a {$nuevoEstadoCuenta}");
    header("Location: " . $destinoUsuarios . "?ok=3");
    exit;
}

mysqli_stmt_close($stmt);
header("Location: " . $destinoUsuarios);
exit;
