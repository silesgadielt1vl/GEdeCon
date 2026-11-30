<?php

require_once("../auth.php");
require_once("../conexion.php");

protegerRol(["Directivo"]);


/*
 * Datos del usuario.
 */
$nombreUsuario = $_SESSION["nombre"] ?? "Directivo";
$apellidoUsuario = $_SESSION["apellido"] ?? "";


/*
 * Función para obtener un único número.
 */
function obtenerCantidad($conn, $sql)
{
    $resultado = mysqli_query($conn, $sql);

    if (!$resultado) {
        return 0;
    }

    $fila = mysqli_fetch_assoc($resultado);

    return (int)($fila["total"] ?? 0);
}


/*
 * =========================================================
 * ESTADÍSTICAS GENERALES
 * =========================================================
 */


/*
 * Alumnos activos.
 */
$totalAlumnos = obtenerCantidad(
    $conn,
    "SELECT COUNT(*) AS total
     FROM alumnos
     WHERE estado = 'Activo'"
);


/*
 * Tutores activos.
 */
$totalTutores = obtenerCantidad(
    $conn,
    "SELECT COUNT(*) AS total
     FROM tutores t
     INNER JOIN usuarios u
        ON u.id = t.usuario_id
     WHERE u.activo = 1"
);


/*
 * Preceptores activos.
 */
$totalPreceptores = obtenerCantidad(
    $conn,
    "SELECT COUNT(*) AS total
     FROM usuarios u
     INNER JOIN roles r
        ON r.id = u.rol_id
     WHERE r.nombre = 'Preceptor'
       AND u.activo = 1"
);


/*
 * Profesores activos.
 */
$totalProfesores = obtenerCantidad(
    $conn,
    "SELECT COUNT(*) AS total
     FROM usuarios u
     INNER JOIN roles r
        ON r.id = u.rol_id
     WHERE r.nombre = 'Profesor'
       AND u.activo = 1"
);


/*
 * Cursos activos.
 */
$totalCursos = obtenerCantidad(
    $conn,
    "SELECT COUNT(*) AS total
     FROM cursos
     WHERE activo = 1"
);


/*
 * Alertas de asistencia pendientes de notificación.
 */
$totalAlertas = obtenerCantidad(
    $conn,
    "SELECT COUNT(*) AS total
     FROM alertas_asistencia
     WHERE notificado = 0"
);


/*
 * =========================================================
 * ÚLTIMAS ALERTAS
 * =========================================================
 */

