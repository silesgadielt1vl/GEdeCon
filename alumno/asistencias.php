<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/config_institucional_helper.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/fecha_helper.php");

protegerRol(["Alumno"]);
$cfgInst = obtenerConfigInstitucional($conn);
$pctMinAsist = (int)$cfgInst['porcentaje_asistencia_minimo'];
$limiteNivel3 = (float)$cfgInst['alerta_nivel_3_faltas'];

$usuario_id = (int)$_SESSION['usuario_id'];

$stmtAl = mysqli_prepare($conn, "SELECT id, legajo FROM alumnos WHERE usuario_id = ? LIMIT 1");
mysqli_stmt_bind_param($stmtAl, "i", $usuario_id);
mysqli_stmt_execute($stmtAl);
$resAl = mysqli_stmt_get_result($stmtAl);
$alumno = mysqli_fetch_assoc($resAl);
mysqli_stmt_close($stmtAl);

if (!$alumno) {
    gedeconMostrarError('Perfil no encontrado', 'No se encontró el legajo de alumno asociado a este usuario.', 404);
}

$alumno_id = (int)$alumno['id'];
$filtro_materia = (int)($_GET['materia_id'] ?? 0);
$fecha_desde_al = trim((string)($_GET['fecha_desde'] ?? ''));
$fecha_hasta_al = trim((string)($_GET['fecha_hasta'] ?? ''));
if ($fecha_desde_al !== '' && !esFechaValida($fecha_desde_al)) {
    $fecha_desde_al = '';
}
if ($fecha_hasta_al !== '' && !esFechaValida($fecha_hasta_al)) {
    $fecha_hasta_al = '';
}
if ($fecha_desde_al !== '' && $fecha_hasta_al !== '' && $fecha_hasta_al < $fecha_desde_al) {
    $fecha_hasta_al = $fecha_desde_al;
}
$paginaAl = max(1, (int)($_GET['page'] ?? 1));
$porPaginaAl = 25;
$faltasAnioActual = obtenerTotalFaltasInjustificadasAnio($conn, $alumno_id, (int)date('Y'));
$superoLimiteFaltas = ($faltasAnioActual >= $limiteNivel3);

// Resumen por materia (requisito del 75% por materia)
$por_materia = [];
$materiasLlevadas = [];
$stmtPM = mysqli_prepare(
    $conn,
    "SELECT
        m.id AS materia_id,
        m.nombre AS materia,
        COUNT(a.id) AS total_clases,
        SUM(CASE WHEN a.estado IN ('Presente', 'Llegada Tarde') OR a.justificada = 1 THEN 1 ELSE 0 END) AS asistencias_efectivas,
        COALESCE(SUM(CASE WHEN a.justificada = 0 THEN a.valor_falta ELSE 0.00 END), 0.00) AS faltas
     FROM asistencias a
     INNER JOIN curso_materia cm ON cm.id = a.curso_materia_id
     INNER JOIN materias m ON m.id = cm.materia_id
     WHERE a.alumno_id = ?
       AND YEAR(a.fecha) = YEAR(CURDATE())
     GROUP BY m.id, m.nombre
     ORDER BY m.nombre ASC"
);
if ($stmtPM) {
    mysqli_stmt_bind_param($stmtPM, "i", $alumno_id);
    mysqli_stmt_execute($stmtPM);
    $rPM = mysqli_stmt_get_result($stmtPM);
    while ($row = mysqli_fetch_assoc($rPM)) {
        $por_materia[] = $row;
        $tc = (int)$row['total_clases'];
        $ef = (int)$row['asistencias_efectivas'];
        if ($tc > 0 && round(($ef / $tc) * 100, 1) < $pctMinAsist) {
            $materiasLlevadas[] = $row['materia'] . ' (' . number_format(round(($ef / $tc) * 100, 1), 1, ',', '') . '%)';
        }
    }
    mysqli_stmt_close($stmtPM);
}

