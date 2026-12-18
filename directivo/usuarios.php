<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/config_institucional_helper.php");
require_once("../includes/permisos_helper.php");

/*
 * Administradores y Directivos pueden gestionar usuarios.
 */
protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'usuarios');

$rolActual = $_SESSION["rol"];
$cfgInst = obtenerConfigInstitucional($conn);


/*
 * Obtener filtros enviados por GET.
 */
$busqueda = trim($_GET["buscar"] ?? "");
$filtroRol = trim($_GET["rol"] ?? "");
$filtroEstado = trim($_GET["estado"] ?? "");
$verTodos = isset($_GET["ver_todos"]) && $_GET["ver_todos"] === "1";
$pagina = max(1, (int)($_GET["page"] ?? 1));
$porPagina = 25;

$resTotDirU = mysqli_query($conn, "SELECT COUNT(*) AS total FROM usuarios");
$totalUsuariosSistema = $resTotDirU ? (int)(mysqli_fetch_assoc($resTotDirU)["total"] ?? 0) : 0;

$debeCargarUsuarios = ($busqueda !== "" || $filtroRol !== "" || $filtroEstado !== "" || $verTodos || isset($_GET["page"]) || isset($_GET["ok"]));

$totalRegistros = 0;
$totalPaginas = 1;
$resultado = null;

if ($debeCargarUsuarios) {
    $whereSql = " WHERE 1 = 1 ";
    $parametros = [];
    $tipos = "";

    if ($busqueda !== "") {
        $whereSql .= " AND (u.username LIKE ? OR u.nombre LIKE ? OR u.apellido LIKE ? OR u.dni LIKE ?) ";
        $textoBusqueda = "%" . $busqueda . "%";
        array_push($parametros, $textoBusqueda, $textoBusqueda, $textoBusqueda, $textoBusqueda);
        $tipos .= "ssss";
    }
    if ($filtroRol !== "") {
        $whereSql .= " AND r.nombre = ? ";
        $parametros[] = $filtroRol;
        $tipos .= "s";
    }
    if ($filtroEstado === "1") {
        $whereSql .= " AND u.activo = 1 AND u.estado_cuenta = 'activo' ";
    } elseif ($filtroEstado === "0") {
        $whereSql .= " AND u.activo = 0 AND u.estado_cuenta <> 'bloqueado' ";
    } elseif ($filtroEstado === "bloqueado") {
        $whereSql .= " AND u.estado_cuenta = 'bloqueado' ";
    }

    $stmtCount = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM usuarios u INNER JOIN roles r ON u.rol_id = r.id" . $whereSql);
    if ($stmtCount && count($parametros) > 0) {
        mysqli_stmt_bind_param($stmtCount, $tipos, ...$parametros);
    }
    mysqli_stmt_execute($stmtCount);
    $totalRegistros = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCount))["total"] ?? 0);
    mysqli_stmt_close($stmtCount);

    $totalPaginas = max(1, (int)ceil($totalRegistros / $porPagina));
    if ($pagina > $totalPaginas) {
        $pagina = $totalPaginas;
    }
    $offset = ($pagina - 1) * $porPagina;

    $sql = "
        SELECT
            u.id, u.username, u.email, u.nombre, u.apellido, u.dni, u.activo, u.estado_cuenta,
            r.nombre AS rol
        FROM usuarios u
        INNER JOIN roles r ON u.rol_id = r.id
        $whereSql
        ORDER BY u.id DESC
        LIMIT ? OFFSET ?
    ";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        gedeconMostrarError('Error interno', 'Error al preparar la consulta de usuarios.', 500);
    }
    $paramsPag = array_merge($parametros, [$porPagina, $offset]);
    $tiposPag = $tipos . "ii";
    mysqli_stmt_bind_param($stmt, $tiposPag, ...$paramsPag);
    mysqli_stmt_execute($stmt);
    $resultado = mysqli_stmt_get_result($stmt);
}


/*
 * Obtener roles para el filtro.
 */
$roles = mysqli_query(
    $conn,
    "SELECT id, nombre
     FROM roles
     ORDER BY nombre"
);


/*
 * Mensaje después de crear/modificar un usuario.
 */
$mensaje = "";
$tipo_mensaje = "";

if (isset($_GET["ok"])) {

    if ($_GET["ok"] == "1") {

        $mensaje = "Usuario creado correctamente.";
        $tipo_mensaje = "success";

    } elseif ($_GET["ok"] == "2") {

        $mensaje = "Usuario actualizado correctamente.";
        $tipo_mensaje = "success";

    } elseif ($_GET["ok"] == "3") {

        $mensaje = "Estado del usuario actualizado.";
        $tipo_mensaje = "success";
    }
}

?>

<!DOCTYPE html>
<html lang="es">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Gestión de Usuarios</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261218a"
    >

    <link
        rel="stylesheet"
        href="../css/usuarios.css?v=20261218a"
    >

