<?php
/**
 * Helper centralizado para el Reporte Individual de Alumno.
 * Reutilizado por Administrador, Directivo y Preceptor (con control de cursos permitidos).
 */

require_once __DIR__ . '/asistencia_helper.php';

if (!function_exists('obtenerListaAlumnosParaReporte')) {
    /**
     * Lista alumnos activos/históricos disponibles para seleccionar en reportes individuales.
     * Si $cursoIdsPermitidos !== null (Preceptor), restringe a alumnos de esos cursos.
     */
    function obtenerListaAlumnosParaReporte(mysqli $conn, ?array $cursoIdsPermitidos = null): array
    {
        if ($cursoIdsPermitidos !== null && count($cursoIdsPermitidos) === 0) {
            return [];
        }

        $sql = "
            SELECT DISTINCT
                a.id AS alumno_id,
                u.nombre,
                u.apellido,
                u.dni,
                a.estado AS estado_alumno,
                c.id AS curso_id,
                c.anio,
                c.division,
                c.especialidad
            FROM alumnos a
            INNER JOIN usuarios u ON u.id = a.usuario_id
            LEFT JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
            LEFT JOIN cursos c ON c.id = ac.curso_id
        ";

        $params = [];
        $types = "";

        if ($cursoIdsPermitidos !== null) {
            $ids = array_values(array_unique(array_map('intval', $cursoIdsPermitidos)));
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $t = str_repeat('i', count($ids));
            $sql .= "
                WHERE (
                    EXISTS (
                        SELECT 1 FROM alumno_curso acp
                        WHERE acp.alumno_id = a.id AND acp.curso_id IN ($ph)
                    )
                    OR EXISTS (
                        SELECT 1 FROM asistencias asp
                        WHERE asp.alumno_id = a.id AND asp.curso_id IN ($ph)
                    )
                )
            ";
            $params = array_merge($ids, $ids);
            $types = $t . $t;
        }

        $sql .= " ORDER BY c.anio ASC, c.division ASC, u.apellido ASC, u.nombre ASC";

        $stmt = mysqli_prepare($conn, $sql);
        if (!$stmt) {
            return [];
        }
        if ($types !== '') {
            mysqli_stmt_bind_param($stmt, $types, ...$params);
        }
        mysqli_stmt_execute($stmt);
        $res = mysqli_stmt_get_result($stmt);
        $lista = [];
        while ($res && ($row = mysqli_fetch_assoc($res))) {
            $lista[] = $row;
        }
        mysqli_stmt_close($stmt);
        return $lista;
    }
}

