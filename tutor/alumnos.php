<?php

require_once("../auth.php");
require_once("../conexion.php");

/*
 * Solo los usuarios con rol Tutor pueden acceder.
 */
protegerRol(["Tutor"]);

$usuario_id = (int)$_SESSION["usuario_id"];

$mensaje = "";
$alumnos = [];


/*
 * Obtener el ID del tutor correspondiente
 * al usuario que inició sesión.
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
 * Obtener los alumnos vinculados al tutor.
 *
 * alumno_tutor conecta:
 *
 * alumno_id -> alumnos.id
 * tutor_id  -> tutores.id
 *
 * El curso actual se obtiene mediante alumno_curso.
 */
$sql = "
    SELECT
        a.id AS alumno_id,
        u.nombre,
        u.apellido,
        u.dni,
        a.legajo,
        a.fecha_nacimiento,
        a.estado,
        at.parentesco,
        at.autorizado_retiro,
        at.es_principal,

        c.anio,
        c.division,
        c.especialidad,
        c.ciclo_lectivo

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

    WHERE at.tutor_id = ?

    ORDER BY
        at.es_principal DESC,
        u.apellido ASC,
        u.nombre ASC
";


$stmt = mysqli_prepare($conn, $sql);

if (!$stmt) {
    die("Error al preparar la consulta de alumnos.");
}

mysqli_stmt_bind_param(
    $stmt,
    "i",
    $tutor_id
);

mysqli_stmt_execute($stmt);

$resultadoAlumnos = mysqli_stmt_get_result($stmt);


while ($alumno = mysqli_fetch_assoc($resultadoAlumnos)) {
    $alumnos[] = $alumno;
}

mysqli_stmt_close($stmt);

?>

<!DOCTYPE html>
<html lang="es">

<head>

    <meta charset="UTF-8">

    <meta
        name="viewport"
        content="width=device-width, initial-scale=1.0"
    >

    <title>Mis Alumnos</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261130b"
    >

    <style>

        .alumnos-container {
            max-width: 1100px;
            margin: 0 auto;
        }

        .alumnos-header {
            margin-bottom: 25px;
        }

        .alumnos-header h1 {
            margin-bottom: 8px;
        }

        .alumnos-header p {
            color: #666;
            margin: 0;
        }

        .alumno-card {
            background: #fff;
            border-radius: 10px;
            padding: 22px;
            margin-bottom: 18px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .alumno-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            margin-bottom: 18px;
        }

        .alumno-nombre {
            margin: 0;
            font-size: 21px;
        }

        .alumno-legajo {
            color: #666;
            font-size: 14px;
            margin-top: 5px;
        }

        .badge-principal {
            background: #e8f0fe;
            color: #2457a6;
            padding: 6px 10px;
            border-radius: 15px;
            font-size: 13px;
            white-space: nowrap;
        }

        .datos-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 15px;
        }

        .dato {
            background: #f7f7f7;
            padding: 12px;
            border-radius: 7px;
        }

        .dato-label {
            display: block;
            font-size: 12px;
            color: #777;
            margin-bottom: 4px;
        }

        .dato-valor {
            font-weight: 500;
        }

        .sin-alumnos {
            background: #fff;
            padding: 30px;
            border-radius: 10px;
            text-align: center;
            color: #666;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        @media (max-width: 800px) {

            .datos-grid {
                grid-template-columns: 1fr 1fr;
            }

        }

        @media (max-width: 550px) {

            .datos-grid {
                grid-template-columns: 1fr;
            }

            .alumno-header {
                flex-direction: column;
                align-items: flex-start;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <?php include("../includes/sidebar_tutor.php"); ?>


    <div class="main">

        <div class="alumnos-container">

            <div class="alumnos-header">

                <h1>Mis Alumnos</h1>

                <p>
                    Alumnos vinculados a su cuenta de tutor.
                </p>

            </div>


            <?php if (count($alumnos) === 0): ?>

                <div class="sin-alumnos">

                    <h3>No tiene alumnos vinculados</h3>

                    <p>
                        Actualmente no hay alumnos asociados
                        a su cuenta.
                    </p>

                </div>


            <?php else: ?>


                <?php foreach ($alumnos as $alumno): ?>

                    <div class="alumno-card">


                        <div class="alumno-header">

                            <div>

                                <h2 class="alumno-nombre">

                                    <?php
                                    echo htmlspecialchars(
                                        $alumno["apellido"] .
                                        ", " .
                                        $alumno["nombre"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </h2>


                                <div class="alumno-legajo">

                                    Legajo:

                                    <?php
                                    echo htmlspecialchars(
                                        $alumno["legajo"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </div>

                            </div>


                            <?php if ((int)$alumno["es_principal"] === 1): ?>

                                <span class="badge-principal">
                                    Tutor principal
                                </span>

                            <?php endif; ?>

                        </div>


                        <div class="datos-grid">


                            <div class="dato">

                                <span class="dato-label">
                                    DNI
                                </span>

                                <span class="dato-valor">

                                    <?php
                                    echo htmlspecialchars(
                                        $alumno["dni"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </span>

                            </div>


                            <div class="dato">

                                <span class="dato-label">
                                    Parentesco
                                </span>

                                <span class="dato-valor">

                                    <?php
                                    echo htmlspecialchars(
                                        $alumno["parentesco"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </span>

                            </div>


                            <div class="dato">

                                <span class="dato-label">
                                    Estado
                                </span>

                                <span class="dato-valor">

                                    <?php
                                    echo htmlspecialchars(
                                        $alumno["estado"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </span>

                            </div>


                            <div class="dato">

                                <span class="dato-label">
                                    Curso
                                </span>

                                <span class="dato-valor">

                                    <?php if ($alumno["anio"] !== null): ?>

                                        <?php
                                        echo (int)$alumno["anio"];
                                        ?>°<?php
                                        echo (int)$alumno["division"];
                                        ?>

                                    <?php else: ?>

                                        Sin curso asignado

                                    <?php endif; ?>

                                </span>

                            </div>


                            <div class="dato">

                                <span class="dato-label">
                                    Especialidad
                                </span>

                                <span class="dato-valor">

                                    <?php

                                    if (
                                        $alumno["especialidad"] !== null &&
                                        $alumno["especialidad"] !== ""
                                    ) {

                                        echo htmlspecialchars(
                                            $alumno["especialidad"],
                                            ENT_QUOTES,
                                            "UTF-8"
                                        );

                                    } else {

                                        echo "No especificada";

                                    }

                                    ?>

                                </span>

                            </div>


                            <div class="dato">

                                <span class="dato-label">
                                    Retiro autorizado
                                </span>

                                <span class="dato-valor">

                                    <?php if ((int)$alumno["autorizado_retiro"] === 1): ?>

                                        Sí

                                    <?php else: ?>

                                        No

                                    <?php endif; ?>

                                </span>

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