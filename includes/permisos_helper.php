<?php
/**
 * Helper centralizado de permisos granulares por usuario (control exclusivo del Administrador).
 *
 * Permite diferenciar funcionalmente al rol Administrador (control total exclusivo)
 * de Directivos, Preceptores y Profesores, habilitando o restringiendo módulos
 * específicos por cuenta individual.
 */

if (!function_exists('rolesConPermisosGestionables')) {
    function rolesConPermisosGestionables(): array
    {
        return ['Directivo', 'Preceptor', 'Profesor'];
    }
}

if (!function_exists('catalogoPermisosPorRol')) {
    function catalogoPermisosPorRol(): array
    {
        return [
            'Directivo' => [
                'usuarios' => [
                    'titulo' => 'Gestión de Usuarios',
                    'descripcion' => 'Ver, crear, editar y activar o desactivar cuentas de usuarios.',
                    'grupo' => 'Administración',
                ],
                'config_alertas' => [
                    'titulo' => 'Alertas y Reglas Institucionales',
                    'descripcion' => 'Modificar umbrales de faltas, tolerancias y reglas de la escuela.',
                    'grupo' => 'Administración',
                ],
                'auditoria' => [
                    'titulo' => 'Auditoría del Sistema',
                    'descripcion' => 'Consultar el registro histórico de acciones y cambios de seguridad.',
                    'grupo' => 'Administración',
                ],
                'alta_alumno' => [
                    'titulo' => 'Alta de Alumnos',
                    'descripcion' => 'Inscribir nuevos alumnos y vincularlos a cursos y tutores.',
                    'grupo' => 'Académico',
                ],
                'crear_tutor' => [
                    'titulo' => 'Crear Tutores',
                    'descripcion' => 'Registrar cuentas de padres o tutores y asociar alumnos.',
                    'grupo' => 'Académico',
                ],
                'gestion_cursos' => [
                    'titulo' => 'Gestión de Cursos y Pase de Año',
                    'descripcion' => 'Crear, editar, suspender/reactivar cursos y realizar pase de año.',
                    'grupo' => 'Académico',
                ],
                'materias_horarios' => [
                    'titulo' => 'Materias y Horarios',
                    'descripcion' => 'Administrar catálogo de materias, bloques horarios, profesores y aulas.',
                    'grupo' => 'Académico',
                ],
                'tomar_asistencia' => [
                    'titulo' => 'Tomar Asistencia',
                    'descripcion' => 'Registrar o editar asistencias de cursos desde el panel directivo.',
                    'grupo' => 'Académico',
                ],
                'reemplazos' => [
                    'titulo' => 'Reemplazos de Preceptores',
                    'descripcion' => 'Asignar o finalizar preceptores suplentes en los cursos.',
                    'grupo' => 'Operativo',
                ],
                'mensajeria' => [
                    'titulo' => 'Mensajería Institucional',
                    'descripcion' => 'Enviar y responder mensajes internos con personal y tutores.',
                    'grupo' => 'Comunicación',
                ],
                'reportes' => [
                    'titulo' => 'Reportes y Estadísticas',
                    'descripcion' => 'Consultar y exportar reportes de asistencia, retiros y alertas.',
                    'grupo' => 'Operativo',
                ],
            ],
            'Preceptor' => [
                'cursos_asistencia' => [
                    'titulo' => 'Cursos y Toma de Asistencia',
                    'descripcion' => 'Ver cursos asignados y pasar lista por materia.',
                    'grupo' => 'Operativo',
                ],
                'certificados' => [
                    'titulo' => 'Certificados Médicos',
                    'descripcion' => 'Revisar, aprobar o rechazar certificados presentados.',
                    'grupo' => 'Operativo',
                ],
                'retiros' => [
                    'titulo' => 'Retiros Anticipados',
                    'descripcion' => 'Registrar salidas anticipadas y emitir comprobantes.',
                    'grupo' => 'Operativo',
                ],
                'reemplazos' => [
                    'titulo' => 'Ver Reemplazos',
                    'descripcion' => 'Consultar asignaciones de reemplazos de preceptores.',
                    'grupo' => 'Operativo',
                ],
                'mensajeria' => [
                    'titulo' => 'Mensajería',
                    'descripcion' => 'Enviar y responder mensajes con tutores y personal.',
                    'grupo' => 'Comunicación',
                ],
                'reportes' => [
                    'titulo' => 'Reportes de Cursos',
                    'descripcion' => 'Consultar y descargar reportes de asistencia de sus cursos.',
                    'grupo' => 'Operativo',
                ],
                'alertas' => [
                    'titulo' => 'Alertas de Asistencia',
                    'descripcion' => 'Visualizar y gestionar alertas de inasistencias y llegadas tarde.',
                    'grupo' => 'Operativo',
                ],
                'crear_tutor' => [
                    'titulo' => 'Crear Tutores',
                    'descripcion' => 'Registrar padres o tutores y vincularlos a alumnos.',
                    'grupo' => 'Académico',
                ],
            ],
            'Profesor' => [
                'tomar_asistencia' => [
                    'titulo' => 'Tomar Asistencia',
                    'descripcion' => 'Registrar asistencias en sus materias y bloques horarios.',
                    'grupo' => 'Académico',
                ],
                'consultar_asistencia' => [
                    'titulo' => 'Consultar Asistencia',
                    'descripcion' => 'Consultar historial, porcentajes y alertas de sus materias.',
                    'grupo' => 'Académico',
                ],
            ],
        ];
    }
}

