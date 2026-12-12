<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/config_institucional_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Directivo"]);
$cfgInst = obtenerConfigInstitucional($conn);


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
        href="../css/style.css?v=20261211c"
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
                Resumen general — <?php echo htmlspecialchars((string)$cfgInst['nombre_escuela'], ENT_QUOTES, 'UTF-8'); ?>.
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


        <?php
        $estadosMesDir = ['Presente' => 0, 'Llegada Tarde' => 0, 'Ausente con Presente' => 0, 'Ausente' => 0];
        $totalAsistMesDir = 0;
        $rEstD = mysqli_query(
            $conn,
            "SELECT estado, COUNT(*) AS total
             FROM asistencias
             WHERE DATE_FORMAT(fecha, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')
             GROUP BY estado"
        );
        while ($rEstD && ($rowD = mysqli_fetch_assoc($rEstD))) {
            $estadosMesDir[$rowD['estado']] = (int)$rowD['total'];
            $totalAsistMesDir += (int)$rowD['total'];
        }
        $riesgoDir = [];
        $rRiesgoD = mysqli_query(
            $conn,
            "SELECT nombre, apellido, legajo, faltas_acumuladas
             FROM vw_resumen_asistencia_alumno
             WHERE faltas_acumuladas > 0
             ORDER BY faltas_acumuladas DESC
             LIMIT 5"
        );
        while ($rRiesgoD && ($rowRD = mysqli_fetch_assoc($rRiesgoD))) {
            $riesgoDir[] = $rowRD;
        }
        ?>
        <div class="ged-charts-grid">
            <div class="card" style="margin-bottom:0;">
                <h2>Asistencias del mes actual</h2>
                <?php if ($totalAsistMesDir === 0): ?>
                    <p style="margin-bottom:0;">Todavía no hay registros de asistencia este mes.</p>
                <?php else: ?>
                    <div class="ged-hbar-list">
                        <?php
                        $colD = ['Presente' => 'success', 'Llegada Tarde' => 'warning', 'Ausente con Presente' => '', 'Ausente' => 'danger'];
                        foreach ($estadosMesDir as $estD => $cntD):
                            $pctD = round(($cntD / $totalAsistMesDir) * 100);
                        ?>
                            <div class="ged-hbar-row">
                                <span class="ged-hbar-label"><?php echo htmlspecialchars($estD, ENT_QUOTES, 'UTF-8'); ?></span>
                                <div class="ged-hbar-track"><div class="ged-hbar-fill <?php echo $colD[$estD]; ?>" style="width:<?php echo $pctD; ?>%;"></div></div>
                                <span class="ged-hbar-val"><?php echo $cntD; ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <div class="card" style="margin-bottom:0;">
                <h2>Alumnos con más faltas acumuladas</h2>
                <?php if (count($riesgoDir) === 0): ?>
                    <p style="margin-bottom:0;">Sin faltas injustificadas acumuladas.</p>
                <?php else: ?>
                    <div class="ged-hbar-list">
                        <?php
                        $n1Dir = (float)$cfgInst['alerta_nivel_1_faltas'];
                        $n2Dir = (float)$cfgInst['alerta_nivel_2_faltas'];
                        $n3Dir = max(1.0, (float)$cfgInst['alerta_nivel_3_faltas']);
                        foreach ($riesgoDir as $alD):
                            $fD = (float)$alD['faltas_acumuladas'];
                            $pctRD = min(100, round(($fD / $n3Dir) * 100));
                            $clsRD = $fD >= $n2Dir ? 'danger' : ($fD >= $n1Dir ? 'warning' : '');
                        ?>
                            <div class="ged-hbar-row">
                                <span class="ged-hbar-label"><?php echo htmlspecialchars($alD['apellido'] . ', ' . $alD['nombre'], ENT_QUOTES, 'UTF-8'); ?></span>
                                <div class="ged-hbar-track"><div class="ged-hbar-fill <?php echo $clsRD; ?>" style="width:<?php echo max(4, $pctRD); ?>%;"></div></div>
                                <span class="ged-hbar-val"><?php echo number_format($fD, 2); ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>


        <!-- ACCIONES RÁPIDAS -->
        <?php
        $accionesDir = [];
        if (usuarioTienePermiso($conn, 'alta_alumno')) {
            $accionesDir[] = ['href' => 'alta_alumno.php', 'label' => 'Alta de Alumno'];
        }
        if (usuarioTienePermiso($conn, 'usuarios')) {
            $accionesDir[] = ['href' => 'usuarios.php', 'label' => 'Gestión de Usuarios'];
        }
        if (usuarioTienePermiso($conn, 'crear_tutor')) {
            $accionesDir[] = ['href' => 'crear_tutor.php', 'label' => 'Crear Tutor'];
        }
        if (usuarioTienePermiso($conn, 'gestion_cursos')) {
            $accionesDir[] = ['href' => 'gestion_cursos.php', 'label' => 'Gestión de Cursos'];
        }
        if (usuarioTienePermiso($conn, 'config_alertas')) {
            $accionesDir[] = ['href' => 'configuracion_alertas.php', 'label' => 'Alertas y Reglas'];
        }
        if (usuarioTienePermiso($conn, 'reportes')) {
            $accionesDir[] = ['href' => 'reportes.php', 'label' => 'Reportes'];
        }
        ?>
        <div class="info-box">

            <h2>Acciones rápidas</h2>

            <?php if (count($accionesDir) > 0): ?>
                <div class="quick-actions">
                    <?php foreach ($accionesDir as $acc): ?>
                        <a href="<?php echo htmlspecialchars($acc['href'], ENT_QUOTES, 'UTF-8'); ?>" class="quick-action-btn">
                            <?php echo htmlspecialchars($acc['label'], ENT_QUOTES, 'UTF-8'); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p style="margin:0; color:var(--muted);">No hay acciones rápidas habilitadas para tu cuenta. Consultá con el Administrador si necesitás permisos adicionales.</p>
            <?php endif; ?>

        </div>


    </div>

</div>

</body>

</html>