</head>

<body>

<div class="container">


    <?php

    /*
     * Cada rol utiliza su propio menú lateral.
     */
    if ($rolActual === "Administrador") {

        include("../includes/sidebar_admin.php");

    } else {

        include("../includes/sidebar_directivo.php");

    }

    ?>


    <div class="main">

        <div class="page-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
            <div>
                <h1>Gestión de Usuarios</h1>
                <p>Buscá y administrá las cuentas del establecimiento.</p>
            </div>
            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <a href="crear_usuario.php" class="btn">+ Crear Usuario</a>
            </div>
        </div>


        <?php if ($mensaje): ?>

            <div class="alert-<?php echo htmlspecialchars($tipo_mensaje); ?>">

                <?php
                echo htmlspecialchars(
                    $mensaje,
                    ENT_QUOTES,
                    "UTF-8"
                );
                ?>

            </div>

        <?php endif; ?>

        <?php if (isset($_GET['err']) && $_GET['err'] === 'dependencias'): ?>
            <div class="alert-error">
                <?php echo htmlspecialchars(trim($_GET['motivo'] ?? 'No se puede dar de baja al usuario porque tiene dependencias activas.'), ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>


        <!--
            Filtros de búsqueda.
        -->

        <div class="filter-box">

            <form method="GET">

                <div class="filter-grid">


                    <div>

                        <label>Buscar</label>

                        <input
                            type="text"
                            name="buscar"
                            placeholder="Usuario, nombre, apellido o DNI"
                            value="<?php echo htmlspecialchars(
                                $busqueda,
                                ENT_QUOTES,
                                "UTF-8"
                            ); ?>"
                        >

                    </div>


                    <div>

                        <label>Rol</label>

                        <select name="rol">

                            <option value="">
                                Todos los roles
                            </option>

                            <?php while (
                                $rol = mysqli_fetch_assoc($roles)
                            ): ?>

                                <option
                                    value="<?php echo htmlspecialchars(
                                        $rol["nombre"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    ); ?>"
                                    <?php
                                    if (
                                        $filtroRol ===
                                        $rol["nombre"]
                                    ) {
                                        echo "selected";
                                    }
                                    ?>
                                >

                                    <?php
                                    echo htmlspecialchars(
                                        $rol["nombre"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </option>

                            <?php endwhile; ?>

                        </select>

                    </div>


                    <div>

                        <label>Estado</label>

                        <select name="estado">

                            <option value="">
                                Todos
                            </option>

                            <option
                                value="1"
                                <?php
                                if ($filtroEstado === "1") {
                                    echo "selected";
                                }
                                ?>
                            >
                                Activos
                            </option>

                            <option
                                value="bloqueado"
                                <?php
                                if ($filtroEstado === "bloqueado") {
                                    echo "selected";
                                }
                                ?>
                            >
                                Bloqueados (<?php echo htmlspecialchars(formatearNumeroFalta((float)$cfgInst['alerta_nivel_3_faltas']), ENT_QUOTES, 'UTF-8'); ?> faltas)
                            </option>

                            <option
                                value="0"
                                <?php
                                if ($filtroEstado === "0") {
                                    echo "selected";
                                }
                                ?>
                            >
                                Inactivos / Baja
                            </option>

                        </select>

                    </div>


                    <div class="filter-buttons">

                        <button
                            type="submit"
                            class="btn"
                        >
                            Buscar
                        </button>

                        <a
                            href="usuarios.php?ver_todos=1"
                            class="btn-secondary"
                        >
                            Ver todos
                        </a>

                        <?php if ($debeCargarUsuarios): ?>
                            <a
                                href="usuarios.php"
                                class="btn-secondary"
                            >
                                Limpiar
                            </a>
                        <?php endif; ?>

                    </div>


                </div>

            </form>

        </div>


        <br>

        <?php if (!$debeCargarUsuarios): ?>
            <div class="card" style="text-align:center; padding:34px 20px;">
                <p style="margin:0 0 14px; color:var(--muted); font-size:0.95rem;">
                    Usá el buscador por <strong>usuario, nombre o DNI</strong> o elegí un rol para consultar las cuentas registradas.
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


                <?php if (mysqli_num_rows($resultado) > 0): ?>


                    <?php while (
                        $usuario = mysqli_fetch_assoc($resultado)
                    ):
                        $uidFilaDir = (int)$usuario["id"];
                    ?>


                        <tr>


                            <td>
                                <div class="cell-primary-line"><?php echo htmlspecialchars($usuario["username"], ENT_QUOTES, "UTF-8"); ?></div>
                                <div class="cell-secondary-line">#<?php echo $uidFilaDir; ?></div>
                            </td>


                            <td>
                                <div class="cell-primary-line"><?php echo htmlspecialchars($usuario["apellido"] . ", " . $usuario["nombre"], ENT_QUOTES, "UTF-8"); ?></div>
                                <div class="cell-secondary-line"><?php echo htmlspecialchars($usuario["email"], ENT_QUOTES, "UTF-8"); ?></div>
                            </td>


                            <td>
                                <?php echo htmlspecialchars($usuario["dni"], ENT_QUOTES, "UTF-8"); ?>
                            </td>


                            <td>
                                <span class="<?php echo getBadgeClass($usuario["rol"]); ?>">
                                    <?php echo htmlspecialchars($usuario["rol"], ENT_QUOTES, "UTF-8"); ?>
                                </span>
                            </td>


                            <td>
                                <?php if (($usuario["estado_cuenta"] ?? "") === "bloqueado"): ?>
                                    <span class="badge-inactivo">Bloqueado</span>
                                <?php elseif ($usuario["activo"]): ?>
                                    <span class="badge-activo">Activo</span>
                                <?php else: ?>
                                    <span class="badge-inactivo">Inactivo</span>
                                <?php endif; ?>
                            </td>


                            <td>
                                <?php
                                $puedeGestionarFila = !(
                                    $rolActual === "Directivo" &&
                                    $usuario["rol"] === "Administrador"
                                );
                                $miUsuarioId = (int)($_SESSION["usuario_id"] ?? $_SESSION["id"] ?? 0);
                                ?>
                                <?php if ($puedeGestionarFila): ?>
                                    <div class="acciones-wrap">
                                        <a href="editar_usuario.php?id=<?php echo $uidFilaDir; ?>" class="btn-small">Editar</a>
                                        <?php if ($uidFilaDir !== $miUsuarioId): ?>
                                            <form method="POST" action="cambiar_estado_usuario.php" style="display:inline;" onsubmit="return confirm('<?php echo $usuario["activo"] ? '¿Desactivar este usuario?' : '¿Activar / desbloquear este usuario?'; ?>');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="id" value="<?php echo $uidFilaDir; ?>">
                                                <input type="hidden" name="estado" value="<?php echo $usuario["activo"] ? '0' : '1'; ?>">
                                                <?php if ($usuario["activo"]): ?>
                                                    <button type="submit" class="btn-small btn-danger">Desactivar</button>
                                                <?php elseif (($usuario["estado_cuenta"] ?? "") === "bloqueado"): ?>
                                                    <button type="submit" class="btn-small" style="background:var(--success);">Desbloquear</button>
                                                <?php else: ?>
                                                    <button type="submit" class="btn-small">Activar</button>
                                                <?php endif; ?>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php else: ?>
                                    <span style="color:var(--muted); font-size:12px;">Protegido</span>
                                <?php endif; ?>
                            </td>


                        </tr>


                    <?php endwhile; ?>


                <?php else: ?>


                    <tr>

                        <td
                            colspan="6"
                            style="text-align:center;"
                        >
                            No se encontraron usuarios.
                        </td>

                    </tr>


                <?php endif; ?>


                </tbody>

            </table>

        </div>

        <?php if ($totalPaginas > 1): ?>
            <div class="ged-pagination">
                <span>Página <?php echo $pagina; ?> de <?php echo $totalPaginas; ?> (<?php echo $totalRegistros; ?> usuarios)</span>
                <div class="ged-pagination-links">
                    <?php
                    $mkUserUrl = fn($p) => '?' . http_build_query(array_filter([
                        'buscar' => $busqueda,
                        'rol' => $filtroRol,
                        'estado' => $filtroEstado,
                        'ver_todos' => $verTodos ? '1' : null,
                        'page' => $p,
                    ], static fn($v) => $v !== null));
                    if ($pagina > 1): ?>
                        <a class="ged-page-btn" href="<?php echo htmlspecialchars($mkUserUrl($pagina - 1), ENT_QUOTES, 'UTF-8'); ?>">← Anterior</a>
                    <?php endif;
                    for ($p = max(1, $pagina - 2); $p <= min($totalPaginas, $pagina + 2); $p++): ?>
                        <a class="ged-page-btn <?php echo $p === $pagina ? 'active' : ''; ?>" href="<?php echo htmlspecialchars($mkUserUrl($p), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $p; ?></a>
                    <?php endfor;
                    if ($pagina < $totalPaginas): ?>
                        <a class="ged-page-btn" href="<?php echo htmlspecialchars($mkUserUrl($pagina + 1), ENT_QUOTES, 'UTF-8'); ?>">Siguiente →</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        <?php endif; ?>


    </div>

</div>

</body>

</html>


<?php

/*
 * Función utilizada para asignar una clase CSS
 * según el rol del usuario.
 */
function getBadgeClass($rol)
{
    $rolLower = strtolower($rol);

    return "badge-" . $rolLower;
}

?>