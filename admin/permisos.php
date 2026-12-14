<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/permisos_helper.php");
require_once("../includes/auditoria_helper.php");

// Función EXCLUSIVA del Administrador (los Directivos y otros roles reciben 403)
protegerRol(["Administrador"]);

asegurarEsquemaPermisos($conn);

$catalogo = catalogoPermisosPorRol();
$rolesGestionables = rolesConPermisosGestionables();
$adminId = (int)$_SESSION['usuario_id'];

$filtroRol = trim($_GET['rol'] ?? '');
if ($filtroRol !== '' && !in_array($filtroRol, $rolesGestionables, true)) {
    $filtroRol = '';
}
$busqueda = trim($_GET['buscar'] ?? '');
$filtroUsuarioId = max(0, (int)($_GET['usuario_id'] ?? 0));
$verTodos = isset($_GET['ver_todos']) && $_GET['ver_todos'] === '1';
$soloRestringidos = isset($_GET['restringidos']) && $_GET['restringidos'] === '1';
$pagina = max(1, (int)($_GET['page'] ?? 1));
$porPagina = 15;

$mensajeExito = '';
$mensajeError = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['guardar_permisos'])) {
    $targetId = (int)($_POST['target_usuario_id'] ?? 0);
    $permisosEnviados = isset($_POST['permisos']) && is_array($_POST['permisos']) ? $_POST['permisos'] : [];

    // Conservar filtros al redirigir (PRG)
    $retRol = trim($_POST['ret_rol'] ?? '');
    $retBuscar = trim($_POST['ret_buscar'] ?? '');
    $retUid = max(0, (int)($_POST['ret_usuario_id'] ?? 0));
    $retVerTodos = isset($_POST['ret_ver_todos']) && $_POST['ret_ver_todos'] === '1';
    $retRest = isset($_POST['ret_restringidos']) && $_POST['ret_restringidos'] === '1';
    $retPage = max(1, (int)($_POST['ret_page'] ?? 1));

    $stmtU = mysqli_prepare(
        $conn,
        "SELECT u.id, u.username, u.nombre, u.apellido, r.nombre AS rol
         FROM usuarios u
         INNER JOIN roles r ON r.id = u.rol_id
         WHERE u.id = ?
         LIMIT 1"
    );
    $target = null;
    if ($stmtU) {
        mysqli_stmt_bind_param($stmtU, "i", $targetId);
        mysqli_stmt_execute($stmtU);
        $resU = mysqli_stmt_get_result($stmtU);
        $target = $resU ? mysqli_fetch_assoc($resU) : null;
        mysqli_stmt_close($stmtU);
    }

    if (!$target) {
        $mensajeError = "El usuario seleccionado no existe.";
    } elseif (!in_array((string)$target['rol'], $rolesGestionables, true)) {
        $mensajeError = "Solo se pueden configurar permisos para Directivos, Preceptores y Profesores. El rol Administrador siempre mantiene control total.";
    } else {
        $targetRol = (string)$target['rol'];
        $clavesValidas = array_keys($catalogo[$targetRol]);
        $habilitados = array_values(array_intersect($clavesValidas, array_map('strval', $permisosEnviados)));
        $deshabilitados = array_values(array_diff($clavesValidas, $habilitados));

        if (guardarPermisosUsuario($conn, $targetId, $targetRol, $habilitados, $adminId)) {
            $descDeshab = count($deshabilitados) > 0
                ? implode(', ', $deshabilitados)
                : 'Ninguno (acceso completo del rol)';
            $detalles = sprintf(
                "Permisos de %s (%s): %d/%d activos. Deshabilitados: %s",
                $target['username'],
                $targetRol,
                count($habilitados),
                count($clavesValidas),
                $descDeshab
            );
            registrarAuditoria(
                $conn,
                'ACTUALIZAR_PERMISOS_USUARIO',
                'usuario_permisos',
                $targetId,
                $detalles
            );

            $qs = array_filter([
                'ok' => '1',
                'mod' => $targetId,
                'rol' => in_array($retRol, $rolesGestionables, true) ? $retRol : null,
                'buscar' => $retBuscar !== '' ? $retBuscar : null,
                'usuario_id' => $retUid > 0 ? $retUid : null,
                'ver_todos' => $retVerTodos ? '1' : null,
                'restringidos' => $retRest ? '1' : null,
                'page' => $retPage > 1 ? $retPage : null,
            ], static fn($v) => $v !== null && $v !== '');

            header('Location: permisos.php?' . http_build_query($qs) . '#usuario-' . $targetId);
            exit;
        } else {
            $mensajeError = "Ocurrió un error al guardar los permisos. Intentá nuevamente.";
        }
    }
}

