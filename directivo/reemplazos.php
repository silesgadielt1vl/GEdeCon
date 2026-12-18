<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/notificaciones_helper.php");
require_once("../includes/fecha_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'reemplazos');

$rolActual = $_SESSION["rol"];
$usuario_id = (int)$_SESSION["usuario_id"];
$mensaje = "";
$tipo_mensaje = "";

// Finalizar un reemplazo activo
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["finalizar_reemplazo"])) {
    $reemplazo_id = (int)($_POST["reemplazo_id"] ?? 0);
    if ($reemplazo_id > 0) {
        $stmtFin = mysqli_prepare(
            $conn,
            "UPDATE reemplazos_preceptores
             SET activo = 0, fecha_fin = NOW()
             WHERE id = ?"
        );
        if ($stmtFin) {
            mysqli_stmt_bind_param($stmtFin, "i", $reemplazo_id);
            if (mysqli_stmt_execute($stmtFin)) {
                registrarAuditoria($conn, 'FINALIZAR_REEMPLAZO', 'reemplazos_preceptores', $reemplazo_id, "Reemplazo #$reemplazo_id finalizado");
                mysqli_stmt_close($stmtFin);
                header("Location: reemplazos.php?ok=2");
                exit;
            }
            mysqli_stmt_close($stmtFin);
        }
    }
}

