<?php

require_once("../auth.php");
require_once("../conexion.php");

/*
 * Administradores y Directivos pueden gestionar usuarios.
 */
protegerRol(["Administrador", "Directivo"]);

$rolActual = $_SESSION["rol"];


/*
 * Obtener filtros enviados por GET.
 */
$busqueda = trim($_GET["buscar"] ?? "");
$filtroRol = trim($_GET["rol"] ?? "");
$filtroEstado = trim($_GET["estado"] ?? "");


/*
 * Consulta principal.
 *
 * Usamos una consulta preparada porque los filtros vienen
 * directamente desde el usuario.
 */
$sql = "
    SELECT
        u.id,
        u.username,
        u.email,
        u.nombre,
        u.apellido,
        u.dni,
        u.activo,
        r.nombre AS rol
    FROM usuarios u
    INNER JOIN roles r
        ON u.rol_id = r.id
    WHERE 1 = 1
";

$parametros = [];
$tipos = "";


/*
 * Filtro de búsqueda.
 *
 * Permite buscar por:
 * - usuario
 * - nombre
 * - apellido
 * - DNI
 */
if ($busqueda !== "") {

    $sql .= "
        AND (
            u.username LIKE ?
            OR u.nombre LIKE ?
            OR u.apellido LIKE ?
            OR u.dni LIKE ?
        )
    ";

    $textoBusqueda = "%" . $busqueda . "%";

    $parametros[] = $textoBusqueda;
    $parametros[] = $textoBusqueda;
    $parametros[] = $textoBusqueda;
    $parametros[] = $textoBusqueda;

    $tipos .= "ssss";
}


/*
 * Filtro por rol.
 */
if ($filtroRol !== "") {

    $sql .= " AND r.nombre = ? ";

    $parametros[] = $filtroRol;

    $tipos .= "s";
}


/*
 * Filtro por estado.
 */
if ($filtroEstado !== "") {

    $sql .= " AND u.activo = ? ";

    $estado = (int)$filtroEstado;

    $parametros[] = $estado;

    $tipos .= "i";
}


$sql .= " ORDER BY u.id DESC";


/*
 * Preparar consulta.
 */
$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    die("Error al preparar la consulta.");
}


/*
 * Asociar parámetros solamente si existen.
 */
if (count($parametros) > 0) {

    mysqli_stmt_bind_param(
        $stmt,
        $tipos,
        ...$parametros
    );
}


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
        href="../css/style.css?v=20261130"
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
                                value="0"
                                <?php
                                if ($filtroEstado === "0") {
                                    echo "selected";
                                }
                                ?>
                            >
                                Inactivos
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

                                <?php if ($usuario["activo"]): ?>

                                    <span class="badge-activo">
                                        Activo
                                    </span>

                                <?php else: ?>

                                    <span class="badge-inactivo">
                                        Inactivo
                                    </span>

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

                                    <?php if ($usuario["activo"]): ?>

                                        <a
                                            href="cambiar_estado_usuario.php?id=<?php
                                            echo (int)$usuario["id"];
                                            ?>&estado=0"
                                            class="btn-small btn-danger"
                                            onclick="return confirm('¿Desactivar este usuario?');"
                                        >
                                            Desactivar
                                        </a>

                                    <?php else: ?>

                                        <a
                                            href="cambiar_estado_usuario.php?id=<?php
                                            echo (int)$usuario["id"];
                                            ?>&estado=1"
                                            class="btn-small"
                                        >
                                            Activar
                                        </a>

                                    <?php endif; ?>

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