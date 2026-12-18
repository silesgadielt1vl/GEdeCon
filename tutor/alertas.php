<?php

require_once("../auth.php");
require_once("../conexion.php");

/*
 * Solo los usuarios con rol Tutor pueden acceder.
 */
protegerRol(["Tutor"]);

$usuario_id = (int)$_SESSION["usuario_id"];


/*
 * Obtener el ID del tutor.
 */
$stmt = mysqli_prepare(
    $conn,
    "SELECT id
     FROM tutores
     WHERE usuario_id = ?
     LIMIT 1"
);

if (!$stmt) {
    gedeconMostrarError('Error interno', 'Error al preparar la consulta del tutor.', 500);
}

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $usuario_id
);

mysqli_stmt_execute($stmt);

$resultadoTutor = mysqli_stmt_get_result($stmt);

if (mysqli_num_rows($resultadoTutor) === 0) {

    mysqli_stmt_close($stmt);

    gedeconMostrarError('Perfil no encontrado', 'No se encontró el registro de tutor asociado a este usuario.', 404);
}

$tutor = mysqli_fetch_assoc($resultadoTutor);

$tutor_id = (int)$tutor["id"];

mysqli_stmt_close($stmt);


/*
 * Contadores livianos y carga bajo demanda de alertas del tutor.
 */
$buscarAlertaTut = trim($_GET["buscar"] ?? "");
$estadoAlertaTut = trim($_GET["estado"] ?? "");
if (!in_array($estadoAlertaTut, ["", "pendiente", "notificada", "todas"], true)) {
    $estadoAlertaTut = "";
}
$debeCargarAlertasTut = ($buscarAlertaTut !== "" || $estadoAlertaTut !== "");

$total_alertas = 0;
$alertas_pendientes = 0;
$alertas_notificadas = 0;

$stmtCntT = mysqli_prepare(
    $conn,
    "SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN aa.notificado = 0 THEN 1 ELSE 0 END) AS pendientes,
        SUM(CASE WHEN aa.notificado = 1 THEN 1 ELSE 0 END) AS notificadas
     FROM alertas_asistencia aa
     INNER JOIN alumno_tutor at ON at.alumno_id = aa.alumno_id
     WHERE at.tutor_id = ?"
);
if ($stmtCntT) {
    mysqli_stmt_bind_param($stmtCntT, "i", $tutor_id);
    mysqli_stmt_execute($stmtCntT);
    $rCT = mysqli_stmt_get_result($stmtCntT);
    if ($rCT && ($rowCT = mysqli_fetch_assoc($rCT))) {
        $total_alertas = (int)($rowCT["total"] ?? 0);
        $alertas_pendientes = (int)($rowCT["pendientes"] ?? 0);
        $alertas_notificadas = (int)($rowCT["notificadas"] ?? 0);
    }
    mysqli_stmt_close($stmtCntT);
}

