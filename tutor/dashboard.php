<?php

require_once("../auth.php");
require_once("../conexion.php");

protegerRol(["Tutor"]);

$usuario_id = (int)$_SESSION["usuario_id"];

$nombre = $_SESSION["nombre"] ?? "";
$apellido = $_SESSION["apellido"] ?? "";


/*
 * Buscar el registro del tutor.
 */
$stmt = mysqli_prepare(
    $conn,
    "SELECT id, telefono, direccion
     FROM tutores
     WHERE usuario_id = ?
     LIMIT 1"
);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $usuario_id
);

mysqli_stmt_execute($stmt);

$resultadoTutor = mysqli_stmt_get_result($stmt);

if (mysqli_num_rows($resultadoTutor) === 0) {
    die("No se encontró el registro de tutor asociado a este usuario.");
}

$tutor = mysqli_fetch_assoc($resultadoTutor);

$tutor_id = (int)$tutor["id"];

mysqli_stmt_close($stmt);


/*
 * Obtener los alumnos vinculados al tutor.
 *
 * IMPORTANTE:
 * El curso NO está directamente en alumnos.
 * Se obtiene mediante alumno_curso.
 */
$stmt = mysqli_prepare(
    $conn,
    "SELECT
        a.id AS alumno_id,
        u.nombre,
        u.apellido,
        u.dni,
        a.legajo,
        a.estado,
        at.parentesco,
        at.autorizado_retiro,

        c.id AS curso_id,
        c.anio,
        c.division,
        c.especialidad,
        c.ciclo_lectivo,

        COALESCE(v.registros_asistencia, 0) AS registros_asistencia,
        COALESCE(v.faltas_acumuladas, 0) AS faltas_acumuladas,
        COALESCE(v.ausencias, 0) AS ausencias,
        COALESCE(v.llegadas_tarde, 0) AS llegadas_tarde,
        COALESCE(v.registros_justificados, 0) AS registros_justificados

    FROM alumno_tutor at

    INNER JOIN alumnos a
        ON a.id = at.alumno_id

    INNER JOIN usuarios u
        ON u.id = a.usuario_id

    LEFT JOIN alumno_curso ac
        ON ac.alumno_id = a.id
        AND ac.es_actual = 1

    LEFT JOIN cursos c
        ON c.id = ac.curso_id

    LEFT JOIN vw_resumen_asistencia_alumno v
        ON v.alumno_id = a.id

    WHERE at.tutor_id = ?

    ORDER BY u.apellido, u.nombre"
);

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $tutor_id
);

mysqli_stmt_execute($stmt);

$resultadoAlumnos = mysqli_stmt_get_result($stmt);

$alumnos = [];

while ($fila = mysqli_fetch_assoc($resultadoAlumnos)) {
    $alumnos[] = $fila;
}

mysqli_stmt_close($stmt);


/*
 * Contadores para el resumen.
 */
$totalAlumnos = count($alumnos);
$totalFaltas = 0;
$totalAusencias = 0;
$totalLlegadasTarde = 0;
$totalAlertas = 0;


/*
 * Buscar alertas activas de los alumnos.
 */
$alertas = [];