if (isset($_GET['ok']) && $_GET['ok'] === '1') {
    $mensajeExito = "Permisos actualizados correctamente. Los cambios ya están vigentes para el usuario.";
}

// Estadísticas generales del personal gestionable
$resResumen = mysqli_query(
    $conn,
    "SELECT r.nombre AS rol, COUNT(*) AS total
     FROM usuarios u
     INNER JOIN roles r ON r.id = u.rol_id
     WHERE r.nombre IN ('Directivo', 'Preceptor', 'Profesor')
     GROUP BY r.nombre"
);
$conteoPorRol = ['Directivo' => 0, 'Preceptor' => 0, 'Profesor' => 0];
$totalPersonal = 0;
while ($resResumen && ($rowR = mysqli_fetch_assoc($resResumen))) {
    $conteoPorRol[$rowR['rol']] = (int)$rowR['total'];
    $totalPersonal += (int)$rowR['total'];
}

$resRest = mysqli_query(
    $conn,
    "SELECT COUNT(DISTINCT up.usuario_id) AS total
     FROM usuario_permisos up
     INNER JOIN usuarios u ON u.id = up.usuario_id
     INNER JOIN roles r ON r.id = u.rol_id
     WHERE up.habilitado = 0
       AND r.nombre IN ('Directivo', 'Preceptor', 'Profesor')"
);
$usuariosConRestricciones = $resRest ? (int)(mysqli_fetch_assoc($resRest)['total'] ?? 0) : 0;

// Carga bajo demanda: NO carga todas las tarjetas de permisos hasta que se busque o filtre
$modificadoId = (int)($_GET['mod'] ?? 0);
$debeCargarListado = ($busqueda !== '' || $filtroRol !== '' || $filtroUsuarioId > 0 || $verTodos || $soloRestringidos || $modificadoId > 0);

$usuarios = [];
$mapaPermisos = [];
$totalCoincidencias = 0;
$totalPaginas = 1;