// Crear nuevo reemplazo
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["crear_reemplazo"])) {
    $curso_id = (int)($_POST["curso_id"] ?? 0);
    $ausente_post_id = (int)($_POST["preceptor_ausente_id"] ?? 0);
    $reemplazante_id = (int)($_POST["preceptor_reemplazante_id"] ?? 0);
    $fecha_inicio = trim($_POST["fecha_inicio"] ?? "");
    $fecha_fin = trim($_POST["fecha_fin"] ?? "");
    $motivo = trim($_POST["motivo"] ?? "");

    $fecha_inicio_sql = normalizarFechaHoraSql($fecha_inicio);
    $fecha_fin_sql = ($fecha_fin !== "") ? normalizarFechaHoraSql($fecha_fin) : null;

    if ($curso_id <= 0 || $reemplazante_id <= 0 || $fecha_inicio === "") {
        $mensaje = "Complete todos los campos obligatorios.";
        $tipo_mensaje = "error";
    } elseif (mb_strlen($motivo, 'UTF-8') > 255) {
        $mensaje = "El motivo no puede superar los 255 caracteres.";
        $tipo_mensaje = "error";
    } elseif ($fecha_inicio_sql === null || !esFechaHoraReemplazoValida($fecha_inicio_sql)) {
        $mensaje = "La fecha y hora de inicio debe estar dentro de un rango lógico (desde hace " . GEDEC_REEMPLAZO_DIAS_ATRAS_MAX . " días hasta 1 año adelante).";
        $tipo_mensaje = "error";
    } elseif ($fecha_fin !== "" && ($fecha_fin_sql === null || !esFechaHoraReemplazoValida($fecha_fin_sql))) {
        $mensaje = "La fecha y hora de fin debe estar dentro de un rango lógico (hasta 1 año adelante).";
        $tipo_mensaje = "error";
    } elseif ($fecha_fin_sql !== null && strtotime($fecha_fin_sql) <= strtotime($fecha_inicio_sql)) {
        $mensaje = "La fecha de fin debe ser posterior a la fecha de inicio.";
        $tipo_mensaje = "error";
    } else {
        // 1. Validar que el curso exista, esté activo y obtener su preceptor Titular real
        $stmtValCur = mysqli_prepare(
            $conn,
            "SELECT c.id, c.anio, c.division, c.especialidad, ap.preceptor_id AS titular_id
             FROM cursos c
             LEFT JOIN asignaciones_preceptores ap ON ap.curso_id = c.id AND ap.activo = 1 AND ap.tipo = 'Titular'
             WHERE c.id = ? AND c.activo = 1
             LIMIT 1"
        );
        mysqli_stmt_bind_param($stmtValCur, "i", $curso_id);
        mysqli_stmt_execute($stmtValCur);
        $rVC = mysqli_stmt_get_result($stmtValCur);
        $cursoRow = $rVC ? mysqli_fetch_assoc($rVC) : null;
        mysqli_stmt_close($stmtValCur);

        $titularRealId = $cursoRow ? (int)($cursoRow['titular_id'] ?? 0) : 0;
        $ausente_id = $titularRealId;

        if (!$cursoRow) {
            $mensaje = "El curso seleccionado no existe o está suspendido.";
            $tipo_mensaje = "error";
        } elseif ($titularRealId <= 0) {
            $mensaje = "El curso seleccionado no tiene un preceptor titular asignado.";
            $tipo_mensaje = "error";
        } elseif ($ausente_post_id > 0 && $ausente_post_id !== $titularRealId) {
            $mensaje = "El preceptor ausente debe corresponder al titular asignado al curso seleccionado.";
            $tipo_mensaje = "error";
        } elseif ($ausente_id === $reemplazante_id) {
            $mensaje = "No podés asignar al mismo preceptor ausente como su propio reemplazante.";
            $tipo_mensaje = "error";
        } else {
            // 2. Validar que tanto el titular ausente como el reemplazante sean preceptores activos
            $stmtValP = mysqli_prepare(
                $conn,
                "SELECT COUNT(*) AS total
                 FROM usuarios u
                 INNER JOIN roles r ON r.id = u.rol_id
                 WHERE u.id IN (?, ?) AND r.nombre = 'Preceptor' AND u.activo = 1"
            );
            $validosPrec = 0;
            if ($stmtValP) {
                mysqli_stmt_bind_param($stmtValP, "ii", $ausente_id, $reemplazante_id);
                mysqli_stmt_execute($stmtValP);
                $rVP = mysqli_stmt_get_result($stmtValP);
                if ($rowVP = mysqli_fetch_assoc($rVP)) {
                    $validosPrec = (int)$rowVP['total'];
                }
                mysqli_stmt_close($stmtValP);
            }

            if ($validosPrec !== 2) {
                $mensaje = "Tanto el titular ausente como el reemplazante deben ser preceptores activos.";
                $tipo_mensaje = "error";
            } else {
                // 3. Verificar que el curso no tenga ya otro reemplazo activo vigente
                $stmtSolap = mysqli_prepare(
                    $conn,
                    "SELECT id FROM reemplazos_preceptores
                     WHERE curso_id = ?
                       AND activo = 1
                       AND (fecha_fin IS NULL OR fecha_fin >= NOW())
                     LIMIT 1"
                );
                $haySolapado = false;
                if ($stmtSolap) {
                    mysqli_stmt_bind_param($stmtSolap, "i", $curso_id);
                    mysqli_stmt_execute($stmtSolap);
                    $rSol = mysqli_stmt_get_result($stmtSolap);
                    $haySolapado = ($rSol && mysqli_num_rows($rSol) > 0);
                    mysqli_stmt_close($stmtSolap);
                }

                // 4. Verificar que el reemplazante NO figure ausente en otro reemplazo activo durante ese período
                $reemplazanteAusente = false;
                if ($fecha_fin_sql !== null) {
                    $stmtReeAus = mysqli_prepare(
                        $conn,
                        "SELECT id FROM reemplazos_preceptores
                         WHERE preceptor_ausente_id = ?
                           AND activo = 1
                           AND (fecha_fin IS NULL OR fecha_fin >= ?)
                           AND fecha_inicio <= ?
                         LIMIT 1"
                    );
                    if ($stmtReeAus) {
                        mysqli_stmt_bind_param($stmtReeAus, "iss", $reemplazante_id, $fecha_inicio_sql, $fecha_fin_sql);
                        mysqli_stmt_execute($stmtReeAus);
                        $rRA = mysqli_stmt_get_result($stmtReeAus);
                        $reemplazanteAusente = ($rRA && mysqli_num_rows($rRA) > 0);
                        mysqli_stmt_close($stmtReeAus);
                    }
                } else {
                    $stmtReeAus = mysqli_prepare(
                        $conn,
                        "SELECT id FROM reemplazos_preceptores
                         WHERE preceptor_ausente_id = ?
                           AND activo = 1
                           AND (fecha_fin IS NULL OR fecha_fin >= ?)
                         LIMIT 1"
                    );
                    if ($stmtReeAus) {
                        mysqli_stmt_bind_param($stmtReeAus, "is", $reemplazante_id, $fecha_inicio_sql);
                        mysqli_stmt_execute($stmtReeAus);
                        $rRA = mysqli_stmt_get_result($stmtReeAus);
                        $reemplazanteAusente = ($rRA && mysqli_num_rows($rRA) > 0);
                        mysqli_stmt_close($stmtReeAus);
                    }
                }

                // 5. Verificar que el preceptor ausente no esté actualmente cubriendo otro reemplazo activo en ese período
                $ausenteCubriendo = false;
                if ($fecha_fin_sql !== null) {
                    $stmtAusCub = mysqli_prepare(
                        $conn,
                        "SELECT id FROM reemplazos_preceptores
                         WHERE preceptor_reemplazante_id = ?
                           AND activo = 1
                           AND (fecha_fin IS NULL OR fecha_fin >= ?)
                           AND fecha_inicio <= ?
                         LIMIT 1"
                    );
                    if ($stmtAusCub) {
                        mysqli_stmt_bind_param($stmtAusCub, "iss", $ausente_id, $fecha_inicio_sql, $fecha_fin_sql);
                        mysqli_stmt_execute($stmtAusCub);
                        $rAC = mysqli_stmt_get_result($stmtAusCub);
                        $ausenteCubriendo = ($rAC && mysqli_num_rows($rAC) > 0);
                        mysqli_stmt_close($stmtAusCub);
                    }
                } else {
                    $stmtAusCub = mysqli_prepare(
                        $conn,
                        "SELECT id FROM reemplazos_preceptores
                         WHERE preceptor_reemplazante_id = ?
                           AND activo = 1
                           AND (fecha_fin IS NULL OR fecha_fin >= ?)
                         LIMIT 1"
                    );
                    if ($stmtAusCub) {
                        mysqli_stmt_bind_param($stmtAusCub, "is", $ausente_id, $fecha_inicio_sql);
                        mysqli_stmt_execute($stmtAusCub);
                        $rAC = mysqli_stmt_get_result($stmtAusCub);
                        $ausenteCubriendo = ($rAC && mysqli_num_rows($rAC) > 0);
                        mysqli_stmt_close($stmtAusCub);
                    }
                }

                if ($haySolapado) {
                    $mensaje = "Este curso ya tiene un reemplazo activo en vigencia. Finalizá el reemplazo actual antes de asignar uno nuevo.";
                    $tipo_mensaje = "error";
                } elseif ($reemplazanteAusente) {
                    $mensaje = "El preceptor elegido como reemplazante figura ausente en otro reemplazo activo durante ese período y no puede cubrir otro curso.";
                    $tipo_mensaje = "error";
                } elseif ($ausenteCubriendo) {
                    $mensaje = "El preceptor titular figura actualmente como reemplazante activo en otro curso durante ese período. Finalizá primero esa cobertura antes de registrar su ausencia.";
                    $tipo_mensaje = "error";
                } else {
                    $stmtIns = mysqli_prepare(
                        $conn,
                        "INSERT INTO reemplazos_preceptores
                            (curso_id, preceptor_ausente_id, preceptor_reemplazante_id, fecha_inicio, fecha_fin, motivo, activo, asignado_por_usuario_id)
                         VALUES (?, ?, ?, ?, ?, ?, 1, ?)"
                    );
                    if ($stmtIns) {
                        mysqli_stmt_bind_param(
                            $stmtIns,
                            "iiisssi",
                            $curso_id,
                            $ausente_id,
                            $reemplazante_id,
                            $fecha_inicio_sql,
                            $fecha_fin_sql,
                            $motivo,
                            $usuario_id
                        );
                        if (mysqli_stmt_execute($stmtIns)) {
                            $nuevo_id = mysqli_insert_id($conn);
                            mysqli_stmt_close($stmtIns);
                            registrarAuditoria(
                                $conn,
                                'ASIGNAR_REEMPLAZO',
                                'reemplazos_preceptores',
                                $nuevo_id,
                                "Curso #$curso_id: preceptor #$reemplazante_id cubre a #$ausente_id"
                            );
                            // Notificar automáticamente al preceptor reemplazante (Sec_05 / Flujo_06)
                            $cursoLabelNotif = formatearCurso($cursoRow['anio'], $cursoRow['division']) . ' - ' . $cursoRow['especialidad'];
                            crearNotificacion(
                                $conn,
                                $reemplazante_id,
                                'REEMPLAZO',
                                'Nuevo reemplazo asignado',
                                "Se te asignó la cobertura temporal del curso {$cursoLabelNotif} desde " . date('d/m/Y H:i', strtotime($fecha_inicio_sql)) . ($motivo !== '' ? " (Motivo: $motivo)." : "."),
                                '../preceptor/reemplazos.php'
                            );
                            header("Location: reemplazos.php?ok=1");
                            exit;
                        } else {
                            error_log("Error al registrar reemplazo: " . mysqli_stmt_error($stmtIns));
                            $mensaje = "No se pudo registrar el reemplazo. Intentá nuevamente.";
                            $tipo_mensaje = "error";
                            mysqli_stmt_close($stmtIns);
                        }
                    }
                }
            }
        }
    }
}

