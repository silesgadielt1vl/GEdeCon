<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/auditoria_helper.php");
require_once("../preceptor/horarios_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Profesor"]);
requerirPermiso($conn, 'tomar_asistencia');
asegurarEsquemaAsistencias($conn);

$profesor_id = (int)$_SESSION['usuario_id'];
$cfgInst = obtenerConfigInstitucional($conn);
$tolMin = (int)$cfgInst['minutos_tolerancia_tarde'];
$vTardeTxt = number_format((float)$cfgInst['valor_falta_tarde'], 2, ',', '');
$vApTxt = number_format((float)$cfgInst['valor_falta_ausente_presente'], 2, ',', '');
$vAusTxt = number_format((float)$cfgInst['valor_falta_ausente'], 2, ',', '');
$vMedTxt = number_format((float)$cfgInst['valor_falta_media_jornada'], 2, ',', '');
$materias = obtenerMateriasDeProfesor($conn, $profesor_id);
$materiasPorId = [];
foreach ($materias as $m) {
    $materiasPorId[(int)$m['curso_materia_id']] = $m;
}

$cm_id = (int)($_REQUEST['curso_materia_id'] ?? 0);
if ($cm_id > 0 && !isset($materiasPorId[$cm_id])) {
    $cm_id = 0;
}

$fecha = normalizarFecha($_REQUEST['fecha'] ?? null, date('Y-m-d'));

$esFechaFut = esFechaFutura($fecha);
$editable = esFechaEditableMesActual($fecha);
$avisoNoLaborable = obtenerAvisoFechaNoLaborable($conn, $fecha);
$mensaje = "";
$tipo_mensaje = "";

$materiaActual = $cm_id > 0 ? $materiasPorId[$cm_id] : null;
$curso_id = $materiaActual ? (int)$materiaActual['curso_id'] : 0;
$esDobleJornada = ($materiaActual && esTurnoDobleJornada($materiaActual['turno'] ?? null));