if (!function_exists('obtenerReporteIndividualAlumno')) {
    /**
     * Genera el dossier completo de un alumno en un rango de fechas.
     */
    function obtenerReporteIndividualAlumno(
        mysqli $conn,
        int $alumnoId,
        string $fechaDesde,
        string $fechaHasta,
        ?array $cursoIdsPermitidos = null
    ): ?array {
        if ($alumnoId <= 0) {
            return null;
        }

        // Control de alcance para Preceptor
        if ($cursoIdsPermitidos !== null) {
            if (count($cursoIdsPermitidos) === 0) {
                return null;
            }
            $ids = array_values(array_unique(array_map('intval', $cursoIdsPermitidos)));
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $t = str_repeat('i', count($ids));
            $stmtChk = mysqli_prepare(
                $conn,
                "SELECT 1
                 FROM alumnos a
                 WHERE a.id = ?
                   AND (
                       EXISTS (SELECT 1 FROM alumno_curso ac WHERE ac.alumno_id = a.id AND ac.curso_id IN ($ph))
                       OR EXISTS (SELECT 1 FROM asistencias ax WHERE ax.alumno_id = a.id AND ax.curso_id IN ($ph))
                   )
                 LIMIT 1"
            );
            if (!$stmtChk) {
                return null;
            }
            $bindParams = array_merge([$alumnoId], $ids, $ids);
            mysqli_stmt_bind_param($stmtChk, "i" . $t . $t, ...$bindParams);
            mysqli_stmt_execute($stmtChk);
            $rChk = mysqli_stmt_get_result($stmtChk);
            $autorizado = ($rChk && mysqli_num_rows($rChk) > 0);
            mysqli_stmt_close($stmtChk);
            if (!$autorizado) {
                return null;
            }
        }

        // 1. Datos personales y curso actual
        $stmtAl = mysqli_prepare(
            $conn,
            "SELECT
                a.id AS alumno_id,
                a.fecha_nacimiento,
                a.estado AS estado_alumno,
                u.id AS usuario_id,
                u.nombre,
                u.apellido,
                u.dni,
                u.email,
                u.estado_cuenta,
                c.id AS curso_id,
                c.anio,
                c.division,
                c.especialidad,
                c.turno,
                c.ciclo_lectivo
             FROM alumnos a
             INNER JOIN usuarios u ON u.id = a.usuario_id
             LEFT JOIN alumno_curso ac ON ac.alumno_id = a.id AND ac.es_actual = 1
             LEFT JOIN cursos c ON c.id = ac.curso_id
             WHERE a.id = ?
             LIMIT 1"
        );
        if (!$stmtAl) {
            return null;
        }
        mysqli_stmt_bind_param($stmtAl, "i", $alumnoId);
        mysqli_stmt_execute($stmtAl);
        $resAl = mysqli_stmt_get_result($stmtAl);
        $alumno = $resAl ? mysqli_fetch_assoc($resAl) : null;
        mysqli_stmt_close($stmtAl);

        if (!$alumno) {
            return null;
        }

        // 2. Tutores vinculados
        $tutores = [];
        $stmtTut = mysqli_prepare(
            $conn,
            "SELECT u.nombre, u.apellido, u.dni, u.email, t.telefono, at.parentesco
             FROM alumno_tutor at
             INNER JOIN tutores t ON t.id = at.tutor_id
             INNER JOIN usuarios u ON u.id = t.usuario_id
             WHERE at.alumno_id = ?
             ORDER BY u.apellido, u.nombre"
        );
        if ($stmtTut) {
            mysqli_stmt_bind_param($stmtTut, "i", $alumnoId);
            mysqli_stmt_execute($stmtTut);
            $rT = mysqli_stmt_get_result($stmtTut);
            while ($rT && ($row = mysqli_fetch_assoc($rT))) {
                $tutores[] = $row;
            }
            mysqli_stmt_close($stmtTut);
        }

        // 3. Historial de asistencias del período
        $asistencias = [];
        $porMateria = [];
        $resumen = [
            'total_registros' => 0,
            'presentes' => 0,
            'llegadas_tarde' => 0,
            'ausentes_presente' => 0,
            'ausentes' => 0,
            'justificados' => 0,
            'efectivas' => 0,
            'faltas_injustificadas' => 0.0,
            'faltas_justificadas' => 0.0,
            'porcentaje_asistencia' => 100.0,
            'faltas_ciclo' => 0.0,
        ];

        $stmtAs = mysqli_prepare(
            $conn,
            "SELECT
                asist.id,
                asist.fecha,
                asist.estado,
                asist.minutos_tarde,
                asist.valor_falta,
                asist.justificada,
                asist.observaciones AS observacion,
                COALESCE(m.nombre, 'General') AS materia,
                c.anio,
                c.division,
                CONCAT(ur.apellido, ', ', ur.nombre) AS registrado_por
             FROM asistencias asist
             LEFT JOIN curso_materia cm ON cm.id = asist.curso_materia_id
             LEFT JOIN materias m ON m.id = cm.materia_id
             LEFT JOIN cursos c ON c.id = asist.curso_id
             LEFT JOIN usuarios ur ON ur.id = asist.registrado_por_usuario_id
             WHERE asist.alumno_id = ?
               AND asist.fecha BETWEEN ? AND ?
             ORDER BY asist.fecha DESC, asist.id DESC"
        );
        if ($stmtAs) {
            mysqli_stmt_bind_param($stmtAs, "iss", $alumnoId, $fechaDesde, $fechaHasta);
            mysqli_stmt_execute($stmtAs);
            $rAs = mysqli_stmt_get_result($stmtAs);
            while ($rAs && ($row = mysqli_fetch_assoc($rAs))) {
                $asistencias[] = $row;
                $resumen['total_registros']++;

                $est = (string)$row['estado'];
                $just = ((int)$row['justificada'] === 1);
                $val = (float)$row['valor_falta'];

                if ($est === 'Presente') {
                    $resumen['presentes']++;
                } elseif ($est === 'Llegada Tarde') {
                    $resumen['llegadas_tarde']++;
                } elseif ($est === 'Ausente con Presente') {
                    $resumen['ausentes_presente']++;
                } elseif ($est === 'Ausente') {
                    $resumen['ausentes']++;
                }

                if ($just) {
                    $resumen['justificados']++;
                    $resumen['faltas_justificadas'] += $val;
                } else {
                    $resumen['faltas_injustificadas'] += $val;
                }

                $esEfectiva = in_array($est, ['Presente', 'Llegada Tarde'], true) || $just;
                if ($esEfectiva) {
                    $resumen['efectivas']++;
                }

                $matKey = (string)$row['materia'];
                if (!isset($porMateria[$matKey])) {
                    $porMateria[$matKey] = [
                        'materia' => $matKey,
                        'clases' => 0,
                        'presentes' => 0,
                        'tardes' => 0,
                        'ausentes_p' => 0,
                        'ausentes' => 0,
                        'justificados' => 0,
                        'efectivas' => 0,
                        'faltas' => 0.0,
                        'porcentaje' => 100.0,
                    ];
                }
                $porMateria[$matKey]['clases']++;
                if ($est === 'Presente') $porMateria[$matKey]['presentes']++;
                elseif ($est === 'Llegada Tarde') $porMateria[$matKey]['tardes']++;
                elseif ($est === 'Ausente con Presente') $porMateria[$matKey]['ausentes_p']++;
                elseif ($est === 'Ausente') $porMateria[$matKey]['ausentes']++;
                if ($just) $porMateria[$matKey]['justificados']++;
                else $porMateria[$matKey]['faltas'] += $val;
                if ($esEfectiva) $porMateria[$matKey]['efectivas']++;
            }
            mysqli_stmt_close($stmtAs);
        }

        if ($resumen['total_registros'] > 0) {
            $resumen['porcentaje_asistencia'] = round(($resumen['efectivas'] / $resumen['total_registros']) * 100, 1);
        }

        ksort($porMateria, SORT_NATURAL | SORT_FLAG_CASE);
        foreach ($porMateria as &$pm) {
            $pm['porcentaje'] = $pm['clases'] > 0 ? round(($pm['efectivas'] / $pm['clases']) * 100, 1) : 100.0;
        }
        unset($pm);

        // Total faltas injustificadas del ciclo (año de fechaHasta)
        $stmtCiclo = mysqli_prepare(
            $conn,
            "SELECT COALESCE(SUM(valor_falta), 0.00) AS total
             FROM asistencias
             WHERE alumno_id = ? AND justificada = 0 AND YEAR(fecha) = YEAR(?)"
        );
        if ($stmtCiclo) {
            mysqli_stmt_bind_param($stmtCiclo, "is", $alumnoId, $fechaHasta);
            mysqli_stmt_execute($stmtCiclo);
            $rC = mysqli_stmt_get_result($stmtCiclo);
            if ($rC && ($rowC = mysqli_fetch_assoc($rC))) {
                $resumen['faltas_ciclo'] = (float)$rowC['total'];
            }
            mysqli_stmt_close($stmtCiclo);
        }

        // 4. Alertas del alumno
        $alertas = [];
        $stmtAlrt = mysqli_prepare(
            $conn,
            "SELECT id, nivel_alerta, faltas_acumuladas, fecha_generacion, notificado
             FROM alertas_asistencia
             WHERE alumno_id = ?
             ORDER BY fecha_generacion DESC
             LIMIT 20"
        );
        if ($stmtAlrt) {
            mysqli_stmt_bind_param($stmtAlrt, "i", $alumnoId);
            mysqli_stmt_execute($stmtAlrt);
            $rAlrt = mysqli_stmt_get_result($stmtAlrt);
            while ($rAlrt && ($row = mysqli_fetch_assoc($rAlrt))) {
                $alertas[] = $row;
            }
            mysqli_stmt_close($stmtAlrt);
        }

        // 5. Retiros anticipados en el período
        $retiros = [];
        $stmtRet = mysqli_prepare(
            $conn,
            "SELECT
                r.id, r.fecha_hora, r.motivo, r.es_mayor_edad,
                CONCAT(ut.apellido, ', ', ut.nombre) AS tutor_nombre,
                CONCAT(up.apellido, ', ', up.nombre) AS preceptor_nombre
             FROM retiros_anticipados r
             LEFT JOIN tutores t ON t.id = r.tutor_autorizado_id
             LEFT JOIN usuarios ut ON ut.id = t.usuario_id
             LEFT JOIN usuarios up ON up.id = r.preceptor_id
             WHERE r.alumno_id = ?
               AND DATE(r.fecha_hora) BETWEEN ? AND ?
             ORDER BY r.fecha_hora DESC"
        );
        if ($stmtRet) {
            mysqli_stmt_bind_param($stmtRet, "iss", $alumnoId, $fechaDesde, $fechaHasta);
            mysqli_stmt_execute($stmtRet);
            $rRet = mysqli_stmt_get_result($stmtRet);
            while ($rRet && ($row = mysqli_fetch_assoc($rRet))) {
                $retiros[] = $row;
            }
            mysqli_stmt_close($stmtRet);
        }

        // 6. Certificados presentados en el período (vinculados vía asistencia)
        $certificados = [];
        $stmtCert = mysqli_prepare(
            $conn,
            "SELECT
                c.id,
                a.fecha AS fecha_falta,
                COALESCE(m.nombre, 'General') AS materia,
                c.observaciones,
                c.motivo_rechazo,
                c.estado,
                c.fecha_presentacion
             FROM certificados c
             INNER JOIN asistencias a ON a.id = c.asistencia_id
             LEFT JOIN curso_materia cm ON cm.id = a.curso_materia_id
             LEFT JOIN materias m ON m.id = cm.materia_id
             WHERE c.alumno_id = ?
               AND (a.fecha BETWEEN ? AND ? OR DATE(c.fecha_presentacion) BETWEEN ? AND ?)
             ORDER BY c.fecha_presentacion DESC"
        );
        if ($stmtCert) {
            mysqli_stmt_bind_param($stmtCert, "issss", $alumnoId, $fechaDesde, $fechaHasta, $fechaDesde, $fechaHasta);
            mysqli_stmt_execute($stmtCert);
            $rCert = mysqli_stmt_get_result($stmtCert);
            while ($rCert && ($row = mysqli_fetch_assoc($rCert))) {
                $certificados[] = $row;
            }
            mysqli_stmt_close($stmtCert);
        }

        return [
            'alumno' => $alumno,
            'tutores' => $tutores,
            'fecha_desde' => $fechaDesde,
            'fecha_hasta' => $fechaHasta,
            'resumen' => $resumen,
            'por_materia' => array_values($porMateria),
            'asistencias' => $asistencias,
            'alertas' => $alertas,
            'retiros' => $retiros,
            'certificados' => $certificados,
        ];
    }
}