if ($_SERVER["REQUEST_METHOD"] !== "POST" && $mensaje === "" && isset($_GET["ok"])) {
    if ($_GET["ok"] === "1") {
        $mensaje = "Reemplazo asignado correctamente.";
        $tipo_mensaje = "success";
    } elseif ($_GET["ok"] === "2") {
        $mensaje = "Reemplazo finalizado correctamente.";
        $tipo_mensaje = "success";
    }
}

// Cursos activos con su preceptor titular actual
$cursos = [];
$resCursos = mysqli_query(
    $conn,
    "SELECT c.id, c.anio, c.division, c.especialidad, c.ciclo_lectivo,
            ap.preceptor_id AS titular_id,
            u.apellido AS titular_apellido, u.nombre AS titular_nombre
     FROM cursos c
     LEFT JOIN asignaciones_preceptores ap ON ap.curso_id = c.id AND ap.activo = 1 AND ap.tipo = 'Titular'
     LEFT JOIN usuarios u ON u.id = ap.preceptor_id AND u.activo = 1
     WHERE c.activo = 1
     ORDER BY c.anio, c.division"
);
if ($resCursos) {
    while ($row = mysqli_fetch_assoc($resCursos)) {
        $cursos[] = $row;
    }
}

// Preceptores activos
$preceptores = [];
$resPrec = mysqli_query(
    $conn,
    "SELECT u.id, u.nombre, u.apellido
     FROM usuarios u
     INNER JOIN roles r ON r.id = u.rol_id
     WHERE r.nombre = 'Preceptor' AND u.activo = 1
     ORDER BY u.apellido, u.nombre"
);
if ($resPrec) {
    while ($row = mysqli_fetch_assoc($resPrec)) {
        $preceptores[] = $row;
    }
}