if ($debeCargarListado) {
    $where = " WHERE r.nombre IN ('Directivo', 'Preceptor', 'Profesor')";
    $params = [];
    $types = "";

    if ($filtroUsuarioId > 0) {
        $where .= " AND u.id = ?";
        $params[] = $filtroUsuarioId;
        $types .= "i";
    } elseif ($modificadoId > 0 && $busqueda === '' && $filtroRol === '' && !$verTodos && !$soloRestringidos) {
        $where .= " AND u.id = ?";
        $params[] = $modificadoId;
        $types .= "i";
    }
    if ($filtroRol !== '') {
        $where .= " AND r.nombre = ?";
        $params[] = $filtroRol;
        $types .= "s";
    }
    if ($soloRestringidos) {
        $where .= " AND EXISTS (SELECT 1 FROM usuario_permisos upx WHERE upx.usuario_id = u.id AND upx.habilitado = 0)";
    }
    if ($busqueda !== '') {
        $where .= " AND (u.username LIKE ? OR u.nombre LIKE ? OR u.apellido LIKE ? OR u.dni LIKE ?)";
        $like = '%' . $busqueda . '%';
        array_push($params, $like, $like, $like, $like);
        $types .= "ssss";
    }

    $stmtCnt = mysqli_prepare($conn, "SELECT COUNT(*) AS total FROM usuarios u INNER JOIN roles r ON r.id = u.rol_id" . $where);
    if ($stmtCnt) {
        if (count($params) > 0) {
            mysqli_stmt_bind_param($stmtCnt, $types, ...$params);
        }
        mysqli_stmt_execute($stmtCnt);
        $totalCoincidencias = (int)(mysqli_fetch_assoc(mysqli_stmt_get_result($stmtCnt))['total'] ?? 0);
        mysqli_stmt_close($stmtCnt);
    }

    $totalPaginas = max(1, (int)ceil($totalCoincidencias / $porPagina));
    if ($pagina > $totalPaginas) {
        $pagina = $totalPaginas;
    }
    $offset = ($pagina - 1) * $porPagina;

    $sqlUsuarios = "SELECT u.id, u.username, u.nombre, u.apellido, u.email, u.dni, u.activo, u.estado_cuenta, r.nombre AS rol
                    FROM usuarios u
                    INNER JOIN roles r ON r.id = u.rol_id"
        . $where
        . " ORDER BY FIELD(r.nombre, 'Directivo', 'Preceptor', 'Profesor'), u.activo DESC, u.apellido ASC, u.nombre ASC"
        . " LIMIT ? OFFSET ?";

    $stmtList = mysqli_prepare($conn, $sqlUsuarios);
    if ($stmtList) {
        $paramsPag = array_merge($params, [$porPagina, $offset]);
        $typesPag = $types . "ii";
        mysqli_stmt_bind_param($stmtList, $typesPag, ...$paramsPag);
        mysqli_stmt_execute($stmtList);
        $resList = mysqli_stmt_get_result($stmtList);
        while ($resList && ($u = mysqli_fetch_assoc($resList))) {
            $usuarios[] = $u;
        }
        mysqli_stmt_close($stmtList);
    }

    $mapaPermisos = obtenerMapaPermisosUsuarios($conn, $usuarios);
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php include("../includes/pwa-meta.php"); ?>
    <title>Permisos de Usuarios - Administrador | GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261213d">
    <link rel="stylesheet" href="../css/usuarios.css">
    <style>
        .perm-hero {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            flex-wrap: wrap;
        }
        .perm-admin-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 700;
            background: rgba(99, 102, 241, 0.16);
            color: var(--primary);
            border: 1px solid rgba(99, 102, 241, 0.35);
            margin-bottom: 8px;
        }
        .perm-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }
        .perm-stat-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 16px 18px;
        }
        .perm-stat-label {
            font-size: 0.8rem;
            color: var(--muted);
            margin-bottom: 6px;
        }
        .perm-stat-val {
            font-size: 1.55rem;
            font-weight: 800;
            color: var(--text);
        }
        .perm-user-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 20px 22px;
            margin-bottom: 18px;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }
        .perm-user-card.just-updated {
            border-color: var(--success);
            box-shadow: 0 0 0 2px rgba(34, 197, 94, 0.18);
        }
        .perm-user-head {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 14px;
            flex-wrap: wrap;
            padding-bottom: 14px;
            margin-bottom: 14px;
            border-bottom: 1px solid var(--border);
        }
        .perm-user-title {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .perm-user-title h2 {
            margin: 0;
            font-size: 1.12rem;
        }
        .perm-user-meta {
            margin-top: 5px;
            font-size: 0.85rem;
            color: var(--muted);
        }
        .perm-counter {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 11px;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 700;
            border: 1px solid var(--border);
            background: var(--surface-alt);
            color: var(--text);
        }
        .perm-counter.full {
            background: rgba(34, 197, 94, 0.14);
            border-color: rgba(34, 197, 94, 0.35);
            color: var(--success);
        }
        .perm-counter.partial {
            background: rgba(245, 158, 11, 0.15);
            border-color: rgba(245, 158, 11, 0.38);
            color: var(--warning);
        }
        .perm-counter.none {
            background: rgba(239, 68, 68, 0.14);
            border-color: rgba(239, 68, 68, 0.38);
            color: var(--danger);
        }
        .perm-presets {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            align-items: center;
        }
        .perm-preset-btn {
            padding: 6px 11px;
            border-radius: 8px;
            font-size: 0.8rem;
            font-weight: 600;
            cursor: pointer;
            border: 1px solid var(--border);
            background: var(--surface-alt);
            color: var(--text);
            transition: background 0.15s ease, border-color 0.15s ease;
        }
        .perm-preset-btn:hover {
            border-color: var(--primary);
            background: rgba(99, 102, 241, 0.12);
        }
        .perm-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(270px, 1fr));
            gap: 10px;
            margin-bottom: 16px;
        }
        .perm-item {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 12px 13px;
            border-radius: 10px;
            border: 1px solid var(--border);
            background: var(--surface-alt);
            cursor: pointer;
            transition: border-color 0.15s ease, opacity 0.15s ease, background 0.15s ease;
            user-select: none;
        }
        .perm-item.is-enabled {
            border-color: rgba(99, 102, 241, 0.42);
            background: rgba(99, 102, 241, 0.06);
        }
        .perm-item.is-disabled {
            opacity: 0.65;
        }
        .perm-item input[type="checkbox"] {
            margin-top: 3px;
            width: 17px;
            height: 17px;
            accent-color: var(--primary);
            cursor: pointer;
            flex-shrink: 0;
        }
        .perm-item-body {
            flex: 1;
            min-width: 0;
        }
        .perm-item-top {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            margin-bottom: 3px;
        }
        .perm-item-title {
            font-weight: 700;
            font-size: 0.9rem;
            color: var(--text);
        }
        .perm-group-tag {
            font-size: 0.68rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            padding: 2px 7px;
            border-radius: 999px;
            background: var(--surface);
            border: 1px solid var(--border);
            color: var(--muted);
            white-space: nowrap;
        }
        .perm-item-desc {
            font-size: 0.8rem;
            color: var(--muted);
            line-height: 1.38;
        }
        .perm-card-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .perm-footer-hint {
            font-size: 0.82rem;
            color: var(--muted);
        }
    </style>
