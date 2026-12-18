<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/config_institucional_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Administrador"]);
$cfgInst = obtenerConfigInstitucional($conn);

$busqueda = trim($_GET["buscar"] ?? "");
$filtroRol = trim($_GET["rol"] ?? "");
$filtroEstado = trim($_GET["estado"] ?? "");
$verTodos = isset($_GET["ver_todos"]) && $_GET["ver_todos"] === "1";
$pagina = max(1, (int)($_GET["page"] ?? 1));
$porPagina = 25;

// Conteo general liviano
$resTotGral = mysqli_query($conn, "SELECT COUNT(*) AS total FROM usuarios");
$totalUsuariosSistema = $resTotGral ? (int)(mysqli_fetch_assoc($resTotGral)['total'] ?? 0) : 0;

$debeCargarUsuarios = ($busqueda !== "" || $filtroRol !== "" || $filtroEstado !== "" || $verTodos || isset($_GET["page"]) || isset($_GET["ok"]));

$totalRegistros = 0;
$totalPaginas = 1;
$usuariosPagina = [];
$rolesConPermisos = rolesConPermisosGestionables();
$mapaPermisosPagina = [];

if ($debeCargarUsuarios) {
    $where = " WHERE 1 = 1";
    $params = [];
    $types = "";

    if ($busqueda !== "") {
        $where .= " AND (u.username LIKE ? OR u.nombre LIKE ? OR u.apellido LIKE ? OR u.dni LIKE ?)";
        $like = "%" . $busqueda . "%";
        array_push($params, $like, $like, $like, $like);
        $types .= "ssss";
    }
    if ($filtroRol !== "") {
        $where .= " AND r.nombre = ?";
        $params[] = $filtroRol;
        $types .= "s";
    }
    if ($filtroEstado === "1") {
        $where .= " AND u.activo = 1 AND u.estado_cuenta = 'activo'";
    } elseif ($filtroEstado === "0") {
        $where .= " AND u.activo = 0 AND u.estado_cuenta <> 'bloqueado'";
    } elseif ($filtroEstado === "bloqueado") {
        $where .= " AND u.estado_cuenta = 'bloqueado'";
    }

    // Conteo total para paginación
    $sqlCount = "SELECT COUNT(*) AS total FROM usuarios u INNER JOIN roles r ON u.rol_id = r.id" . $where;
    $stmtC = mysqli_prepare($conn, $sqlCount);
    if ($stmtC && count($params) > 0) {
        mysqli_stmt_bind_param($stmtC, $types, ...$params);
    }
    mysqli_stmt_execute($stmtC);
    $totalRegistros = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtC))['total'] ?? 0);
    mysqli_stmt_close($stmtC);

    $totalPaginas = max(1, (int)ceil($totalRegistros / $porPagina));
    if ($pagina > $totalPaginas) {
        $pagina = $totalPaginas;
    }
    $offset = ($pagina - 1) * $porPagina;

    $sql = "SELECT u.id, u.username, u.nombre, u.apellido, u.email, u.dni, u.activo, u.estado_cuenta, r.nombre AS rol
            FROM usuarios u
            INNER JOIN roles r ON u.rol_id = r.id" . $where . " ORDER BY u.id DESC LIMIT ? OFFSET ?";
    $stmt = mysqli_prepare($conn, $sql);
    $paramsList = array_merge($params, [$porPagina, $offset]);
    $typesList = $types . "ii";
    mysqli_stmt_bind_param($stmt, $typesList, ...$paramsList);
    mysqli_stmt_execute($stmt);
    $resultado = mysqli_stmt_get_result($stmt);
    while ($resultado && ($filaU = mysqli_fetch_assoc($resultado))) {
        $usuariosPagina[] = $filaU;
    }
    mysqli_stmt_close($stmt);
    $mapaPermisosPagina = obtenerMapaPermisosUsuarios($conn, $usuariosPagina);
}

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

