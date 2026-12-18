<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/permisos_helper.php");
require_once("../includes/fecha_helper.php");

protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'auditoria');

$rolActual = $_SESSION["rol"];


/*
 * Filtros
 */
$usuarioFiltro = (int)($_GET["usuario_id"] ?? 0);
$buscarUsuario = trim((string)($_GET["buscar_usuario"] ?? ""));
$tablaFiltro = trim((string)($_GET["tabla"] ?? ""));
$accionFiltro = trim((string)($_GET["accion"] ?? ""));
$fechaDesde = trim((string)($_GET["fecha_desde"] ?? ""));
$fechaHasta = trim((string)($_GET["fecha_hasta"] ?? ""));
if ($fechaDesde !== "" && !esFechaValida($fechaDesde)) {
    $fechaDesde = "";
}
if ($fechaHasta !== "" && !esFechaValida($fechaHasta)) {
    $fechaHasta = "";
}
if ($fechaDesde !== "" && $fechaHasta !== "" && $fechaHasta < $fechaDesde) {
    $fechaHasta = $fechaDesde;
}
$verTodos = isset($_GET["ver_todos"]) && $_GET["ver_todos"] === "1";
$pagina = max(1, (int)($_GET["page"] ?? 1));
$porPagina = 25;

$resTotAud = mysqli_query($conn, "SELECT COUNT(*) AS total FROM logs_auditoria");
$totalEventosSistema = $resTotAud ? (int)(mysqli_fetch_assoc($resTotAud)['total'] ?? 0) : 0;

$debeCargarAuditoria = ($usuarioFiltro > 0 || $buscarUsuario !== "" || $tablaFiltro !== "" || $accionFiltro !== "" || $fechaDesde !== "" || $fechaHasta !== "" || $verTodos || isset($_GET["page"]));

$totalRegistros = 0;
$totalPaginas = 1;
$resultado = null;