</head>
<body>
<div class="container">
    <?php include("../includes/sidebar_admin.php"); ?>

    <div class="main">
        <div class="page-header perm-hero">
            <div>
                <div class="perm-admin-pill">Función exclusiva de Administrador</div>
                <h1>Permisos y Funciones por Usuario</h1>
                <p>Decidí exactamente qué módulos puede ver y utilizar cada <strong>Directivo</strong>, <strong>Preceptor</strong> o <strong>Profesor</strong>. Si desactivás una función, desaparece de su menú lateral y se bloquea el acceso directo por URL. El rol <strong>Administrador</strong> siempre mantiene control total.</p>
            </div>
            <a href="usuarios.php" class="btn-secondary">← Volver a Usuarios</a>
        </div>

        <?php if ($mensajeExito !== ''): ?>
            <div class="alert-success"><?php echo htmlspecialchars($mensajeExito, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <?php if ($mensajeError !== ''): ?>
            <div class="alert-error"><?php echo htmlspecialchars($mensajeError, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <div class="perm-stats">
            <div class="perm-stat-card">
                <div class="perm-stat-label">Personal gestionable</div>
                <div class="perm-stat-val"><?php echo $totalPersonal; ?></div>
            </div>
            <div class="perm-stat-card">
                <div class="perm-stat-label">Con permisos restringidos</div>
                <div class="perm-stat-val" style="color:<?php echo $usuariosConRestricciones > 0 ? 'var(--warning)' : 'var(--success)'; ?>;">
                    <?php echo $usuariosConRestricciones; ?>
                </div>
            </div>
            <div class="perm-stat-card">
                <div class="perm-stat-label">Directivos</div>
                <div class="perm-stat-val"><?php echo $conteoPorRol['Directivo']; ?></div>
            </div>
            <div class="perm-stat-card">
                <div class="perm-stat-label">Preceptores</div>
                <div class="perm-stat-val"><?php echo $conteoPorRol['Preceptor']; ?></div>
            </div>
            <div class="perm-stat-card">
                <div class="perm-stat-label">Profesores</div>
                <div class="perm-stat-val"><?php echo $conteoPorRol['Profesor']; ?></div>
            </div>
        </div>

        <div class="filter-box">
            <form method="GET">
                <div class="filter-grid">
                    <div>
                        <label>Buscar personal</label>
                        <input type="text" name="buscar" placeholder="Usuario, nombre, apellido o DNI" value="<?php echo htmlspecialchars($busqueda, ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                    <div>
                        <label>Filtrar por rol</label>
                        <select name="rol">
                            <option value="">Todos (Directivo, Preceptor, Profesor)</option>
                            <?php foreach ($rolesGestionables as $rg): ?>
                                <option value="<?php echo htmlspecialchars($rg, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $filtroRol === $rg ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($rg, ENT_QUOTES, 'UTF-8'); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-buttons">
                        <button type="submit" class="btn">Buscar / Filtrar</button>
                        <a href="permisos.php?ver_todos=1" class="btn-secondary">Ver todos</a>
                        <?php if ($debeCargarListado): ?>
                            <a href="permisos.php" class="btn-secondary">Limpiar</a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <?php if (!$debeCargarListado): ?>
            <div class="card" style="text-align:center; padding:34px 20px;">
                <p style="margin:0 0 14px; color:var(--muted); font-size:0.95rem;">
                    Buscá un usuario por <strong>nombre, usuario o DNI</strong> o elegí un rol para cargar únicamente sus permisos.
                </p>
                <div style="display:flex; justify-content:center; gap:8px; flex-wrap:wrap;">
                    <a href="permisos.php?rol=Directivo" class="btn-secondary">Directivos (<?php echo $conteoPorRol['Directivo']; ?>)</a>
                    <a href="permisos.php?rol=Preceptor" class="btn-secondary">Preceptores (<?php echo $conteoPorRol['Preceptor']; ?>)</a>
                    <a href="permisos.php?rol=Profesor" class="btn-secondary">Profesores (<?php echo $conteoPorRol['Profesor']; ?>)</a>
                    <?php if ($usuariosConRestricciones > 0): ?>
                        <a href="permisos.php?restringidos=1" class="btn-secondary">Con restricciones (<?php echo $usuariosConRestricciones; ?>)</a>
                    <?php endif; ?>
                    <a href="permisos.php?ver_todos=1" class="btn">Ver todo el personal</a>
                </div>
            </div>
        <?php elseif (count($usuarios) === 0): ?>
            <div class="card" style="text-align:center; padding:32px;">
                <p style="margin:0 0 12px;">No se encontraron cuentas de Directivos, Preceptores o Profesores con esos filtros.</p>
                <a href="permisos.php?ver_todos=1" class="btn-secondary">Mostrar todo el personal</a>
            </div>
        <?php else: ?>
            <?php foreach ($usuarios as $u):
                $uid = (int)$u['id'];
                $rolU = (string)$u['rol'];
                $defsRol = $catalogo[$rolU] ?? [];
                $permU = $mapaPermisos[$uid] ?? [];
                $totalPerm = count($defsRol);
                $activosPerm = 0;
                foreach ($defsRol as $clave => $_info) {
                    if (!empty($permU[$clave])) {
                        $activosPerm++;
                    }
                }
                $counterClass = $activosPerm === $totalPerm ? 'full' : ($activosPerm === 0 ? 'none' : 'partial');
                $esRecienMod = ($modificadoId === $uid);
            ?>
                <form method="POST"
                      class="perm-user-card <?php echo $esRecienMod ? 'just-updated' : ''; ?>"
                      id="usuario-<?php echo $uid; ?>"
                      data-perm-card="1"
                      data-total="<?php echo $totalPerm; ?>">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="target_usuario_id" value="<?php echo $uid; ?>">
                    <input type="hidden" name="ret_rol" value="<?php echo htmlspecialchars($filtroRol, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="ret_buscar" value="<?php echo htmlspecialchars($busqueda, ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="ret_usuario_id" value="<?php echo $filtroUsuarioId; ?>">
                    <input type="hidden" name="ret_ver_todos" value="<?php echo $verTodos ? '1' : '0'; ?>">
                    <input type="hidden" name="ret_restringidos" value="<?php echo $soloRestringidos ? '1' : '0'; ?>">
                    <input type="hidden" name="ret_page" value="<?php echo $pagina; ?>">

                    <div class="perm-user-head">
                        <div>
                            <div class="perm-user-title">
                                <h2><?php echo htmlspecialchars($u['apellido'] . ', ' . $u['nombre'], ENT_QUOTES, 'UTF-8'); ?></h2>
                                <span class="badge-<?php echo htmlspecialchars(strtolower($rolU), ENT_QUOTES, 'UTF-8'); ?>">
                                    <?php echo htmlspecialchars($rolU, ENT_QUOTES, 'UTF-8'); ?>
                                </span>
                                <?php if ((int)$u['activo'] !== 1): ?>
                                    <span class="badge-inactivo">Cuenta inactiva</span>
                                <?php endif; ?>
                                <span class="perm-counter <?php echo $counterClass; ?>" data-perm-counter="1">
                                    <?php echo $activosPerm; ?> / <?php echo $totalPerm; ?> funciones activas
                                </span>
                            </div>
                            <div class="perm-user-meta">
                                Usuario: <strong>@<?php echo htmlspecialchars($u['username'], ENT_QUOTES, 'UTF-8'); ?></strong>
                                · DNI <?php echo htmlspecialchars($u['dni'], ENT_QUOTES, 'UTF-8'); ?>
                                · <?php echo htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8'); ?>
                            </div>
                        </div>

                        <div class="perm-presets">
                            <button type="button" class="perm-preset-btn" data-preset="all">Activar todos</button>
                            <?php if ($rolU === 'Directivo'): ?>
                                <button type="button" class="perm-preset-btn" data-preset="academico" title="Desactiva Gestión de Usuarios, Alertas/Reglas y Auditoría para diferenciarlo del Administrador">
                                    Solo gestión académica
                                </button>
                            <?php endif; ?>
                            <button type="button" class="perm-preset-btn" data-preset="none">Desactivar todos</button>
                        </div>
                    </div>

                    <div class="perm-grid">
                        <?php foreach ($defsRol as $clave => $info):
                            $checked = !empty($permU[$clave]);
                        ?>
                            <label class="perm-item <?php echo $checked ? 'is-enabled' : 'is-disabled'; ?>" data-perm-item="1">
                                <input type="checkbox"
                                       name="permisos[]"
                                       value="<?php echo htmlspecialchars($clave, ENT_QUOTES, 'UTF-8'); ?>"
                                       <?php echo $checked ? 'checked' : ''; ?>>
                                <div class="perm-item-body">
                                    <div class="perm-item-top">
                                        <span class="perm-item-title"><?php echo htmlspecialchars($info['titulo'], ENT_QUOTES, 'UTF-8'); ?></span>
                                        <span class="perm-group-tag"><?php echo htmlspecialchars($info['grupo'], ENT_QUOTES, 'UTF-8'); ?></span>
                                    </div>
                                    <div class="perm-item-desc"><?php echo htmlspecialchars($info['descripcion'], ENT_QUOTES, 'UTF-8'); ?></div>
                                </div>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <div class="perm-card-footer">
                        <span class="perm-footer-hint">
                            <?php if ($rolU === 'Directivo'): ?>
                                Tip: podés usar <strong>Solo gestión académica</strong> para reservar Usuarios, Reglas/Alertas y Auditoría únicamente al Administrador.
                            <?php else: ?>
                                El panel de Inicio siempre permanece disponible para el usuario.
                            <?php endif; ?>
                        </span>
                        <button type="submit" name="guardar_permisos" value="1" class="btn">
                            Guardar permisos
                        </button>
                    </div>
                </form>
            <?php endforeach; ?>

            <?php if ($totalPaginas > 1):
                $basePermQs = array_filter([
                    'buscar' => $busqueda !== '' ? $busqueda : null,
                    'rol' => $filtroRol !== '' ? $filtroRol : null,
                    'ver_todos' => $verTodos ? '1' : null,
                    'restringidos' => $soloRestringidos ? '1' : null,
                ], static fn($v) => $v !== null);
            ?>
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-top:14px;">
                    <span style="font-size:0.86rem; color:var(--muted);">
                        Mostrando <?php echo count($usuarios); ?> de <?php echo $totalCoincidencias; ?> cuentas (página <?php echo $pagina; ?> de <?php echo $totalPaginas; ?>)
                    </span>
                    <div style="display:flex; gap:8px;">
                        <?php if ($pagina > 1): ?>
                            <a class="btn-secondary" href="?<?php echo htmlspecialchars(http_build_query($basePermQs + ['page' => $pagina - 1]), ENT_QUOTES, 'UTF-8'); ?>">← Anterior</a>
                        <?php endif; ?>
                        <?php if ($pagina < $totalPaginas): ?>
                            <a class="btn-secondary" href="?<?php echo htmlspecialchars(http_build_query($basePermQs + ['page' => $pagina + 1]), ENT_QUOTES, 'UTF-8'); ?>">Siguiente →</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    const soloAdminDirectivo = new Set(['usuarios', 'config_alertas', 'auditoria']);

    function actualizarTarjeta(card) {
        const checks = card.querySelectorAll('input[type="checkbox"][name="permisos[]"]');
        const total = checks.length;
        let activos = 0;

        checks.forEach((cb) => {
            const label = cb.closest('[data-perm-item="1"]');
            if (cb.checked) {
                activos++;
                if (label) {
                    label.classList.add('is-enabled');
                    label.classList.remove('is-disabled');
                }
            } else if (label) {
                label.classList.remove('is-enabled');
                label.classList.add('is-disabled');
            }
        });

        const counter = card.querySelector('[data-perm-counter="1"]');
        if (counter) {
            counter.textContent = activos + ' / ' + total + ' funciones activas';
            counter.classList.remove('full', 'partial', 'none');
            if (activos === total) {
                counter.classList.add('full');
            } else if (activos === 0) {
                counter.classList.add('none');
            } else {
                counter.classList.add('partial');
            }
        }
    }

    document.querySelectorAll('[data-perm-card="1"]').forEach((card) => {
        card.addEventListener('change', (ev) => {
            if (ev.target && ev.target.matches('input[type="checkbox"][name="permisos[]"]')) {
                actualizarTarjeta(card);
            }
        });

        card.querySelectorAll('[data-preset]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const mode = btn.getAttribute('data-preset');
                const checks = card.querySelectorAll('input[type="checkbox"][name="permisos[]"]');
                checks.forEach((cb) => {
                    if (mode === 'all') {
                        cb.checked = true;
                    } else if (mode === 'none') {
                        cb.checked = false;
                    } else if (mode === 'academico') {
                        cb.checked = !soloAdminDirectivo.has(cb.value);
                    }
                });
                actualizarTarjeta(card);
            });
        });
    });
})();
</script>
</body>
</html>
