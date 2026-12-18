<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Preceptor", "Directivo", "Administrador"]);
if ($_SESSION['rol'] === 'Preceptor') {
    requerirPermiso($conn, 'retiros');
}
$cfgInst = obtenerConfigInstitucional($conn);

$retiro_id = (int)($_GET['id'] ?? 0);
if ($retiro_id <= 0) {
    gedeconMostrarError('Comprobante inválido', 'El identificador de comprobante de retiro no es válido.', 400);
}

$stmt = mysqli_prepare(
    $conn,
    "SELECT
        r.id, r.fecha_hora, r.motivo, r.es_mayor_edad, r.preceptor_id,
        al.legajo, u_al.nombre AS al_nombre, u_al.apellido AS al_apellido, u_al.dni AS al_dni,
        c.id AS curso_id, c.anio, c.division, c.especialidad, c.turno,
        u_tut.nombre AS tut_nombre, u_tut.apellido AS tut_apellido, u_tut.dni AS tut_dni,
        at.parentesco,
        u_prec.nombre AS prec_nombre, u_prec.apellido AS prec_apellido
     FROM retiros_anticipados r
     INNER JOIN alumnos al ON al.id = r.alumno_id
     INNER JOIN usuarios u_al ON u_al.id = al.usuario_id
     LEFT JOIN alumno_curso ac ON ac.alumno_id = al.id AND ac.es_actual = 1
     LEFT JOIN cursos c ON c.id = ac.curso_id
     LEFT JOIN tutores t ON t.id = r.tutor_autorizado_id
     LEFT JOIN usuarios u_tut ON u_tut.id = t.usuario_id
     LEFT JOIN alumno_tutor at ON at.alumno_id = r.alumno_id AND at.tutor_id = r.tutor_autorizado_id
     INNER JOIN usuarios u_prec ON u_prec.id = r.preceptor_id
     WHERE r.id = ?
     LIMIT 1"
);
mysqli_stmt_bind_param($stmt, "i", $retiro_id);
mysqli_stmt_execute($stmt);
$res = mysqli_stmt_get_result($stmt);
$retiro = $res ? mysqli_fetch_assoc($res) : null;
mysqli_stmt_close($stmt);

if (!$retiro) {
    gedeconMostrarError('Retiro no encontrado', 'No se encontró el comprobante de retiro solicitado.', 404);
}

