<?php
require_once("../auth.php");
require_once("../conexion.php");

protegerRol(["Alumno"]);

$usuario_id = (int)$_SESSION['usuario_id'];

$stmtAl = mysqli_prepare($conn, "SELECT id FROM alumnos WHERE usuario_id = ? LIMIT 1");
mysqli_stmt_bind_param($stmtAl, "i", $usuario_id);
mysqli_stmt_execute($stmtAl);
$resAl = mysqli_stmt_get_result($stmtAl);
$alumno = mysqli_fetch_assoc($resAl);
mysqli_stmt_close($stmtAl);

if (!$alumno) {
    gedeconMostrarError('Perfil no encontrado', 'No se encontró el legajo de alumno asociado a este usuario.', 404);
}

$alumno_id = (int)$alumno['id'];

$buscarRetAlu = trim($_GET['buscar'] ?? '');
$verRetAlu = ($buscarRetAlu !== '' || (isset($_GET['ver_todos']) && $_GET['ver_todos'] === '1'));

$retiros = [];
if ($verRetAlu) {
    $whereRA = " WHERE r.alumno_id = ? ";
    $typesRA = "i";
    $paramsRA = [$alumno_id];
    if ($buscarRetAlu !== '') {
        $whereRA .= " AND (r.motivo LIKE ? OR tu.nombre LIKE ? OR tu.apellido LIKE ? OR p.nombre LIKE ? OR p.apellido LIKE ?) ";
        $likeRA = '%' . $buscarRetAlu . '%';
        array_push($paramsRA, $likeRA, $likeRA, $likeRA, $likeRA, $likeRA);
        $typesRA .= "sssss";
    }
    $stmtRet = mysqli_prepare(
        $conn,
        "SELECT
            r.fecha_hora,
            r.motivo,
            r.es_mayor_edad,
            tu.nombre AS tutor_nombre,
            tu.apellido AS tutor_apellido,
            p.nombre AS prec_nombre,
            p.apellido AS prec_apellido
         FROM retiros_anticipados r
         LEFT JOIN tutores t ON t.id = r.tutor_autorizado_id
         LEFT JOIN usuarios tu ON tu.id = t.usuario_id
         INNER JOIN usuarios p ON p.id = r.preceptor_id
         $whereRA
         ORDER BY r.fecha_hora DESC
         LIMIT 40"
    );
    if ($stmtRet) {
        mysqli_stmt_bind_param($stmtRet, $typesRA, ...$paramsRA);
        mysqli_stmt_execute($stmtRet);
        $resRet = mysqli_stmt_get_result($stmtRet);
        while ($row = mysqli_fetch_assoc($resRet)) {
            $retiros[] = $row;
        }
        mysqli_stmt_close($stmtRet);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Mis Retiros Anticipados - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_alumno.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Mis Retiros Anticipados</h1>
        </div>

        <div class="card">
            <form method="GET" class="filter-grid" style="margin-bottom:16px;">
                <div>
                    <label for="buscarRetAlu">Buscar por motivo, tutor o preceptor</label>
                    <input type="text" id="buscarRetAlu" name="buscar" placeholder="Buscar..." value="<?php echo htmlspecialchars($buscarRetAlu, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                </div>
                <div class="filter-buttons">
                    <button type="submit" class="btn">Buscar</button>
                    <a href="retiros.php?ver_todos=1" class="btn-secondary">Ver historial</a>
                    <?php if ($verRetAlu): ?>
                        <a href="retiros.php" class="btn-secondary">Limpiar</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if (!$verRetAlu): ?>
                <p style="color:var(--muted); text-align:center; margin:8px 0 0;">Buscá o tocá <strong>Ver historial</strong> para consultar tus retiros anticipados.</p>
            <?php elseif (count($retiros) === 0): ?>
                <p style="color:#666;">No se encontraron retiros anticipados.</p>
            <?php else: ?>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Fecha y Hora</th>
                                <th>Retirado por</th>
                                <th>Motivo</th>
                                <th>Preceptor que registró</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($retiros as $r): ?>
                                <tr>
                                    <td><?php echo date('d/m/Y H:i', strtotime($r['fecha_hora'])); ?></td>
                                    <td>
                                        <?php if (!empty($r['tutor_apellido'])): ?>
                                            <?php echo htmlspecialchars($r['tutor_apellido'] . ', ' . $r['tutor_nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                        <?php else: ?>
                                            Retiro propio (Mayor de edad)
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($r['motivo'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo htmlspecialchars($r['prec_apellido'] . ', ' . $r['prec_nombre'], ENT_QUOTES, 'UTF-8'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
