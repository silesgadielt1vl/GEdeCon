<?php

require_once("../auth.php");
require_once("../conexion.php");

/*
 * Solo los usuarios con rol Tutor pueden acceder.
 */
protegerRol(["Tutor"]);

$usuario_id = (int)$_SESSION["usuario_id"];

$alumno_seleccionado = (int)($_GET["alumno_id"] ?? 0);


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
 * Esto también sirve para comprobar que el alumno
 * seleccionado realmente pertenece a este tutor.
 */
$sqlAlumnos = "
    SELECT
        a.id AS alumno_id,
        u.nombre,
        u.apellido,
        a.legajo
    FROM alumno_tutor at
    INNER JOIN alumnos a
        ON a.id = at.alumno_id
    INNER JOIN usuarios u
        ON u.id = a.usuario_id
    WHERE at.tutor_id = ?
      AND a.estado = 'Activo'
    ORDER BY
        u.apellido ASC,
        u.nombre ASC
";

$stmt = mysqli_prepare($conn, $sqlAlumnos);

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

$alumnos = [];

while ($alumno = mysqli_fetch_assoc($resultadoAlumnos)) {
    $alumnos[] = $alumno;
}

mysqli_stmt_close($stmt);


/*
 * Verificar que el alumno seleccionado
 * pertenezca realmente al tutor.
 */
$alumnoValido = false;

foreach ($alumnos as $alumno) {

    if ((int)$alumno["alumno_id"] === $alumno_seleccionado) {
        $alumnoValido = true;
        break;
    }
}


/*
 * Si se recibió un alumno que no pertenece
 * al tutor, no mostramos información.
 */
if ($alumno_seleccionado > 0 && !$alumnoValido) {
    $alumno_seleccionado = 0;
}


/*
 * Variables para el resumen.
 */
$resumen = null;
$registros = [];


/*
 * Si hay un alumno seleccionado,
 * obtener su resumen de asistencia.
 */
if ($alumno_seleccionado > 0) {

    $stmt = mysqli_prepare(
        $conn,
        "SELECT
            alumno_id,
            nombre,
            apellido,
            legajo,
            registros_asistencia,
            faltas_acumuladas,
            ausencias,
            llegadas_tarde,
            registros_justificados
         FROM vw_resumen_asistencia_alumno
         WHERE alumno_id = ?
         LIMIT 1"
    );

    if (!$stmt) {
        die("Error al preparar el resumen de asistencia.");
    }

    mysqli_stmt_bind_param(
        $stmt,
        "i",
        $alumno_seleccionado
    );

    mysqli_stmt_execute($stmt);

    $resultadoResumen = mysqli_stmt_get_result($stmt);

    if (mysqli_num_rows($resultadoResumen) > 0) {

        $resumen = mysqli_fetch_assoc($resultadoResumen);

    }

    mysqli_stmt_close($stmt);


    /*
     * Obtener detalle de asistencias.
     */
    $sqlRegistros = "
        SELECT
            a.fecha,
            a.hora_catedra,
            a.estado,
            a.valor_falta,
            a.justificada,
            c.anio,
            c.division,
            m.nombre AS materia

        FROM asistencias a

        INNER JOIN cursos c
            ON c.id = a.curso_id

        LEFT JOIN curso_materia cm
            ON cm.id = a.curso_materia_id

        LEFT JOIN materias m
            ON m.id = cm.materia_id

        WHERE a.alumno_id = ?

        ORDER BY
            a.fecha DESC,
            a.hora_catedra DESC
    ";

    $stmt = mysqli_prepare($conn, $sqlRegistros);

    if (!$stmt) {
        die("Error al preparar los registros de asistencia.");
    }

    mysqli_stmt_bind_param(
        $stmt,
        "i",
        $alumno_seleccionado
    );

    mysqli_stmt_execute($stmt);

    $resultadoRegistros = mysqli_stmt_get_result($stmt);

    while ($registro = mysqli_fetch_assoc($resultadoRegistros)) {
        $registros[] = $registro;
    }

    mysqli_stmt_close($stmt);
}


/*
 * Nombre del alumno seleccionado.
 */
$nombreAlumnoSeleccionado = "";