// Control anti-IDOR para Preceptor: solo retiros registrados por él o de sus cursos a cargo
if ($_SESSION['rol'] === 'Preceptor') {
    $uid = (int)$_SESSION['usuario_id'];
    $cursosPrec = obtenerCursosDePreceptor($conn, $uid);
    $cursoIds = array_map(fn($c) => (int)$c['id'], $cursosPrec);
    if ((int)$retiro['preceptor_id'] !== $uid && !in_array((int)($retiro['curso_id'] ?? 0), $cursoIds, true)) {
        gedeconMostrarError('Acceso denegado', 'No tenés permiso para ver el comprobante de este curso.', 403);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Comprobante de Retiro #<?php echo (int)$retiro['id']; ?> - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <style>
        .receipt-wrap { max-width: 720px; margin: 32px auto; padding: 0 16px; }
        .receipt-card { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius); padding: 32px; box-shadow: var(--shadow-md); }
        .receipt-head { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; border-bottom: 2px solid var(--border); padding-bottom: 16px; margin-bottom: 22px; gap: 16px; }
        .receipt-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 14px; margin-bottom: 24px; }
        .receipt-item { background: var(--surface-alt); border: 1px solid var(--border); border-radius: var(--radius-sm); padding: 12px 14px; }
        .receipt-item span { display: block; font-size: 0.76rem; color: var(--muted); text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 4px; }
        .receipt-item strong { font-size: 0.95rem; color: var(--text); }
        .signatures { display: grid; grid-template-columns: repeat(2, 1fr); gap: 40px; margin-top: 48px; }
        .sig-box { border-top: 1px solid var(--muted); padding-top: 8px; text-align: center; font-size: 0.82rem; color: var(--muted); }
        .receipt-actions { display: flex; gap: 10px; flex-wrap: wrap; justify-content: flex-end; margin-bottom: 16px; }
        @media (max-width: 600px) { .receipt-grid, .signatures { grid-template-columns: 1fr; } }
        @media print {
            body { background: #fff !important; color: #000 !important; }
            .receipt-wrap { margin: 0; max-width: 100%; padding: 0; }
            .receipt-card { box-shadow: none !important; border: 1px solid #000 !important; background: #fff !important; color: #000 !important; }
            .receipt-item { background: #fff !important; border: 1px solid #cbd5e1 !important; color: #000 !important; }
            .receipt-item span { color: #333 !important; }
            .receipt-item strong { color: #000 !important; }
            .sig-box { color: #333 !important; border-top-color: #333 !important; }
            .receipt-actions { display: none !important; }
        }
    </style>
</head>
<body>
<div class="receipt-wrap">
    <div class="receipt-actions hide-on-print">
        <?php if ($_SESSION['rol'] === 'Preceptor'): ?>
            <a href="retiros.php" class="btn-secondary">← Volver a Retiros</a>
        <?php else: ?>
            <a href="../directivo/reportes.php" class="btn-secondary">← Volver a Reportes</a>
        <?php endif; ?>
        <button type="button" class="btn" onclick="window.print()">Imprimir comprobante</button>
    </div>

    <div class="receipt-card">
        <div class="receipt-head">
            <div>
                <h1 style="margin:0; font-size:1.45rem; color:var(--primary);"><?php echo htmlspecialchars((string)$cfgInst['nombre_escuela'], ENT_QUOTES, 'UTF-8'); ?></h1>
                <p style="margin:4px 0 0; color:var(--muted); font-size:0.88rem;">Comprobante Oficial de Retiro Anticipado</p>
            </div>
            <div style="text-align:right;">
                <div style="font-weight:700; font-size:1rem;">N.° <?php echo str_pad((string)$retiro['id'], 6, '0', STR_PAD_LEFT); ?></div>
                <div style="font-size:0.84rem; color:var(--muted);"><?php echo date('d/m/Y H:i', strtotime($retiro['fecha_hora'])); ?> hs</div>
            </div>
        </div>

        <div class="receipt-grid">
            <div class="receipt-item">
                <span>Alumno</span>
                <strong><?php echo htmlspecialchars($retiro['al_apellido'] . ', ' . $retiro['al_nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
            </div>
            <div class="receipt-item">
                <span>DNI</span>
                <strong>DNI <?php echo htmlspecialchars($retiro['al_dni'], ENT_QUOTES, 'UTF-8'); ?></strong>
            </div>
            <div class="receipt-item">
                <span>Curso y Especialidad</span>
                <strong><?php echo $retiro['anio'] !== null ? (formatearCursoHtml($retiro['anio'], $retiro['division']) . ' — ' . htmlspecialchars($retiro['especialidad'], ENT_QUOTES, 'UTF-8')) : 'Sin curso asignado'; ?></strong>
            </div>
            <div class="receipt-item">
                <span>Registrado por Preceptoría</span>
                <strong><?php echo htmlspecialchars($retiro['prec_apellido'] . ', ' . $retiro['prec_nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
            </div>
            <div class="receipt-item" style="grid-column: 1 / -1;">
                <span>Tutor / Condición de retiro</span>
                <strong>
                    <?php if (!empty($retiro['tut_apellido'])): ?>
                        <?php echo htmlspecialchars($retiro['tut_apellido'] . ', ' . $retiro['tut_nombre'], ENT_QUOTES, 'UTF-8'); ?>
                        (<?php echo htmlspecialchars($retiro['parentesco'] ?? 'Tutor', ENT_QUOTES, 'UTF-8'); ?> · DNI <?php echo htmlspecialchars($retiro['tut_dni'] ?? '—', ENT_QUOTES, 'UTF-8'); ?>)
                    <?php else: ?>
                        Retiro por sus propios medios (Alumno mayor de 18 años)
                    <?php endif; ?>
                </strong>
            </div>
            <div class="receipt-item" style="grid-column: 1 / -1;">
                <span>Motivo declarado</span>
                <strong><?php echo htmlspecialchars($retiro['motivo'], ENT_QUOTES, 'UTF-8'); ?></strong>
            </div>
        </div>

        <div class="signatures">
            <div class="sig-box">Firma y aclaración de quien retira</div>
            <div class="sig-box">Firma y sello de Preceptoría</div>
        </div>
    </div>
</div>
</body>
</html>
