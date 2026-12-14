<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Preceptor"]);
requerirPermiso($conn, 'reemplazos');

$preceptor_id = (int)$_SESSION['usuario_id'];

$busquedaReemp = trim($_GET['buscar'] ?? '');
$filtroEstadoReemp = trim($_GET['estado'] ?? '');
if (!in_array($filtroEstadoReemp, ['', 'activo', 'finalizado', 'todos'], true)) {
    $filtroEstadoReemp = '';
}
$debeCargarReemp = ($busquedaReemp !== '' || $filtroEstadoReemp !== '');

$reemplazos = [];
if ($debeCargarReemp) {
    $whereR = " WHERE (r.preceptor_reemplazante_id = ? OR r.preceptor_ausente_id = ?) ";
    $typesR = "ii";
    $paramsR = [$preceptor_id, $preceptor_id];

    if ($filtroEstadoReemp === 'activo') {
        $whereR .= " AND r.activo = 1 ";
    } elseif ($filtroEstadoReemp === 'finalizado') {
        $whereR .= " AND r.activo = 0 ";
    }
    if ($busquedaReemp !== '') {
        $whereR .= " AND (c.especialidad LIKE ? OR u_aus.nombre LIKE ? OR u_aus.apellido LIKE ? OR u_ree.nombre LIKE ? OR u_ree.apellido LIKE ? OR r.motivo LIKE ?) ";
        $likeR = '%' . $busquedaReemp . '%';
        array_push($paramsR, $likeR, $likeR, $likeR, $likeR, $likeR, $likeR);
        $typesR .= "ssssss";
    }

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
         $whereR
         ORDER BY r.activo DESC, r.fecha_inicio DESC
         LIMIT 50"
    );

    if ($stmt) {
        mysqli_stmt_bind_param($stmt, $typesR, ...$paramsR);
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        while ($row = mysqli_fetch_assoc($res)) {
            $reemplazos[] = $row;
        }
        mysqli_stmt_close($stmt);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>GEdeCon - Mis Reemplazos</title>
    <link rel="stylesheet" href="../css/style.css?v=20261214i">
    <link rel="stylesheet" href="../css/preceptor_sidebar.css">
    <link rel="stylesheet" href="../css/preceptor_reemplazos.css">
</head>
<body>
    <div class="container">
        <?php include("../includes/sidebar_preceptor.php"); ?>

        <div class="main">
            <div class="page-header">
                <h1>Cobertura de Reemplazos</h1>
            </div>

            <div class="filter-box" style="margin-bottom:18px;">
                <form method="GET" class="filter-grid">
                    <div>
                        <label for="buscarReemp">Buscar curso, preceptor o motivo</label>
                        <input type="text" id="buscarReemp" name="buscar" placeholder="Buscar..." value="<?php echo htmlspecialchars($busquedaReemp, ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div>
                        <label for="estadoReemp">Estado</label>
                        <select id="estadoReemp" name="estado">
                            <option value="">Seleccionar estado...</option>
                            <option value="activo" <?php echo $filtroEstadoReemp === 'activo' ? 'selected' : ''; ?>>Activos</option>
                            <option value="finalizado" <?php echo $filtroEstadoReemp === 'finalizado' ? 'selected' : ''; ?>>Finalizados</option>
                            <option value="todos" <?php echo $filtroEstadoReemp === 'todos' ? 'selected' : ''; ?>>Todos</option>
                        </select>
                    </div>
                    <div class="filter-buttons">
                        <button type="submit" class="btn">Buscar</button>
                        <a href="reemplazos.php?estado=activo" class="btn-secondary">Activos</a>
                        <?php if ($debeCargarReemp): ?>
                            <a href="reemplazos.php" class="btn-secondary">Limpiar</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <?php if (!$debeCargarReemp): ?>
                <div class="card" style="text-align:center; padding:32px 20px;">
                    <p style="margin:0 0 14px; color:var(--muted); font-size:0.95rem;">
                        Buscá o elegí un estado para consultar tus reemplazos.
                    </p>
                    <div style="display:flex; justify-content:center; gap:8px; flex-wrap:wrap;">
                        <a href="reemplazos.php?estado=activo" class="btn">Ver activos</a>
                        <a href="reemplazos.php?estado=todos" class="btn-secondary">Ver todos</a>
                    </div>
                </div>
            <?php else: ?>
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
            <?php endif; ?>
        </div>
    </div>
</body>
</html>