$alertas = [];
if ($debeCargarAlertasTut) {
    $whereAT = " WHERE at.tutor_id = ? ";
    $typesAT = "i";
    $paramsAT = [$tutor_id];
    if ($estadoAlertaTut === "pendiente") {
        $whereAT .= " AND aa.notificado = 0 ";
    } elseif ($estadoAlertaTut === "notificada") {
        $whereAT .= " AND aa.notificado = 1 ";
    }
    if ($buscarAlertaTut !== "") {
        $whereAT .= " AND (u.nombre LIKE ? OR u.apellido LIKE ? OR aa.nivel_alerta LIKE ? OR aa.mensaje LIKE ?) ";
        $likeAT = "%" . $buscarAlertaTut . "%";
        array_push($paramsAT, $likeAT, $likeAT, $likeAT, $likeAT);
        $typesAT .= "ssss";
    }

    $sql = "
        SELECT
            aa.id,
            aa.alumno_id,
            aa.faltas_acumuladas,
            aa.nivel_alerta,
            aa.fecha_generacion,
            aa.notificado,
            aa.fecha_notificacion,
            aa.mensaje,
            u.nombre,
            u.apellido,
            a.legajo
        FROM alertas_asistencia aa
        INNER JOIN alumnos a ON a.id = aa.alumno_id
        INNER JOIN usuarios u ON u.id = a.usuario_id
        INNER JOIN alumno_tutor at ON at.alumno_id = aa.alumno_id
        $whereAT
        ORDER BY
            aa.notificado ASC,
            aa.fecha_generacion DESC
        LIMIT 40
    ";

    $stmt = mysqli_prepare($conn, $sql);
    if ($stmt) {
        mysqli_stmt_bind_param($stmt, $typesAT, ...$paramsAT);
        mysqli_stmt_execute($stmt);
        $resultadoAlertas = mysqli_stmt_get_result($stmt);
        while ($alerta = mysqli_fetch_assoc($resultadoAlertas)) {
            $alertas[] = $alerta;
        }
        mysqli_stmt_close($stmt);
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

    <title>Alertas de Asistencia</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261218a"
    >

    <style>

        .alertas-container {
            max-width: 1100px;
            margin: 0 auto;
        }

        .page-header {
            margin-bottom: 25px;
        }

        .page-header h1 {
            margin-bottom: 8px;
        }

        .page-header p {
            color: #666;
            margin: 0;
        }

        .resumen-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin-bottom: 25px;
        }

        .resumen-card {
            background: #fff;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .resumen-titulo {
            color: #777;
            font-size: 13px;
            margin-bottom: 8px;
        }

        .resumen-valor {
            font-size: 28px;
            font-weight: bold;
        }

        .alerta-card {
            background: #fff;
            border-radius: 10px;
            padding: 22px;
            margin-bottom: 18px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            border-left: 5px solid #d9534f;
        }

        .alerta-card.notificada {
            border-left-color: #777;
        }

        .alerta-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 15px;
            margin-bottom: 15px;
        }

        .alerta-alumno {
            margin: 0 0 5px 0;
            font-size: 20px;
        }

        .badge {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 15px;
            font-size: 12px;
            font-weight: 600;
            white-space: nowrap;
        }

        .badge-pendiente {
            background: #fff0f0;
            color: #c62828;
        }

        .badge-notificada {
            background: #eeeeee;
            color: #555;
        }

        .alerta-info {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
            margin-bottom: 15px;
        }

        .dato {
            background: #f7f7f7;
            padding: 12px;
            border-radius: 7px;
        }

        .dato-label {
            display: block;
            color: #777;
            font-size: 12px;
            margin-bottom: 4px;
        }

        .dato-valor {
            font-weight: 600;
        }

        .alerta-mensaje {
            background: #f7f7f7;
            border-radius: 7px;
            padding: 14px;
            color: #444;
        }

        .alerta-mensaje strong {
            display: block;
            margin-bottom: 5px;
        }

        .sin-alertas {
            background: #fff;
            padding: 35px;
            border-radius: 10px;
            text-align: center;
            color: #666;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        @media (max-width: 800px) {

            .resumen-grid {
                grid-template-columns: 1fr;
            }

            .alerta-info {
                grid-template-columns: 1fr 1fr;
            }

        }

        @media (max-width: 550px) {

            .alerta-info {
                grid-template-columns: 1fr;
            }

            .alerta-header {
                flex-direction: column;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <?php include("../includes/sidebar_tutor.php"); ?>


    <div class="main">

        <div class="alertas-container">


            <div class="page-header">

                <h1>Alertas de Asistencia</h1>

                <p>
                    Consulte las alertas de asistencia
                    correspondientes a sus alumnos.
                </p>

            </div>


            <!-- RESUMEN -->

            <div class="resumen-grid">


                <div class="resumen-card">

                    <div class="resumen-titulo">
                        Total de alertas
                    </div>

                    <div class="resumen-valor">

                        <?php echo $total_alertas; ?>

                    </div>

                </div>


                <div class="resumen-card">

                    <div class="resumen-titulo">
                        Pendientes
                    </div>

                    <div class="resumen-valor">

                        <?php echo $alertas_pendientes; ?>

                    </div>

                </div>


                <div class="resumen-card">

                    <div class="resumen-titulo">
                        Notificadas
                    </div>

                    <div class="resumen-valor">

                        <?php echo $alertas_notificadas; ?>

                    </div>

                </div>


            </div>


            <!-- FILTROS Y ALERTAS -->
            <div class="filter-box" style="margin-bottom:18px;">
                <form method="GET" class="filter-grid">
                    <div>
                        <label for="buscarAlertaTut">Buscar alumno o nivel</label>
                        <input type="text" id="buscarAlertaTut" name="buscar" placeholder="Nombre, apellido o nivel..." value="<?php echo htmlspecialchars($buscarAlertaTut, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                    </div>
                    <div>
                        <label for="estadoAlertaTut">Estado</label>
                        <select id="estadoAlertaTut" name="estado" style="margin-bottom:0;">
                            <option value="">Seleccionar estado...</option>
                            <option value="pendiente" <?php echo $estadoAlertaTut === "pendiente" ? "selected" : ""; ?>>Pendientes</option>
                            <option value="notificada" <?php echo $estadoAlertaTut === "notificada" ? "selected" : ""; ?>>Notificadas</option>
                            <option value="todas" <?php echo $estadoAlertaTut === "todas" ? "selected" : ""; ?>>Todas</option>
                        </select>
                    </div>
                    <div class="filter-buttons">
                        <button type="submit" class="btn">Buscar</button>
                        <a href="alertas.php?estado=todas" class="btn-secondary">Ver todas</a>
                        <?php if ($debeCargarAlertasTut): ?>
                            <a href="alertas.php" class="btn-secondary">Ocultar</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <?php if (!$debeCargarAlertasTut): ?>
                <div class="sin-alertas">
                    <p style="margin:0 0 12px;">Usá el buscador o elegí un filtro para consultar las alertas de tus alumnos.</p>
                    <a href="alertas.php?estado=todas" class="btn">Ver alertas (<?php echo $total_alertas; ?>)</a>
                </div>
            <?php elseif (count($alertas) === 0): ?>


                <div class="sin-alertas">

                    <h3>No hay alertas de asistencia</h3>

                    <p>
                        No se encontraron alertas con los filtros seleccionados.
                    </p>

                </div>


            <?php else: ?>


                <?php foreach ($alertas as $alerta): ?>


                    <div
                        class="alerta-card <?php
                        echo ((int)$alerta["notificado"] === 1)
                            ? "notificada"
                            : "";
                        ?>"
                    >


                        <div class="alerta-header">

                            <div>

                                <h2 class="alerta-alumno">

                                    <?php
                                    echo htmlspecialchars(
                                        $alerta["apellido"] .
                                        ", " .
                                        $alerta["nombre"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </h2>

                            </div>


                            <?php if (
                                (int)$alerta["notificado"] === 1
                            ): ?>

                                <span class="badge badge-notificada">
                                    Notificada
                                </span>

                            <?php else: ?>

                                <span class="badge badge-pendiente">
                                    Pendiente
                                </span>

                            <?php endif; ?>


                        </div>


                        <div class="alerta-info">


                            <div class="dato">

                                <span class="dato-label">
                                    Nivel de alerta
                                </span>

                                <span class="dato-valor">

                                    <?php
                                    echo htmlspecialchars(
                                        $alerta["nivel_alerta"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </span>

                            </div>


                            <div class="dato">

                                <span class="dato-label">
                                    Faltas acumuladas
                                </span>

                                <span class="dato-valor">

                                    <?php
                                    echo htmlspecialchars(
                                        $alerta["faltas_acumuladas"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </span>

                            </div>


                            <div class="dato">

                                <span class="dato-label">
                                    Fecha de generación
                                </span>

                                <span class="dato-valor">

                                    <?php

                                    echo htmlspecialchars(
                                        date(
                                            "d/m/Y H:i",
                                            strtotime(
                                                $alerta["fecha_generacion"]
                                            )
                                        ),
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );

                                    ?>

                                </span>

                            </div>


                        </div>


                        <?php if (
                            !empty($alerta["mensaje"])
                        ): ?>


                            <div class="alerta-mensaje">

                                <strong>
                                    Mensaje
                                </strong>

                                <?php
                                echo htmlspecialchars(
                                    $alerta["mensaje"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>

                            </div>


                        <?php endif; ?>


                        <?php if (
                            (int)$alerta["notificado"] === 1 &&
                            !empty($alerta["fecha_notificacion"])
                        ): ?>


                            <div
                                style="
                                    margin-top:12px;
                                    color:#777;
                                    font-size:13px;
                                "
                            >

                                Notificada el:

                                <?php

                                echo htmlspecialchars(
                                    date(
                                        "d/m/Y H:i",
                                        strtotime(
                                            $alerta["fecha_notificacion"]
                                        )
                                    ),
                                    ENT_QUOTES,
                                    "UTF-8"
                                );

                                ?>

                            </div>


                        <?php endif; ?>


                    </div>


                <?php endforeach; ?>


            <?php endif; ?>


        </div>

    </div>

</div>

</body>

</html>