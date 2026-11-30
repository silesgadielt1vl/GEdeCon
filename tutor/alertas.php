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
    die("Error al preparar la consulta del tutor.");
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

    die("No se encontró el registro de tutor asociado a este usuario.");
}

$tutor = mysqli_fetch_assoc($resultadoTutor);

$tutor_id = (int)$tutor["id"];

mysqli_stmt_close($stmt);


/*
 * Obtener las alertas correspondientes únicamente
 * a los alumnos vinculados con este tutor.
 */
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

    INNER JOIN alumnos a
        ON a.id = aa.alumno_id

    INNER JOIN usuarios u
        ON u.id = a.usuario_id

    INNER JOIN alumno_tutor at
        ON at.alumno_id = aa.alumno_id

    WHERE at.tutor_id = ?

    ORDER BY
        aa.notificado ASC,
        aa.fecha_generacion DESC
";


$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    die("Error al preparar la consulta de alertas.");
}

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $tutor_id
);

mysqli_stmt_execute($stmt);

$resultadoAlertas = mysqli_stmt_get_result($stmt);

$alertas = [];

while ($alerta = mysqli_fetch_assoc($resultadoAlertas)) {
    $alertas[] = $alerta;
}

mysqli_stmt_close($stmt);


/*
 * Contadores.
 */
$total_alertas = count($alertas);
$alertas_pendientes = 0;
$alertas_notificadas = 0;

foreach ($alertas as $alerta) {

    if ((int)$alerta["notificado"] === 1) {

        $alertas_notificadas++;

    } else {

        $alertas_pendientes++;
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
        href="../css/style.css?v=20261130b"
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

        .alerta-legajo {
            color: #777;
            font-size: 14px;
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


            <!-- ALERTAS -->

            <?php if ($total_alertas === 0): ?>


                <div class="sin-alertas">

                    <h3>No hay alertas de asistencia</h3>

                    <p>
                        Actualmente no existen alertas
                        registradas para sus alumnos.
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


                                <div class="alerta-legajo">

                                    Legajo:

                                    <?php
                                    echo htmlspecialchars(
                                        $alerta["legajo"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </div>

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