if ($debeCargarAuditoria) {
    $whereSql = " WHERE 1 = 1 ";
    $parametros = [];
    $tipos = "";

    if ($usuarioFiltro > 0) {
        $whereSql .= " AND l.usuario_id = ? ";
        $parametros[] = $usuarioFiltro;
        $tipos .= "i";
    }
    if ($buscarUsuario !== "") {
        $whereSql .= " AND (u.username LIKE ? OR u.nombre LIKE ? OR u.apellido LIKE ? OR CONCAT(u.apellido, ' ', u.nombre) LIKE ?) ";
        $likeU = "%" . $buscarUsuario . "%";
        array_push($parametros, $likeU, $likeU, $likeU, $likeU);
        $tipos .= "ssss";
    }
    if ($tablaFiltro !== "") {
        $whereSql .= " AND l.tabla_afectada = ? ";
        $parametros[] = $tablaFiltro;
        $tipos .= "s";
    }
    if ($accionFiltro !== "") {
        $whereSql .= " AND l.accion LIKE ? ";
        $parametros[] = "%" . $accionFiltro . "%";
        $tipos .= "s";
    }
    if ($fechaDesde !== "") {
        $whereSql .= " AND DATE(l.fecha_hora) >= ? ";
        $parametros[] = $fechaDesde;
        $tipos .= "s";
    }
    if ($fechaHasta !== "") {
        $whereSql .= " AND DATE(l.fecha_hora) <= ? ";
        $parametros[] = $fechaHasta;
        $tipos .= "s";
    }

    $stmtCount = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM logs_auditoria l LEFT JOIN usuarios u ON u.id = l.usuario_id" . $whereSql);
    if ($stmtCount && count($parametros) > 0) {
        mysqli_stmt_bind_param($stmtCount, $tipos, ...$parametros);
    }
    mysqli_stmt_execute($stmtCount);
    $totalRegistros = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCount))['total'] ?? 0);
    mysqli_stmt_close($stmtCount);

    $totalPaginas = max(1, (int)ceil($totalRegistros / $porPagina));
    if ($pagina > $totalPaginas) {
        $pagina = $totalPaginas;
    }
    $offset = ($pagina - 1) * $porPagina;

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
        LEFT JOIN usuarios u ON u.id = l.usuario_id
        LEFT JOIN roles r ON r.id = u.rol_id
        $whereSql
        ORDER BY l.fecha_hora DESC
        LIMIT ? OFFSET ?
    ";

    $stmt = mysqli_prepare($conn, $sql);
    if (!$stmt) {
        gedeconMostrarError('Error interno', 'Error al preparar la consulta de auditoría.', 500);
    }
    $paramsPag = array_merge($parametros, [$porPagina, $offset]);
    $tiposPag = $tipos . "ii";
    mysqli_stmt_bind_param($stmt, $tiposPag, ...$paramsPag);
    mysqli_stmt_execute($stmt);
    $resultado = mysqli_stmt_get_result($stmt);
}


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
                        <label for="audBuscarUsuario">Usuario</label>
                        <input
                            type="text"
                            id="audBuscarUsuario"
                            name="buscar_usuario"
                            placeholder="Usuario, nombre o apellido..."
                            value="<?php echo htmlspecialchars($buscarUsuario, ENT_QUOTES, 'UTF-8'); ?>"
                        >
                    </div>


                    <div>

                        <label for="audTabla">Tabla afectada</label>

                        <select id="audTabla" name="tabla">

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

                        <label for="audAccion">Acción</label>

                        <input
                            type="text"
                            id="audAccion"
                            name="accion"
                            placeholder="Ej: LOGIN, CREAR_USUARIO"
                            value="<?php
                            echo htmlspecialchars(
                                $accionFiltro,
                                ENT_QUOTES,
                                "UTF-8"
                            );
                            ?>"
                        >

                    </div>

                    <div>
                        <label for="audDesde">Desde</label>
                        <input
                            type="date"
                            id="audDesde"
                            name="fecha_desde"
                            min="2020-01-01"
                            max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>"
                            value="<?php echo htmlspecialchars($fechaDesde, ENT_QUOTES, 'UTF-8'); ?>"
                        >
                    </div>

                    <div>
                        <label for="audHasta">Hasta</label>
                        <input
                            type="date"
                            id="audHasta"
                            name="fecha_hasta"
                            min="<?php echo htmlspecialchars($fechaDesde !== '' ? $fechaDesde : '2020-01-01', ENT_QUOTES, 'UTF-8'); ?>"
                            max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>"
                            value="<?php echo htmlspecialchars($fechaHasta, ENT_QUOTES, 'UTF-8'); ?>"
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
                            href="auditoria.php?ver_todos=1"
                            class="btn-secondary"
                        >
                            Ver recientes
                        </a>

                        <?php if ($debeCargarAuditoria): ?>
                            <a
                                href="auditoria.php"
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

        <?php if (!$debeCargarAuditoria): ?>
            <div class="card" style="text-align:center; padding:34px 20px;">
                <p style="margin:0 0 14px; color:var(--muted); font-size:0.95rem;">
                    Filtrá por <strong>usuario, tabla o acción</strong> para consultar el historial de auditoría sin cargar todos los registros de una vez.
                </p>
                <a href="auditoria.php?ver_todos=1" class="btn">Ver eventos recientes (<?php echo $totalEventosSistema; ?> registrados)</a>
            </div>
        <?php else: ?>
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

        <?php if ($totalPaginas > 1): ?>
            <div class="ged-pagination">
                <span>Página <?php echo $pagina; ?> de <?php echo $totalPaginas; ?> (<?php echo $totalRegistros; ?> eventos)</span>
                <div class="ged-pagination-links">
                    <?php
                    $mkAudUrl = fn($p) => '?' . http_build_query(array_filter([
                        'usuario_id' => $usuarioFiltro > 0 ? $usuarioFiltro : null,
                        'buscar_usuario' => $buscarUsuario !== '' ? $buscarUsuario : null,
                        'tabla' => $tablaFiltro !== '' ? $tablaFiltro : null,
                        'accion' => $accionFiltro !== '' ? $accionFiltro : null,
                        'fecha_desde' => $fechaDesde !== '' ? $fechaDesde : null,
                        'fecha_hasta' => $fechaHasta !== '' ? $fechaHasta : null,
                        'ver_todos' => $verTodos ? '1' : null,
                        'page' => $p,
                    ], static fn($v) => $v !== null));
                    if ($pagina > 1): ?>
                        <a class="ged-page-btn" href="<?php echo htmlspecialchars($mkAudUrl($pagina - 1), ENT_QUOTES, 'UTF-8'); ?>">← Anterior</a>
                    <?php endif;
                    for ($p = max(1, $pagina - 2); $p <= min($totalPaginas, $pagina + 2); $p++): ?>
                        <a class="ged-page-btn <?php echo $p === $pagina ? 'active' : ''; ?>" href="<?php echo htmlspecialchars($mkAudUrl($p), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $p; ?></a>
                    <?php endfor;
                    if ($pagina < $totalPaginas): ?>
                        <a class="ged-page-btn" href="<?php echo htmlspecialchars($mkAudUrl($pagina + 1), ENT_QUOTES, 'UTF-8'); ?>">Siguiente →</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        <?php endif; ?>


    </div>

</div>

<script>
(function () {
    var d1 = document.getElementById('audDesde');
    var d2 = document.getElementById('audHasta');
    function syncAudFechas(desdeCambio) {
        if (!d1 || !d2) return;
        d2.setCustomValidity('');
        d2.min = d1.value || '2020-01-01';
        if (desdeCambio && d1.value && d2.value && d2.value < d1.value) {
            d2.value = d1.value;
        } else if (d1.value && d2.value && d2.value < d1.value) {
            d2.setCustomValidity('La fecha Hasta no puede ser anterior a Desde.');
        }
    }
    if (d1) {
        d1.addEventListener('input', function () { syncAudFechas(true); });
        d1.addEventListener('change', function () { syncAudFechas(true); });
    }
    if (d2) {
        d2.addEventListener('input', function () { syncAudFechas(false); });
        d2.addEventListener('change', function () { syncAudFechas(false); });
    }
})();
</script>

</body>

</html>