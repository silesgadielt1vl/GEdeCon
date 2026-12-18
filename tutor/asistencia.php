<?php

require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/fecha_helper.php");

/*
 * Solo los usuarios con rol Tutor pueden acceder.
 */
protegerRol(["Tutor"]);

$usuario_id = (int)$_SESSION["usuario_id"];

$alumno_seleccionado = (int)($_GET["alumno_id"] ?? 0);
$filtro_materia = (int)($_GET["materia_id"] ?? 0);
$fecha_desde_tut = trim((string)($_GET["fecha_desde"] ?? ""));
$fecha_hasta_tut = trim((string)($_GET["fecha_hasta"] ?? ""));
if ($fecha_desde_tut !== "" && !esFechaValida($fecha_desde_tut)) {
    $fecha_desde_tut = "";
}
if ($fecha_hasta_tut !== "" && !esFechaValida($fecha_hasta_tut)) {
    $fecha_hasta_tut = "";
}
if ($fecha_desde_tut !== "" && $fecha_hasta_tut !== "" && $fecha_hasta_tut < $fecha_desde_tut) {
    $fecha_hasta_tut = $fecha_desde_tut;
}
$paginaTut = max(1, (int)($_GET["page"] ?? 1));
$porPaginaTut = 25;
$totalRegTut = 0;
$totalPagTut = 1;
$verHistorial = ($filtro_materia > 0 || $fecha_desde_tut !== "" || $fecha_hasta_tut !== "" || isset($_GET["page"]) || (isset($_GET["ver_historial"]) && $_GET["ver_historial"] === "1"));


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
    gedeconMostrarError('Error interno', 'Error al preparar la consulta de alumnos.', 500);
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
$materiasAlumno = [];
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
        gedeconMostrarError('Error interno', 'Error al preparar el resumen de asistencia.', 500);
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
     * Materias cursadas por el alumno (para filtro liviano)
     */
    $stmtMatAl = mysqli_prepare(
        $conn,
        "SELECT DISTINCT m.id, m.nombre
         FROM asistencias a
         INNER JOIN curso_materia cm ON cm.id = a.curso_materia_id
         INNER JOIN materias m ON m.id = cm.materia_id
         WHERE a.alumno_id = ?
         ORDER BY m.nombre ASC"
    );
    if ($stmtMatAl) {
        mysqli_stmt_bind_param($stmtMatAl, "i", $alumno_seleccionado);
        mysqli_stmt_execute($stmtMatAl);
        $rMatAl = mysqli_stmt_get_result($stmtMatAl);
        while ($rMatAl && ($rowM = mysqli_fetch_assoc($rMatAl))) {
            $materiasAlumno[] = $rowM;
        }
        mysqli_stmt_close($stmtMatAl);
    }

    /*
     * Obtener detalle de asistencias bajo demanda con filtros de fecha y paginación.
     */
    if ($verHistorial) {
        $whereTut = " WHERE a.alumno_id = ? ";
        $typesTut = "i";
        $paramsTut = [$alumno_seleccionado];
        if ($filtro_materia > 0) {
            $whereTut .= " AND m.id = ? ";
            $typesTut .= "i";
            $paramsTut[] = $filtro_materia;
        }
        if ($fecha_desde_tut !== "") {
            $whereTut .= " AND a.fecha >= ? ";
            $typesTut .= "s";
            $paramsTut[] = $fecha_desde_tut;
        }
        if ($fecha_hasta_tut !== "") {
            $whereTut .= " AND a.fecha <= ? ";
            $typesTut .= "s";
            $paramsTut[] = $fecha_hasta_tut;
        }

        $stmtCntT = mysqli_prepare(
            $conn,
            "SELECT COUNT(*) AS total
             FROM asistencias a
             LEFT JOIN curso_materia cm ON cm.id = a.curso_materia_id
             LEFT JOIN materias m ON m.id = cm.materia_id
             $whereTut"
        );
        if ($stmtCntT) {
            mysqli_stmt_bind_param($stmtCntT, $typesTut, ...$paramsTut);
            mysqli_stmt_execute($stmtCntT);
            $totalRegTut = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCntT))['total'] ?? 0);
            mysqli_stmt_close($stmtCntT);
        }

        $totalPagTut = max(1, (int)ceil($totalRegTut / $porPaginaTut));
        if ($paginaTut > $totalPagTut) {
            $paginaTut = $totalPagTut;
        }
        $offsetTut = ($paginaTut - 1) * $porPaginaTut;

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

            $whereTut
            ORDER BY
                a.fecha DESC,
                a.hora_catedra DESC
            LIMIT ? OFFSET ?
        ";

        $stmt = mysqli_prepare($conn, $sqlRegistros);

        if (!$stmt) {
            gedeconMostrarError('Error interno', 'Error al preparar los registros de asistencia.', 500);
        }

        $typesPagTut = $typesTut . "ii";
        $paramsPagTut = array_merge($paramsTut, [$porPaginaTut, $offsetTut]);
        mysqli_stmt_bind_param($stmt, $typesPagTut, ...$paramsPagTut);

        mysqli_stmt_execute($stmt);

        $resultadoRegistros = mysqli_stmt_get_result($stmt);

        while ($registro = mysqli_fetch_assoc($resultadoRegistros)) {
            $registros[] = $registro;
        }

        mysqli_stmt_close($stmt);
    }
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
        href="../css/style.css?v=20261218a"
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
            color: var(--muted);
            margin: 0;
        }

        .selector-box {
            background: var(--surface);
            border: 1px solid var(--border);
            padding: 20px;
            border-radius: 10px;
            margin-bottom: 25px;
            box-shadow: var(--shadow-sm);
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
            border: 1px solid var(--border);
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
            background: var(--surface);
            border: 1px solid var(--border);
            padding: 20px;
            border-radius: 10px;
            box-shadow: var(--shadow-sm);
        }

        .resumen-card .titulo {
            color: var(--muted);
            font-size: 13px;
            margin-bottom: 8px;
        }

        .resumen-card .valor {
            font-size: 27px;
            font-weight: bold;
            color: var(--text);
        }

        .tabla-container {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 20px;
            box-shadow: var(--shadow-sm);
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
            background: var(--surface);
            border: 1px solid var(--border);
            padding: 30px;
            border-radius: 10px;
            text-align: center;
            color: var(--muted);
            box-shadow: var(--shadow-sm);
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
                                    $alumno["nombre"],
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

                <div class="tabla-container" id="historial-asistencia">

                    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                        <h2 style="margin:0;">Historial de asistencia</h2>
                        <a href="certificados.php?alumno_id=<?php echo (int)$alumno_seleccionado; ?>" class="btn-small">Presentar certificado de falta</a>
                    </div>

                    <form method="GET" action="asistencia.php#historial-asistencia" class="filter-grid" style="margin-bottom:16px;">
                        <input type="hidden" name="alumno_id" value="<?php echo (int)$alumno_seleccionado; ?>">
                        <input type="hidden" name="ver_historial" value="1">
                        <div>
                            <label for="filtroMateriaTutor">Filtrar por materia</label>
                            <select id="filtroMateriaTutor" name="materia_id" style="margin-bottom:0;">
                                <option value="0">Todas las materias</option>
                                <?php foreach ($materiasAlumno as $mat): ?>
                                    <option value="<?php echo (int)$mat['id']; ?>" <?php echo $filtro_materia === (int)$mat['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($mat['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="tutFechaDesde">Desde</label>
                            <input type="date" id="tutFechaDesde" name="fecha_desde" min="<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($fecha_desde_tut, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                        </div>
                        <div>
                            <label for="tutFechaHasta">Hasta</label>
                            <input type="date" id="tutFechaHasta" name="fecha_hasta" min="<?php echo htmlspecialchars($fecha_desde_tut !== '' ? $fecha_desde_tut : fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($fecha_hasta_tut, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                        </div>
                        <div class="filter-buttons">
                            <button type="submit" class="btn">Filtrar / Ver</button>
                            <?php if ($verHistorial): ?>
                                <a href="asistencia.php?alumno_id=<?php echo (int)$alumno_seleccionado; ?>" class="btn-secondary">Ocultar</a>
                            <?php endif; ?>
                        </div>
                    </form>

                    <?php if (!$verHistorial): ?>

                        <p class="sin-datos" style="padding:18px; box-shadow:none; margin:0;">
                            Elegí una materia, un rango de fechas o tocá <strong>Filtrar / Ver</strong> para consultar el historial detallado de asistencias.
                        </p>

                    <?php elseif (count($registros) === 0): ?>

                        <p>
                            No hay registros detallados de asistencia para el filtro elegido.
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

                                            <?php echo formatearCursoHtml($registro["anio"], $registro["division"]); ?>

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

                        <?php if ($totalPagTut > 1):
                            $baseTutQs = array_filter([
                                'alumno_id' => $alumno_seleccionado,
                                'materia_id' => $filtro_materia > 0 ? $filtro_materia : null,
                                'fecha_desde' => $fecha_desde_tut !== '' ? $fecha_desde_tut : null,
                                'fecha_hasta' => $fecha_hasta_tut !== '' ? $fecha_hasta_tut : null,
                                'ver_historial' => '1',
                            ], static fn($v) => $v !== null);
                        ?>
                            <div class="ged-pagination">
                                <span>Página <?php echo $paginaTut; ?> de <?php echo $totalPagTut; ?> (<?php echo $totalRegTut; ?> registros)</span>
                                <div class="ged-pagination-links">
                                    <?php if ($paginaTut > 1): ?>
                                        <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseTutQs + ['page' => $paginaTut - 1]), ENT_QUOTES, 'UTF-8'); ?>#historial-asistencia">← Anterior</a>
                                    <?php endif; ?>
                                    <?php for ($p = max(1, $paginaTut - 2); $p <= min($totalPagTut, $paginaTut + 2); $p++): ?>
                                        <a class="ged-page-btn <?php echo $p === $paginaTut ? 'active' : ''; ?>" href="?<?php echo htmlspecialchars(http_build_query($baseTutQs + ['page' => $p]), ENT_QUOTES, 'UTF-8'); ?>#historial-asistencia"><?php echo $p; ?></a>
                                    <?php endfor; ?>
                                    <?php if ($paginaTut < $totalPagTut): ?>
                                        <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseTutQs + ['page' => $paginaTut + 1]), ENT_QUOTES, 'UTF-8'); ?>#historial-asistencia">Siguiente →</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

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
                    <h2 style="margin-bottom:14px;">Retiros anticipados</h2>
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

<script>
(function () {
    var d1 = document.getElementById('tutFechaDesde');
    var d2 = document.getElementById('tutFechaHasta');
    function syncT(desdeCambio) {
        if (!d1 || !d2) return;
        d2.setCustomValidity('');
        d2.min = d1.value || '<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>';
        if (desdeCambio && d1.value && d2.value && d2.value < d1.value) d2.value = d1.value;
        else if (d1.value && d2.value && d2.value < d1.value) d2.setCustomValidity('La fecha Hasta no puede ser anterior a Desde.');
    }
    if (d1) { d1.addEventListener('input', function () { syncT(true); }); d1.addEventListener('change', function () { syncT(true); }); }
    if (d2) { d2.addEventListener('input', function () { syncT(false); }); d2.addEventListener('change', function () { syncT(false); }); }
})();
</script>

</body>

</html>