// Reemplazos activos livianos para validación de solapamientos en el formulario
$reemplazosActivosJs = [];
$resReeAct = mysqli_query(
    $conn,
    "SELECT preceptor_ausente_id, preceptor_reemplazante_id, fecha_inicio, fecha_fin
     FROM reemplazos_preceptores
     WHERE activo = 1
       AND (fecha_fin IS NULL OR fecha_fin >= NOW())"
);
if ($resReeAct) {
    while ($row = mysqli_fetch_assoc($resReeAct)) {
        $reemplazosActivosJs[] = [
            'ausente_id' => (int)$row['preceptor_ausente_id'],
            'reemplazante_id' => (int)$row['preceptor_reemplazante_id'],
            'fecha_inicio' => str_replace(' ', 'T', substr((string)$row['fecha_inicio'], 0, 16)),
            'fecha_fin' => $row['fecha_fin'] ? str_replace(' ', 'T', substr((string)$row['fecha_fin'], 0, 16)) : null,
        ];
    }
}

// Listado de reemplazos: carga bajo demanda (no consulta todo al entrar)
$buscarReempDir = trim($_GET['buscar_reemp'] ?? '');
$estadoReempDir = trim($_GET['estado_reemp'] ?? '');
if (!in_array($estadoReempDir, ['', 'activo', 'finalizado', 'todos'], true)) {
    $estadoReempDir = '';
}
$debeCargarReempDir = ($buscarReempDir !== '' || $estadoReempDir !== '' || isset($_GET['ok']));