if (!function_exists('asegurarEsquemaPermisos')) {
    function asegurarEsquemaPermisos(mysqli $conn): void
    {
        static $verificado = false;
        if ($verificado) {
            return;
        }
        $verificado = true;

        $sql = "CREATE TABLE IF NOT EXISTS `usuario_permisos` (
            `usuario_id` INT NOT NULL,
            `permiso` VARCHAR(60) NOT NULL,
            `habilitado` TINYINT(1) NOT NULL DEFAULT 1,
            `actualizado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            `actualizado_por_usuario_id` INT DEFAULT NULL,
            PRIMARY KEY (`usuario_id`, `permiso`),
            KEY `idx_up_permiso` (`permiso`),
            KEY `idx_up_actualizado_por` (`actualizado_por_usuario_id`),
            CONSTRAINT `fk_up_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
                ON UPDATE CASCADE ON DELETE CASCADE,
            CONSTRAINT `fk_up_admin` FOREIGN KEY (`actualizado_por_usuario_id`) REFERENCES `usuarios` (`id`)
                ON UPDATE CASCADE ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        @mysqli_query($conn, $sql);
    }
}

if (!function_exists('obtenerPermisosUsuario')) {
    function obtenerPermisosUsuario(mysqli $conn, int $usuarioId, string $rol, bool $forzarRecarga = false): array
    {
        static $cache = [];
        $cacheKey = $usuarioId . ':' . $rol;

        if (!$forzarRecarga && isset($cache[$cacheKey])) {
            return $cache[$cacheKey];
        }

        $catalogo = catalogoPermisosPorRol();
        if (!isset($catalogo[$rol])) {
            $cache[$cacheKey] = [];
            return [];
        }

        // Por defecto, todos los permisos del rol vienen habilitados salvo restricción explícita del Admin
        $permisos = [];
        foreach (array_keys($catalogo[$rol]) as $clave) {
            $permisos[$clave] = true;
        }

        if ($usuarioId <= 0) {
            $cache[$cacheKey] = $permisos;
            return $permisos;
        }

        asegurarEsquemaPermisos($conn);

        $stmt = mysqli_prepare(
            $conn,
            "SELECT permiso, habilitado FROM usuario_permisos WHERE usuario_id = ?"
        );
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, "i", $usuarioId);
            if (mysqli_stmt_execute($stmt)) {
                $res = mysqli_stmt_get_result($stmt);
                while ($res && ($row = mysqli_fetch_assoc($res))) {
                    $clave = (string)$row['permiso'];
                    if (array_key_exists($clave, $permisos)) {
                        $permisos[$clave] = ((int)$row['habilitado'] === 1);
                    }
                }
            }
            mysqli_stmt_close($stmt);
        }

        $cache[$cacheKey] = $permisos;
        return $permisos;
    }
}

