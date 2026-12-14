<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/config_institucional_helper.php");
require_once("../includes/asistencia_helper.php");
require_once("../includes/auditoria_helper.php");
require_once("../includes/validacion_helper.php");
require_once("../includes/permisos_helper.php");

protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'config_alertas');

$rolActual = $_SESSION["rol"];
$usuario_id = (int)$_SESSION["usuario_id"];
$mensaje = "";
$tipo_mensaje = "";

$cfg = obtenerConfigInstitucional($conn, true);

// Restaurar valores institucionales por defecto
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["restaurar_defaults"])) {
    $defs = obtenerConfigInstitucionalDefaults();
    if (guardarConfigInstitucional($conn, $defs, $usuario_id)) {
        registrarAuditoria(
            $conn,
            'RESTAURAR_CONFIG_ALERTAS',
            'configuracion_institucional',
            null,
            "Restauración de reglas institucionales por defecto (10/20/28 faltas, 15 min, 75%)"
        );
        header("Location: configuracion_alertas.php?ok=restaurado");
        exit;
    } else {
        $mensaje = "No se pudieron restaurar los valores por defecto.";
        $tipo_mensaje = "error";
    }
}

// Guardar configuración personalizada de la escuela
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["guardar_config"])) {
    $nombreEscuela = trim($_POST["nombre_escuela"] ?? "");
    $n1 = (float)str_replace(',', '.', trim($_POST["alerta_nivel_1_faltas"] ?? "0"));
    $n2 = (float)str_replace(',', '.', trim($_POST["alerta_nivel_2_faltas"] ?? "0"));
    $n3 = (float)str_replace(',', '.', trim($_POST["alerta_nivel_3_faltas"] ?? "0"));
    $et1 = trim($_POST["alerta_nivel_1_etiqueta"] ?? "");
    $et2 = trim($_POST["alerta_nivel_2_etiqueta"] ?? "");
    $et3 = trim($_POST["alerta_nivel_3_etiqueta"] ?? "");

    $alertaTardeAct = isset($_POST["alerta_llegada_tarde_activa"]) ? 1 : 0;
    $bloqueoAutoAct = 0;

    $minTol = (int)($_POST["minutos_tolerancia_tarde"] ?? 15);
    $pctMin = (int)($_POST["porcentaje_asistencia_minimo"] ?? 75);

    $vTarde = round((float)str_replace(',', '.', trim($_POST["valor_falta_tarde"] ?? "0.25")), 2);
    $vAusPres = round((float)str_replace(',', '.', trim($_POST["valor_falta_ausente_presente"] ?? "0.50")), 2);
    $vMedia = round((float)str_replace(',', '.', trim($_POST["valor_falta_media_jornada"] ?? "0.50")), 2);
    $vAus = round((float)str_replace(',', '.', trim($_POST["valor_falta_ausente"] ?? "1.00")), 2);

    $recalcularAhora = isset($_POST["recalcular_ahora"]);

    if (!esTextoConLetrasValido($nombreEscuela, 120)) {
        $mensaje = "Ingresá un nombre válido para la institución (debe contener letras y hasta 120 caracteres).";
        $tipo_mensaje = "error";
    } elseif (!esTextoConLetrasValido($et1, 50) || !esTextoConLetrasValido($et2, 50) || !esTextoConLetrasValido($et3, 50)) {
        $mensaje = "Las etiquetas de cada nivel de alerta deben contener texto válido (hasta 50 caracteres).";
        $tipo_mensaje = "error";
    } elseif ($n1 < 1 || $n1 > 100 || $n2 < 1 || $n2 > 100 || $n3 < 1 || $n3 > 100) {
        $mensaje = "Los umbrales de alertas deben estar entre 1 y 100 faltas.";
        $tipo_mensaje = "error";
    } elseif (!($n1 < $n2 && $n2 < $n3)) {
        $mensaje = "Los umbrales deben ser estrictamente crecientes (Nivel 1 < Nivel 2 < Nivel 3). Por ejemplo: 10, 20 y 28.";
        $tipo_mensaje = "error";
    } elseif ($minTol < 1 || $minTol > 60) {
        $mensaje = "La tolerancia de llegada tarde debe estar entre 1 y 60 minutos.";
        $tipo_mensaje = "error";
    } elseif ($pctMin < 50 || $pctMin > 100) {
        $mensaje = "El porcentaje mínimo de asistencia por materia debe estar entre 50% y 100%.";
        $tipo_mensaje = "error";
    } elseif (
        $vTarde < 0 || $vTarde > 1 ||
        $vAusPres < 0 || $vAusPres > 1 ||
        $vMedia < 0 || $vMedia > 1 ||
        $vAus < 0.25 || $vAus > 1
    ) {
        $mensaje = "Los valores de cada falta deben estar entre 0,00 y 1,00 (Ausente entre 0,25 y 1,00).";
        $tipo_mensaje = "error";
    } elseif (!($vTarde <= $vAusPres && $vAusPres <= $vAus && $vMedia <= $vAus)) {
        $mensaje = "Los pesos de falta deben ser coherentes: Llegada Tarde ≤ Ausente con Presente ≤ Ausente (y Media Jornada ≤ Ausente).";
        $tipo_mensaje = "error";
    } else {
        $nuevos = [
            'nombre_escuela'               => $nombreEscuela,
            'alerta_nivel_1_faltas'        => formatearNumeroFalta($n1),
            'alerta_nivel_1_etiqueta'      => $et1,
            'alerta_nivel_2_faltas'        => formatearNumeroFalta($n2),
            'alerta_nivel_2_etiqueta'      => $et2,
            'alerta_nivel_3_faltas'        => formatearNumeroFalta($n3),
            'alerta_nivel_3_etiqueta'      => $et3,
            'alerta_llegada_tarde_activa'  => $alertaTardeAct,
            'bloqueo_automatico_activo'    => $bloqueoAutoAct,
            'minutos_tolerancia_tarde'     => $minTol,
            'porcentaje_asistencia_minimo' => $pctMin,
            'valor_falta_tarde'            => number_format($vTarde, 2, '.', ''),
            'valor_falta_ausente_presente' => number_format($vAusPres, 2, '.', ''),
            'valor_falta_media_jornada'    => number_format($vMedia, 2, '.', ''),
            'valor_falta_ausente'          => number_format($vAus, 2, '.', ''),
        ];

        if (guardarConfigInstitucional($conn, $nuevos, $usuario_id)) {
            $recalculados = 0;
            if ($recalcularAhora) {
                $anioAct = (int)date('Y');
                $hoy = date('Y-m-d');
                $rAl = mysqli_query($conn, "SELECT id FROM alumnos WHERE estado = 'Activo'");
                while ($rAl && ($rowAl = mysqli_fetch_assoc($rAl))) {
                    evaluarYGenerarAlertas($conn, (int)$rowAl['id'], 'Presente', $hoy);
                    $recalculados++;
                }
            }

            registrarAuditoria(
                $conn,
                'ACTUALIZAR_CONFIG_ALERTAS',
                'configuracion_institucional',
                null,
                "{$rolActual} actualizó reglas: escuela='{$nombreEscuela}', alertas={$nuevos['alerta_nivel_1_faltas']}/{$nuevos['alerta_nivel_2_faltas']}/{$nuevos['alerta_nivel_3_faltas']}, tolerancia={$minTol}min, min_asist={$pctMin}%, bloqueo_auto={$bloqueoAutoAct}"
            );
            header("Location: configuracion_alertas.php?ok=guardado&rec={$recalculados}");
            exit;
        } else {
            $mensaje = "Error al guardar la configuración institucional.";
            $tipo_mensaje = "error";
        }
    }

    // Conservar valores enviados si hubo error
    $cfg = array_merge($cfg, [
        'nombre_escuela'               => $nombreEscuela,
        'alerta_nivel_1_faltas'        => $n1,
        'alerta_nivel_1_etiqueta'      => $et1,
        'alerta_nivel_2_faltas'        => $n2,
        'alerta_nivel_2_etiqueta'      => $et2,
        'alerta_nivel_3_faltas'        => $n3,
        'alerta_nivel_3_etiqueta'      => $et3,
        'alerta_llegada_tarde_activa'  => $alertaTardeAct,
        'bloqueo_automatico_activo'    => $bloqueoAutoAct,
        'minutos_tolerancia_tarde'     => $minTol,
        'porcentaje_asistencia_minimo' => $pctMin,
        'valor_falta_tarde'            => $vTarde,
        'valor_falta_ausente_presente' => $vAusPres,
        'valor_falta_media_jornada'    => $vMedia,
        'valor_falta_ausente'          => $vAus,
    ]);
}

