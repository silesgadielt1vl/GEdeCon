<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Preceptor"]);
requerirPermiso($conn, 'reemplazos');

$preceptor_id = (int)$_SESSION['usuario_id'];

$reemplazos = [];
$stmt = mysqli_prepare(
    $conn,
    "SELECT
        r.id, r.curso_id, r.preceptor_ausente_id, r.preceptor_reemplazante_id,
        r.fecha_inicio, r.fecha_fin, r.motivo, r.activo,
        c.anio, c.division, c.especialidad,
        u_aus.nombre AS aus_nombre, u_aus.apellido AS aus_apellido,
        u_ree.nombre AS ree_nombre, u_ree.apellido AS ree_apellido
     FROM reemplazos_preceptores r
     INNER JOIN cursos c ON r.curso_id = c.id
     INNER JOIN usuarios u_aus ON r.preceptor_ausente_id = u_aus.id
     INNER JOIN usuarios u_ree ON r.preceptor_reemplazante_id = u_ree.id
     WHERE r.preceptor_reemplazante_id = ? OR r.preceptor_ausente_id = ?
     ORDER BY r.activo DESC, r.fecha_inicio DESC"
);

if ($stmt) {
    mysqli_stmt_bind_param($stmt, "ii", $preceptor_id, $preceptor_id);
    mysqli_stmt_execute($stmt);
    $res = mysqli_stmt_get_result($stmt);
    while ($row = mysqli_fetch_assoc($res)) {
        $reemplazos[] = $row;
    }
    mysqli_stmt_close($stmt);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>GEdeCon - Mis Reemplazos</title>
    <link rel="stylesheet" href="../css/style.css?v=20261211c">
    <link rel="stylesheet" href="../css/preceptor_sidebar.css">
    <link rel="stylesheet" href="../css/preceptor_reemplazos.css">
</head>
<body>
    <div class="container">
        <?php include("../includes/sidebar_preceptor.php"); ?>

        <div class="main">
            <div class="page-header">
                <h1>Cobertura de Reemplazos</h1>
                <p>Monitorea los reemplazos en curso donde participas como titular o reemplazante. Los cursos cubiertos aparecen automáticamente en "Cursos".</p>
            </div>

            <div class="card list-card">
                <h2>Mis Reemplazos Activos y Pasados</h2>

                <div class="table-container">
                    <table class="reemplazos-table">
                        <thead>
                            <tr>
                                <th>Curso</th>
                                <th>Tipo de Rol</th>
                                <th>Relación de Cobertura</th>
                                <th>Fecha Inicio</th>
                                <th>Fecha Fin</th>
                                <th>Estado</th>
                                <th>Acción</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($reemplazos) > 0): ?>
                                <?php foreach ($reemplazos as $row): ?>
                                    <?php
                                        $es_reemplazante = ((int)$row['preceptor_reemplazante_id'] === $preceptor_id);
                                        $rol_tipo = $es_reemplazante ? 'Reemplazante' : 'Ausente (Titular)';
                                        $rol_badge_class = $es_reemplazante ? 'badge-ree' : 'badge-aus';
                                        $estado_badge = (int)$row['activo'] ? 'Activo' : 'Finalizado';
                                        $estado_class = (int)$row['activo'] ? 'status-active' : 'status-inactive';
                                    ?>
                                    <tr>
                                        <td>
                                            <strong><?php echo (int)$row['anio']; ?>° <?php echo (int)$row['division']; ?>ª</strong>
                                            <div class="cell-subtext"><?php echo htmlspecialchars($row['especialidad'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        </td>
                                        <td>
                                            <span class="role-badge <?php echo $rol_badge_class; ?>">
                                                <?php echo $rol_tipo; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($es_reemplazante): ?>
                                                Cubres a: <strong><?php echo htmlspecialchars($row['aus_apellido'] . ', ' . $row['aus_nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                            <?php else: ?>
                                                Cubierto por: <strong><?php echo htmlspecialchars($row['ree_apellido'] . ', ' . $row['ree_nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                            <?php endif; ?>
                                            <?php if (!empty($row['motivo'])): ?>
                                                <div class="cell-subtext">Motivo: <?php echo htmlspecialchars($row['motivo'], ENT_QUOTES, 'UTF-8'); ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?php echo date('d/m/Y H:i', strtotime($row['fecha_inicio'])); ?></td>
                                        <td>
                                            <?php echo !empty($row['fecha_fin']) ? date('d/m/Y H:i', strtotime($row['fecha_fin'])) : 'Indefinido'; ?>
                                        </td>
                                        <td>
                                            <span class="status-indicator <?php echo $estado_class; ?>">
                                                <?php echo $estado_badge; ?>
                                            </span>
                                        </td>
                                        <td>
                                            <?php if ($es_reemplazante && (int)$row['activo'] === 1): ?>
                                                <a href="cursos.php" class="btn" style="padding:6px 12px; font-size:12px;">Ir a Cursos</a>
                                            <?php else: ?>
                                                —
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" class="empty-table">No se registran reemplazos asignados a tu usuario.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="info-footer">
                <svg viewBox="0 0 24 24" width="20" height="20" style="color: var(--primary);"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm1 15h-2v-6h2v6zm0-8h-2V7h2v2z" fill="currentColor"/></svg>
                <p>Nota: Los reemplazos de preceptorías son asignados por el equipo directivo desde su panel de gestión y quedan registrados en auditoría.</p>
            </div>
        </div>
    </div>
</body>
</html>
