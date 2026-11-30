<?php
require_once("../auth.php");
require_once("../conexion.php");

protegerRol(["Administrador"]);

$busqueda = trim($_GET["buscar"] ?? "");
$filtroRol = trim($_GET["rol"] ?? "");
$filtroEstado = trim($_GET["estado"] ?? "");

$sql = "SELECT u.id, u.username, u.nombre, u.apellido, u.email, u.dni, u.activo, u.estado_cuenta, r.nombre AS rol
        FROM usuarios u
        INNER JOIN roles r ON u.rol_id = r.id
        WHERE 1 = 1";
$params = [];
$types = "";

if ($busqueda !== "") {
    $sql .= " AND (u.username LIKE ? OR u.nombre LIKE ? OR u.apellido LIKE ? OR u.dni LIKE ?)";
    $like = "%" . $busqueda . "%";
    array_push($params, $like, $like, $like, $like);
    $types .= "ssss";
}
if ($filtroRol !== "") {
    $sql .= " AND r.nombre = ?";
    $params[] = $filtroRol;
    $types .= "s";
}
if ($filtroEstado !== "") {
    $sql .= " AND u.activo = ?";
    $params[] = (int)$filtroEstado;
    $types .= "i";
}
$sql .= " ORDER BY u.id DESC";

$stmt = mysqli_prepare($conn, $sql);
if ($stmt && count($params) > 0) {
    mysqli_stmt_bind_param($stmt, $types, ...$params);
}
mysqli_stmt_execute($stmt);
$resultado = mysqli_stmt_get_result($stmt);

$rolesRes = mysqli_query($conn, "SELECT nombre FROM roles ORDER BY nombre");

$mensaje = "";
$mensajeError = "";
if (isset($_GET['ok'])) {
    if ($_GET['ok'] === '1') $mensaje = "Usuario creado correctamente.";
    elseif ($_GET['ok'] === '2') $mensaje = "Usuario actualizado correctamente.";
    elseif ($_GET['ok'] === '3') $mensaje = "Estado del usuario actualizado.";
}
if (isset($_GET['err']) && $_GET['err'] === 'dependencias') {
    $mensajeError = trim($_GET['motivo'] ?? "No se puede dar de baja al usuario porque tiene dependencias activas.");
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Gestión de Usuarios - Administrador</title>
    <link rel="stylesheet" href="../css/style.css?v=20261130">
    <link rel="stylesheet" href="../css/usuarios.css">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_admin.php"); ?>

    <div class="main">
        <div class="page-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
            <div>
                <h1>Gestión de Usuarios</h1>
                <p>Administrá todas las cuentas registradas en el sistema.</p>
            </div>
            <a href="crear_usuario.php" class="btn">+ Crear Usuario</a>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="alert-success">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <?php if ($mensajeError !== ""): ?>
            <div class="alert-error">
                <?php echo htmlspecialchars($mensajeError, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <div class="filter-box">
            <form method="GET">
                <div class="filter-grid">
                    <div>
                        <label>Buscar</label>
                        <input type="text" name="buscar" placeholder="Usuario, nombre, apellido o DNI" value="<?php echo htmlspecialchars($busqueda, ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div>
                        <label>Rol</label>
                        <select name="rol">
                            <option value="">Todos los roles</option>
                            <?php while ($r = mysqli_fetch_assoc($rolesRes)): ?>
                                <option value="<?php echo htmlspecialchars($r['nombre'], ENT_QUOTES, 'UTF-8'); ?>" <?php echo $filtroRol === $r['nombre'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($r['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endwhile; ?>
                        </select>
                    </div>
                    <div>
                        <label>Estado</label>
                        <select name="estado">
                            <option value="">Todos</option>
                            <option value="1" <?php echo $filtroEstado === '1' ? 'selected' : ''; ?>>Activos</option>
                            <option value="0" <?php echo $filtroEstado === '0' ? 'selected' : ''; ?>>Inactivos</option>
                        </select>
                    </div>
                    <div class="filter-buttons">
                        <button type="submit" class="btn">Buscar</button>
                        <a href="usuarios.php" class="btn-secondary">Limpiar</a>
                    </div>
                </div>
            </form>
        </div>

        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Usuario</th>
                        <th>Nombre</th>
                        <th>Apellido</th>
                        <th>Email</th>
                        <th>DNI</th>
                        <th>Rol</th>
                        <th>Estado</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($resultado && mysqli_num_rows($resultado) > 0): ?>
                        <?php while ($usuario = mysqli_fetch_assoc($resultado)): ?>
                            <tr>
                                <td><?php echo (int)$usuario['id']; ?></td>
                                <td><strong><?php echo htmlspecialchars($usuario['username'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                <td><?php echo htmlspecialchars($usuario['nombre'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($usuario['apellido'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($usuario['email'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td><?php echo htmlspecialchars($usuario['dni'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <span class="badge-<?php echo htmlspecialchars(strtolower($usuario['rol']), ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars($usuario['rol'], ENT_QUOTES, 'UTF-8'); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if (($usuario['estado_cuenta'] ?? '') === 'bloqueado'): ?>
                                        <span class="badge-inactivo">Bloqueado</span>
                                    <?php elseif ((int)$usuario['activo'] === 1): ?>
                                        <span class="badge-activo">Activo</span>
                                    <?php else: ?>
                                        <span class="badge-inactivo">Inactivo</span>
                                    <?php endif; ?>
                                </td>
                                <td style="white-space:nowrap;">
                                    <a href="../directivo/editar_usuario.php?id=<?php echo (int)$usuario['id']; ?>" class="btn-small">Editar</a>
                                    <?php if ((int)$usuario['id'] !== (int)$_SESSION['usuario_id']): ?>
                                        <?php if ((int)$usuario['activo'] === 1): ?>
                                            <a href="../directivo/cambiar_estado_usuario.php?id=<?php echo (int)$usuario['id']; ?>&estado=0" class="btn-small btn-danger" onclick="return confirm('¿Desactivar este usuario?');">Desactivar</a>
                                        <?php else: ?>
                                            <a href="../directivo/cambiar_estado_usuario.php?id=<?php echo (int)$usuario['id']; ?>&estado=1" class="btn-small">Activar</a>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="9" style="text-align:center; color:#64748B; padding:24px;">No se encontraron usuarios con esos filtros.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
</body>
</html>
