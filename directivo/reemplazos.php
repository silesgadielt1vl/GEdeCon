<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/notificaciones_helper.php");

protegerRol(["Administrador", "Directivo"]);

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
             SET activo = 0, fecha_fin = COALESCE(fecha_fin, NOW())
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
    $ausente_id = (int)($_POST["preceptor_ausente_id"] ?? 0);
    $reemplazante_id = (int)($_POST["preceptor_reemplazante_id"] ?? 0);
    $fecha_inicio = trim($_POST["fecha_inicio"] ?? "");
    $fecha_fin = trim($_POST["fecha_fin"] ?? "");
    $motivo = trim($_POST["motivo"] ?? "");

    if ($curso_id <= 0 || $ausente_id <= 0 || $reemplazante_id <= 0 || $fecha_inicio === "") {
        $mensaje = "Complete todos los campos obligatorios.";
        $tipo_mensaje = "error";
    } elseif ($ausente_id === $reemplazante_id) {
        $mensaje = "El preceptor reemplazante debe ser distinto del preceptor ausente.";
        $tipo_mensaje = "error";
    } elseif ($fecha_fin !== "" && strtotime(str_replace("T", " ", $fecha_fin)) <= strtotime(str_replace("T", " ", $fecha_inicio))) {
        $mensaje = "La fecha de fin debe ser posterior a la fecha de inicio.";
        $tipo_mensaje = "error";
    } else {
        // Validar que ambos usuarios seleccionados sean preceptores activos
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
            // Verificar que el curso no tenga ya otro reemplazo activo vigente
            $stmtSolap = mysqli_prepare(
                $conn,
                "SELECT id FROM reemplazos_preceptores WHERE curso_id = ? AND activo = 1 LIMIT 1"
            );
            $haySolapado = false;
            if ($stmtSolap) {
                mysqli_stmt_bind_param($stmtSolap, "i", $curso_id);
                mysqli_stmt_execute($stmtSolap);
                $rSol = mysqli_stmt_get_result($stmtSolap);
                $haySolapado = ($rSol && mysqli_num_rows($rSol) > 0);
                mysqli_stmt_close($stmtSolap);
            }

            if ($haySolapado) {
                $mensaje = "Este curso ya tiene un reemplazo activo en vigencia. Finalizá el reemplazo actual antes de asignar uno nuevo.";
                $tipo_mensaje = "error";
            } else {
                $fecha_inicio_sql = str_replace("T", " ", $fecha_inicio) . ":00";
                $fecha_fin_sql = ($fecha_fin !== "") ? (str_replace("T", " ", $fecha_fin) . ":00") : null;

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
                        crearNotificacion(
                            $conn,
                            $reemplazante_id,
                            'REEMPLAZO',
                            'Nuevo reemplazo asignado',
                            "Se te asignó la cobertura temporal del curso #$curso_id desde $fecha_inicio_sql" . ($motivo !== '' ? " (Motivo: $motivo)." : "."),
                            '../preceptor/reemplazos.php'
                        );
                        header("Location: reemplazos.php?ok=1");
                        exit;
                    } else {
                        $mensaje = "Error al registrar el reemplazo: " . mysqli_stmt_error($stmtIns);
                        $tipo_mensaje = "error";
                        mysqli_stmt_close($stmtIns);
                    }
                }
            }
        }
    }
}

if (isset($_GET["ok"])) {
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
            ap.preceptor_id AS titular_id
     FROM cursos c
     LEFT JOIN asignaciones_preceptores ap ON ap.curso_id = c.id AND ap.activo = 1 AND ap.tipo = 'Titular'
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

// Listado de reemplazos
$reemplazos = [];
$resReemp = mysqli_query(
    $conn,
    "SELECT
        r.id, r.fecha_inicio, r.fecha_fin, r.motivo, r.activo,
        c.anio, c.division, c.especialidad,
        u_aus.nombre AS aus_nombre, u_aus.apellido AS aus_apellido,
        u_ree.nombre AS ree_nombre, u_ree.apellido AS ree_apellido
     FROM reemplazos_preceptores r
     INNER JOIN cursos c ON c.id = r.curso_id
     INNER JOIN usuarios u_aus ON u_aus.id = r.preceptor_ausente_id
     INNER JOIN usuarios u_ree ON u_ree.id = r.preceptor_reemplazante_id
     ORDER BY r.activo DESC, r.fecha_inicio DESC"
);
if ($resReemp) {
    while ($row = mysqli_fetch_assoc($resReemp)) {
        $reemplazos[] = $row;
    }
}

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
    <link rel="stylesheet" href="../css/style.css?v=20261130b">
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
            <p>Asigná un preceptor reemplazante para cubrir un curso cuando el titular se encuentra ausente.</p>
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
                        <select name="curso_id" id="curso_id" required onchange="autoseleccionarTitular()">
                            <option value="">Seleccionar curso...</option>
                            <?php foreach ($cursos as $c): ?>
                                <option value="<?php echo (int)$c['id']; ?>" data-titular="<?php echo (int)($c['titular_id'] ?? 0); ?>">
                                    <?php echo (int)$c['anio']; ?>° <?php echo (int)$c['division']; ?>ª - <?php echo htmlspecialchars($c['especialidad'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo (int)$c['ciclo_lectivo']; ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Motivo</label>
                        <input type="text" name="motivo" placeholder="Ej: Licencia médica, capacitación...">
                    </div>
                    <div>
                        <label>Preceptor Ausente (Titular) *</label>
                        <select name="preceptor_ausente_id" id="preceptor_ausente_id" required>
                            <option value="">Seleccionar preceptor ausente...</option>
                            <?php foreach ($preceptores as $p): ?>
                                <option value="<?php echo (int)$p['id']; ?>">
                                    <?php echo htmlspecialchars($p['apellido'] . ', ' . $p['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Preceptor Reemplazante *</label>
                        <select name="preceptor_reemplazante_id" required>
                            <option value="">Seleccionar preceptor reemplazante...</option>
                            <?php foreach ($preceptores as $p): ?>
                                <option value="<?php echo (int)$p['id']; ?>">
                                    <?php echo htmlspecialchars($p['apellido'] . ', ' . $p['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>Fecha y hora de inicio *</label>
                        <input type="datetime-local" name="fecha_inicio" value="<?php echo date('Y-m-d\TH:i'); ?>" required>
                    </div>
                    <div>
                        <label>Fecha y hora de fin (opcional)</label>
                        <input type="datetime-local" name="fecha_fin">
                    </div>
                </div>
                <button type="submit" name="crear_reemplazo" class="btn">Asignar Reemplazo</button>
            </form>
        </div>

        <div class="card">
            <h2 style="margin-bottom:14px;">Reemplazos Registrados</h2>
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
                                    <td><strong><?php echo (int)$r['anio']; ?>° <?php echo (int)$r['division']; ?>ª</strong> (<?php echo htmlspecialchars($r['especialidad'], ENT_QUOTES, 'UTF-8'); ?>)</td>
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
        </div>
    </div>
</div>
<script>
function autoseleccionarTitular() {
    const selCurso = document.getElementById('curso_id');
    const opt = selCurso.options[selCurso.selectedIndex];
    const titularId = opt ? opt.getAttribute('data-titular') : '';
    if (titularId && titularId !== '0') {
        document.getElementById('preceptor_ausente_id').value = titularId;
    }
}
</script>
</body>
</html>