if ($totalAlumnos > 0) {

    foreach ($alumnos as $alumno) {

        $totalFaltas += (float)$alumno["faltas_acumuladas"];
        $totalAusencias += (int)$alumno["ausencias"];
        $totalLlegadasTarde += (int)$alumno["llegadas_tarde"];


        $stmtAlerta = mysqli_prepare(
            $conn,
            "SELECT
                id,
                faltas_acumuladas,
                nivel_alerta,
                fecha_generacion,
                mensaje,
                notificado
             FROM alertas_asistencia
             WHERE alumno_id = ?
             ORDER BY fecha_generacion DESC
             LIMIT 1"
        );

        mysqli_stmt_bind_param(
            $stmtAlerta,
            "i",
            $alumno["alumno_id"]
        );

        mysqli_stmt_execute($stmtAlerta);

        $resultadoAlerta = mysqli_stmt_get_result($stmtAlerta);

        if (mysqli_num_rows($resultadoAlerta) > 0) {

            $alerta = mysqli_fetch_assoc($resultadoAlerta);

            $alertas[] = [
                "alumno" =>
                    $alumno["apellido"] . ", " . $alumno["nombre"],
                "faltas" =>
                    $alerta["faltas_acumuladas"],
                "nivel" =>
                    $alerta["nivel_alerta"],
                "mensaje" =>
                    $alerta["mensaje"],
                "fecha" =>
                    $alerta["fecha_generacion"]
            ];

            $totalAlertas++;
        }

        mysqli_stmt_close($stmtAlerta);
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

    <title>Panel del Tutor</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261130b"
    >

    <style>

        .dashboard-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 20px;
            margin-bottom: 30px;
        }

        .stat-card {
            background: white;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .stat-card h3 {
            margin: 0 0 10px;
            font-size: 14px;
            color: #666;
        }

        .stat-card p {
            margin: 0;
            font-size: 28px;
            font-weight: bold;
        }

        .section {
            background: white;
            padding: 20px;
            margin-bottom: 25px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .section h2 {
            margin-top: 0;
        }

        .alumno-card {
            border: 1px solid #ddd;
            border-radius: 8px;
            padding: 18px;
            margin-bottom: 15px;
        }

        .alumno-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .alumno-header h3 {
            margin: 0;
        }

        .datos-alumno {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 10px;
            margin-top: 15px;
        }

        .dato {
            background: #f7f7f7;
            padding: 10px;
            border-radius: 6px;
        }

        .dato strong {
            display: block;
            font-size: 12px;
            color: #666;
            margin-bottom: 4px;
        }

        .alerta {
            background: #fff3cd;
            border: 1px solid #ffe08a;
            padding: 15px;
            border-radius: 8px;
            margin-bottom: 10px;
        }

        .sin-datos {
            color: #666;
        }

        @media (max-width: 900px) {

            .dashboard-grid {
                grid-template-columns: repeat(2, 1fr);
            }

            .datos-alumno {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media (max-width: 600px) {

            .dashboard-grid {
                grid-template-columns: 1fr;
            }

            .datos-alumno {
                grid-template-columns: 1fr;
            }
        }

    </style>

</head>

<body>

<div class="container">

    <?php include("../includes/sidebar_tutor.php"); ?>


    <div class="main">

        <h1>
            Bienvenido,
            <?php
            echo htmlspecialchars(
                $nombre . " " . $apellido,
                ENT_QUOTES,
                "UTF-8"
            );
            ?>
        </h1>

        <p>
            Panel del tutor
        </p>


        <!-- RESUMEN -->

        <div class="dashboard-grid">

            <div class="stat-card">

                <h3>Alumnos vinculados</h3>

                <p>
                    <?php echo $totalAlumnos; ?>
                </p>

            </div>


            <div class="stat-card">

                <h3>Faltas acumuladas</h3>

                <p>
                    <?php echo number_format($totalFaltas, 2); ?>
                </p>

            </div>


            <div class="stat-card">

                <h3>Ausencias</h3>

                <p>
                    <?php echo $totalAusencias; ?>
                </p>

            </div>


            <div class="stat-card">

                <h3>Llegadas tarde</h3>

                <p>
                    <?php echo $totalLlegadasTarde; ?>
                </p>

            </div>

        </div>


        <!-- ALERTAS -->

        <div class="section">

            <h2>Alertas de asistencia</h2>

            <?php if (count($alertas) === 0): ?>

                <p class="sin-datos">
                    No hay alertas de asistencia registradas.
                </p>

            <?php else: ?>

                <?php foreach ($alertas as $alerta): ?>

                    <div class="alerta">

                        <strong>
                            <?php
                            echo htmlspecialchars(
                                $alerta["alumno"],
                                ENT_QUOTES,
                                "UTF-8"
                            );
                            ?>
                        </strong>

                        <br>

                        <?php
                        echo htmlspecialchars(
                            $alerta["nivel"],
                            ENT_QUOTES,
                            "UTF-8"
                        );
                        ?>

                        —

                        <?php
                        echo number_format(
                            (float)$alerta["faltas"],
                            2
                        );
                        ?>

                        faltas

                        <?php if (!empty($alerta["mensaje"])): ?>

                            <br>

                            <?php
                            echo htmlspecialchars(
                                $alerta["mensaje"],
                                ENT_QUOTES,
                                "UTF-8"
                            );
                            ?>

                        <?php endif; ?>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        </div>


        <!-- ALUMNOS -->

        <div class="section">

            <h2>Mis alumnos</h2>


            <?php if ($totalAlumnos === 0): ?>

                <p class="sin-datos">
                    No hay alumnos vinculados a este tutor.
                </p>

            <?php else: ?>

                <?php foreach ($alumnos as $alumno): ?>

                    <div class="alumno-card">

                        <div class="alumno-header">

                            <h3>

                                <?php
                                echo htmlspecialchars(
                                    $alumno["apellido"] .
                                    ", " .
                                    $alumno["nombre"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>

                            </h3>

                            <span>

                                <?php
                                echo htmlspecialchars(
                                    $alumno["estado"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>

                            </span>

                        </div>


                        <div class="datos-alumno">


                            <div class="dato">

                                <strong>Legajo</strong>

                                <?php
                                echo htmlspecialchars(
                                    $alumno["legajo"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>

                            </div>


                            <div class="dato">

                                <strong>Curso</strong>

                                <?php if ($alumno["curso_id"] !== null): ?>

                                    <?php
                                    echo (int)$alumno["anio"];
                                    ?>°

                                    <?php
                                    echo (int)$alumno["division"];
                                    ?>

                                    <?php if (!empty($alumno["especialidad"])): ?>

                                        —
                                        <?php
                                        echo htmlspecialchars(
                                            $alumno["especialidad"],
                                            ENT_QUOTES,
                                            "UTF-8"
                                        );
                                        ?>

                                    <?php endif; ?>

                                <?php else: ?>

                                    Sin curso asignado

                                <?php endif; ?>

                            </div>


                            <div class="dato">

                                <strong>Parentesco</strong>

                                <?php
                                echo htmlspecialchars(
                                    $alumno["parentesco"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );
                                ?>

                            </div>


                            <div class="dato">

                                <strong>Faltas acumuladas</strong>

                                <?php
                                echo number_format(
                                    (float)$alumno["faltas_acumuladas"],
                                    2
                                );
                                ?>

                            </div>


                            <div class="dato">

                                <strong>Ausencias</strong>

                                <?php
                                echo (int)$alumno["ausencias"];
                                ?>

                            </div>


                            <div class="dato">

                                <strong>Llegadas tarde</strong>

                                <?php
                                echo (int)$alumno["llegadas_tarde"];
                                ?>

                            </div>


                        </div>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        </div>

    </div>

</div>

</body>

</html>