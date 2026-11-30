<?php

require_once("../auth.php");
require_once("../conexion.php");

protegerRol(["Administrador", "Directivo"]);

$rolActual = $_SESSION["rol"];


/*
 * Filtros
 */
$usuarioFiltro = (int)($_GET["usuario_id"] ?? 0);
$tablaFiltro = trim($_GET["tabla"] ?? "");
$accionFiltro = trim($_GET["accion"] ?? "");


/*
 * Consulta principal
 */
$sql = "
    SELECT
        l.id,
        l.usuario_id,
        l.accion,
        l.tabla_afectada,
        l.registro_id,
        l.valor_anterior,
        l.valor_nuevo,
        l.detalles,
        l.fecha_hora,
        l.ip_address,
        u.username,
        u.nombre,
        u.apellido,
        r.nombre AS rol
    FROM logs_auditoria l
    LEFT JOIN usuarios u
        ON u.id = l.usuario_id
    LEFT JOIN roles r
        ON r.id = u.rol_id
    WHERE 1 = 1
";

$parametros = [];
$tipos = "";


/*
 * Filtro por usuario
 */
if ($usuarioFiltro > 0) {

    $sql .= " AND l.usuario_id = ? ";

    $parametros[] = $usuarioFiltro;
    $tipos .= "i";
}


/*
 * Filtro por tabla
 */
if ($tablaFiltro !== "") {

    $sql .= " AND l.tabla_afectada = ? ";

    $parametros[] = $tablaFiltro;
    $tipos .= "s";
}


/*
 * Filtro por acción
 */
if ($accionFiltro !== "") {

    $sql .= " AND l.accion LIKE ? ";

    $accionBusqueda = "%" . $accionFiltro . "%";

    $parametros[] = $accionBusqueda;
    $tipos .= "s";
}


$sql .= " ORDER BY l.fecha_hora DESC LIMIT 200";


$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    die("Error al preparar la consulta de auditoría.");
}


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
 * Obtener usuarios para el filtro
 */
$usuarios = mysqli_query(
    $conn,
    "
    SELECT
        u.id,
        u.nombre,
        u.apellido,
        u.username
    FROM usuarios u
    ORDER BY u.apellido, u.nombre
    "
);


/*
 * Obtener tablas que aparecen en los logs
 */
$tablas = mysqli_query(
    $conn,
    "
    SELECT DISTINCT tabla_afectada
    FROM logs_auditoria
    WHERE tabla_afectada IS NOT NULL
      AND tabla_afectada <> ''
    ORDER BY tabla_afectada
    "
);

?>