if (!function_exists('exportarExcelReporteIndividualAlumno')) {
    require_once __DIR__ . '/excel_helper.php';

    function exportarExcelReporteIndividualAlumno(array $rep, array $cfgInst): void
    {
        $al = $rep['alumno'];
        $res = $rep['resumen'];
        $pctMin = (int)($cfgInst['porcentaje_asistencia_minimo'] ?? 75);
        $n1 = (float)($cfgInst['alerta_nivel_1_faltas'] ?? 10);
        $n2 = (float)($cfgInst['alerta_nivel_2_faltas'] ?? 20);
        $n3 = (float)($cfgInst['alerta_nivel_3_faltas'] ?? 28);
        $escuela = (string)($cfgInst['nombre_escuela'] ?? 'GEdeCon');

        $cursoTxt = $al['anio'] !== null
            ? (formatearCurso($al['anio'], $al['division']) . ' — ' . ($al['especialidad'] ?? '') . (!empty($al['turno']) ? ' (' . $al['turno'] . ')' : ''))
            : 'Sin curso actual asignado';

        $periodoTxt = date('d/m/Y', strtotime($rep['fecha_desde'])) . ' al ' . date('d/m/Y', strtotime($rep['fecha_hasta']));
        $faltasCiclo = (float)$res['faltas_ciclo'];
        if ($faltasCiclo >= $n3) {
            $estadoCiclo = ['v' => ($cfgInst['alerta_nivel_3_etiqueta'] ?? 'Límite alcanzado') . ' (' . formatearNumeroFalta($faltasCiclo) . ' faltas)', 't' => 'badge_risk'];
        } elseif ($faltasCiclo >= $n2) {
            $estadoCiclo = ['v' => ($cfgInst['alerta_nivel_2_etiqueta'] ?? 'Nivel 2') . ' (' . formatearNumeroFalta($faltasCiclo) . ' faltas)', 't' => 'badge_risk'];
        } elseif ($faltasCiclo >= $n1) {
            $estadoCiclo = ['v' => ($cfgInst['alerta_nivel_1_etiqueta'] ?? 'Nivel 1') . ' (' . formatearNumeroFalta($faltasCiclo) . ' faltas)', 't' => 'badge_warn'];
        } else {
            $estadoCiclo = ['v' => 'Situación normal (' . formatearNumeroFalta($faltasCiclo) . ' faltas)', 't' => 'badge_ok'];
        }

        // Hoja 1: Resumen general
        $tutoresRows = [];
        foreach ($rep['tutores'] as $t) {
            $tutoresRows[] = [
                $t['apellido'] . ', ' . $t['nombre'],
                $t['parentesco'] ?: 'Tutor',
                $t['telefono'] ?: '—',
                $t['email'] ?: '—',
            ];
        }

        $hojaResumen = [
            'name' => 'Resumen',
            'title' => $escuela . ' — Reporte Individual de Alumno',
            'subtitle' => 'Generado el ' . date('d/m/Y H:i') . ' · Período: ' . $periodoTxt,
            'blocks' => [
                [
                    'section' => 'Datos del Alumno',
                    'rows' => [
                        [['v' => 'Alumno', 't' => 'kpi_label'], ['v' => $al['apellido'] . ', ' . $al['nombre'], 't' => 'kpi_val'], ['v' => 'DNI', 't' => 'kpi_label'], ['v' => (string)$al['dni'], 't' => 'kpi_val']],
                        [['v' => 'Curso Actual', 't' => 'kpi_label'], ['v' => $cursoTxt, 't' => 'kpi_val'], ['v' => 'Período Evaluado', 't' => 'kpi_label'], ['v' => $periodoTxt, 't' => 'kpi_val']],
                        [['v' => 'Estado del Ciclo', 't' => 'kpi_label'], $estadoCiclo, ['v' => 'Mínimo Asistencia', 't' => 'kpi_label'], ['v' => $pctMin . '% por materia', 't' => 'center']],
                    ],
                ],
                [
                    'section' => 'Indicadores del Período',
                    'rows' => [
                        [['v' => 'Porcentaje de Asistencia', 't' => 'kpi_label'], ['v' => number_format((float)$res['porcentaje_asistencia'], 1, ',', '') . '%', 't' => ((float)$res['porcentaje_asistencia'] >= $pctMin ? 'badge_ok' : 'badge_risk')], ['v' => 'Total Clases Registradas', 't' => 'kpi_label'], ['v' => (int)$res['total_clases'], 't' => 'int']],
                        [['v' => 'Presentes', 't' => 'kpi_label'], ['v' => (int)$res['presentes'], 't' => 'int'], ['v' => 'Llegadas Tarde', 't' => 'kpi_label'], ['v' => (int)$res['llegadas_tarde'], 't' => 'int']],
                        [['v' => 'Ausente con Presente', 't' => 'kpi_label'], ['v' => (int)$res['ausentes_presente'], 't' => 'int'], ['v' => 'Ausentes', 't' => 'kpi_label'], ['v' => (int)$res['ausentes'], 't' => 'int']],
                        [['v' => 'Faltas Injustificadas (Período)', 't' => 'kpi_label'], ['v' => (float)$res['faltas_injustificadas'], 't' => 'dec'], ['v' => 'Faltas Justificadas (Período)', 't' => 'kpi_label'], ['v' => (float)$res['faltas_justificadas'], 't' => 'dec']],
                        [['v' => 'Faltas Injustificadas (Ciclo Completo)', 't' => 'kpi_label'], ['v' => $faltasCiclo, 't' => 'dec'], ['v' => 'Alertas / Retiros en Período', 't' => 'kpi_label'], ['v' => count($rep['alertas']) . ' alerta(s) · ' . count($rep['retiros']) . ' retiro(s)', 't' => 'center']],
                    ],
                ],
                [
                    'section' => 'Tutores / Responsables Vinculados',
                    'headers' => ['Apellido y Nombre', 'Parentesco', 'Teléfono', 'Correo Electrónico'],
                    'rows' => $tutoresRows,
                    'empty_message' => 'Sin tutores vinculados registrados.',
                ],
            ],
        ];

        // Hoja 2: Resumen por Materia
        $matRows = [];
        foreach ($rep['por_materia'] as $pm) {
            $pctM = (float)$pm['porcentaje'];
            $condM = $pctM >= $pctMin
                ? ['v' => 'En condiciones', 't' => 'badge_ok']
                : ['v' => "Debajo del {$pctMin}%", 't' => 'badge_risk'];
            $matRows[] = [
                $pm['materia'],
                ['v' => (int)$pm['clases'], 't' => 'int'],
                ['v' => (int)$pm['presentes'], 't' => 'int'],
                ['v' => (int)$pm['tardes'], 't' => 'int'],
                ['v' => (int)$pm['ausentes_p'], 't' => 'int'],
                ['v' => (int)$pm['ausentes'], 't' => 'int'],
                ['v' => (int)$pm['justificados'], 't' => 'int'],
                ['v' => (float)$pm['faltas'], 't' => 'dec'],
                ['v' => number_format($pctM, 1, ',', '') . '%', 't' => 'center'],
                $condM,
            ];
        }
        $hojaMaterias = [
            'name' => 'Por Materia',
            'title' => 'Asistencia por Materia — ' . $al['apellido'] . ', ' . $al['nombre'],
            'subtitle' => $cursoTxt . ' · Período: ' . $periodoTxt . ' · Requisito mínimo: ' . $pctMin . '%',
            'headers' => ['Materia', 'Clases', 'Presentes', 'Tardes', 'Ausente c/ Pres.', 'Ausentes', 'Justificadas', 'Faltas Injust.', '% Asistencia', 'Condición'],
            'rows' => $matRows,
            'empty_message' => 'No hay registros de asistencia por materia en este período.',
        ];

        // Hoja 3: Detalle cronológico
        $asistRows = [];
        foreach ($rep['asistencias'] as $a) {
            $est = (string)$a['estado'];
            $estCell = ['v' => $est, 't' => ($est === 'Presente' ? 'badge_ok' : ($est === 'Llegada Tarde' ? 'badge_warn' : 'badge_risk'))];
            $asistRows[] = [
                ['v' => date('d/m/Y', strtotime($a['fecha'])), 't' => 'center'],
                $a['materia'],
                $estCell,
                ['v' => $a['minutos_tarde'] !== null ? ((int)$a['minutos_tarde'] . ' min') : '—', 't' => 'center'],
                ['v' => (float)$a['valor_falta'], 't' => 'dec'],
                ['v' => ((int)$a['justificada'] === 1) ? 'Sí' : 'No', 't' => 'center'],
                $a['registrado_por'] ?? '—',
                $a['observacion'] ?: '—',
            ];
        }
        $hojaAsistencias = [
            'name' => 'Asistencias',
            'title' => 'Detalle Cronológico de Asistencias — ' . $al['apellido'] . ', ' . $al['nombre'],
            'subtitle' => $cursoTxt . ' · Período: ' . $periodoTxt,
            'headers' => ['Fecha', 'Materia', 'Estado', 'Demora', 'Valor Falta', 'Justificada', 'Registrado Por', 'Observación'],
            'rows' => $asistRows,
            'empty_message' => 'Sin registros de asistencia en el período consultado.',
        ];

        // Hoja 4: Alertas, Retiros y Certificados
        $alertaRows = [];
        foreach ($rep['alertas'] as $alr) {
            $alertaRows[] = [
                ['v' => date('d/m/Y H:i', strtotime($alr['fecha_generacion'])), 't' => 'center'],
                ['v' => (string)$alr['nivel_alerta'], 't' => 'badge_warn'],
                ['v' => (float)$alr['faltas_acumuladas'], 't' => 'dec'],
                ['v' => ((int)$alr['notificado'] === 1) ? 'Notificada' : 'Pendiente', 't' => 'center'],
                (string)($alr['mensaje'] ?? '—'),
            ];
        }
        $retiroRows = [];
        foreach ($rep['retiros'] as $rt) {
            $retiroRows[] = [
                ['v' => date('d/m/Y H:i', strtotime($rt['fecha_hora'])), 't' => 'center'],
                $rt['tutor_nombre'] ?: 'Retiro propio (mayor de edad)',
                $rt['preceptor_nombre'] ?: '—',
                (string)($rt['motivo'] ?? '—'),
            ];
        }
        $certRows = [];
        foreach ($rep['certificados'] as $ct) {
            $estC = (string)($ct['estado'] ?? 'Pendiente');
            $certRows[] = [
                ['v' => !empty($ct['fecha_falta']) ? date('d/m/Y', strtotime($ct['fecha_falta'])) : date('d/m/Y', strtotime($ct['fecha_presentacion'])), 't' => 'center'],
                (string)($ct['materia'] ?: 'Inasistencia'),
                ['v' => $estC, 't' => ($estC === 'Aprobado' ? 'badge_ok' : ($estC === 'Rechazado' ? 'badge_risk' : 'badge_warn'))],
                (string)($ct['observaciones'] ?: ($ct['motivo_rechazo'] ?: '—')),
            ];
        }
        $hojaEventos = [
            'name' => 'Alertas y Retiros',
            'title' => 'Alertas, Retiros y Certificados — ' . $al['apellido'] . ', ' . $al['nombre'],
            'subtitle' => $cursoTxt . ' · Período: ' . $periodoTxt,
            'blocks' => [
                [
                    'section' => 'Alertas de Asistencia',
                    'headers' => ['Fecha', 'Nivel', 'Faltas Acum.', 'Estado', 'Detalle'],
                    'rows' => $alertaRows,
                    'empty_message' => 'Sin alertas registradas en este período.',
                ],
                [
                    'section' => 'Retiros Anticipados',
                    'headers' => ['Fecha y Hora', 'Retirado Por / Condición', 'Preceptor', 'Motivo'],
                    'rows' => $retiroRows,
                    'empty_message' => 'Sin retiros anticipados en este período.',
                ],
                [
                    'section' => 'Certificados Médicos',
                    'headers' => ['Fecha Falta', 'Materia', 'Estado', 'Observaciones'],
                    'rows' => $certRows,
                    'empty_message' => 'Sin certificados presentados en este período.',
                ],
            ],
        ];

        $slug = preg_replace('/[^a-zA-Z0-9_-]/', '_', $al['apellido'] . '_' . $al['nombre']);
        $fname = "reporte_alumno_{$slug}_" . date('Ymd') . ".xlsx";
        gedeconDescargarXlsx($fname, [$hojaResumen, $hojaMaterias, $hojaAsistencias, $hojaEventos]);
    }
}