$reemplazos = [];
if ($debeCargarReempDir) {
    $whereRD = " WHERE 1 = 1 ";
    $typesRD = "";
    $paramsRD = [];
    if ($estadoReempDir === 'activo') {
        $whereRD .= " AND r.activo = 1 AND (r.fecha_fin IS NULL OR r.fecha_fin >= NOW()) ";
    } elseif ($estadoReempDir === 'finalizado') {
        $whereRD .= " AND (r.activo = 0 OR (r.fecha_fin IS NOT NULL AND r.fecha_fin < NOW())) ";
    }
    if ($buscarReempDir !== '') {
        $whereRD .= " AND (c.especialidad LIKE ? OR u_aus.nombre LIKE ? OR u_aus.apellido LIKE ? OR u_ree.nombre LIKE ? OR u_ree.apellido LIKE ? OR r.motivo LIKE ?) ";
        $likeRD = '%' . $buscarReempDir . '%';
        array_push($paramsRD, $likeRD, $likeRD, $likeRD, $likeRD, $likeRD, $likeRD);
        $typesRD .= "ssssss";
    }
    $stmtReemp = mysqli_prepare(
        $conn,
        "SELECT
            r.id, r.curso_id, r.preceptor_ausente_id, r.preceptor_reemplazante_id, r.fecha_inicio, r.fecha_fin, r.motivo, r.activo,
            c.anio, c.division, c.especialidad,
            u_aus.nombre AS aus_nombre, u_aus.apellido AS aus_apellido,
            u_ree.nombre AS ree_nombre, u_ree.apellido AS ree_apellido
         FROM reemplazos_preceptores r
         INNER JOIN cursos c ON c.id = r.curso_id
         INNER JOIN usuarios u_aus ON u_aus.id = r.preceptor_ausente_id
         INNER JOIN usuarios u_ree ON u_ree.id = r.preceptor_reemplazante_id
         $whereRD
         ORDER BY r.activo DESC, r.fecha_inicio DESC
         LIMIT 50"
    );
    if ($stmtReemp) {
        if ($typesRD !== '') {
            mysqli_stmt_bind_param($stmtReemp, $typesRD, ...$paramsRD);
        }
        mysqli_stmt_execute($stmtReemp);
        $resReemp = mysqli_stmt_get_result($stmtReemp);
        while ($resReemp && ($row = mysqli_fetch_assoc($resReemp))) {
            $reemplazos[] = $row;
        }
        mysqli_stmt_close($stmtReemp);
    }
}

$preceptoresJs = array_map(fn($p) => [
    'id' => (int)$p['id'],
    'label' => $p['apellido'] . ', ' . $p['nombre'],
], $preceptores);