// Detalle de asistencias: carga bajo demanda con filtros de fecha y paginación
$verDetalle = ($filtro_materia > 0 || $fecha_desde_al !== '' || $fecha_hasta_al !== '' || isset($_GET['page']) || (isset($_GET['ver_historial']) && $_GET['ver_historial'] === '1'));
$registros = [];
$totalRegAl = 0;
$totalPagAl = 1;
if ($verDetalle) {
    $whereAl = " WHERE a.alumno_id = ? ";
    $typesAl = "i";
    $paramsAl = [$alumno_id];
    if ($filtro_materia > 0) {
        $whereAl .= " AND m.id = ? ";
        $typesAl .= "i";
        $paramsAl[] = $filtro_materia;
    }
    if ($fecha_desde_al !== '') {
        $whereAl .= " AND a.fecha >= ? ";
        $typesAl .= "s";
        $paramsAl[] = $fecha_desde_al;
    }
    if ($fecha_hasta_al !== '') {
        $whereAl .= " AND a.fecha <= ? ";
        $typesAl .= "s";
        $paramsAl[] = $fecha_hasta_al;
    }

    $stmtCntAl = mysqli_prepare(
        $conn,
        "SELECT COUNT(*) AS total
         FROM asistencias a
         LEFT JOIN curso_materia cm ON cm.id = a.curso_materia_id
         LEFT JOIN materias m ON m.id = cm.materia_id
         $whereAl"
    );
    if ($stmtCntAl) {
        mysqli_stmt_bind_param($stmtCntAl, $typesAl, ...$paramsAl);
        mysqli_stmt_execute($stmtCntAl);
        $totalRegAl = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCntAl))['total'] ?? 0);
        mysqli_stmt_close($stmtCntAl);
    }

    $totalPagAl = max(1, (int)ceil($totalRegAl / $porPaginaAl));
    if ($paginaAl > $totalPagAl) {
        $paginaAl = $totalPagAl;
    }
    $offsetAl = ($paginaAl - 1) * $porPaginaAl;

    $sqlDet = "
        SELECT a.fecha, a.estado, a.valor_falta, a.minutos_tarde, a.justificada, m.nombre AS materia, c.anio, c.division
        FROM asistencias a
        INNER JOIN cursos c ON c.id = a.curso_id
        LEFT JOIN curso_materia cm ON cm.id = a.curso_materia_id
        LEFT JOIN materias m ON m.id = cm.materia_id
        $whereAl
        ORDER BY a.fecha DESC, a.id DESC
        LIMIT ? OFFSET ?
    ";

    $stmtDet = mysqli_prepare($conn, $sqlDet);
    if ($stmtDet) {
        $typesPagAl = $typesAl . "ii";
        $paramsPagAl = array_merge($paramsAl, [$porPaginaAl, $offsetAl]);
        mysqli_stmt_bind_param($stmtDet, $typesPagAl, ...$paramsPagAl);
        mysqli_stmt_execute($stmtDet);
        $rDet = mysqli_stmt_get_result($stmtDet);
        while ($row = mysqli_fetch_assoc($rDet)) {
            $registros[] = $row;
        }
        mysqli_stmt_close($stmtDet);
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Mis Asistencias - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261218a">
    <style>
        .badge-ok { background: #E6F4EA; color: #137333; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; }
        .badge-risk { background: #FCE8E6; color: #C5221F; padding: 4px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; }
    </style>
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_alumno.php"); ?>

    <div class="main">
        <h1>Mis Asistencias</h1>
        <p style="color:var(--muted); margin-top:4px; margin-bottom:20px;">Seguimiento de asistencia por materia (se requiere al menos <?php echo $pctMinAsist; ?>% por materia para aprobar)</p>

        <?php if ($superoLimiteFaltas): ?>
            <div class="alert-error" style="margin-bottom:20px;">
                <strong>Límite de inasistencias superado (<?php echo number_format($faltasAnioActual, 2, ',', ''); ?> / <?php echo formatearNumeroFalta($limiteNivel3); ?>):</strong>
                Ya te llevaste todas las materias en las que tenés menos del <?php echo $pctMinAsist; ?>% de asistencia<?php echo count($materiasLlevadas) > 0 ? ': <strong>' . htmlspecialchars(implode(', ', $materiasLlevadas), ENT_QUOTES, 'UTF-8') . '</strong>.' : '.'; ?>
            </div>
        <?php endif; ?>

        <div class="card">
            <h2 style="margin-bottom:12px;">Estado por materia</h2>
            <?php if (count($por_materia) === 0): ?>
                <p style="color:var(--muted);">Aún no hay registros agrupados por materia.</p>
            <?php else: ?>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Materia</th>
                                <th>Clases registradas</th>
                                <th>Faltas</th>
                                <th>% Asistencia</th>
                                <th>Condición (<?php echo $pctMinAsist; ?>%)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($por_materia as $pm):
                                $pct = (int)$pm['total_clases'] > 0
                                    ? round(((int)$pm['asistencias_efectivas'] / (int)$pm['total_clases']) * 100, 1)
                                    : 100.0;
                            ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($pm['materia'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><?php echo (int)$pm['total_clases']; ?></td>
                                    <td><?php echo number_format((float)$pm['faltas'], 2); ?></td>
                                    <td><strong><?php echo number_format($pct, 1); ?>%</strong></td>
                                    <td>
                                        <?php if ($pct >= $pctMinAsist): ?>
                                            <span class="badge-ok">En condiciones</span>
                                        <?php else: ?>
                                            <span class="badge-risk"><?php echo $superoLimiteFaltas ? "Se la llevó (&lt; {$pctMinAsist}%)" : "Debajo del {$pctMinAsist}%"; ?></span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="card" id="historial-detallado">
            <h2 style="margin-bottom:14px;">Historial detallado<?php echo $verDetalle ? ' (' . $totalRegAl . ')' : ''; ?></h2>
            <form method="GET" action="asistencias.php#historial-detallado" class="filter-grid" style="margin-bottom:16px;">
                <input type="hidden" name="ver_historial" value="1">
                <div>
                    <label for="alMateriaFiltro">Materia</label>
                    <select id="alMateriaFiltro" name="materia_id" style="max-width:100%; margin-bottom:0;">
                        <option value="0">Todas las materias</option>
                        <?php foreach ($por_materia as $pm): ?>
                            <option value="<?php echo (int)$pm['materia_id']; ?>" <?php echo $filtro_materia === (int)$pm['materia_id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($pm['materia'], ENT_QUOTES, 'UTF-8'); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="alFechaDesde">Desde</label>
                    <input type="date" id="alFechaDesde" name="fecha_desde" min="<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($fecha_desde_al, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                </div>
                <div>
                    <label for="alFechaHasta">Hasta</label>
                    <input type="date" id="alFechaHasta" name="fecha_hasta" min="<?php echo htmlspecialchars($fecha_desde_al !== '' ? $fecha_desde_al : fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>" max="<?php echo htmlspecialchars(fechaHoy(), ENT_QUOTES, 'UTF-8'); ?>" value="<?php echo htmlspecialchars($fecha_hasta_al, ENT_QUOTES, 'UTF-8'); ?>" style="margin-bottom:0;">
                </div>
                <div class="filter-buttons">
                    <button type="submit" class="btn">Filtrar / Ver</button>
                    <?php if ($verDetalle): ?>
                        <a href="asistencias.php" class="btn-secondary">Ocultar</a>
                    <?php endif; ?>
                </div>
            </form>

            <?php if (!$verDetalle): ?>
                <p style="color:var(--muted); text-align:center; margin:8px 0 0;">Elegí una materia, un rango de fechas o tocá <strong>Filtrar / Ver</strong> para consultar tu historial detallado.</p>
            <?php elseif (count($registros) === 0): ?>
                <p style="color:var(--muted);">No se encontraron registros de asistencia.</p>
            <?php else: ?>
                <div class="table-wrapper">
                    <table>
                        <thead>
                            <tr>
                                <th>Fecha</th>
                                <th>Materia</th>
                                <th>Curso</th>
                                <th>Estado</th>
                                <th>Demora</th>
                                <th>Valor falta</th>
                                <th>Justificada</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($registros as $r): ?>
                                <tr>
                                    <td><?php echo date('d/m/Y', strtotime($r['fecha'])); ?></td>
                                    <td><?php echo htmlspecialchars($r['materia'] ?? 'Sin materia', ENT_QUOTES, 'UTF-8'); ?></td>
                                    <td><?php echo formatearCursoHtml($r['anio'], $r['division']); ?></td>
                                    <td><strong><?php echo htmlspecialchars($r['estado'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><?php echo $r['minutos_tarde'] !== null ? ((int)$r['minutos_tarde'] . ' min') : '—'; ?></td>
                                    <td><?php echo number_format((float)$r['valor_falta'], 2); ?></td>
                                    <td><?php echo (int)$r['justificada'] === 1 ? 'Sí' : 'No'; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($totalPagAl > 1):
                    $baseAlQs = array_filter([
                        'materia_id' => $filtro_materia > 0 ? $filtro_materia : null,
                        'fecha_desde' => $fecha_desde_al !== '' ? $fecha_desde_al : null,
                        'fecha_hasta' => $fecha_hasta_al !== '' ? $fecha_hasta_al : null,
                        'ver_historial' => '1',
                    ], static fn($v) => $v !== null);
                ?>
                    <div class="ged-pagination">
                        <span>Página <?php echo $paginaAl; ?> de <?php echo $totalPagAl; ?> (<?php echo $totalRegAl; ?> registros)</span>
                        <div class="ged-pagination-links">
                            <?php if ($paginaAl > 1): ?>
                                <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseAlQs + ['page' => $paginaAl - 1]), ENT_QUOTES, 'UTF-8'); ?>#historial-detallado">← Anterior</a>
                            <?php endif; ?>
                            <?php for ($p = max(1, $paginaAl - 2); $p <= min($totalPagAl, $paginaAl + 2); $p++): ?>
                                <a class="ged-page-btn <?php echo $p === $paginaAl ? 'active' : ''; ?>" href="?<?php echo htmlspecialchars(http_build_query($baseAlQs + ['page' => $p]), ENT_QUOTES, 'UTF-8'); ?>#historial-detallado"><?php echo $p; ?></a>
                            <?php endfor; ?>
                            <?php if ($paginaAl < $totalPagAl): ?>
                                <a class="ged-page-btn" href="?<?php echo htmlspecialchars(http_build_query($baseAlQs + ['page' => $paginaAl + 1]), ENT_QUOTES, 'UTF-8'); ?>#historial-detallado">Siguiente →</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
<script>
(function () {
    var d1 = document.getElementById('alFechaDesde');
    var d2 = document.getElementById('alFechaHasta');
    function syncF(desdeCambio) {
        if (!d1 || !d2) return;
        d2.setCustomValidity('');
        d2.min = d1.value || '<?php echo htmlspecialchars(fechaMinEscolar(), ENT_QUOTES, 'UTF-8'); ?>';
        if (desdeCambio && d1.value && d2.value && d2.value < d1.value) d2.value = d1.value;
        else if (d1.value && d2.value && d2.value < d1.value) d2.setCustomValidity('La fecha Hasta no puede ser anterior a Desde.');
    }
    if (d1) { d1.addEventListener('input', function () { syncF(true); }); d1.addEventListener('change', function () { syncF(true); }); }
    if (d2) { d2.addEventListener('input', function () { syncF(false); }); d2.addEventListener('change', function () { syncF(false); }); }
})();
</script>
</body>
</html>
