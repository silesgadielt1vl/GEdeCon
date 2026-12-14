<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/asistencia_helper.php");
require_once("horarios_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Preceptor"]);
requerirPermiso($conn, 'cursos_asistencia');

$preceptor_id = (int)$_SESSION['usuario_id'];

// Filtro de fecha (por defecto hoy, validada hasta hoy sin fechas futuras)
$fecha_filtro = normalizarFechaHastaHoy($_GET['fecha'] ?? null, date('Y-m-d'));
$dia_semana_filtro = (int)date('N', strtotime($fecha_filtro));

$fecha_manana = date('Y-m-d', strtotime($fecha_filtro . ' +1 day'));
$dia_semana_manana = (int)date('N', strtotime($fecha_manana));

// Cursos asignados al preceptor (titular + reemplazos activos)
$cursos_preceptor = obtenerCursosDePreceptor($conn, $preceptor_id);
$curso_ids = array_map(fn($c) => (int)$c['id'], $cursos_preceptor);

$coberturaPorCurso = [];
foreach ($cursos_preceptor as $cp) {
    $coberturaPorCurso[(int)$cp['id']] = $cp;
}

$todas_materias = [];
$asistencias_tomadas_hoy = [];

if (count($curso_ids) > 0) {
    $placeholders = implode(',', array_fill(0, count($curso_ids), '?'));
    $types = str_repeat('i', count($curso_ids));

    // Materias con asistencia ya cargada para la fecha seleccionada
    $stmtTomadas = mysqli_prepare(
        $conn,
        "SELECT DISTINCT curso_materia_id
         FROM asistencias
         WHERE curso_id IN ($placeholders)
           AND fecha = ?"
    );
    if ($stmtTomadas) {
        $paramsTomadas = array_merge($curso_ids, [$fecha_filtro]);
        mysqli_stmt_bind_param($stmtTomadas, $types . 's', ...$paramsTomadas);
        mysqli_stmt_execute($stmtTomadas);
        $resTomadas = mysqli_stmt_get_result($stmtTomadas);
        while ($rt = mysqli_fetch_assoc($resTomadas)) {
            $asistencias_tomadas_hoy[(int)$rt['curso_materia_id']] = true;
        }
        mysqli_stmt_close($stmtTomadas);
    }

    // Obtener todas las materias asignadas a los cursos del preceptor
    $sqlMat = "
        SELECT
            cm.id AS curso_materia_id,
            m.id AS materia_id,
            m.nombre AS materia_nombre,
            cm.aula AS aula_defecto,
            c.id AS curso_id,
            c.anio,
            c.division,
            c.especialidad
        FROM curso_materia cm
        INNER JOIN materias m ON m.id = cm.materia_id
        INNER JOIN cursos c ON c.id = cm.curso_id
        WHERE cm.curso_id IN ($placeholders)
          AND cm.activo = 1
          AND m.activo = 1
        ORDER BY c.anio ASC, c.division ASC, m.nombre ASC
    ";
    $stmtMat = mysqli_prepare($conn, $sqlMat);
    if ($stmtMat) {
        mysqli_stmt_bind_param($stmtMat, $types, ...$curso_ids);
        mysqli_stmt_execute($stmtMat);
        $resMat = mysqli_stmt_get_result($stmtMat);
        while ($row = mysqli_fetch_assoc($resMat)) {
            $cmId = (int)$row['curso_materia_id'];
            $aulaDef = !empty($row['aula_defecto']) ? $row['aula_defecto'] : 'Aula 101';
            $row['horarios'] = obtenerHorariosCursoMateria($conn, $cmId, $aulaDef);
            $row['tipo_cobertura'] = $coberturaPorCurso[(int)$row['curso_id']]['tipo_cobertura'] ?? 'Titular';
            $row['titular_ausente'] = $coberturaPorCurso[(int)$row['curso_id']]['titular_ausente'] ?? null;
            $row['asistencia_cargada'] = isset($asistencias_tomadas_hoy[$cmId]);
            $todas_materias[] = $row;
        }
        mysqli_stmt_close($stmtMat);
    }
}

// Agrupar UNA sola tarjeta por materia en cada día (regla: se toma asistencia por cambio de materia, no cada hora)
$materias_hoy = [];
$materias_manana = [];