function buildAdminUsersPageUrl(int $p, string $b, string $r, string $e, bool $vt = false): string {
    $q = ['buscar' => $b, 'rol' => $r, 'estado' => $e, 'page' => $p];
    if ($vt) {
        $q['ver_todos'] = '1';
    }
    return '?' . http_build_query($q);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Gestión de Usuarios - Administrador</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <link rel="stylesheet" href="../css/usuarios.css?v=20261218a">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_admin.php"); ?>

    <div class="main">
        <div class="page-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
            <div>
                <h1>Gestión de Usuarios</h1>
                <p>Administrá todas las cuentas registradas en el sistema (<?php echo $totalUsuariosSistema; ?> en total).</p>
            </div>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <a href="permisos.php" class="btn-secondary">Gestionar Permisos</a>
                <a href="crear_usuario.php" class="btn">+ Crear Usuario</a>
            </div>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="alert-success"><?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <?php if ($mensajeError !== ""): ?>
            <div class="alert-error"><?php echo htmlspecialchars($mensajeError, ENT_QUOTES, 'UTF-8'); ?></div>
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
                            <option value="bloqueado" <?php echo $filtroEstado === 'bloqueado' ? 'selected' : ''; ?>>Bloqueados (<?php echo htmlspecialchars(formatearNumeroFalta((float)$cfgInst['alerta_nivel_3_faltas']), ENT_QUOTES, 'UTF-8'); ?> faltas)</option>
                            <option value="0" <?php echo $filtroEstado === '0' ? 'selected' : ''; ?>>Inactivos / Baja</option>
                        </select>
                    </div>
                    <div class="filter-buttons">
                        <button type="submit" class="btn">Buscar</button>
                        <a href="usuarios.php?ver_todos=1" class="btn-secondary">Ver todos</a>
                        <?php if ($debeCargarUsuarios): ?>
                            <a href="usuarios.php" class="btn-secondary">Limpiar</a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <?php if (!$debeCargarUsuarios): ?>
            <div class="card" style="text-align:center; padding:34px 20px;">
                <p style="margin:0 0 14px; color:var(--muted); font-size:0.95rem;">
                    Usá el buscador por <strong>usuario, nombre o DNI</strong> o elegí un rol para cargar solo los usuarios que necesitás.
                </p>
                <a href="usuarios.php?ver_todos=1" class="btn">Ver todos los usuarios (<?php echo $totalUsuariosSistema; ?>)</a>
            </div>
        <?php else: ?>
        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <th>Usuario</th>
                        <th>Nombre y Apellido / Email</th>
                        <th>DNI</th>
                        <th>Rol</th>
                        <th>Estado</th>
                        <th>Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($usuariosPagina) > 0): ?>
                        <?php foreach ($usuariosPagina as $usuario):
                            $uidFila = (int)$usuario['id'];
                            $rolFila = (string)$usuario['rol'];
                            $puedeGestionarPerm = in_array($rolFila, $rolesConPermisos, true);
                            $permActivosFila = 0;
                            $permTotalFila = 0;
                            if ($puedeGestionarPerm && isset($mapaPermisosPagina[$uidFila])) {
                                $permTotalFila = count($mapaPermisosPagina[$uidFila]);
                                foreach ($mapaPermisosPagina[$uidFila] as $hab) {
                                    if ($hab) {
                                        $permActivosFila++;
                                    }
                                }
                            }
                        ?>
                            <tr>
                                <td>
                                    <div class="cell-primary-line"><?php echo htmlspecialchars($usuario['username'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="cell-secondary-line">#<?php echo $uidFila; ?></div>
                                </td>
                                <td>
                                    <div class="cell-primary-line"><?php echo htmlspecialchars($usuario['apellido'] . ', ' . $usuario['nombre'], ENT_QUOTES, 'UTF-8'); ?></div>
                                    <div class="cell-secondary-line"><?php echo htmlspecialchars($usuario['email'], ENT_QUOTES, 'UTF-8'); ?></div>
                                </td>
                                <td><?php echo htmlspecialchars($usuario['dni'], ENT_QUOTES, 'UTF-8'); ?></td>
                                <td>
                                    <span class="badge-<?php echo htmlspecialchars(strtolower($rolFila), ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php echo htmlspecialchars($rolFila, ENT_QUOTES, 'UTF-8'); ?>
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
                                <td>
                                    <div class="acciones-wrap">
                                        <a href="../directivo/editar_usuario.php?id=<?php echo $uidFila; ?>" class="btn-small">Editar</a>
                                        <?php if ($puedeGestionarPerm): ?>
                                            <a href="permisos.php?usuario_id=<?php echo $uidFila; ?>"
                                               class="btn-small"
                                               style="<?php echo $permActivosFila < $permTotalFila ? 'background:rgba(245,158,11,0.18); color:var(--warning); border:1px solid rgba(245,158,11,0.45);' : 'background:var(--surface-alt); color:var(--text); border:1px solid var(--border);'; ?>"
                                               title="Configurar funciones habilitadas para este usuario">
                                                Permisos<?php echo $permTotalFila > 0 && $permActivosFila < $permTotalFila ? ' (' . $permActivosFila . '/' . $permTotalFila . ')' : ''; ?>
                                            </a>
                                        <?php endif; ?>
                                        <?php if ($uidFila !== (int)$_SESSION['usuario_id']): ?>
                                            <form method="POST" action="../directivo/cambiar_estado_usuario.php" style="display:inline;" onsubmit="return confirm('<?php echo (int)$usuario['activo'] === 1 ? '¿Desactivar este usuario?' : '¿Activar / desbloquear este usuario?'; ?>');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="id" value="<?php echo $uidFila; ?>">
                                                <input type="hidden" name="estado" value="<?php echo (int)$usuario['activo'] === 1 ? '0' : '1'; ?>">
                                                <?php if ((int)$usuario['activo'] === 1): ?>
                                                    <button type="submit" class="btn-small btn-danger">Desactivar</button>
                                                <?php elseif (($usuario['estado_cuenta'] ?? '') === 'bloqueado'): ?>
                                                    <button type="submit" class="btn-small" style="background:var(--success);">Desbloquear</button>
                                                <?php else: ?>
                                                    <button type="submit" class="btn-small">Activar</button>
                                                <?php endif; ?>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" style="text-align:center; padding:24px;">No se encontraron usuarios con esos filtros.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPaginas > 1): ?>
            <div class="ged-pagination">
                <span>Página <?php echo $pagina; ?> de <?php echo $totalPaginas; ?> (<?php echo $totalRegistros; ?> registros)</span>
                <div class="ged-pagination-links">
                    <?php if ($pagina > 1): ?>
                        <a class="ged-page-btn" href="<?php echo htmlspecialchars(buildAdminUsersPageUrl($pagina - 1, $busqueda, $filtroRol, $filtroEstado, $verTodos), ENT_QUOTES, 'UTF-8'); ?>">← Anterior</a>
                    <?php endif; ?>
                    <?php for ($p = max(1, $pagina - 2); $p <= min($totalPaginas, $pagina + 2); $p++): ?>
                        <a class="ged-page-btn <?php echo $p === $pagina ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(buildAdminUsersPageUrl($p, $busqueda, $filtroRol, $filtroEstado, $verTodos), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $p; ?></a>
                    <?php endfor; ?>
                    <?php if ($pagina < $totalPaginas): ?>
                        <a class="ged-page-btn" href="<?php echo htmlspecialchars(buildAdminUsersPageUrl($pagina + 1, $busqueda, $filtroRol, $filtroEstado, $verTodos), ENT_QUOTES, 'UTF-8'); ?>">Siguiente →</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
</body>
</html>