<!DOCTYPE html>
<html lang="es">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Auditoría</title>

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

    if ($rolActual === "Administrador") {

        include("../includes/sidebar_admin.php");

    } else {

        include("../includes/sidebar_directivo.php");

    }

    ?>


    <div class="main">

        <h1>Auditoría del Sistema</h1>

        <p>
            Registro de acciones realizadas dentro del sistema.
        </p>

        <br>


        <!-- FILTROS -->

        <div class="filter-box">

            <form method="GET">

                <div class="filter-grid">


                    <div>

                        <label>Usuario</label>

                        <select name="usuario_id">

                            <option value="">
                                Todos los usuarios
                            </option>

                            <?php while (
                                $usuario = mysqli_fetch_assoc($usuarios)
                            ): ?>

                                <option
                                    value="<?php echo (int)$usuario["id"]; ?>"
                                    <?php
                                    if (
                                        $usuarioFiltro ===
                                        (int)$usuario["id"]
                                    ) {
                                        echo "selected";
                                    }
                                    ?>
                                >

                                    <?php

                                    echo htmlspecialchars(
                                        $usuario["apellido"] .
                                        ", " .
                                        $usuario["nombre"] .
                                        " (" .
                                        $usuario["username"] .
                                        ")",
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );

                                    ?>

                                </option>

                            <?php endwhile; ?>

                        </select>

                    </div>


                    <div>

                        <label>Tabla afectada</label>

                        <select name="tabla">

                            <option value="">
                                Todas las tablas
                            </option>

                            <?php while (
                                $tabla = mysqli_fetch_assoc($tablas)
                            ): ?>

                                <option
                                    value="<?php
                                    echo htmlspecialchars(
                                        $tabla["tabla_afectada"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>"
                                    <?php
                                    if (
                                        $tablaFiltro ===
                                        $tabla["tabla_afectada"]
                                    ) {
                                        echo "selected";
                                    }
                                    ?>
                                >

                                    <?php
                                    echo htmlspecialchars(
                                        $tabla["tabla_afectada"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </option>

                            <?php endwhile; ?>

                        </select>

                    </div>


                    <div>

                        <label>Acción</label>

                        <input
                            type="text"
                            name="accion"
                            placeholder="Ej: INSERT, UPDATE, DELETE"
                            value="<?php
                            echo htmlspecialchars(
                                $accionFiltro,
                                ENT_QUOTES,
                                "UTF-8"
                            );
                            ?>"
                        >

                    </div>


                    <div class="filter-buttons">

                        <button
                            type="submit"
                            class="btn"
                        >
                            Buscar
                        </button>

                        <a
                            href="auditoria.php"
                            class="btn-secondary"
                        >
                            Limpiar
                        </a>

                    </div>

                </div>

            </form>

        </div>


        <br>


        <!-- TABLA DE AUDITORÍA -->

        <div class="table-wrapper">

            <table>

                <thead>

                    <tr>

                        <th>ID</th>

                        <th>Fecha</th>

                        <th>Usuario</th>

                        <th>Rol</th>

                        <th>Acción</th>

                        <th>Tabla</th>

                        <th>Registro</th>

                        <th>Detalles</th>

                    </tr>

                </thead>


                <tbody>

                <?php if (
                    mysqli_num_rows($resultado) > 0
                ): ?>


                    <?php while (
                        $log = mysqli_fetch_assoc($resultado)
                    ): ?>

                        <tr>

                            <td>

                                <?php
                                echo (int)$log["id"];
                                ?>

                            </td>


                            <td>

                                <?php

                                echo htmlspecialchars(
                                    date(
                                        "d/m/Y H:i:s",
                                        strtotime(
                                            $log["fecha_hora"]
                                        )
                                    ),
                                    ENT_QUOTES,
                                    "UTF-8"
                                );

                                ?>

                            </td>


                            <td>

                                <?php if (
                                    $log["usuario_id"] !== null
                                ): ?>

                                    <?php

                                    echo htmlspecialchars(
                                        $log["nombre"] .
                                        " " .
                                        $log["apellido"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );

                                    ?>

                                    <br>

                                    <small>

                                        <?php

                                        echo htmlspecialchars(
                                            $log["username"],
                                            ENT_QUOTES,
                                            "UTF-8"
                                        );

                                        ?>

                                    </small>

                                <?php else: ?>

                                    Sistema

                                <?php endif; ?>

                            </td>


                            <td>

                                <?php

                                echo htmlspecialchars(
                                    $log["rol"] ?? "-",
                                    ENT_QUOTES,
                                    "UTF-8"
                                );

                                ?>

                            </td>


                            <td>

                                <strong>

                                    <?php

                                    echo htmlspecialchars(
                                        $log["accion"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );

                                    ?>

                                </strong>

                            </td>


                            <td>

                                <?php

                                echo htmlspecialchars(
                                    $log["tabla_afectada"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );

                                ?>

                            </td>


                            <td>

                                <?php

                                echo $log["registro_id"] !== null
                                    ? (int)$log["registro_id"]
                                    : "-";

                                ?>

                            </td>


                            <td>

                                <?php

                                echo htmlspecialchars(
                                    $log["detalles"] ?? "-",
                                    ENT_QUOTES,
                                    "UTF-8"
                                );

                                ?>

                            </td>

                        </tr>

                    <?php endwhile; ?>


                <?php else: ?>

                    <tr>

                        <td
                            colspan="8"
                            style="text-align:center;"
                        >

                            No existen registros de auditoría.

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