$sidebar = ($rolActual === "Administrador")
    ? "../includes/sidebar_admin.php"
    : "../includes/sidebar_directivo.php";
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Gestión de Reemplazos - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <style>
        .badge-act { background: #E6F4EA; color: #137333; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; }
        .badge-fin { background: #E2E8F0; color: #475569; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; }
    </style>
</head>
<body>
<div class="container">
    <?php include($sidebar); ?>

    <div class="main">
        <div class="page-header">
            <h1>Gestión de Reemplazos de Preceptores</h1>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="alert-<?php echo htmlspecialchars($tipo_mensaje, ENT_QUOTES, 'UTF-8'); ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2 style="margin-bottom:14px;">Asignar Nuevo Reemplazo</h2>
            <form method="POST">
    <?php echo csrfField(); ?>
                <div class="form-grid">
                    <div>
                        <label>Curso *</label>
                        <select name="curso_id" id="curso_id" required onchange="actualizarFormularioReemplazo()">
                            <option value="">Seleccionar curso...</option>
                            <?php foreach ($cursos as $c):
                                $titNombre = !empty($c['titular_apellido'])
                                    ? ($c['titular_apellido'] . ', ' . $c['titular_nombre'])
                                    : '';
                            ?>
                                <option
                                    value="<?php echo (int)$c['id']; ?>"
                                    data-titular-id="<?php echo (int)($c['titular_id'] ?? 0); ?>"
                                    data-titular-nombre="<?php echo htmlspecialchars($titNombre, ENT_QUOTES, 'UTF-8'); ?>"
                                >
                                    <?php echo formatearCursoHtml($c['anio'], $c['division']); ?> - <?php echo htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo (int)$c['ciclo_lectivo']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Motivo</label>
                        <input type="text" name="motivo" maxlength="255" placeholder="Ej: Licencia médica, capacitación...">
                    </div>
                    <div>
                        <label>Preceptor Ausente (Titular del curso) *</label>
                        <input type="hidden" name="preceptor_ausente_id" id="preceptor_ausente_id" value="">
                        <input type="text" id="preceptor_ausente_display" readonly placeholder="Seleccioná un curso para ver su titular..." style="opacity:0.88; cursor:not-allowed;">
                    </div>
                    <div>
                        <label>Preceptor Reemplazante *</label>
                        <select name="preceptor_reemplazante_id" id="preceptor_reemplazante_id" required disabled>
                            <option value="">Primero seleccioná un curso...</option>
                        </select>
                        <small id="reemplazante_help" style="display:block; margin-top:4px; color:var(--muted); font-size:12px;">
                            Solo se muestran preceptores disponibles (nunca el titular ausente ni preceptores ausentes en ese período).
                        </small>
                    </div>
                    <div>
                        <label>Fecha y hora de inicio *</label>
                        <input type="datetime-local" name="fecha_inicio" id="fecha_inicio" value="<?php echo date('Y-m-d\TH:i'); ?>" min="<?php echo htmlspecialchars(fechaHoraMinReemplazo(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoraMaxReemplazo(), ENT_QUOTES, 'UTF-8'); ?>" required>
                    </div>
                    <div>
                        <label>Fecha y hora de fin (opcional)</label>
                        <input type="datetime-local" name="fecha_fin" id="fecha_fin" min="<?php echo htmlspecialchars(fechaHoraMinReemplazo(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoraMaxReemplazo(), ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>
                <button type="submit" name="crear_reemplazo" id="btnAsignarReemplazo" class="btn">Asignar Reemplazo</button>
            </form>
        </div>

        <div class="card" id="reemplazos-registrados">
            <h2 style="margin-bottom:14px;">Reemplazos Registrados</h2>
            <form method="GET" action="reemplazos.php#reemplazos-registrados" class="filter-grid" style="margin-bottom:14px;">
                <div>
                    <label for="buscarReempDir">Buscar curso o preceptor</label>
                    <input type="text" id="buscarReempDir" name="buscar_reemp" placeholder="Especialidad, preceptor o motivo..." value="<?php echo htmlspecialchars($buscarReempDir, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                </div>
                <div>
                    <label for="estadoReempDir">Estado</label>
                    <select id="estadoReempDir" name="estado_reemp" style="margin-bottom:0;">
                        <option value="">Seleccionar estado...</option>
                        <option value="activo" <?php echo $estadoReempDir === 'activo' ? 'selected' : ''; ?>>Activos</option>
                        <option value="finalizado" <?php echo $estadoReempDir === 'finalizado' ? 'selected' : ''; ?>>Finalizados</option>
                        <option value="todos" <?php echo $estadoReempDir === 'todos' ? 'selected' : ''; ?>>Todos</option>
                    </select>
                </div>
                <div class="filter-buttons">
                    <button type="submit" class="btn">Buscar</button>
                    <a href="reemplazos.php?estado_reemp=activo#reemplazos-registrados" class="btn-secondary">Activos (<?php echo count($reemplazosActivosJs); ?>)</a>
                    <?php if ($debeCargarReempDir): ?>
                        <a href="reemplazos.php" class="btn-secondary">Ocultar</a>
                    <?php endif; ?>
                </div>
            </form>
            <?php if (!$debeCargarReempDir): ?>
                <p style="margin:8px 0 0; color:var(--muted); text-align:center; font-size:0.92rem;">
                    Buscá por curso/preceptor o tocá <strong>Activos (<?php echo count($reemplazosActivosJs); ?>)</strong> para consultar reemplazos registrados.
                </p>
            <?php else: ?>
            <div class="table-wrapper">
                <table>
                    <thead>
                        <tr>
                            <th>Curso</th>
                            <th>Ausente (Titular)</th>
                            <th>Reemplazante</th>
                            <th>Inicio</th>
                            <th>Fin</th>
                            <th>Estado</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($reemplazos) === 0): ?>
                            <tr><td colspan="7" style="text-align:center; color:#777;">No hay reemplazos registrados.</td></tr>
                        <?php else: ?>
                            <?php foreach ($reemplazos as $r): ?>
                                <tr>
                                    <td><strong><?php echo formatearCursoHtml($r['anio'], $r['division']); ?></strong> (<?php echo htmlspecialchars($r['especialidad'], ENT_QUOTES, 'UTF-8'); ?>)</td>
                                    <td><?php echo htmlspecialchars($r['aus_apellido'] . ', ' . $r['aus_nombre'], ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><strong><?php echo htmlspecialchars($r['ree_apellido'] . ', ' . $r['ree_nombre'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><?php echo date('d/m/Y H:i', strtotime($r['fecha_inicio'])); ?></td>
                                    <td><?php echo $r['fecha_fin'] ? date('d/m/Y H:i', strtotime($r['fecha_fin'])) : 'Indefinido'; ?></td>
                                    <td>
                                        <?php if ((int)$r['activo'] === 1): ?>
                                            <span class="badge-act">Activo</span>
                                        <?php else: ?>
                                            <span class="badge-fin">Finalizado</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ((int)$r['activo'] === 1): ?>
                                            <form method="POST" style="display:inline;" onsubmit="return confirm('¿Finalizar este reemplazo?');">
    <?php echo csrfField(); ?>
                                                <input type="hidden" name="reemplazo_id" value="<?php echo (int)$r['id']; ?>">
                                                <button type="submit" name="finalizar_reemplazo" class="btn-secondary" style="padding:5px 10px; font-size:12px;">Finalizar</button>
                                            </form>
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>
<script>
const PRECEPTORES_ACTIVOS = <?php echo json_encode($preceptoresJs, JSON_UNESCAPED_UNICODE); ?>;
const REEMPLAZOS_ACTIVOS = <?php echo json_encode($reemplazosActivosJs, JSON_UNESCAPED_UNICODE); ?>;

function rangosSeSuperponen(iniA, finA, iniB, finB) {
    if (!iniA || !iniB) return true;
    const bTerminaDespuesQueAInicia = !finB || finB >= iniA;
    const bIniciaAntesQueATermine = !finA || iniB <= finA;
    return bTerminaDespuesQueAInicia && bIniciaAntesQueATermine;
}

function actualizarFormularioReemplazo() {
    const selCurso = document.getElementById('curso_id');
    const hidAus = document.getElementById('preceptor_ausente_id');
    const dispAus = document.getElementById('preceptor_ausente_display');
    const selRee = document.getElementById('preceptor_reemplazante_id');
    const helpRee = document.getElementById('reemplazante_help');
    const btnGuardar = document.getElementById('btnAsignarReemplazo');
    const fIni = document.getElementById('fecha_inicio');
    const fFin = document.getElementById('fecha_fin');

    if (!selCurso || !hidAus || !dispAus || !selRee) return;

    const opt = selCurso.options[selCurso.selectedIndex];
    const cursoVal = selCurso.value;
    const titularId = opt ? parseInt(opt.getAttribute('data-titular-id') || '0', 10) : 0;
    const titularNombre = opt ? (opt.getAttribute('data-titular-nombre') || '') : '';
    const prevSelRee = selRee.value;

    selRee.innerHTML = '';

    if (!cursoVal) {
        hidAus.value = '';
        dispAus.value = '';
        selRee.disabled = true;
        selRee.innerHTML = '<option value="">Primero seleccioná un curso...</option>';
        if (btnGuardar) btnGuardar.disabled = false;
        if (helpRee) helpRee.textContent = 'Solo se muestran preceptores disponibles (nunca el titular ausente ni preceptores ausentes en ese período).';
        return;
    }

    if (titularId <= 0 || !titularNombre) {
        hidAus.value = '';
        dispAus.value = 'Sin preceptor titular asignado';
        selRee.disabled = true;
        selRee.innerHTML = '<option value="">Este curso no tiene titular asignado</option>';
        if (btnGuardar) btnGuardar.disabled = true;
        if (helpRee) helpRee.textContent = 'Asigná primero un preceptor titular desde Gestión de Cursos.';
        return;
    }

    hidAus.value = String(titularId);
    dispAus.value = titularNombre;

    const iniVal = fIni ? fIni.value : '';
    const finVal = fFin ? fFin.value : '';

    // Detectar preceptores que ya están ausentes en el período seleccionado
    const ausentesEnPeriodo = new Set();
    REEMPLAZOS_ACTIVOS.forEach((r) => {
        if (rangosSeSuperponen(iniVal, finVal, r.fecha_inicio, r.fecha_fin)) {
            ausentesEnPeriodo.add(r.ausente_id);
        }
    });

    const disponibles = PRECEPTORES_ACTIVOS.filter(
        (p) => p.id !== titularId && !ausentesEnPeriodo.has(p.id)
    );

    if (disponibles.length === 0) {
        selRee.disabled = true;
        selRee.innerHTML = '<option value="">No hay preceptores disponibles para cubrir este período</option>';
        if (btnGuardar) btnGuardar.disabled = true;
        if (helpRee) helpRee.textContent = 'No hay otro preceptor disponible (el resto es el mismo titular o ya figura ausente en ese período).';
        return;
    }

    selRee.disabled = false;
    if (btnGuardar) btnGuardar.disabled = false;

    const defOpt = document.createElement('option');
    defOpt.value = '';
    defOpt.textContent = 'Seleccionar preceptor reemplazante...';
    selRee.appendChild(defOpt);

    disponibles.forEach((p) => {
        const o = document.createElement('option');
        o.value = String(p.id);
        o.textContent = p.label;
        if (String(p.id) === prevSelRee) {
            o.selected = true;
        }
        selRee.appendChild(o);
    });

    if (helpRee) {
        helpRee.textContent = 'Se excluyó automáticamente a ' + titularNombre + ' y a cualquier preceptor ausente en este período.';
    }
}

(function () {
    const fIni = document.getElementById('fecha_inicio');
    const fFin = document.getElementById('fecha_fin');
    const syncFechas = () => {
        if (fIni && fFin && fIni.value) {
            fFin.min = fIni.value;
            if (fFin.value && fFin.value <= fIni.value) {
                fFin.setCustomValidity('La fecha y hora de fin debe ser posterior al inicio.');
            } else {
                fFin.setCustomValidity('');
            }
        }
        actualizarFormularioReemplazo();
    };
    if (fIni) {
        fIni.addEventListener('input', syncFechas);
        fIni.addEventListener('change', syncFechas);
    }
    if (fFin) {
        fFin.addEventListener('input', syncFechas);
        fFin.addEventListener('change', syncFechas);
    }
    document.addEventListener('DOMContentLoaded', syncFechas);
})();
</script>
</body>
</html>