if (isset($_GET["ok"])) {
    if ($_GET["ok"] === "guardado") {
        $rec = (int)($_GET["rec"] ?? 0);
        $mensaje = "Configuración institucional y umbrales de alertas guardados correctamente."
            . ($rec > 0 ? " Se reevaluaron {$rec} alumno(s) activo(s) con las nuevas reglas." : "");
        $tipo_mensaje = "success";
    } elseif ($_GET["ok"] === "restaurado") {
        $mensaje = "Se restauraron los valores por defecto del sistema (10 / 20 / 28 faltas · 15 min · 75%).";
        $tipo_mensaje = "success";
    }
}

// Estadísticas rápidas de alertas actuales
$resStats = mysqli_query(
    $conn,
    "SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN notificado = 0 THEN 1 ELSE 0 END) AS pendientes,
        SUM(CASE WHEN notificado = 1 THEN 1 ELSE 0 END) AS notificadas
     FROM alertas_asistencia"
);
$statsAl = $resStats ? mysqli_fetch_assoc($resStats) : ['total' => 0, 'pendientes' => 0, 'notificadas' => 0];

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
    <title>Alertas y Reglas Institucionales - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261213d">
    <style>
        .cfg-section {
            border: 1px solid var(--border, rgba(148,163,184,0.22));
            border-radius: 12px;
            padding: 18px;
            margin-bottom: 18px;
            background: var(--surface-alt, rgba(148,163,184,0.05));
        }
        .cfg-section h3 {
            margin: 0 0 6px 0;
            font-size: 16px;
        }
        .cfg-section p.cfg-hint {
            margin: 0 0 14px 0;
            font-size: 13px;
            color: var(--muted, #64748b);
        }
        .nivel-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 14px;
            margin-bottom: 14px;
        }
        .nivel-card {
            border: 1px solid var(--border, rgba(148,163,184,0.25));
            border-radius: 10px;
            padding: 14px;
            background: var(--surface, rgba(15,23,42,0.22));
        }
        .nivel-pill {
            display: inline-block;
            font-size: 11px;
            font-weight: 700;
            padding: 3px 9px;
            border-radius: 999px;
            margin-bottom: 10px;
        }
        .pill-n1 { background: rgba(245, 158, 11, 0.18); color: #f59e0b; }
        .pill-n2 { background: rgba(249, 115, 22, 0.18); color: #f97316; }
        .pill-n3 { background: rgba(239, 68, 68, 0.18); color: #ef4444; }
        .switch-row {
            display: flex;
            flex-direction: column;
            gap: 10px;
            margin-top: 8px;
        }
        .switch-item {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            font-size: 13.5px;
            cursor: pointer;
        }
        .switch-item input[type="checkbox"] {
            width: auto;
            margin-top: 3px;
            accent-color: var(--primary, #6366f1);
        }
        .preview-reglas {
            padding: 14px 16px;
            border-radius: 10px;
            background: rgba(99, 102, 241, 0.1);
            border: 1px solid rgba(99, 102, 241, 0.3);
            font-size: 13.5px;
            line-height: 1.6;
            margin-bottom: 16px;
        }
        @media (max-width: 900px) {
            .nivel-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="container">
    <?php include($sidebar); ?>

    <div class="main">
        <div class="page-header">
            <h1>Configuración de Alertas y Reglas Institucionales</h1>
            <p>Adaptá el sistema al reglamento de cualquier escuela: personalizá el nombre institucional, los umbrales de inasistencias, la tolerancia de llegadas tarde y el porcentaje mínimo por materia.</p>
        </div>

        <?php if ($mensaje !== ""): ?>
            <div class="alert-<?php echo htmlspecialchars($tipo_mensaje, ENT_QUOTES, 'UTF-8'); ?>">
                <?php echo htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8'); ?>
            </div>
        <?php endif; ?>

        <div class="dashboard-grid" style="margin-bottom:18px;">
            <div class="info-box">
                <h3>Alertas registradas</h3>
                <div class="stat-number"><?php echo (int)($statsAl['total'] ?? 0); ?></div>
            </div>
            <div class="info-box">
                <h3>Pendientes de notificar</h3>
                <div class="stat-number" style="color:var(--warning, #f59e0b);"><?php echo (int)($statsAl['pendientes'] ?? 0); ?></div>
            </div>
            <div class="info-box">
                <h3>Umbrales vigentes</h3>
                <div class="stat-number" style="font-size:1.35rem;">
                    <?php echo formatearNumeroFalta((float)$cfg['alerta_nivel_1_faltas']) . ' / ' . formatearNumeroFalta((float)$cfg['alerta_nivel_2_faltas']) . ' / ' . formatearNumeroFalta((float)$cfg['alerta_nivel_3_faltas']); ?>
                </div>
            </div>
            <div class="info-box">
                <h3>Tolerancia / Mínimo</h3>
                <div class="stat-number" style="font-size:1.35rem;">
                    <?php echo (int)$cfg['minutos_tolerancia_tarde']; ?> min · <?php echo (int)$cfg['porcentaje_asistencia_minimo']; ?>%
                </div>
            </div>
        </div>

        <div class="card">
            <form method="POST" id="formConfigAlertas">
                <?php echo csrfField(); ?>

                <!-- 1. IDENTIDAD DE LA ESCUELA -->
                <div class="cfg-section">
                    <h3>1. Identidad de la Institución</h3>
                    <p class="cfg-hint">Se utiliza en comprobantes oficiales de retiro, reportes impresos y encabezados del sistema si se implementa en otra escuela.</p>
                    <div class="form-group" style="margin-bottom:0; max-width:560px;">
                        <label for="nombre_escuela">Nombre de la Escuela / Institución *</label>
                        <input
                            type="text"
                            id="nombre_escuela"
                            name="nombre_escuela"
                            maxlength="120"
                            value="<?php echo htmlspecialchars((string)$cfg['nombre_escuela'], ENT_QUOTES, 'UTF-8'); ?>"
                            placeholder="Ej: E.E.S.T. N° 1 - Vicente López"
                            required
                        >
                    </div>
                </div>

                <!-- 2. UMBRALES DE ALERTAS DE INASISTENCIAS -->
                <div class="cfg-section">
                    <h3>2. Umbrales de Alertas por Inasistencias</h3>
                    <p class="cfg-hint">Definí a cuántas faltas injustificadas se dispara cada nivel de alerta automática. Deben cumplir: <strong>Nivel 1 &lt; Nivel 2 &lt; Nivel 3</strong>.</p>

                    <div class="nivel-grid">
                        <div class="nivel-card">
                            <span class="nivel-pill pill-n1">Nivel 1 · Aviso inicial</span>
                            <div class="form-group">
                                <label for="alerta_nivel_1_faltas">Cantidad de faltas *</label>
                                <input type="number" id="alerta_nivel_1_faltas" name="alerta_nivel_1_faltas" min="1" max="98" step="0.5" value="<?php echo htmlspecialchars(formatearNumeroFalta((float)$cfg['alerta_nivel_1_faltas']), ENT_QUOTES, 'UTF-8'); ?>" required>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label for="alerta_nivel_1_etiqueta">Nombre / Acción *</label>
                                <input type="text" id="alerta_nivel_1_etiqueta" name="alerta_nivel_1_etiqueta" maxlength="50" value="<?php echo htmlspecialchars((string)$cfg['alerta_nivel_1_etiqueta'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="Ej: Telecomunicado" required>
                            </div>
                        </div>

                        <div class="nivel-card">
                            <span class="nivel-pill pill-n2">Nivel 2 · Alerta alta</span>
                            <div class="form-group">
                                <label for="alerta_nivel_2_faltas">Cantidad de faltas *</label>
                                <input type="number" id="alerta_nivel_2_faltas" name="alerta_nivel_2_faltas" min="2" max="99" step="0.5" value="<?php echo htmlspecialchars(formatearNumeroFalta((float)$cfg['alerta_nivel_2_faltas']), ENT_QUOTES, 'UTF-8'); ?>" required>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label for="alerta_nivel_2_etiqueta">Nombre / Acción *</label>
                                <input type="text" id="alerta_nivel_2_etiqueta" name="alerta_nivel_2_etiqueta" maxlength="50" value="<?php echo htmlspecialchars((string)$cfg['alerta_nivel_2_etiqueta'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="Ej: Acta formal" required>
                            </div>
                        </div>

                        <div class="nivel-card">
                            <span class="nivel-pill pill-n3">Nivel 3 · Crítico / Límite</span>
                            <div class="form-group">
                                <label for="alerta_nivel_3_faltas">Cantidad de faltas *</label>
                                <input type="number" id="alerta_nivel_3_faltas" name="alerta_nivel_3_faltas" min="3" max="100" step="0.5" value="<?php echo htmlspecialchars(formatearNumeroFalta((float)$cfg['alerta_nivel_3_faltas']), ENT_QUOTES, 'UTF-8'); ?>" required>
                            </div>
                            <div class="form-group" style="margin-bottom:0;">
                                <label for="alerta_nivel_3_etiqueta">Nombre / Acción *</label>
                                <input type="text" id="alerta_nivel_3_etiqueta" name="alerta_nivel_3_etiqueta" maxlength="50" value="<?php echo htmlspecialchars((string)$cfg['alerta_nivel_3_etiqueta'], ENT_QUOTES, 'UTF-8'); ?>" placeholder="Ej: Límite máximo" required>
                            </div>
                        </div>
                    </div>

                    <div class="switch-row">
                        <label class="switch-item">
                            <input type="checkbox" name="alerta_llegada_tarde_activa" value="1" <?php echo (int)$cfg['alerta_llegada_tarde_activa'] === 1 ? 'checked' : ''; ?>>
                            <span><strong>Generar alerta automática por Llegada Tarde:</strong> crea un aviso diario en Preceptoría cada vez que un alumno llega tarde.</span>
                        </label>
                        <div class="switch-item" style="cursor:default; padding:10px 12px; border-radius:8px; background:var(--surface, rgba(15,23,42,0.12)); border:1px solid var(--border);">
                            <span><strong>Al superar el Nivel 3 (sin bloqueo de cuenta):</strong> el alumno <strong>no</strong> se deshabilita; el sistema envía automáticamente un aviso al alumno y a sus padres/tutores informando que se llevó todas las materias con menos del <strong><?php echo (int)$cfg['porcentaje_asistencia_minimo']; ?>%</strong> de asistencia.</span>
                        </div>
                    </div>
                </div>

                <!-- 3. REGLAS ACADÉMICAS DE ASISTENCIA -->
                <div class="cfg-section">
                    <h3>3. Reglas de Asistencia y Ponderación de Faltas</h3>
                    <p class="cfg-hint">Ajustá los criterios de puntualidad, porcentaje de aprobación y cuánto descuenta cada estado según el régimen de la escuela.</p>

                    <div class="form-grid">
                        <div class="form-group">
                            <label for="minutos_tolerancia_tarde">Tolerancia de Llegada Tarde (minutos) *</label>
                            <input type="number" id="minutos_tolerancia_tarde" name="minutos_tolerancia_tarde" min="1" max="60" value="<?php echo (int)$cfg['minutos_tolerancia_tarde']; ?>" required>
                            <small style="color:var(--muted, #64748b); font-size:12px;">Si supera estos minutos pasa automáticamente a "Ausente con Presente".</small>
                        </div>
                        <div class="form-group">
                            <label for="porcentaje_asistencia_minimo">Asistencia mínima por materia (%) *</label>
                            <input type="number" id="porcentaje_asistencia_minimo" name="porcentaje_asistencia_minimo" min="50" max="100" value="<?php echo (int)$cfg['porcentaje_asistencia_minimo']; ?>" required>
                            <small style="color:var(--muted, #64748b); font-size:12px;">Usado en consultas de Profesores y panel del Alumno.</small>
                        </div>
                        <div class="form-group">
                            <label for="valor_falta_tarde">Valor Llegada Tarde *</label>
                            <input type="number" id="valor_falta_tarde" name="valor_falta_tarde" min="0" max="1" step="0.05" value="<?php echo number_format((float)$cfg['valor_falta_tarde'], 2, '.', ''); ?>" required>
                        </div>
                        <div class="form-group">
                            <label for="valor_falta_ausente_presente">Valor Ausente con Presente *</label>
                            <input type="number" id="valor_falta_ausente_presente" name="valor_falta_ausente_presente" min="0" max="1" step="0.05" value="<?php echo number_format((float)$cfg['valor_falta_ausente_presente'], 2, '.', ''); ?>" required>
                        </div>
                        <div class="form-group">
                            <label for="valor_falta_media_jornada">Valor Media Jornada (Doble Jornada) *</label>
                            <input type="number" id="valor_falta_media_jornada" name="valor_falta_media_jornada" min="0" max="1" step="0.05" value="<?php echo number_format((float)$cfg['valor_falta_media_jornada'], 2, '.', ''); ?>" required>
                        </div>
                        <div class="form-group">
                            <label for="valor_falta_ausente">Valor Ausente completo *</label>
                            <input type="number" id="valor_falta_ausente" name="valor_falta_ausente" min="0.25" max="1" step="0.05" value="<?php echo number_format((float)$cfg['valor_falta_ausente'], 2, '.', ''); ?>" required>
                        </div>
                    </div>

                    <label class="switch-item" style="margin-top:6px;">
                        <input type="checkbox" name="recalcular_ahora" value="1" checked>
                        <span><strong>Aplicar los nuevos umbrales a los alumnos activos del ciclo actual</strong> (genera alertas faltantes y envía los avisos según el nuevo límite).</span>
                    </label>
                </div>

                <div class="preview-reglas" id="previewReglas"></div>

                <div style="display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
                    <button type="submit" name="guardar_config" class="btn">Guardar Configuración</button>
                    <button type="submit" name="restaurar_defaults" class="btn-secondary" formnovalidate onclick="return confirm('¿Restaurar las alertas y reglas a los valores por defecto (10 / 20 / 28 faltas · 15 min · 75%)?');">
                        Restaurar valores por defecto
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    const ids = [
        'nombre_escuela', 'alerta_nivel_1_faltas', 'alerta_nivel_1_etiqueta',
        'alerta_nivel_2_faltas', 'alerta_nivel_2_etiqueta',
        'alerta_nivel_3_faltas', 'alerta_nivel_3_etiqueta',
        'minutos_tolerancia_tarde', 'porcentaje_asistencia_minimo',
        'valor_falta_tarde', 'valor_falta_ausente_presente', 'valor_falta_ausente'
    ];
    const preview = document.getElementById('previewReglas');
    const esc = (s) => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

    function actualizarPreview() {
        const n1 = parseFloat(document.getElementById('alerta_nivel_1_faltas').value) || 0;
        const n2 = parseFloat(document.getElementById('alerta_nivel_2_faltas').value) || 0;
        const n3 = parseFloat(document.getElementById('alerta_nivel_3_faltas').value) || 0;
        const e1 = document.getElementById('alerta_nivel_1_etiqueta').value.trim() || 'Nivel 1';
        const e2 = document.getElementById('alerta_nivel_2_etiqueta').value.trim() || 'Nivel 2';
        const e3 = document.getElementById('alerta_nivel_3_etiqueta').value.trim() || 'Nivel 3';
        const tol = document.getElementById('minutos_tolerancia_tarde').value || '15';
        const pct = document.getElementById('porcentaje_asistencia_minimo').value || '75';
        const escNom = document.getElementById('nombre_escuela').value.trim() || 'Institución';

        const n2Inp = document.getElementById('alerta_nivel_2_faltas');
        const n3Inp = document.getElementById('alerta_nivel_3_faltas');
        n2Inp.setCustomValidity(n2 <= n1 ? 'El Nivel 2 debe ser mayor al Nivel 1.' : '');
        n3Inp.setCustomValidity(n3 <= n2 ? 'El Nivel 3 debe ser mayor al Nivel 2.' : '');

        if (preview) {
            preview.innerHTML =
                '<strong>Vista previa de reglas para ' + esc(escNom) + ':</strong><br>' +
                '• <strong>' + esc(n1) + ' faltas</strong> → ' + esc(e1) +
                ' &nbsp;|&nbsp; <strong>' + esc(n2) + ' faltas</strong> → ' + esc(e2) +
                ' &nbsp;|&nbsp; <strong>' + esc(n3) + ' faltas</strong> → ' + esc(e3) + '<br>' +
                '• Llegada Tarde hasta <strong>' + esc(tol) + ' min</strong> · Asistencia mínima por materia: <strong>' + esc(pct) + '%</strong> (al superar Nivel 3 se avisa al alumno y a sus padres sin deshabilitar la cuenta).';
        }
    }

    ids.forEach((id) => {
        const el = document.getElementById(id);
        if (el) el.addEventListener('input', actualizarPreview);
    });
    actualizarPreview();
})();
</script>
</body>
</html>
