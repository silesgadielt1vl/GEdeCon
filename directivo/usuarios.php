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
$pagina = max(1, (int)($_GET["page"] ?? 1));
$porPagina = 25;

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
    die("Error al preparar la consulta.");
}
$paramsPag = array_merge($parametros, [$porPagina, $offset]);
$tiposPag = $tipos . "ii";
mysqli_stmt_bind_param($stmt, $tiposPag, ...$paramsPag);
mysqli_stmt_execute($stmt);
$resultado = mysqli_stmt_get_result($stmt);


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
        href="../css/style.css?v=20261211c"
    >

    <link
        rel="stylesheet"
        href="../css/usuarios.css"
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

        <h1>Gestión de Usuarios</h1>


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


        <br>


        <a
            href="crear_usuario.php"
            class="btn"
        >
            + Crear Usuario
        </a>


        <br>
        <br>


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
                            href="usuarios.php"
                            class="btn-secondary"
                        >
                            Limpiar
                        </a>

                    </div>


                </div>

            </form>

        </div>


        <br>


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


                <?php if (mysqli_num_rows($resultado) > 0): ?>


                    <?php while (
                        $usuario = mysqli_fetch_assoc($resultado)
                    ): ?>


                        <tr>


                            <td>
                                <?php
                                echo (int)$usuario["id"];
                                ?>
                            </td>


                            <td>
                                <?php
                                echo htmlspecialchars(
                                    $usuario["username"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>
                            </td>


                            <td>
                                <?php
                                echo htmlspecialchars(
                                    $usuario["nombre"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>
                            </td>


                            <td>
                                <?php
                                echo htmlspecialchars(
                                    $usuario["apellido"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>
                            </td>


                            <td>
                                <?php
                                echo htmlspecialchars(
                                    $usuario["email"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>
                            </td>


                            <td>
                                <?php
                                echo htmlspecialchars(
                                    $usuario["dni"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>
                            </td>


                            <td>

                                <span
                                    class="<?php
                                    echo getBadgeClass(
                                        $usuario["rol"]
                                    );
                                    ?>"
                                >

                                    <?php
                                    echo htmlspecialchars(
                                        $usuario["rol"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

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
                                ?>

                                <?php if ($puedeGestionarFila): ?>

                                <a
                                    href="editar_usuario.php?id=<?php
                                    echo (int)$usuario["id"];
                                    ?>"
                                    class="btn-small"
                                >
                                    Editar
                                </a>


                                <?php

                                /*
                                 * Un usuario no se elimina.
                                 * Se activa/desactiva para conservar
                                 * su historial dentro del sistema.
                                 */

                                if (
                                    (int)$usuario["id"] !==
                                    (int)$_SESSION["id"]
                                ):

                                ?>

                                    <form method="POST" action="cambiar_estado_usuario.php" style="display:inline;" onsubmit="return confirm('<?php echo $usuario["activo"] ? '¿Desactivar este usuario?' : '¿Activar / desbloquear este usuario?'; ?>');">
                                        <?php echo csrfField(); ?>
                                        <input type="hidden" name="id" value="<?php echo (int)$usuario["id"]; ?>">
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

                                <?php else: ?>
                                    <span style="color:#888; font-size:12px;">Protegido</span>
                                <?php endif; ?>


                            </td>


                        </tr>


                    <?php endwhile; ?>


                <?php else: ?>


                    <tr>

                        <td
                            colspan="9"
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
                    $mkUserUrl = fn($p) => '?' . http_build_query(['buscar' => $busqueda, 'rol' => $filtroRol, 'estado' => $filtroEstado, 'page' => $p]);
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