if (!function_exists('exportarCsvReporteIndividualAlumno')) {
    function exportarCsvReporteIndividualAlumno(array $rep): void
    {
        $al = $rep['alumno'];
        $res = $rep['resumen'];
        $slug = preg_replace('/[^a-zA-Z0-9_-]/', '_', $al['apellido'] . '_' . $al['nombre']);
        $fname = "reporte_alumno_{$slug}_" . date('Ymd') . ".csv";

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        echo "\xEF\xBB\xBF";
        $out = fopen('php://output', 'w');

        $cursoTxt = $al['anio'] !== null
            ? (formatearCurso($al['anio'], $al['division']) . ' - ' . ($al['especialidad'] ?? ''))
            : 'Sin curso actual';

        fputcsv($out, ['REPORTE INDIVIDUAL DE ALUMNO - GEdeCon'], ';');
        fputcsv($out, ['Alumno', $al['apellido'] . ', ' . $al['nombre']], ';');
        fputcsv($out, ['DNI', $al['dni']], ';');
        fputcsv($out, ['Curso Actual', $cursoTxt], ';');
        fputcsv($out, ['Período', $rep['fecha_desde'] . ' al ' . $rep['fecha_hasta']], ';');
        fputcsv($out, ['Asistencia %', number_format((float)$res['porcentaje_asistencia'], 1, ',', '') . '%'], ';');
        fputcsv($out, ['Presentes', $res['presentes'], 'Llegadas Tarde', $res['llegadas_tarde'], 'Ausente c/ Pres.', $res['ausentes_presente'], 'Ausentes', $res['ausentes']], ';');
        fputcsv($out, ['Faltas Injustificadas Período', number_format((float)$res['faltas_injustificadas'], 2, ',', ''), 'Faltas Justificadas', number_format((float)$res['faltas_justificadas'], 2, ',', ''), 'Faltas Totales Ciclo', number_format((float)$res['faltas_ciclo'], 2, ',', '')], ';');
        fputcsv($out, [], ';');

        fputcsv($out, ['RESUMEN POR MATERIA'], ';');
        fputcsv($out, ['Materia', 'Clases', 'Presentes', 'Tardes', 'Ausente c/ Pres.', 'Ausentes', 'Justificadas', 'Faltas Injustificadas', 'Asistencia %'], ';');
        foreach ($rep['por_materia'] as $pm) {
            fputcsv($out, [
                $pm['materia'],
                $pm['clases'],
                $pm['presentes'],
                $pm['tardes'],
                $pm['ausentes_p'],
                $pm['ausentes'],
                $pm['justificados'],
                number_format((float)$pm['faltas'], 2, ',', ''),
                number_format((float)$pm['porcentaje'], 1, ',', '') . '%',
            ], ';');
        }
        fputcsv($out, [], ';');

        fputcsv($out, ['DETALLE CRONOLÓGICO DE ASISTENCIAS'], ';');
        fputcsv($out, ['Fecha', 'Materia', 'Estado', 'Minutos Demora', 'Valor Falta', 'Justificada', 'Registrado Por', 'Observación'], ';');
        foreach ($rep['asistencias'] as $a) {
            fputcsv($out, [
                date('d/m/Y', strtotime($a['fecha'])),
                $a['materia'],
                $a['estado'],
                $a['minutos_tarde'] !== null ? $a['minutos_tarde'] : '',
                number_format((float)$a['valor_falta'], 2, ',', ''),
                ((int)$a['justificada'] === 1) ? 'Sí' : 'No',
                $a['registrado_por'] ?? '',
                $a['observacion'] ?? '',
            ], ';');
        }

        if (count($rep['retiros']) > 0) {
            fputcsv($out, [], ';');
            fputcsv($out, ['RETIROS ANTICIPADOS'], ';');
            fputcsv($out, ['Fecha y Hora', 'Tutor / Retiro', 'Preceptor', 'Motivo'], ';');
            foreach ($rep['retiros'] as $r) {
                fputcsv($out, [
                    date('d/m/Y H:i', strtotime($r['fecha_hora'])),
                    $r['tutor_nombre'] ?: 'Retiro propio (mayor de edad)',
                    $r['preceptor_nombre'] ?? '',
                    $r['motivo'] ?? '',
                ], ';');
            }
        }

        fclose($out);
        exit;
    }
}