$ultimasAlertas = mysqli_query(
    $conn,
    "SELECT
        aa.id,
        aa.faltas_acumuladas,
        aa.nivel_alerta,
        aa.fecha_generacion,
        u.nombre,
        u.apellido,
        c.anio,
        c.division
     FROM alertas_asistencia aa

     INNER JOIN alumnos a
        ON a.id = aa.alumno_id

     INNER JOIN usuarios u
        ON u.id = a.usuario_id

     LEFT JOIN alumno_curso ac
        ON ac.alumno_id = a.id
       AND ac.es_actual = 1

     LEFT JOIN cursos c
        ON c.id = ac.curso_id

     WHERE aa.notificado = 0

     ORDER BY aa.fecha_generacion DESC

     LIMIT 5"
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

    <title>Panel Directivo</title>

    <?php include("../includes/pwa-meta.php"); ?>

    <link
        rel="stylesheet"
        href="../css/style.css?v=20261130"
    >

    <link
        rel="stylesheet"
        href="../css/dashboard.css"
    >

</head>


<body>

<div class="container">


    <?php include("../includes/sidebar_directivo.php"); ?>


    <div class="main">


        <!-- ENCABEZADO -->

        <div class="page-header">

            <h1>
                Bienvenido
                <?php
                echo htmlspecialchars(
                    $nombreUsuario . " " . $apellidoUsuario,
                    ENT_QUOTES,
                    "UTF-8"
                );
                ?>
            </h1>

            <p>
                Resumen general de la institución.
            </p>

        </div>


        <!-- ESTADÍSTICAS -->

        <div class="dashboard-grid">


            <!-- ALUMNOS -->

            <div class="info-box">

                <h3>Alumnos activos</h3>

                <div class="stat-number">
                    <?php echo $totalAlumnos; ?>
                </div>

            </div>


            <!-- TUTORES -->

            <div class="info-box">

                <h3>Tutores activos</h3>

                <div class="stat-number">
                    <?php echo $totalTutores; ?>
                </div>

            </div>


            <!-- PRECEPTORES -->

            <div class="info-box">

                <h3>Preceptores activos</h3>

                <div class="stat-number">
                    <?php echo $totalPreceptores; ?>
                </div>

            </div>


            <!-- PROFESORES -->

            <div class="info-box">

                <h3>Profesores activos</h3>

                <div class="stat-number">
                    <?php echo $totalProfesores; ?>
                </div>

            </div>


            <!-- CURSOS -->

            <div class="info-box">

                <h3>Cursos activos</h3>

                <div class="stat-number">
                    <?php echo $totalCursos; ?>
                </div>

            </div>


            <!-- ALERTAS -->

            <div class="info-box">

                <h3>Alertas pendientes</h3>

                <div class="stat-number">
                    <?php echo $totalAlertas; ?>
                </div>

            </div>


        </div>


        <!-- ALERTAS RECIENTES -->

        <div class="info-box">

            <h2>Alertas de asistencia recientes</h2>


            <?php if ($ultimasAlertas && mysqli_num_rows($ultimasAlertas) > 0): ?>


                <div class="table-container">

                    <table>

                        <thead>

                            <tr>

                                <th>Alumno</th>

                                <th>Curso</th>

                                <th>Faltas</th>

                                <th>Nivel</th>

                                <th>Fecha</th>

                            </tr>

                        </thead>


                        <tbody>


                        <?php while (
                            $alerta = mysqli_fetch_assoc($ultimasAlertas)
                        ): ?>

                            <tr>

                                <td>

                                    <?php
                                    echo htmlspecialchars(
                                        $alerta["apellido"] .
                                        ", " .
                                        $alerta["nombre"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </td>


                                <td>

                                    <?php

                                    if (
                                        $alerta["anio"] !== null &&
                                        $alerta["division"] !== null
                                    ) {

                                        echo (int)$alerta["anio"];
                                        echo "° ";
                                        echo (int)$alerta["division"];
                                        echo "ª";

                                    } else {

                                        echo "Sin curso";

                                    }

                                    ?>

                                </td>


                                <td>

                                    <?php
                                    echo htmlspecialchars(
                                        $alerta["faltas_acumuladas"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </td>


                                <td>

                                    <?php
                                    echo htmlspecialchars(
                                        $alerta["nivel_alerta"],
                                        ENT_QUOTES,
                                        "UTF-8"
                                    );
                                    ?>

                                </td>


                                <td>

                                    <?php

                                    echo date(
                                        "d/m/Y H:i",
                                        strtotime(
                                            $alerta["fecha_generacion"]
                                        )
                                    );

                                    ?>

                                </td>

                            </tr>

                        <?php endwhile; ?>


                        </tbody>

                    </table>

                </div>


            <?php else: ?>

                <p>
                    No hay alertas de asistencia pendientes.
                </p>

            <?php endif; ?>


        </div>


        <!-- ACCIONES RÁPIDAS -->

        <div class="info-box">

            <h2>Acciones rápidas</h2>


            <div class="quick-actions">

                <a
                    href="alta_alumno.php"
                    class="quick-action-btn"
                >
                    Alta de Alumno
                </a>


                <a
                    href="usuarios.php"
                    class="quick-action-btn"
                >
                    Gestión de Usuarios
                </a>


                <a
                    href="crear_tutor.php"
                    class="quick-action-btn"
                >
                    Crear Tutor
                </a>

            </div>

        </div>


    </div>

</div>

</body>

</html>