$alumnos = [];
$alumnosValidos = [];
if ($curso_id > 0) {
    $stmtAl = mysqli_prepare(
        $conn,
        "SELECT a.id AS alumno_id, a.legajo, u.nombre, u.apellido
         FROM alumno_curso ac
         INNER JOIN alumnos a ON a.id = ac.alumno_id
         INNER JOIN usuarios u ON u.id = a.usuario_id
         WHERE ac.curso_id = ? AND ac.es_actual = 1 AND a.estado = 'Activo' AND u.activo = 1
         ORDER BY u.apellido ASC, u.nombre ASC"
    );
    if ($stmtAl) {
        mysqli_stmt_bind_param($stmtAl, "i", $curso_id);
        mysqli_stmt_execute($stmtAl);
        $rAl = mysqli_stmt_get_result($stmtAl);
        while ($rAl && ($row = mysqli_fetch_assoc($rAl))) {
            $alumnos[] = $row;
            $alumnosValidos[(int)$row['alumno_id']] = true;
        }
        mysqli_stmt_close($stmtAl);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar_asistencia'])) {
    if (!verificarCsrf()) {
        $mensaje = "Token de seguridad inválido.";
        $tipo_mensaje = "error";
    } elseif (!$materiaActual) {
        $mensaje = "No tenés permiso para tomar asistencia en esta materia.";
        $tipo_mensaje = "error";
    } elseif (!$editable) {
        $mensaje = $esFechaFut
            ? "No se puede registrar asistencia en fechas futuras."
            : "Mes cerrado: solo se pueden registrar o modificar asistencias del mes en curso.";
        $tipo_mensaje = "error";
    } else {
        $estadosPost = $_POST['estado'] ?? [];
        $minutosPost = $_POST['minutos'] ?? [];
        $mediaPost = $_POST['media_jornada'] ?? [];
        $horaIngreso = date('H:i:s');
        $guardados = 0;
        $alertasGeneradas = 0;

        $stmtUp = mysqli_prepare(
            $conn,
            "INSERT INTO asistencias
                (alumno_id, curso_id, curso_materia_id, fecha, hora_catedra, hora_ingreso, estado, valor_falta, es_media_jornada, minutos_tarde, registrado_por_usuario_id)
             VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                hora_ingreso = VALUES(hora_ingreso),
                estado = VALUES(estado),
                valor_falta = VALUES(valor_falta),
                es_media_jornada = VALUES(es_media_jornada),
                minutos_tarde = VALUES(minutos_tarde),
                justificada = IF(VALUES(estado) = 'Presente', 0, justificada),
                certificado_id = IF(VALUES(estado) = 'Presente', NULL, certificado_id),
                registrado_por_usuario_id = VALUES(registrado_por_usuario_id),
                fecha_registro = CURRENT_TIMESTAMP"
        );

        if (!$stmtUp) {
            $mensaje = "Error al preparar el registro de asistencia. Verificá la estructura de la tabla asistencias.";
            $tipo_mensaje = "error";
        } else {
            $estadosPermitidos = ['Presente', 'Llegada Tarde', 'Ausente con Presente', 'Ausente'];
            $alumnosAEvaluar = [];
            foreach ($estadosPost as $aidRaw => $estadoReq) {
                $aid = (int)$aidRaw;
                if (!isset($alumnosValidos[$aid])) {
                    continue;
                }
                if (!in_array($estadoReq, $estadosPermitidos, true)) {
                    $estadoReq = 'Presente';
                }
                $minRaw = null;
                if ($estadoReq === 'Llegada Tarde' && isset($minutosPost[$aid]) && $minutosPost[$aid] !== '') {
                    $minCand = (int)$minutosPost[$aid];
                    $minRaw = $minCand > 0 ? min(180, $minCand) : null;
                }
                $estadoFinal = ($estadoReq === 'Llegada Tarde')
                    ? resolverEstadoPorDemora($estadoReq, $minRaw, $cfgInst)
                    : $estadoReq;
                $esMedia = ($esDobleJornada && !empty($mediaPost[$aid]) && $estadoFinal === 'Ausente') ? 1 : 0;
                $valorFalta = calcularValorFalta($estadoFinal, $esMedia === 1, $cfgInst);
                $horaReal = ($estadoFinal === 'Ausente') ? null : $horaIngreso;

                mysqli_stmt_bind_param(
                    $stmtUp,
                    "iiisssdiii",
                    $aid,
                    $curso_id,
                    $cm_id,
                    $fecha,
                    $horaReal,
                    $estadoFinal,
                    $valorFalta,
                    $esMedia,
                    $minRaw,
                    $profesor_id
                );
                if (mysqli_stmt_execute($stmtUp)) {
                    $guardados++;
                    $alumnosAEvaluar[] = [$aid, $estadoFinal];
                }
            }
            mysqli_stmt_close($stmtUp);

            foreach ($alumnosAEvaluar as [$aidEv, $estadoEv]) {
                $al = evaluarYGenerarAlertas($conn, $aidEv, $estadoEv, $fecha);
                $alertasGeneradas += count($al);
            }

            registrarAuditoria(
                $conn,
                'TOMAR_ASISTENCIA_PROFESOR',
                'asistencias',
                $cm_id,
                "Profesor registró asistencia para curso #$curso_id materia #$cm_id fecha $fecha ($guardados alumnos)"
            );

            $mensaje = "Asistencia guardada correctamente ($guardados alumnos)." . ($alertasGeneradas > 0 ? " Se generaron $alertasGeneradas alerta(s) automática(s)." : "");
            $tipo_mensaje = "success";
        }
    }
}

$asistenciasPrevias = [];
if ($cm_id > 0) {
    $stmtPrev = mysqli_prepare(
        $conn,
        "SELECT alumno_id, estado, minutos_tarde, es_media_jornada
         FROM asistencias
         WHERE curso_materia_id = ? AND fecha = ?"
    );
    if (!$stmtPrev) {
        $stmtPrev = mysqli_prepare(
            $conn,
            "SELECT alumno_id, estado, NULL AS minutos_tarde, 0 AS es_media_jornada
             FROM asistencias
             WHERE curso_materia_id = ? AND fecha = ?"
        );
    }
    if ($stmtPrev) {
        mysqli_stmt_bind_param($stmtPrev, "is", $cm_id, $fecha);
        mysqli_stmt_execute($stmtPrev);
        $rP = mysqli_stmt_get_result($stmtPrev);
        while ($rP && ($row = mysqli_fetch_assoc($rP))) {
            $asistenciasPrevias[(int)$row['alumno_id']] = $row;
        }
        mysqli_stmt_close($stmtPrev);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Tomar Asistencia - Profesor - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_profesor.php"); ?>

    <div class="main">
        <div class="page-header">
            <h1>Tomar Asistencia por Materia</h1>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="<?php echo $tipo_mensaje === 'success' ? 'alert-success' : 'alert-error'; ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <?php if ($avisoNoLaborable !== null): ?>
            <div class="alert-warning"><?php echo htmlspecialchars($avisoNoLaborable, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <?php if (!$editable): ?>
            <div class="alert-warning">
                <?php echo $esFechaFut
                    ? 'No se puede registrar asistencia en fechas futuras. Seleccioná hoy o un día anterior del mes en curso.'
                    : 'La fecha seleccionada corresponde a un mes cerrado. Solo se permite consulta.'; ?>
            </div>
        <?php endif; ?>

        <div class="filter-box">
            <form method="GET" class="filter-grid">
                <div>
                    <label for="curso_materia_id">Curso y Materia</label>
                    <select id="curso_materia_id" name="curso_materia_id" onchange="this.form.submit()">
                        <option value="0">— Seleccioná un curso y materia —</option>
                        <?php foreach ($materias as $m): ?>
                            <option value="<?php echo (int)$m['curso_materia_id']; ?>" <?php echo (int)$m['curso_materia_id'] === $cm_id ? 'selected' : ''; ?>>
                                <?php echo formatearCursoHtml($m['anio'], $m['division']) . ' (' . htmlspecialchars($m['especialidad'], ENT_QUOTES, 'UTF-8') . ') — ' . htmlspecialchars($m['materia_nombre'], ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="fecha">Fecha</label>
                    <input type="date" id="fecha" name="fecha" value="<?php echo htmlspecialchars($fecha, ENT_QUOTES, 'UTF-8'); ?>" min="<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>" onchange="this.form.submit()">
                </div>
                <div>
                    <label for="buscarAlumno">Buscar alumno</label>
                    <input type="text" id="buscarAlumno" placeholder="Filtrar por nombre o apellido...">
                </div>
            </form>
        </div>

        <?php if (!$materiaActual): ?>
            <div class="card" style="text-align:center; padding:34px 20px;">
                <p style="margin:0; color:var(--muted); font-size:0.95rem;">
                    Seleccioná un <strong>Curso y Materia</strong> arriba para cargar la lista de alumnos y tomar asistencia.
                </p>
            </div>
        <?php else:
            $detTurnoMat = obtenerDetalleTurno($materiaActual['turno'] ?? null);
        ?>
            <div class="card">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:14px;">
                    <div>
                        <h2 style="margin:0;"><?php echo htmlspecialchars($materiaActual['materia_nombre'], ENT_QUOTES, 'UTF-8'); ?> — <?php echo formatearCursoHtml($materiaActual['anio'], $materiaActual['division']); ?></h2>
                        <div style="font-size:13px; color:var(--muted); margin-top:4px;">
                            <strong>Aula:</strong> <?php echo htmlspecialchars($materiaActual['aula'] ?: 'Sin asignar', ENT_QUOTES, 'UTF-8'); ?>
                            &nbsp;|&nbsp;
                            <strong>Turno:</strong> <?php echo htmlspecialchars($detTurnoMat['nombre'] . ' (' . $detTurnoMat['rango'] . ')', ENT_QUOTES, 'UTF-8'); ?>
                        </div>
                    </div>
                    <?php if ($editable && count($alumnos) > 0): ?>
                        <button type="button" id="btnTodosPresentes" class="btn-secondary" style="padding:8px 14px; font-size:0.84rem;">Marcar todos Presentes</button>
                    <?php endif; ?>
                </div>
                <?php if (count($alumnos) === 0): ?>
                    <p>No hay alumnos activos inscriptos en este curso.</p>
                <?php else: ?>
                    <form method="POST" id="formAsistencia">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="curso_materia_id" value="<?php echo $cm_id; ?>">
                        <input type="hidden" name="fecha" value="<?php echo htmlspecialchars($fecha, ENT_QUOTES, 'UTF-8'); ?>">

                        <div class="asist-summary-bar" aria-live="polite">
                            <div class="asist-stat-pill st-presente"><span>Presentes</span><strong id="cnt-presente">0</strong></div>
                            <div class="asist-stat-pill st-tarde"><span>Tardes</span><strong id="cnt-tarde">0</strong></div>
                            <div class="asist-stat-pill st-ap"><span>Ausente c/ Pres.</span><strong id="cnt-ap">0</strong></div>
                            <div class="asist-stat-pill st-ausente"><span>Ausentes</span><strong id="cnt-ausente">0</strong></div>
                        </div>

                        <div class="table-wrapper asist-responsive-table" style="margin-bottom:18px;">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Alumno</th>
                                        <th class="cell-minutos">Demora (min)</th>
                                        <?php if ($esDobleJornada): ?><th class="cell-media">Media jornada (0,50)</th><?php endif; ?>
                                        <th class="actions-header">Estado de Asistencia</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($alumnos as $al):
                                        $aid = (int)$al['alumno_id'];
                                        $prev = $asistenciasPrevias[$aid] ?? null;
                                        $estActual = $prev['estado'] ?? 'Presente';
                                        $minActual = $prev['minutos_tarde'] ?? '';
                                        $mediaActual = (int)($prev['es_media_jornada'] ?? 0) === 1;
                                        $searchKey = mb_strtolower($al['apellido'] . ' ' . $al['nombre'], 'UTF-8');
                                        $puedeEditarMin = $editable && ($estActual === 'Llegada Tarde');
                                    ?>
                                        <tr class="fila-alumno" data-search="<?php echo htmlspecialchars($searchKey, ENT_QUOTES, 'UTF-8'); ?>">
                                            <td class="asist-cell-alumno">
                                                <strong><?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                                <span class="asist-mobile-badge" id="badge-prof-<?php echo $aid; ?>" data-estado="<?php echo htmlspecialchars($estActual, ENT_QUOTES, 'UTF-8'); ?>">
                                                    <?php echo htmlspecialchars($estActual, ENT_QUOTES, 'UTF-8'); ?>
                                                </span>
                                            </td>
                                            <td class="cell-minutos" data-label="Demora (min — solo Llegada Tarde)">
                                                <input class="input-min" id="min-prof-<?php echo $aid; ?>" type="number" name="minutos[<?php echo $aid; ?>]" min="1" max="180" value="<?php echo $estActual === 'Llegada Tarde' ? htmlspecialchars((string)$minActual, ENT_QUOTES, 'UTF-8') : ''; ?>" placeholder="<?php echo $puedeEditarMin ? 'Ej: 10' : '—'; ?>" <?php echo !$puedeEditarMin ? 'disabled' : ''; ?> style="margin-bottom:0; max-width:110px;">
                                            </td>
                                            <?php if ($esDobleJornada): ?>
                                                <td class="cell-media" data-label="Media jornada (0,50)">
                                                    <label style="display:inline-flex; align-items:center; gap:6px; margin:0; font-weight:500;">
                                                        <input type="checkbox" name="media_jornada[<?php echo $aid; ?>]" value="1" <?php echo $mediaActual ? 'checked' : ''; ?> <?php echo !$editable ? 'disabled' : ''; ?>>
                                                        0,50 falta
                                                    </label>
                                                </td>
                                            <?php endif; ?>
                                            <td class="cell-actions" data-label="Estado de Asistencia (P · T · AP · A)">
                                                <input type="hidden" class="input-estado" id="estado-prof-<?php echo $aid; ?>" data-alumno-id="<?php echo $aid; ?>" name="estado[<?php echo $aid; ?>]" value="<?php echo htmlspecialchars($estActual, ENT_QUOTES, 'UTF-8'); ?>">
                                                <div class="btn-group-asistencia" role="group" aria-label="Estado de asistencia de <?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?>" data-alumno-id="<?php echo $aid; ?>">
                                                    <button type="button" class="btn-status status-presente <?php echo $estActual === 'Presente' ? 'active' : ''; ?>" data-status="Presente" title="Presente (0,00)" aria-label="Presente" aria-pressed="<?php echo $estActual === 'Presente' ? 'true' : 'false'; ?>" <?php echo !$editable ? 'disabled' : ''; ?>>P</button>
                                                    <button type="button" class="btn-status status-tarde <?php echo $estActual === 'Llegada Tarde' ? 'active' : ''; ?>" data-status="Llegada Tarde" title="Llegada Tarde hasta <?php echo $tolMin; ?> min" aria-label="Llegada Tarde" aria-pressed="<?php echo $estActual === 'Llegada Tarde' ? 'true' : 'false'; ?>" <?php echo !$editable ? 'disabled' : ''; ?>>T</button>
                                                    <button type="button" class="btn-status status-ausente-p <?php echo $estActual === 'Ausente con Presente' ? 'active' : ''; ?>" data-status="Ausente con Presente" title="Ausente con Presente más de <?php echo $tolMin; ?> min" aria-label="Ausente con Presente" aria-pressed="<?php echo $estActual === 'Ausente con Presente' ? 'true' : 'false'; ?>" <?php echo !$editable ? 'disabled' : ''; ?>>AP</button>
                                                    <button type="button" class="btn-status status-ausente <?php echo $estActual === 'Ausente' ? 'active' : ''; ?>" data-status="Ausente" title="Ausente (1,00)" aria-label="Ausente" aria-pressed="<?php echo $estActual === 'Ausente' ? 'true' : 'false'; ?>" <?php echo !$editable ? 'disabled' : ''; ?>>A</button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <tr id="sinResultadosAlumnoProf" style="display:none;">
                                        <td colspan="<?php echo $esDobleJornada ? 4 : 3; ?>" style="text-align:center; padding:18px; color:var(--muted);">No se encontraron alumnos que coincidan con la búsqueda.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="form-submit-container">
                            <button type="submit" name="guardar_asistencia" class="btn" <?php echo !$editable ? 'disabled' : ''; ?>>Confirmar y guardar asistencia</button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<script>
(function () {
    var dirty = false;
    var form = document.getElementById('formAsistencia');
    if (form) {
        form.addEventListener('change', function () { dirty = true; });
        form.addEventListener('submit', function () { dirty = false; });
        window.addEventListener('beforeunload', function (e) {
            if (!dirty) return;
            e.preventDefault();
            e.returnValue = '';
        });
    }
    var esMesEditable = <?php echo $editable ? 'true' : 'false'; ?>;
    function actualizarResumen() {
        var p = 0, t = 0, ap = 0, a = 0;
        document.querySelectorAll('.input-estado').forEach(function (inp) {
            if (inp.value === 'Presente') p++;
            else if (inp.value === 'Llegada Tarde') t++;
            else if (inp.value === 'Ausente con Presente') ap++;
            else if (inp.value === 'Ausente') a++;
        });
        var ep = document.getElementById('cnt-presente');
        var et = document.getElementById('cnt-tarde');
        var eap = document.getElementById('cnt-ap');
        var ea = document.getElementById('cnt-ausente');
        if (ep) ep.textContent = p;
        if (et) et.textContent = t;
        if (eap) eap.textContent = ap;
        if (ea) ea.textContent = a;
    }
    function aplicarEstadoAlumno(aid, status) {
        var inp = document.getElementById('estado-prof-' + aid);
        if (inp) inp.value = status;
        var group = document.querySelector('.btn-group-asistencia[data-alumno-id="' + aid + '"]');
        if (group) {
            group.querySelectorAll('.btn-status').forEach(function (b) {
                var activo = b.getAttribute('data-status') === status;
                b.classList.toggle('active', activo);
                b.setAttribute('aria-pressed', activo ? 'true' : 'false');
            });
        }
        var badge = document.getElementById('badge-prof-' + aid);
        if (badge) {
            badge.textContent = status;
            badge.setAttribute('data-estado', status);
        }
        var minInp = document.getElementById('min-prof-' + aid);
        if (!minInp) return;
        var habilitar = esMesEditable && status === 'Llegada Tarde';
        minInp.disabled = !habilitar;
        minInp.placeholder = habilitar ? 'Ej: 10' : '—';
        if (!habilitar) {
            minInp.value = '';
        }
    }
    document.querySelectorAll('.btn-group-asistencia').forEach(function (group) {
        var aid = group.getAttribute('data-alumno-id');
        var inp = document.getElementById('estado-prof-' + aid);
        if (inp) aplicarEstadoAlumno(aid, inp.value);
        group.querySelectorAll('.btn-status').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!esMesEditable) return;
                aplicarEstadoAlumno(aid, btn.getAttribute('data-status'));
                actualizarResumen();
                dirty = true;
            });
        });
    });
    actualizarResumen();

    var btnTodos = document.getElementById('btnTodosPresentes');
    if (btnTodos) {
        btnTodos.addEventListener('click', function () {
            document.querySelectorAll('.input-estado').forEach(function (inp) {
                aplicarEstadoAlumno(inp.getAttribute('data-alumno-id'), 'Presente');
            });
            actualizarResumen();
            dirty = true;
        });
    }
    var buscador = document.getElementById('buscarAlumno');
    var emptyRowProf = document.getElementById('sinResultadosAlumnoProf');
    if (buscador) {
        buscador.addEventListener('input', function () {
            var q = buscador.value.trim().toLowerCase();
            var visibles = 0;
            document.querySelectorAll('.fila-alumno').forEach(function (tr) {
                var hay = (tr.getAttribute('data-search') || '').indexOf(q) !== -1;
                tr.style.display = hay ? '' : 'none';
                if (hay) visibles++;
            });
            if (emptyRowProf) emptyRowProf.style.display = visibles === 0 ? '' : 'none';
        });
    }
})();
</script>
</body>
</html>