foreach ($todas_materias as $materia) {
    $agregadaHoy = false;
    $agregadaManana = false;

    foreach ($materia['horarios'] as $h) {
        if ($h['dia'] === $dia_semana_filtro && !$agregadaHoy) {
            $item = $materia;
            $item['hora_inicio'] = $h['hora_inicio'];
            $item['hora_fin'] = $h['hora_fin'];
            $item['aula'] = $h['aula'];
            $item['fecha_asistencia'] = $fecha_filtro;
            $materias_hoy[] = $item;
            $agregadaHoy = true;
        }
        if ($h['dia'] === $dia_semana_manana && !$agregadaManana) {
            $item = $materia;
            $item['hora_inicio'] = $h['hora_inicio'];
            $item['hora_fin'] = $h['hora_fin'];
            $item['aula'] = $h['aula'];
            $item['fecha_asistencia'] = $fecha_manana;
            $materias_manana[] = $item;
            $agregadaManana = true;
        }
    }
}

usort($materias_hoy, fn($a, $b) => $a['hora_inicio'] <=> $b['hora_inicio']);
usort($materias_manana, fn($a, $b) => $a['hora_inicio'] <=> $b['hora_inicio']);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>GEdeCon - Mis Cursos y Materias</title>
    <link rel="stylesheet" href="../css/style.css?v=20261214i">
    <link rel="stylesheet" href="../css/preceptor_sidebar.css">
    <link rel="stylesheet" href="../css/preceptor_cursos.css">
    <style>
        .badges-row {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-bottom: 12px;
        }
        .course-badge {
            margin-bottom: 0;
        }
        .badge-taken {
            font-size: 11px;
            font-weight: 700;
            color: #137333;
            background: #e6f4ea;
            padding: 4px 8px;
            border-radius: 6px;
        }
        .badge-reemplazo {
            font-size: 11px;
            font-weight: 700;
            color: #b45309;
            background: #fff4e5;
            padding: 4px 8px;
            border-radius: 6px;
        }
    </style>