foreach ($alumnos as $alumno) {

    if ((int)$alumno["alumno_id"] === $alumno_seleccionado) {

        $nombreAlumnoSeleccionado =
            $alumno["apellido"] . ", " . $alumno["nombre"];

        break;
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

    <title>Asistencia</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261130b"
    >

    <style>

        .asistencia-container {
            max-width: 1200px;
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

        .selector-box {
            background: #fff;
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 25px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .selector-box label {
            display: block;
            margin-bottom: 8px;
            font-weight: 600;
        }

        .selector-box select {
            width: 100%;
            max-width: 500px;
            padding: 10px;
            border: 1px solid #ccc;
            border-radius: 6px;
            font-size: 15px;
        }

        .resumen-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
            margin-bottom: 25px;
        }

        .resumen-card {
            background: #fff;
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        .resumen-card .titulo {
            color: #777;
            font-size: 13px;
            margin-bottom: 8px;
        }

        .resumen-card .valor {
            font-size: 27px;
            font-weight: bold;
        }

        .tabla-container {
            background: #fff;
            border-radius: 10px;
            padding: 20px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
            overflow-x: auto;
        }

        .tabla-container h2 {
            margin-top: 0;
            margin-bottom: 16px;
        }

        .estado {
            font-weight: 600;
        }

        .justificada {
            font-size: 13px;
        }

        .sin-datos {
            background: #fff;
            padding: 30px;
            border-radius: 10px;
            text-align: center;
            color: #666;
            box-shadow: 0 2px 8px rgba(0,0,0,0.08);
        }

        @media (max-width: 900px) {

            .resumen-grid {
                grid-template-columns: repeat(2, 1fr);
            }

        }

        @media (max-width: 550px) {

            .resumen-grid {
                grid-template-columns: 1fr;
            }

        }

    </style>

</head>

<body>

<div class="container">

    <?php include("../includes/sidebar_tutor.php"); ?>


    <div class="main">

        <div class="asistencia-container">


            <div class="page-header">

                <h1>Asistencia</h1>

                <p>
                    Consulte el estado de asistencia de sus alumnos.
                </p>

            </div>


            <!-- SELECTOR DE ALUMNO -->

            <div class="selector-box">

                <form method="GET">

                    <label for="alumno_id">
                        Seleccionar alumno
                    </label>

                    <select
                        name="alumno_id"
                        id="alumno_id"
                        onchange="this.form.submit()"
                    >

                        <option value="0">
                            Seleccione un alumno
                        </option>


                        <?php foreach ($alumnos as $alumno): ?>

                            <option
                                value="<?php echo (int)$alumno["alumno_id"]; ?>"
                                <?php
                                if (
                                    $alumno_seleccionado ===
                                    (int)$alumno["alumno_id"]
                                ) {
                                    echo "selected";
                                }
                                ?>
                            >

                                <?php

                                echo htmlspecialchars(
                                    $alumno["apellido"] .
                                    ", " .
                                    $alumno["nombre"] .
                                    " - Legajo " .
                                    $alumno["legajo"],
                                    ENT_QUOTES,
                                    "UTF-8"
                                );

                                ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </form>

            </div>


            <?php if ($alumno_seleccionado === 0): ?>


                <div class="sin-datos">

                    <h3>Seleccione un alumno</h3>

                    <p>
                        Seleccione uno de sus alumnos para consultar
                        su asistencia.
                    </p>

                </div>


            <?php elseif ($resumen === null): ?>


                <div class="sin-datos">

                    <h3>Sin registros de asistencia</h3>

                    <p>
                        No existen registros de asistencia
                        para este alumno.
                    </p>

                </div>


            <?php else: ?>


                <h2>
                    <?php
                    echo htmlspecialchars(
                        $nombreAlumnoSeleccionado,
                        ENT_QUOTES,
                        "UTF-8"
                    );
                    ?>
                </h2>


                <!-- RESUMEN -->

                <div class="resumen-grid">


                    <div class="resumen-card">

                        <div class="titulo">
                            Faltas acumuladas
                        </div>

                        <div class="valor">

                            <?php
                            echo htmlspecialchars(
                                $resumen["faltas_acumuladas"],
                                ENT_QUOTES,
                                "UTF-8"
                            );
                            ?>

                        </div>

                    </div>


                    <div class="resumen-card">

                        <div class="titulo">
                            Ausencias
                        </div>

                        <div class="valor">

                            <?php
                            echo htmlspecialchars(
                                $resumen["ausencias"],
                                ENT_QUOTES,
                                "UTF-8"
                            );
                            ?>

                        </div>

                    </div>


                    <div class="resumen-card">

                        <div class="titulo">
                            Llegadas tarde
                        </div>

                        <div class="valor">

                            <?php
                            echo htmlspecialchars(
                                $resumen["llegadas_tarde"],
                                ENT_QUOTES,
                                "UTF-8"
                            );
                            ?>

                        </div>

                    </div>


                    <div class="resumen-card">

                        <div class="titulo">
                            Registros justificados
                        </div>

                        <div class="valor">

                            <?php
                            echo htmlspecialchars(
                                $resumen["registros_justificados"],
                                ENT_QUOTES,
                                "UTF-8"
                            );
                            ?>

                        </div>

                    </div>


                </div>


                <!-- DETALLE -->

                <div class="tabla-container">

                    <h2>
                        Historial de asistencia
                    </h2>


                    <?php if (count($registros) === 0): ?>

                        <p>
                            No hay registros detallados de asistencia.
                        </p>


                    <?php else: ?>


                        <table>

                            <thead>

                                <tr>

                                    <th>Fecha</th>

                                    <th>Hora cátedra</th>

                                    <th>Materia</th>

                                    <th>Curso</th>

                                    <th>Estado</th>

                                    <th>Falta</th>

                                    <th>Justificada</th>

                                </tr>

                            </thead>


                            <tbody>


                                <?php foreach ($registros as $registro): ?>

                                    <tr>

                                        <td>

                                            <?php
                                            echo htmlspecialchars(
                                                date(
                                                    "d/m/Y",
                                                    strtotime(
                                                        $registro["fecha"]
                                                    )
                                                ),
                                                ENT_QUOTES,
                                                "UTF-8"
                                            );
                                            ?>

                                        </td>


                                        <td>

                                            <?php
                                            echo (int)$registro[
                                                "hora_catedra"
                                            ];
                                            ?>

                                        </td>


                                        <td>

                                            <?php

                                            if (
                                                $registro["materia"] !== null
                                            ) {

                                                echo htmlspecialchars(
                                                    $registro["materia"],
                                                    ENT_QUOTES,
                                                    "UTF-8"
                                                );

                                            } else {

                                                echo "Sin materia";

                                            }

                                            ?>

                                        </td>


                                        <td>

                                            <?php

                                            echo (int)$registro["anio"];
                                            ?>°<?php
                                            echo (int)$registro["division"];
                                            ?>

                                        </td>


                                        <td class="estado">

                                            <?php
                                            echo htmlspecialchars(
                                                $registro["estado"],
                                                ENT_QUOTES,
                                                "UTF-8"
                                            );
                                            ?>

                                        </td>


                                        <td>

                                            <?php
                                            echo htmlspecialchars(
                                                $registro["valor_falta"],
                                                ENT_QUOTES,
                                                "UTF-8"
                                            );
                                            ?>

                                        </td>


                                        <td class="justificada">

                                            <?php if (
                                                (int)$registro["justificada"] === 1
                                            ): ?>

                                                Sí

                                            <?php else: ?>

                                                No

                                            <?php endif; ?>

                                        </td>

                                    </tr>

                                <?php endforeach; ?>


                            </tbody>

                        </table>


                    <?php endif; ?>


                </div>

                <?php
                // Retiros anticipados del alumno seleccionado (CU_05 / Flujo_05 / Sec_09)
                $retirosAlumno = [];
                $stmtRetAl = mysqli_prepare(
                    $conn,
                    "SELECT r.fecha_hora, r.motivo, r.es_mayor_edad,
                            tu.nombre AS tutor_nombre, tu.apellido AS tutor_apellido
                     FROM retiros_anticipados r
                     LEFT JOIN tutores t ON t.id = r.tutor_autorizado_id
                     LEFT JOIN usuarios tu ON tu.id = t.usuario_id
                     WHERE r.alumno_id = ?
                     ORDER BY r.fecha_hora DESC
                     LIMIT 25"
                );
                if ($stmtRetAl) {
                    mysqli_stmt_bind_param($stmtRetAl, "i", $alumno_seleccionado);
                    mysqli_stmt_execute($stmtRetAl);
                    $rRetAl = mysqli_stmt_get_result($stmtRetAl);
                    while ($rRetAl && ($rowR = mysqli_fetch_assoc($rRetAl))) {
                        $retirosAlumno[] = $rowR;
                    }
                    mysqli_stmt_close($stmtRetAl);
                }
                ?>
                <div class="tabla-container" style="margin-top:20px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                        <h2 style="margin:0;">Retiros anticipados</h2>
                        <a href="certificados.php?alumno_id=<?php echo (int)$alumno_seleccionado; ?>" class="btn-small">Presentar certificado de falta</a>
                    </div>
                    <?php if (count($retirosAlumno) === 0): ?>
                        <p class="sin-datos" style="padding:16px; box-shadow:none;">No hay retiros anticipados registrados para este alumno.</p>
                    <?php else: ?>
                        <table>
                            <thead>
                                <tr>
                                    <th>Fecha y Hora</th>
                                    <th>Adulto que retiró / Condición</th>
                                    <th>Motivo</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($retirosAlumno as $ret): ?>
                                    <tr>
                                        <td><?php echo date("d/m/Y H:i", strtotime($ret["fecha_hora"])); ?></td>
                                        <td>
                                            <?php
                                            if (!empty($ret["tutor_apellido"])) {
                                                echo htmlspecialchars($ret["tutor_apellido"] . ", " . $ret["tutor_nombre"], ENT_QUOTES, "UTF-8");
                                            } elseif ((int)$ret["es_mayor_edad"] === 1) {
                                                echo "Retiro propio (Mayor de edad)";
                                            } else {
                                                echo "—";
                                            }
                                            ?>
                                        </td>
                                        <td><?php echo htmlspecialchars($ret["motivo"], ENT_QUOTES, "UTF-8"); ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>


            <?php endif; ?>


        </div>

    </div>

</div>

</body>

</html>