if (!function_exists('renderizarReporteIndividualAlumno')) {
    function renderizarReporteIndividualAlumno(array $rep, array $cfgInst, string $csvUrl): void
    {
        $al = $rep['alumno'];
        $res = $rep['resumen'];
        $pctMin = (int)($cfgInst['porcentaje_asistencia_minimo'] ?? 75);
        $n1 = (float)($cfgInst['alerta_nivel_1_faltas'] ?? 10);
        $n2 = (float)($cfgInst['alerta_nivel_2_faltas'] ?? 20);
        $n3 = (float)($cfgInst['alerta_nivel_3_faltas'] ?? 28);

        $cursoTxt = $al['anio'] !== null
            ? (formatearCurso($al['anio'], $al['division']) . ' — ' . ($al['especialidad'] ?? '') . ' (' . ($al['turno'] ?? '') . ')')
            : 'Sin curso actual asignado';

        $faltasCiclo = (float)$res['faltas_ciclo'];
        if ($faltasCiclo >= $n3) {
            $nivelBadge = ['bg' => 'var(--danger-bg)', 'fg' => 'var(--danger-text)', 'txt' => ($cfgInst['alerta_nivel_3_etiqueta'] ?? 'Nivel 3') . ' (' . formatearNumeroFalta($faltasCiclo) . ' faltas)'];
        } elseif ($faltasCiclo >= $n2) {
            $nivelBadge = ['bg' => 'var(--danger-bg)', 'fg' => 'var(--danger-text)', 'txt' => ($cfgInst['alerta_nivel_2_etiqueta'] ?? 'Nivel 2') . ' (' . formatearNumeroFalta($faltasCiclo) . ' faltas)'];
        } elseif ($faltasCiclo >= $n1) {
            $nivelBadge = ['bg' => 'var(--warning-bg)', 'fg' => 'var(--warning-text)', 'txt' => ($cfgInst['alerta_nivel_1_etiqueta'] ?? 'Nivel 1') . ' (' . formatearNumeroFalta($faltasCiclo) . ' faltas)'];
        } else {
            $nivelBadge = ['bg' => 'var(--success-bg)', 'fg' => 'var(--success-text)', 'txt' => 'Situación normal (' . formatearNumeroFalta($faltasCiclo) . ' faltas)'];
        }
        ?>
        <div class="card">
            <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:14px; border-bottom:1.5px solid var(--border); padding-bottom:16px; margin-bottom:18px;">
                <div>
                    <div style="font-size:0.78rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--muted); margin-bottom:4px;">
                        <?php echo htmlspecialchars((string)($cfgInst['nombre_escuela'] ?? 'GEdeCon'), ENT_QUOTES, 'UTF-8'); ?> · Ficha Individual de Alumno
                    </div>
                    <h2 style="margin:0 0 6px; font-size:1.35rem;">
                        <?php echo htmlspecialchars($al['apellido'] . ', ' . $al['nombre'], ENT_QUOTES, 'UTF-8'); ?>
                    </h2>
                    <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center; font-size:0.86rem; color:var(--text-secondary);">
                        <span><strong>DNI:</strong> <?php echo htmlspecialchars((string)$al['dni'], ENT_QUOTES, 'UTF-8'); ?></span>
                        <span>·</span>
                        <span><strong>Curso:</strong> <?php echo htmlspecialchars($cursoTxt, ENT_QUOTES, 'UTF-8'); ?></span>
                        <span>·</span>
                        <span><strong>Período:</strong> <?php echo date('d/m/Y', strtotime($rep['fecha_desde'])); ?> al <?php echo date('d/m/Y', strtotime($rep['fecha_hasta'])); ?></span>
                    </div>
                    <div style="margin-top:8px; display:flex; gap:8px; flex-wrap:wrap; align-items:center;">
                        <span style="display:inline-flex; padding:4px 11px; border-radius:999px; font-size:0.78rem; font-weight:700; background:<?php echo $nivelBadge['bg']; ?>; color:<?php echo $nivelBadge['fg']; ?>;">
                            <?php echo htmlspecialchars($nivelBadge['txt'], ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                        <?php if (($al['estado_cuenta'] ?? '') === 'bloqueado'): ?>
                            <span style="display:inline-flex; padding:4px 11px; border-radius:999px; font-size:0.78rem; font-weight:700; background:var(--danger-bg); color:var(--danger-text);">
                                Cuenta bloqueada por inasistencias
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="hide-on-print" style="display:flex; gap:8px; flex-wrap:wrap;">
                    <a href="<?php echo htmlspecialchars($csvUrl, ENT_QUOTES, 'UTF-8'); ?>" class="btn-secondary">Exportar Excel (.xlsx)</a>
                    <button type="button" onclick="window.print()" class="btn">Imprimir / PDF</button>
                </div>
            </div>

            <?php if (count($rep['tutores']) > 0): ?>
                <div style="margin-bottom:18px; padding:12px 14px; border-radius:var(--radius-sm); background:var(--surface-alt); border:1px solid var(--border); font-size:0.85rem;">
                    <strong>Tutores / Responsables:</strong>
                    <?php
                    $tutStrings = [];
                    foreach ($rep['tutores'] as $t) {
                        $tel = !empty($t['telefono']) ? ' · Tel: ' . $t['telefono'] : '';
                        $par = !empty($t['parentesco']) ? ' (' . $t['parentesco'] . ')' : '';
                        $tutStrings[] = $t['apellido'] . ', ' . $t['nombre'] . $par . $tel;
                    }
                    echo htmlspecialchars(implode('  |  ', $tutStrings), ENT_QUOTES, 'UTF-8');
                    ?>
                </div>
            <?php endif; ?>

            <div class="dashboard-grid" style="margin-bottom:20px;">
                <div class="info-box">
                    <h3>Asistencia del período</h3>
                    <div class="stat-number" style="color:<?php echo $res['porcentaje_asistencia'] < $pctMin ? 'var(--danger)' : 'var(--success)'; ?>;">
                        <?php echo number_format((float)$res['porcentaje_asistencia'], 1); ?>%
                    </div>
                </div>
                <div class="info-box">
                    <h3>Presentes / Tardes</h3>
                    <div class="stat-number" style="font-size:1.45rem;">
                        <?php echo (int)$res['presentes']; ?> <span style="font-size:0.9rem; color:var(--warning);">/ <?php echo (int)$res['llegadas_tarde']; ?> T</span>
                    </div>
                </div>
                <div class="info-box">
                    <h3>Ausentes / Aus. c/ Pres.</h3>
                    <div class="stat-number" style="font-size:1.45rem; color:var(--danger);">
                        <?php echo (int)$res['ausentes']; ?> <span style="font-size:0.9rem; color:var(--primary);">/ <?php echo (int)$res['ausentes_presente']; ?> AP</span>
                    </div>
                </div>
                <div class="info-box">
                    <h3>Faltas injustificadas (período)</h3>
                    <div class="stat-number"><?php echo number_format((float)$res['faltas_injustificadas'], 2); ?></div>
                </div>
                <div class="info-box">
                    <h3>Faltas justificadas</h3>
                    <div class="stat-number" style="color:var(--success);"><?php echo number_format((float)$res['faltas_justificadas'], 2); ?></div>
                </div>
            </div>

            <!-- Desglose por materia -->
            <h3 style="margin:6px 0 10px;">Resumen por materia (mínimo institucional: <?php echo $pctMin; ?>%)</h3>
            <div class="table-wrapper" style="margin-bottom:22px;">
                <table>
                    <thead>
                        <tr>
                            <th>Materia</th>
                            <th>Clases</th>
                            <th>Presentes</th>
                            <th>Tardes</th>
                            <th>Aus. c/ Pres.</th>
                            <th>Ausentes</th>
                            <th>Justificadas</th>
                            <th>Faltas</th>
                            <th>% Asistencia</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($rep['por_materia']) > 0): ?>
                            <?php foreach ($rep['por_materia'] as $pm): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($pm['materia'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td><?php echo (int)$pm['clases']; ?></td>
                                    <td><?php echo (int)$pm['presentes']; ?></td>
                                    <td><?php echo (int)$pm['tardes']; ?></td>
                                    <td><?php echo (int)$pm['ausentes_p']; ?></td>
                                    <td><?php echo (int)$pm['ausentes']; ?></td>
                                    <td><?php echo (int)$pm['justificados']; ?></td>
                                    <td><strong><?php echo number_format((float)$pm['faltas'], 2); ?></strong></td>
                                    <td>
                                        <strong style="color:<?php echo $pm['porcentaje'] < $pctMin ? 'var(--danger)' : 'var(--success)'; ?>;">
                                            <?php echo number_format((float)$pm['porcentaje'], 1); ?>%
                                        </strong>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="9" style="text-align:center; color:var(--muted);">No hay registros de asistencia para este alumno en el período seleccionado.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Detalle cronológico de asistencias -->
            <h3 style="margin:6px 0 10px;">Detalle cronológico de asistencias (<?php echo count($rep['asistencias']); ?>)</h3>
            <div class="table-wrapper" style="margin-bottom:22px;">
                <table>
                    <thead>
                        <tr>
                            <th>Fecha</th>
                            <th>Materia</th>
                            <th>Estado</th>
                            <th>Demora</th>
                            <th>Falta</th>
                            <th>Justificada</th>
                            <th>Registrado por</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($rep['asistencias']) > 0): ?>
                            <?php foreach ($rep['asistencias'] as $a):
                                $estA = (string)$a['estado'];
                                $colorEst = $estA === 'Presente' ? 'var(--success-text)'
                                    : ($estA === 'Llegada Tarde' ? 'var(--warning-text)'
                                        : ($estA === 'Ausente con Presente' ? 'var(--info-text)' : 'var(--danger-text)'));
                                $bgEst = $estA === 'Presente' ? 'var(--success-bg)'
                                    : ($estA === 'Llegada Tarde' ? 'var(--warning-bg)'
                                        : ($estA === 'Ausente con Presente' ? 'var(--info-bg)' : 'var(--danger-bg)'));
                            ?>
                                <tr>
                                    <td><?php echo date('d/m/Y', strtotime($a['fecha'])); ?></td>
                                    <td><strong><?php echo htmlspecialchars($a['materia'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                    <td>
                                        <span style="display:inline-block; padding:3px 9px; border-radius:999px; font-size:0.76rem; font-weight:700; background:<?php echo $bgEst; ?>; color:<?php echo $colorEst; ?>;">
                                            <?php echo htmlspecialchars($estA, ENT_QUOTES, 'UTF-8'); ?>
                                        </span>
                                    </td>
                                    <td><?php echo $a['minutos_tarde'] !== null ? ((int)$a['minutos_tarde'] . ' min') : '—'; ?></td>
                                    <td><?php echo number_format((float)$a['valor_falta'], 2); ?></td>
                                    <td><?php echo (int)$a['justificada'] === 1 ? 'Sí' : 'No'; ?></td>
                                    <td><?php echo htmlspecialchars($a['registrado_por'] ?: '—', ENT_QUOTES, 'UTF-8'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr><td colspan="7" style="text-align:center; color:var(--muted);">Sin asistencias cargadas en el período.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <!-- Alertas, Retiros y Certificados -->
            <div class="ged-charts-grid" style="margin-bottom:0;">
                <div>
                    <h3 style="margin:0 0 10px;">Alertas registradas (<?php echo count($rep['alertas']); ?>)</h3>
                    <div class="table-wrapper">
                        <table>
                            <thead>
                                <tr><th>Fecha</th><th>Nivel</th><th>Faltas</th><th>Notificada</th></tr>
                            </thead>
                            <tbody>
                                <?php if (count($rep['alertas']) > 0): ?>
                                    <?php foreach ($rep['alertas'] as $alrt): ?>
                                        <tr>
                                            <td><?php echo date('d/m/Y', strtotime($alrt['fecha_generacion'])); ?></td>
                                            <td><strong><?php echo htmlspecialchars($alrt['nivel_alerta'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                            <td><?php echo number_format((float)$alrt['faltas_acumuladas'], 2); ?></td>
                                            <td><?php echo (int)$alrt['notificado'] === 1 ? 'Sí' : 'Pendiente'; ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="4" style="text-align:center; color:var(--muted);">Sin alertas registradas.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div>
                    <h3 style="margin:0 0 10px;">Retiros anticipados (<?php echo count($rep['retiros']); ?>) y Certificados (<?php echo count($rep['certificados']); ?>)</h3>
                    <div class="table-wrapper" style="margin-bottom:14px;">
                        <table>
                            <thead>
                                <tr><th>Fecha retiro</th><th>Retiró</th><th>Motivo</th></tr>
                            </thead>
                            <tbody>
                                <?php if (count($rep['retiros']) > 0): ?>
                                    <?php foreach ($rep['retiros'] as $ret): ?>
                                        <tr>
                                            <td><?php echo date('d/m/Y H:i', strtotime($ret['fecha_hora'])); ?></td>
                                            <td><?php echo htmlspecialchars($ret['tutor_nombre'] ?: 'Mayor de edad', ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><?php echo htmlspecialchars($ret['motivo'], ENT_QUOTES, 'UTF-8'); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="3" style="text-align:center; color:var(--muted);">Sin retiros en el período.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (count($rep['certificados']) > 0): ?>
                        <div class="table-wrapper">
                            <table>
                                <thead>
                                    <tr><th>Fecha falta / Materia</th><th>Detalle</th><th>Estado</th></tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($rep['certificados'] as $cert):
                                        $detalleCert = ($cert['estado'] === 'Rechazado' && !empty($cert['motivo_rechazo']))
                                            ? $cert['motivo_rechazo']
                                            : (!empty($cert['observaciones']) ? $cert['observaciones'] : '—');
                                    ?>
                                        <tr>
                                            <td>
                                                <?php echo date('d/m/Y', strtotime($cert['fecha_falta'])); ?>
                                                · <?php echo htmlspecialchars($cert['materia'] ?? 'General', ENT_QUOTES, 'UTF-8'); ?>
                                            </td>
                                            <td><?php echo htmlspecialchars($detalleCert, ENT_QUOTES, 'UTF-8'); ?></td>
                                            <td><strong><?php echo htmlspecialchars($cert['estado'], ENT_QUOTES, 'UTF-8'); ?></strong></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        <?php
    }
}