if (!function_exists('obtenerMapaPermisosUsuarios')) {
    /**
     * Carga en lote los permisos efectivos de una lista de usuarios [['id'=>int, 'rol'=>string], ...].
     * Retorna [usuario_id => [clave_permiso => bool]].
     */
    function obtenerMapaPermisosUsuarios(mysqli $conn, array $usuarios): array
    {
        $catalogo = catalogoPermisosPorRol();
        $mapa = [];
        $ids = [];

        foreach ($usuarios as $u) {
            $uid = (int)($u['id'] ?? 0);
            $rol = (string)($u['rol'] ?? '');
            if ($uid <= 0 || !isset($catalogo[$rol])) {
                continue;
            }
            $ids[] = $uid;
            $mapa[$uid] = [];
            foreach (array_keys($catalogo[$rol]) as $clave) {
                $mapa[$uid][$clave] = true;
            }
        }

        if (count($ids) === 0) {
            return $mapa;
        }

        asegurarEsquemaPermisos($conn);

        $idsUnicos = array_values(array_unique($ids));
        $placeholders = implode(',', array_fill(0, count($idsUnicos), '?'));
        $types = str_repeat('i', count($idsUnicos));

        $stmt = mysqli_prepare(
            $conn,
            "SELECT usuario_id, permiso, habilitado
             FROM usuario_permisos
             WHERE usuario_id IN ($placeholders)"
        );
        if ($stmt) {
            mysqli_stmt_bind_param($stmt, $types, ...$idsUnicos);
            if (mysqli_stmt_execute($stmt)) {
                $res = mysqli_stmt_get_result($stmt);
                while ($res && ($row = mysqli_fetch_assoc($res))) {
                    $uid = (int)$row['usuario_id'];
                    $clave = (string)$row['permiso'];
                    if (isset($mapa[$uid]) && array_key_exists($clave, $mapa[$uid])) {
                        $mapa[$uid][$clave] = ((int)$row['habilitado'] === 1);
                    }
                }
            }
            mysqli_stmt_close($stmt);
        }

        return $mapa;
    }
}

if (!function_exists('usuarioTienePermiso')) {
    function usuarioTienePermiso(?mysqli $conn, string $permiso): bool
    {
        $rol = (string)($_SESSION['rol'] ?? '');
        $usuarioId = (int)($_SESSION['usuario_id'] ?? 0);

        // El Administrador siempre conserva control total e irrestricto
        if ($rol === 'Administrador') {
            return true;
        }

        if ($usuarioId <= 0 || $rol === '') {
            return false;
        }

        $catalogo = catalogoPermisosPorRol();
        if (!isset($catalogo[$rol]) || !array_key_exists($permiso, $catalogo[$rol])) {
            return true;
        }

        $conexion = $conn ?? ($GLOBALS['conn'] ?? null);
        if (!($conexion instanceof mysqli)) {
            return true;
        }

        $mapa = obtenerPermisosUsuario($conexion, $usuarioId, $rol);
        return (bool)($mapa[$permiso] ?? true);
    }
}