</head>
<body>
    <div class="container">
        <?php include("../includes/sidebar_preceptor.php"); ?>

        <div class="main">
            <div class="page-header">
                <h1>Mis Cursos y Materias</h1>
                <p>Selecciona una materia para registrar la asistencia (una toma por cada nueva materia del día)</p>
            </div>

            <div class="card controls-card">
                <form method="GET" class="filter-form" id="dateFilterForm">
                    <div class="form-group">
                        <label for="fecha">Fecha para Asistencia:</label>
                        <input type="date" name="fecha" id="fecha" value="<?php echo htmlspecialchars($fecha_filtro, ENT_QUOTES, 'UTF-8'); ?>" min="<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>" onchange="document.getElementById('dateFilterForm').submit();">
                    </div>
                    <div class="form-group search-group">
                        <label for="search">Buscar:</label>
                        <input type="text" id="search" placeholder="Buscar por materia, año o división..." autocomplete="off">
                    </div>
                </form>
            </div>

            <div class="tabs-container">
                <div class="tabs-header">
                    <button type="button" class="tab-btn active" onclick="switchTab(event, 'tab-hoy')">Hoy (<?php echo date('d/m', strtotime($fecha_filtro)); ?>)</button>
                    <button type="button" class="tab-btn" onclick="switchTab(event, 'tab-manana')">Mañana (<?php echo date('d/m', strtotime($fecha_manana)); ?>)</button>
                    <button type="button" class="tab-btn" onclick="switchTab(event, 'tab-todos')">Todas mis Materias (<?php echo count($todas_materias); ?>)</button>
                </div>

                <div class="tabs-content">
                    <!-- Tab Hoy -->
                    <div id="tab-hoy" class="tab-panel active">
                        <?php if (count($materias_hoy) > 0): ?>
                            <div class="courses-grid">
                                <?php foreach ($materias_hoy as $m): ?>
                                    <a href="tomar_asistencia.php?curso_materia_id=<?php echo (int)$m['curso_materia_id']; ?>&fecha=<?php echo htmlspecialchars($m['fecha_asistencia'], ENT_QUOTES, 'UTF-8'); ?>"
                                       class="course-card"
                                       data-search="<?php echo htmlspecialchars(mb_strtolower($m['materia_nombre'] . ' ' . $m['anio'] . ' ' . $m['division'] . ' ' . $m['especialidad'], 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>">
                                        <div class="badges-row">
                                            <span class="course-badge">
                                                <?php echo obtenerRangoBloque($m['hora_inicio'], $m['hora_fin']); ?>
                                                (<?php echo htmlspecialchars(formatearEtiquetaBloque($m['hora_inicio'], $m['hora_fin']), ENT_QUOTES, 'UTF-8'); ?>)
                                            </span>
                                            <?php if ($m['asistencia_cargada']): ?>
                                                <span class="badge-taken">Asistencia registrada</span>
                                            <?php endif; ?>
                                            <?php if ($m['tipo_cobertura'] === 'Reemplazo'): ?>
                                                <span class="badge-reemplazo">Reemplazo</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="course-info">
                                            <h3><?php echo (int)$m['anio']; ?>° <?php echo (int)$m['division']; ?>ª - <?php echo htmlspecialchars($m['materia_nombre'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                            <p class="course-spec"><?php echo htmlspecialchars($m['especialidad'], ENT_QUOTES, 'UTF-8'); ?></p>
                                            <p class="course-room">Aula: <?php echo htmlspecialchars($m['aula'], ENT_QUOTES, 'UTF-8'); ?></p>
                                            <?php if ($m['tipo_cobertura'] === 'Reemplazo' && !empty($m['titular_ausente'])): ?>
                                                <p style="font-size:12px; color:#b45309; margin-top:4px;">Cubriendo a: <?php echo htmlspecialchars($m['titular_ausente'], ENT_QUOTES, 'UTF-8'); ?></p>
                                            <?php endif; ?>
                                        </div>
                                        <div class="card-action-indicator">
                                            <span><?php echo $m['asistencia_cargada'] ? 'Ver / Editar Asistencia' : 'Tomar Asistencia'; ?></span>
                                            <svg viewBox="0 0 24 24" width="18" height="18"><path d="M8.59 16.59L13.17 12 8.59 7.41 10 6l6 6-6 6-1.41-1.41z" fill="currentColor"/></svg>
                                        </div>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <p>No hay materias programadas para la fecha seleccionada (<?php echo date('d/m/Y', strtotime($fecha_filtro)); ?>). Puedes ver todas tus materias en la pestaña "Todas mis Materias".</p>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Tab Mañana -->
                    <div id="tab-manana" class="tab-panel">
                        <?php $es_manana_futura = ($fecha_manana > fechaHoy()); ?>
                        <?php if (count($materias_manana) > 0): ?>
                            <div class="courses-grid">
                                <?php foreach ($materias_manana as $m): ?>
                                    <?php $searchManana = htmlspecialchars(mb_strtolower($m['materia_nombre'] . ' ' . $m['anio'] . ' ' . $m['division'] . ' ' . $m['especialidad'], 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if ($es_manana_futura): ?>
                                    <div class="course-card-static" data-search="<?php echo $searchManana; ?>">
                                    <?php else: ?>
                                    <a href="tomar_asistencia.php?curso_materia_id=<?php echo (int)$m['curso_materia_id']; ?>&fecha=<?php echo htmlspecialchars($m['fecha_asistencia'], ENT_QUOTES, 'UTF-8'); ?>"
                                       class="course-card"
                                       data-search="<?php echo $searchManana; ?>">
                                    <?php endif; ?>
                                        <div class="badges-row">
                                            <span class="course-badge">
                                                <?php echo obtenerRangoBloque($m['hora_inicio'], $m['hora_fin']); ?>
                                                (<?php echo htmlspecialchars(formatearEtiquetaBloque($m['hora_inicio'], $m['hora_fin']), ENT_QUOTES, 'UTF-8'); ?>)
                                            </span>
                                            <?php if ($m['tipo_cobertura'] === 'Reemplazo'): ?>
                                                <span class="badge-reemplazo">Reemplazo</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="course-info">
                                            <h3><?php echo (int)$m['anio']; ?>° <?php echo (int)$m['division']; ?>ª - <?php echo htmlspecialchars($m['materia_nombre'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                            <p class="course-spec"><?php echo htmlspecialchars($m['especialidad'], ENT_QUOTES, 'UTF-8'); ?></p>
                                            <p class="course-room">Aula: <?php echo htmlspecialchars($m['aula'], ENT_QUOTES, 'UTF-8'); ?></p>
                                        </div>
                                        <div class="card-action-indicator">
                                            <?php if ($es_manana_futura): ?>
                                                <span style="color:var(--muted);">Próxima clase (disponible el <?php echo date('d/m', strtotime($fecha_manana)); ?>)</span>
                                            <?php else: ?>
                                                <span>Tomar Asistencia</span>
                                                <svg viewBox="0 0 24 24" width="18" height="18"><path d="M8.59 16.59L13.17 12 8.59 7.41 10 6l6 6-6 6-1.41-1.41z" fill="currentColor"/></svg>
                                            <?php endif; ?>
                                        </div>
                                    <?php echo $es_manana_futura ? '</div>' : '</a>'; ?>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <p>No hay materias programadas para mañana (<?php echo date('d/m/Y', strtotime($fecha_manana)); ?>).</p>
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- Tab Todos -->
                    <div id="tab-todos" class="tab-panel">
                        <?php if (count($todas_materias) > 0): ?>
                            <div class="courses-grid">
                                <?php foreach ($todas_materias as $m): ?>
                                    <div class="course-card-static" data-search="<?php echo htmlspecialchars(mb_strtolower($m['materia_nombre'] . ' ' . $m['anio'] . ' ' . $m['division'] . ' ' . $m['especialidad'], 'UTF-8'), ENT_QUOTES, 'UTF-8'); ?>">
                                        <div class="course-info">
                                            <div class="badges-row">
                                                <?php if ($m['tipo_cobertura'] === 'Reemplazo'): ?>
                                                    <span class="badge-reemplazo">Reemplazo</span>
                                                <?php endif; ?>
                                                <?php if ($m['asistencia_cargada']): ?>
                                                    <span class="badge-taken">Cargada el <?php echo date('d/m', strtotime($fecha_filtro)); ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <h3><?php echo (int)$m['anio']; ?>° <?php echo (int)$m['division']; ?>ª - <?php echo htmlspecialchars($m['materia_nombre'], ENT_QUOTES, 'UTF-8'); ?></h3>
                                            <p class="course-spec"><?php echo htmlspecialchars($m['especialidad'], ENT_QUOTES, 'UTF-8'); ?></p>

                                            <div class="schedules-list">
                                                <strong>Bloques semanales (1 toma por materia):</strong>
                                                <ul>
                                                    <?php foreach ($m['horarios'] as $h): ?>
                                                        <li>
                                                            <a href="tomar_asistencia.php?curso_materia_id=<?php echo (int)$m['curso_materia_id']; ?>&fecha=<?php echo htmlspecialchars($fecha_filtro, ENT_QUOTES, 'UTF-8'); ?>" class="schedule-link-item">
                                                                <span>
                                                                    <?php echo obtenerNombreDia($h['dia']); ?>:
                                                                    <?php echo obtenerRangoBloque($h['hora_inicio'], $h['hora_fin']); ?>
                                                                    (<?php echo htmlspecialchars($h['aula'], ENT_QUOTES, 'UTF-8'); ?>)
                                                                </span>
                                                                <svg viewBox="0 0 24 24" width="14" height="14"><path d="M5 13h11.86l-5.43 5.43 1.42 1.42L21 12l-8.15-8.15-1.42 1.42 5.43 5.43H5v2z" fill="currentColor"/></svg>
                                                            </a>
                                                        </li>
                                                    <?php endforeach; ?>
                                                </ul>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <div class="empty-state">
                                <p>No tienes materias asignadas en el sistema.</p>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
    function switchTab(evt, tabId) {
        document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
        document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
        document.getElementById(tabId).classList.add('active');
        evt.currentTarget.classList.add('active');
        document.getElementById('search').value = '';
        filterCards('');
    }

    function filterCards(query) {
        const activePanel = document.querySelector('.tab-panel.active');
        if (!activePanel) return;
        const q = query.toLowerCase();
        activePanel.querySelectorAll('.course-card, .course-card-static').forEach(card => {
            const searchText = card.getAttribute('data-search') || '';
            card.style.display = searchText.includes(q) ? '' : 'none';
        });
    }

    document.getElementById('search').addEventListener('input', function(e) {
        filterCards(e.target.value);
    });
    </script>
</body>
</html>