if (!function_exists('guardarPermisosUsuario')) {
    function guardarPermisosUsuario(
        mysqli $conn,
        int $usuarioId,
        string $rol,
        array $permisosHabilitados,
        int $adminId
    ): bool {
        $catalogo = catalogoPermisosPorRol();
        if ($usuarioId <= 0 || !isset($catalogo[$rol])) {
            return false;
        }

        asegurarEsquemaPermisos($conn);

        $setHabilitados = array_flip(array_map('strval', $permisosHabilitados));

        mysqli_begin_transaction($conn);
        try {
            $stmt = mysqli_prepare(
                $conn,
                "INSERT INTO usuario_permisos (usuario_id, permiso, habilitado, actualizado_por_usuario_id)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    habilitado = VALUES(habilitado),
                    actualizado_por_usuario_id = VALUES(actualizado_por_usuario_id),
                    actualizado_at = CURRENT_TIMESTAMP"
            );
            if (!$stmt) {
                throw new RuntimeException('No se pudo preparar la consulta de permisos.');
            }

            foreach (array_keys($catalogo[$rol]) as $clave) {
                $hab = isset($setHabilitados[$clave]) ? 1 : 0;
                mysqli_stmt_bind_param($stmt, "isii", $usuarioId, $clave, $hab, $adminId);
                if (!mysqli_stmt_execute($stmt)) {
                    mysqli_stmt_close($stmt);
                    throw new RuntimeException('Error al guardar permiso ' . $clave);
                }
            }

            mysqli_stmt_close($stmt);
            mysqli_commit($conn);

            // Refrescar caché en memoria si coincide con la sesión
            obtenerPermisosUsuario($conn, $usuarioId, $rol, true);
            return true;
        } catch (Throwable $e) {
            mysqli_rollback($conn);
            return false;
        }
    }
}

if (!function_exists('requerirPermiso')) {
    function requerirPermiso(mysqli $conn, string $permiso, string $nombreFuncion = ''): void
    {
        if (usuarioTienePermiso($conn, $permiso)) {
            return;
        }

        $rol = (string)($_SESSION['rol'] ?? '');
        $catalogo = catalogoPermisosPorRol();
        $etiqueta = $nombreFuncion !== ''
            ? $nombreFuncion
            : ($catalogo[$rol][$permiso]['titulo'] ?? $permiso);

        $rutasInicio = [
            'Administrador' => '../admin/dashboard.php',
            'Directivo' => '../directivo/dashboard.php',
            'Preceptor' => '../preceptor/dashboard.php',
            'Profesor' => '../profesor/dashboard.php',
            'Alumno' => '../alumno/dashboard.php',
            'Tutor' => '../tutor/dashboard.php',
        ];
        $volverUrl = $rutasInicio[$rol] ?? '../index.php';

        http_response_code(403);
        ?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php
    $pwaMetaPath = __DIR__ . '/pwa-meta.php';
    if (is_file($pwaMetaPath)) {
        include $pwaMetaPath;
    }
    ?>
    <title>Acceso restringido - GEdeCon</title>
    <link rel="stylesheet" href="../css/style.css?v=20261216a">
</head>
<body>
<div style="min-height:100vh; display:flex; align-items:center; justify-content:center; padding:24px;">
    <div class="card" style="max-width:540px; width:100%; text-align:center; padding:34px 28px;">
        <div style="width:56px; height:56px; margin:0 auto 16px; border-radius:50%; background:rgba(239,68,68,0.14); color:var(--danger); display:flex; align-items:center; justify-content:center;">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>
                <path d="M7 11V7a5 5 0 0 1 10 0v4"></path>
            </svg>
        </div>
        <h1 style="margin:0 0 10px; font-size:1.35rem;">Función deshabilitada para tu cuenta</h1>
        <p style="margin:0 0 18px; color:var(--muted); line-height:1.55;">
            El Administrador del sistema restringió el acceso a <strong><?php echo htmlspecialchars($etiqueta, ENT_QUOTES, 'UTF-8'); ?></strong> para tu usuario (rol <?php echo htmlspecialchars($rol, ENT_QUOTES, 'UTF-8'); ?>).
        </p>
        <p style="margin:0 0 24px; color:var(--muted); font-size:0.9rem;">
            Si necesitás usar esta función, solicitale al Administrador que la habilite desde <strong>Permisos de Usuarios</strong>.
        </p>
        <a href="<?php echo htmlspecialchars($volverUrl, ENT_QUOTES, 'UTF-8'); ?>" class="btn">← Volver a mi inicio</a>
    </div>
</div>
</body>
</html>
        <?php
        exit;
    }
}
