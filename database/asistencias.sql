-- ============================================================================
-- GEdeCon - Sistema de Gestión de Asistencias Escolares (Esquema V2 Corregido)
-- Base de Datos Normalizada para MySQL / MariaDB 10.4+ (XAMPP Local y Hosting)
-- Alineada con los 30 diagramas UML/DER y buenas prácticas de integridad.
-- ============================================================================

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET time_zone = "-03:00";

CREATE DATABASE IF NOT EXISTS `asistencias`
    DEFAULT CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `asistencias`;

SET FOREIGN_KEY_CHECKS = 0;

-- Limpieza segura si se reimporta desde cero
DROP VIEW IF EXISTS `vw_resumen_asistencia_alumno`;
DROP VIEW IF EXISTS `vw_preceptores_actuales`;
DROP VIEW IF EXISTS `vw_curso_actual_alumno`;

DROP TABLE IF EXISTS `usuario_permisos`;
DROP TABLE IF EXISTS `configuracion_institucional`;
DROP TABLE IF EXISTS `notificaciones`;
DROP TABLE IF EXISTS `certificados`;
DROP TABLE IF EXISTS `logs_auditoria`;
DROP TABLE IF EXISTS `reportes`;
DROP TABLE IF EXISTS `mensaje_eliminados_usuario`;
DROP TABLE IF EXISTS `mensaje_lecturas`;
DROP TABLE IF EXISTS `mensajes`;
DROP TABLE IF EXISTS `conversacion_participantes`;
DROP TABLE IF EXISTS `conversaciones`;
DROP TABLE IF EXISTS `alertas_asistencia`;
DROP TABLE IF EXISTS `retiros_anticipados`;
DROP TABLE IF EXISTS `asistencias`;
DROP TABLE IF EXISTS `horarios_materia`;
DROP TABLE IF EXISTS `curso_materia`;
DROP TABLE IF EXISTS `materias`;
DROP TABLE IF EXISTS `alumno_tutor`;
DROP TABLE IF EXISTS `tutores`;
DROP TABLE IF EXISTS `alumno_curso`;
DROP TABLE IF EXISTS `alumnos`;
DROP TABLE IF EXISTS `reemplazos_preceptores`;
DROP TABLE IF EXISTS `asignaciones_preceptores`;
DROP TABLE IF EXISTS `cursos`;
DROP TABLE IF EXISTS `usuarios`;
DROP TABLE IF EXISTS `roles`;

SET FOREIGN_KEY_CHECKS = 1;

-- ----------------------------------------------------------------------------
-- 1. ROLES
-- ----------------------------------------------------------------------------
CREATE TABLE `roles` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `nombre` VARCHAR(50) NOT NULL,
    `descripcion` VARCHAR(255) DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_roles_nombre` (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `roles` (`id`, `nombre`, `descripcion`) VALUES
(1, 'Administrador', 'Control total del sistema, usuarios, cursos, reemplazos, mensajería y auditoría'),
(2, 'Directivo', 'Gestión institucional, altas/bajas, cursos, reemplazos, asistencia, mensajería y reportes'),
(3, 'Preceptor', 'Gestión diaria de asistencias, certificados, retiros, alertas y mensajería'),
(4, 'Alumno', 'Consulta de historial personal de asistencias, retiros y presentación de certificados'),
(5, 'Tutor', 'Seguimiento de asistencia, retiros, alertas, certificados y mensajería'),
(6, 'Profesor', 'Toma y consulta de asistencia en los cursos y materias que dicta');

-- ----------------------------------------------------------------------------
-- 2. USUARIOS (Incluye estado_cuenta: activo | bloqueado | baja + activo 0/1)
-- ----------------------------------------------------------------------------
CREATE TABLE `usuarios` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `username` VARCHAR(50) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `email` VARCHAR(120) NOT NULL,
    `nombre` VARCHAR(100) NOT NULL,
    `apellido` VARCHAR(100) NOT NULL,
    `dni` VARCHAR(20) NOT NULL,
    `rol_id` INT NOT NULL,
    `activo` TINYINT(1) NOT NULL DEFAULT 1,
    `estado_cuenta` ENUM('activo', 'bloqueado', 'baja') NOT NULL DEFAULT 'activo',
    `creado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `actualizado_at` DATETIME DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_usuarios_username` (`username`),
    UNIQUE KEY `uk_usuarios_email` (`email`),
    UNIQUE KEY `uk_usuarios_dni` (`dni`),
    KEY `idx_usuarios_rol` (`rol_id`),
    KEY `idx_usuarios_estado` (`estado_cuenta`, `activo`),
    CONSTRAINT `fk_usuarios_rol` FOREIGN KEY (`rol_id`) REFERENCES `roles` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Usuarios demo (contraseñas hasheadas con bcrypt / PASSWORD_DEFAULT):
-- admin / 123456 | ENZO_91231 / 123 | Gadigol / gastax
-- Martin / tincho | Messi / Messi | Lautaro / toro
-- tutor_martinez / 123456 | suplente1 / 123456
INSERT INTO `usuarios` (`id`, `username`, `password_hash`, `email`, `nombre`, `apellido`, `dni`, `rol_id`, `activo`, `estado_cuenta`) VALUES
(3,  'admin',          '$2y$10$hHAGWW8.zasvltC8soNzZO0bRjksOp.hTGrbxGR7wT8l5tR6Ig1OC', 'admin@demo.com',             'Administrador', 'Sistema',    '11111111', 1, 1, 'activo'),
(4,  'ENZO_91231',     '$2y$10$GtCkO2SVStjxGMQT2/9px.cw2foAmDtqzyWJ0TifQHqF67RcEbxLu', 'enzo.puntano.t1vl@gmail.com', 'Enzo',          'Puntano',    '48370829', 2, 1, 'activo'),
(5,  'Gadigol',        '$2y$10$gCQBKxk1.bLypGyf1AfxO.xhPv9Rko/Pm04.omH8j7kzKO4aSg9wS', 'gastaxt@gmail.com',          'Gadiel',        'Siles',      '48628664', 2, 1, 'activo'),
(14, 'Martin',         '$2y$10$RcaZvGZVOdAC6D9QfD3nkOh5KBr5R40Wf03VAIp6x9k4HNE82uxg.', 'martinhofstetter@gmail.com', 'Martín',        'Hofstetter', '48541092', 3, 1, 'activo'),
(15, 'Messi',          '$2y$10$FmXnPYSMJYFbUVoY2hlZduElK8PMb6SZmW9kifl87j/eNnRfqexwy', 'leomessi@gmail.com',         'Lionel',        'Messi',      '33016244', 6, 1, 'activo'),
(16, 'Lautaro',        '$2y$10$4Sj8GiWXiXSrscnSATpUl.rGF4mwr.YleFsgQ1Qoe9jpeKmxFS9la', 'lautaromartinez@gmail.com',  'Lautaro',       'Martínez',   '39543120', 4, 1, 'activo'),
(17, 'tutor_martinez', '$2y$10$H65X/KgpIHEGxj5cmHiVxOAHN/hk0EkxWZU45ikq.sGLI9A2Q6BEC', 'tutor.martinez@demo.com',    'Carlos',        'Martínez',   '22456789', 5, 1, 'activo'),
(18, 'suplente1',      '$2y$10$hZ60hofL4m9koymj5Eq5cOhacHXq9thYZtiQ9XBBe53f5SbreNREy', 'suplente1@demo.com',         'Cintia',        'Gómez',      '34123456', 3, 1, 'activo');

-- ----------------------------------------------------------------------------
-- 3. CURSOS
-- ----------------------------------------------------------------------------
CREATE TABLE `cursos` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `anio` TINYINT NOT NULL,
    `division` VARCHAR(20) NOT NULL,
    `especialidad` VARCHAR(100) NOT NULL,
    `ciclo_lectivo` SMALLINT NOT NULL,
    `turno` VARCHAR(40) NOT NULL DEFAULT 'Mañana',
    `activo` TINYINT(1) NOT NULL DEFAULT 1,
    `creado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_curso_ciclo` (`anio`, `division`, `especialidad`, `ciclo_lectivo`),
    CONSTRAINT `chk_curso_anio` CHECK (`anio` BETWEEN 1 AND 7),
    CONSTRAINT `chk_curso_division` CHECK (CHAR_LENGTH(TRIM(`division`)) >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `cursos` (`id`, `anio`, `division`, `especialidad`, `ciclo_lectivo`, `turno`, `activo`) VALUES
(1, 5, '1', 'Electrónica',  2026, 'Mañana', 1),
(2, 7, '2', 'Programación', 2026, 'Mañana y Tarde', 1);

-- ----------------------------------------------------------------------------
-- 4. ASIGNACIONES DE PRECEPTORES (Titular / Suplente por curso)
-- ----------------------------------------------------------------------------
CREATE TABLE `asignaciones_preceptores` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `curso_id` INT NOT NULL,
    `preceptor_id` INT NOT NULL,
    `tipo` ENUM('Titular', 'Suplente') NOT NULL DEFAULT 'Titular',
    `fecha_inicio` DATE NOT NULL,
    `fecha_fin` DATE DEFAULT NULL,
    `activo` TINYINT(1) NOT NULL DEFAULT 1,
    `asignado_por_usuario_id` INT DEFAULT NULL,
    `creado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_asig_curso` (`curso_id`, `activo`),
    KEY `idx_asig_preceptor` (`preceptor_id`, `activo`),
    CONSTRAINT `fk_asig_curso` FOREIGN KEY (`curso_id`) REFERENCES `cursos` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_asig_preceptor` FOREIGN KEY (`preceptor_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_asig_asignador` FOREIGN KEY (`asignado_por_usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `asignaciones_preceptores` (`id`, `curso_id`, `preceptor_id`, `tipo`, `fecha_inicio`, `fecha_fin`, `activo`, `asignado_por_usuario_id`) VALUES
(1, 1, 14, 'Titular', '2026-03-01', NULL, 1, 4),
(2, 2, 18, 'Titular', '2026-03-01', NULL, 1, 4);

-- ----------------------------------------------------------------------------
-- 5. REEMPLAZOS DE PRECEPTORES
-- ----------------------------------------------------------------------------
CREATE TABLE `reemplazos_preceptores` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `curso_id` INT NOT NULL,
    `preceptor_ausente_id` INT NOT NULL,
    `preceptor_reemplazante_id` INT NOT NULL,
    `fecha_inicio` DATETIME NOT NULL,
    `fecha_fin` DATETIME DEFAULT NULL,
    `motivo` VARCHAR(255) DEFAULT NULL,
    `activo` TINYINT(1) NOT NULL DEFAULT 1,
    `asignado_por_usuario_id` INT DEFAULT NULL,
    `creado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_reemp_curso` (`curso_id`, `activo`),
    KEY `idx_reemp_ausente` (`preceptor_ausente_id`, `activo`),
    KEY `idx_reemp_reemplazante` (`preceptor_reemplazante_id`, `activo`),
    CONSTRAINT `fk_reemp_curso` FOREIGN KEY (`curso_id`) REFERENCES `cursos` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_reemp_ausente` FOREIGN KEY (`preceptor_ausente_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_reemp_reemplazante` FOREIGN KEY (`preceptor_reemplazante_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_reemp_asignador` FOREIGN KEY (`asignado_por_usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 6. ALUMNOS Y RELACIÓN HISTÓRICA CON CURSOS
-- ----------------------------------------------------------------------------
CREATE TABLE `alumnos` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `usuario_id` INT NOT NULL,
    `legajo` VARCHAR(50) NOT NULL,
    `fecha_nacimiento` DATE NOT NULL,
    `estado` ENUM('Activo', 'Inactivo', 'Egresado', 'Baja') NOT NULL DEFAULT 'Activo',
    `creado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_alumnos_usuario` (`usuario_id`),
    UNIQUE KEY `uk_alumnos_legajo` (`legajo`),
    CONSTRAINT `fk_alumnos_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `alumnos` (`id`, `usuario_id`, `legajo`, `fecha_nacimiento`, `estado`) VALUES
(1, 16, '22', '2009-08-22', 'Activo');

CREATE TABLE `alumno_curso` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `alumno_id` INT NOT NULL,
    `curso_id` INT NOT NULL,
    `fecha_inicio` DATE NOT NULL,
    `fecha_fin` DATE DEFAULT NULL,
    `es_actual` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `idx_ac_alumno` (`alumno_id`, `es_actual`),
    KEY `idx_ac_curso` (`curso_id`, `es_actual`),
    CONSTRAINT `fk_ac_alumno` FOREIGN KEY (`alumno_id`) REFERENCES `alumnos` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_ac_curso` FOREIGN KEY (`curso_id`) REFERENCES `cursos` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `alumno_curso` (`id`, `alumno_id`, `curso_id`, `fecha_inicio`, `fecha_fin`, `es_actual`) VALUES
(1, 1, 1, '2026-03-01', NULL, 1);

-- ----------------------------------------------------------------------------
-- 7. TUTORES (Incluye foto para legajo de retiros) Y RELACIÓN ALUMNO-TUTOR
-- ----------------------------------------------------------------------------
CREATE TABLE `tutores` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `usuario_id` INT NOT NULL,
    `telefono` VARCHAR(50) DEFAULT NULL,
    `direccion` VARCHAR(255) DEFAULT NULL,
    `foto` VARCHAR(255) DEFAULT NULL,
    `creado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_tutores_usuario` (`usuario_id`),
    CONSTRAINT `fk_tutores_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `tutores` (`id`, `usuario_id`, `telefono`, `direccion`, `foto`) VALUES
(1, 17, '11-4567-8910', 'Cerrito 3966, Villa Adelina', NULL);

CREATE TABLE `alumno_tutor` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `alumno_id` INT NOT NULL,
    `tutor_id` INT NOT NULL,
    `parentesco` VARCHAR(50) NOT NULL,
    `autorizado_retiro` TINYINT(1) NOT NULL DEFAULT 1,
    `es_principal` TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_alumno_tutor` (`alumno_id`, `tutor_id`),
    KEY `idx_at_tutor` (`tutor_id`),
    CONSTRAINT `fk_at_alumno` FOREIGN KEY (`alumno_id`) REFERENCES `alumnos` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_at_tutor` FOREIGN KEY (`tutor_id`) REFERENCES `tutores` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `alumno_tutor` (`id`, `alumno_id`, `tutor_id`, `parentesco`, `autorizado_retiro`, `es_principal`) VALUES
(1, 1, 1, 'Padre', 1, 1);

-- ----------------------------------------------------------------------------
-- 8. MATERIAS, CURSO_MATERIA Y HORARIOS POR BLOQUE DE MATERIA
-- ----------------------------------------------------------------------------
CREATE TABLE `materias` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `nombre` VARCHAR(120) NOT NULL,
    `codigo` VARCHAR(30) DEFAULT NULL,
    `ciclo` VARCHAR(30) NOT NULL DEFAULT 'Todos',
    `especialidad_objetivo` VARCHAR(120) DEFAULT NULL,
    `activo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_materias_nombre` (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `materias` (`id`, `nombre`, `codigo`, `ciclo`, `especialidad_objetivo`, `activo`) VALUES
(1, 'Matemática', 'MAT', 'Todos', NULL, 1),
(2, 'Historia', 'HIS', 'Todos', NULL, 1),
(3, 'Electrónica Digital', 'EDI', 'Ciclo Superior', 'Electrónica', 1),
(4, 'Programación Móvil', 'PMO', 'Ciclo Superior', 'Programación', 1);

CREATE TABLE `curso_materia` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `curso_id` INT NOT NULL,
    `materia_id` INT NOT NULL,
    `profesor_id` INT DEFAULT NULL,
    `aula` VARCHAR(60) DEFAULT 'Aula 101',
    `activo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_curso_materia` (`curso_id`, `materia_id`),
    KEY `idx_cm_materia` (`materia_id`),
    KEY `idx_cm_profesor` (`profesor_id`, `activo`),
    CONSTRAINT `fk_cm_curso` FOREIGN KEY (`curso_id`) REFERENCES `cursos` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_cm_materia` FOREIGN KEY (`materia_id`) REFERENCES `materias` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_cm_profesor` FOREIGN KEY (`profesor_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `curso_materia` (`id`, `curso_id`, `materia_id`, `profesor_id`, `aula`, `activo`) VALUES
(1, 1, 2, 15, 'Aula 102', 1),
(2, 1, 1, 15, 'Aula 101', 1),
(3, 1, 3, 15, 'Laboratorio Electrónica', 1),
(4, 2, 4, 15, 'Laboratorio 1', 1);

CREATE TABLE `horarios_materia` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `curso_materia_id` INT NOT NULL,
    `dia_semana` TINYINT NOT NULL COMMENT '1=Lunes .. 7=Domingo',
    `hora_inicio` TINYINT NOT NULL COMMENT 'Hora cátedra de inicio (1..6 Mañana, 7..12 Tarde, 13..18 Vespertino)',
    `hora_fin` TINYINT NOT NULL COMMENT 'Hora cátedra de fin (1..6 Mañana, 7..12 Tarde, 13..18 Vespertino)',
    `aula` VARCHAR(60) DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_horario_bloque` (`curso_materia_id`, `dia_semana`, `hora_inicio`),
    CONSTRAINT `chk_horario_dia` CHECK (`dia_semana` BETWEEN 1 AND 7),
    CONSTRAINT `chk_horario_horas` CHECK (`hora_inicio` >= 1 AND `hora_fin` >= `hora_inicio`),
    CONSTRAINT `fk_hm_curso_materia` FOREIGN KEY (`curso_materia_id`) REFERENCES `curso_materia` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `horarios_materia` (`curso_materia_id`, `dia_semana`, `hora_inicio`, `hora_fin`, `aula`) VALUES
(1, 1, 1, 2, 'Aula 102'),
(1, 3, 3, 4, 'Aula 102'),
(1, 5, 1, 2, 'Aula 102'),
(2, 1, 3, 4, 'Aula 101'),
(2, 2, 1, 2, 'Aula 101'),
(2, 4, 1, 2, 'Aula 101'),
(3, 2, 3, 4, 'Laboratorio Electrónica'),
(3, 4, 3, 5, 'Laboratorio Electrónica'),
(3, 5, 3, 4, 'Laboratorio Electrónica'),
(4, 1, 1, 3, 'Laboratorio 1'),
(4, 3, 1, 3, 'Laboratorio 1'),
(4, 5, 1, 3, 'Laboratorio 1');

-- ----------------------------------------------------------------------------
-- 9. ASISTENCIAS (Una toma por materia por fecha, con soporte de certificado)
-- Reglas:
--   Presente                    = 0.00
--   Llegada Tarde (<=15m)       = 0.25
--   Ausente con Presente (>15m) = 0.50
--   Ausente                     = 1.00
-- ----------------------------------------------------------------------------
CREATE TABLE `asistencias` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `alumno_id` INT NOT NULL,
    `curso_id` INT NOT NULL,
    `curso_materia_id` INT NOT NULL,
    `fecha` DATE NOT NULL,
    `hora_catedra` TINYINT NOT NULL DEFAULT 1 COMMENT 'Hora cátedra de inicio de la materia',
    `hora_ingreso` TIME DEFAULT NULL COMMENT 'Hora real de ingreso registrada',
    `estado` ENUM('Presente', 'Llegada Tarde', 'Ausente con Presente', 'Ausente') NOT NULL,
    `valor_falta` DECIMAL(4,2) NOT NULL DEFAULT 0.00,
    `es_media_jornada` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = media falta (0.50) en cursos Doble Jornada',
    `minutos_tarde` SMALLINT DEFAULT NULL,
    `justificada` TINYINT(1) NOT NULL DEFAULT 0,
    `certificado_id` INT DEFAULT NULL,
    `observaciones` VARCHAR(255) DEFAULT NULL,
    `registrado_por_usuario_id` INT NOT NULL,
    `reemplazo_id` INT DEFAULT NULL,
    `fecha_registro` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_asistencia_materia` (`alumno_id`, `curso_materia_id`, `fecha`),
    KEY `idx_asistencia_curso_fecha` (`curso_id`, `fecha`, `hora_catedra`),
    KEY `idx_asistencia_alumno_just` (`alumno_id`, `fecha`, `justificada`),
    KEY `idx_asistencia_registrador` (`registrado_por_usuario_id`),
    KEY `idx_asistencia_certificado` (`certificado_id`),
    CONSTRAINT `chk_valor_falta` CHECK (`valor_falta` >= 0.00 AND `valor_falta` <= 1.00),
    CONSTRAINT `fk_asist_alumno` FOREIGN KEY (`alumno_id`) REFERENCES `alumnos` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_asist_curso` FOREIGN KEY (`curso_id`) REFERENCES `cursos` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_asist_curso_materia` FOREIGN KEY (`curso_materia_id`) REFERENCES `curso_materia` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_asist_registrador` FOREIGN KEY (`registrado_por_usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_asist_reemplazo` FOREIGN KEY (`reemplazo_id`) REFERENCES `reemplazos_preceptores` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Registros demo iniciales para probar historial, alertas y presentación de certificados
INSERT INTO `asistencias` (`id`, `alumno_id`, `curso_id`, `curso_materia_id`, `fecha`, `hora_catedra`, `hora_ingreso`, `estado`, `valor_falta`, `minutos_tarde`, `justificada`, `registrado_por_usuario_id`) VALUES
(1, 1, 1, 1, DATE_SUB(CURDATE(), INTERVAL 2 DAY), 1, '07:30:00', 'Presente',      0.00, NULL, 0, 14),
(2, 1, 1, 2, DATE_SUB(CURDATE(), INTERVAL 1 DAY), 3, '09:20:00', 'Llegada Tarde', 0.25, 10,   0, 14),
(3, 1, 1, 3, DATE_SUB(CURDATE(), INTERVAL 1 DAY), 3, NULL,       'Ausente',       1.00, NULL, 0, 14);

-- ----------------------------------------------------------------------------
-- 10. CERTIFICADOS DE JUSTIFICACIÓN DE FALTAS (Flujo_03, Sec_08, DER corregido)
-- ----------------------------------------------------------------------------
CREATE TABLE `certificados` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `asistencia_id` INT NOT NULL,
    `alumno_id` INT NOT NULL,
    `archivo_ruta` VARCHAR(255) NOT NULL,
    `archivo_nombre` VARCHAR(255) NOT NULL,
    `mime_type` VARCHAR(100) NOT NULL,
    `tamano_bytes` INT NOT NULL DEFAULT 0,
    `estado` ENUM('Pendiente', 'Aprobado', 'Rechazado') NOT NULL DEFAULT 'Pendiente',
    `observaciones` VARCHAR(500) DEFAULT NULL,
    `motivo_rechazo` VARCHAR(500) DEFAULT NULL,
    `presentado_por_usuario_id` INT NOT NULL,
    `validado_por_usuario_id` INT DEFAULT NULL,
    `fecha_presentacion` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `fecha_validacion` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_cert_asistencia` (`asistencia_id`),
    KEY `idx_cert_alumno` (`alumno_id`, `estado`),
    KEY `idx_cert_estado` (`estado`, `fecha_presentacion`),
    CONSTRAINT `fk_cert_asistencia` FOREIGN KEY (`asistencia_id`) REFERENCES `asistencias` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_cert_alumno` FOREIGN KEY (`alumno_id`) REFERENCES `alumnos` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_cert_presentador` FOREIGN KEY (`presentado_por_usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_cert_validador` FOREIGN KEY (`validado_por_usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `asistencias`
    ADD CONSTRAINT `fk_asist_certificado` FOREIGN KEY (`certificado_id`) REFERENCES `certificados` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL;

-- ----------------------------------------------------------------------------
-- 11. RETIROS ANTICIPADOS
-- ----------------------------------------------------------------------------
CREATE TABLE `retiros_anticipados` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `alumno_id` INT NOT NULL,
    `tutor_autorizado_id` INT DEFAULT NULL,
    `es_mayor_edad` TINYINT(1) NOT NULL DEFAULT 0,
    `fecha_hora` DATETIME NOT NULL,
    `motivo` VARCHAR(255) NOT NULL,
    `preceptor_id` INT NOT NULL,
    `creado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_retiro_alumno` (`alumno_id`),
    KEY `idx_retiro_fecha` (`fecha_hora`),
    CONSTRAINT `fk_retiro_alumno` FOREIGN KEY (`alumno_id`) REFERENCES `alumnos` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_retiro_tutor` FOREIGN KEY (`tutor_autorizado_id`) REFERENCES `tutores` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_retiro_preceptor` FOREIGN KEY (`preceptor_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12. ALERTAS DE ASISTENCIA (TELECOMUNICADOS)
-- ----------------------------------------------------------------------------
CREATE TABLE `alertas_asistencia` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `alumno_id` INT NOT NULL,
    `faltas_acumuladas` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
    `nivel_alerta` VARCHAR(60) NOT NULL,
    `mensaje` VARCHAR(500) DEFAULT NULL,
    `fecha_generacion` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `notificado` TINYINT(1) NOT NULL DEFAULT 0,
    `notificado_tutor_id` INT DEFAULT NULL,
    `fecha_notificacion` DATETIME DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_alerta_alumno` (`alumno_id`),
    KEY `idx_alerta_notificado` (`notificado`),
    CONSTRAINT `fk_alerta_alumno` FOREIGN KEY (`alumno_id`) REFERENCES `alumnos` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_alerta_tutor` FOREIGN KEY (`notificado_tutor_id`) REFERENCES `tutores` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 12b. CONFIGURACIÓN INSTITUCIONAL (ADAPTABLE A CADA ESCUELA)
-- ----------------------------------------------------------------------------
CREATE TABLE `configuracion_institucional` (
    `clave` VARCHAR(60) NOT NULL,
    `valor` VARCHAR(255) NOT NULL,
    `actualizado_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    `actualizado_por_usuario_id` INT DEFAULT NULL,
    PRIMARY KEY (`clave`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `configuracion_institucional` (`clave`, `valor`) VALUES
('nombre_escuela', 'GEdeCon - Institución Educativa'),
('alerta_nivel_1_faltas', '10'),
('alerta_nivel_1_etiqueta', 'Telecomunicado'),
('alerta_nivel_2_faltas', '20'),
('alerta_nivel_2_etiqueta', 'Acta formal'),
('alerta_nivel_3_faltas', '28'),
('alerta_nivel_3_etiqueta', 'Límite máximo'),
('alerta_llegada_tarde_activa', '1'),
('bloqueo_automatico_activo', '0'),
('minutos_tolerancia_tarde', '15'),
('porcentaje_asistencia_minimo', '75'),
('valor_falta_tarde', '0.25'),
('valor_falta_ausente_presente', '0.50'),
('valor_falta_media_jornada', '0.50'),
('valor_falta_ausente', '1.00');

-- ----------------------------------------------------------------------------
-- 13. MENSAJERÍA NORMALIZADA (PRIVADO Y GRUPAL POR CURSO)
-- ----------------------------------------------------------------------------
CREATE TABLE `conversaciones` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `creada_por_usuario_id` INT NOT NULL,
    `curso_id` INT DEFAULT NULL COMMENT 'NULL = conversación privada; ID = aviso grupal de curso',
    `asunto` VARCHAR(150) DEFAULT NULL,
    `activa` TINYINT(1) NOT NULL DEFAULT 1,
    `creada_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_conv_creador` (`creada_por_usuario_id`),
    KEY `idx_conv_curso` (`curso_id`),
    CONSTRAINT `fk_conv_creador` FOREIGN KEY (`creada_por_usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_conv_curso` FOREIGN KEY (`curso_id`) REFERENCES `cursos` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `conversacion_participantes` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `conversacion_id` INT NOT NULL,
    `usuario_id` INT NOT NULL,
    `agregado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_conv_usuario` (`conversacion_id`, `usuario_id`),
    KEY `idx_cp_usuario` (`usuario_id`),
    CONSTRAINT `fk_cp_conversacion` FOREIGN KEY (`conversacion_id`) REFERENCES `conversaciones` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_cp_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `mensajes` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `conversacion_id` INT NOT NULL,
    `remitente_id` INT NOT NULL,
    `contenido` TEXT NOT NULL,
    `fecha_envio` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_msg_conversacion` (`conversacion_id`),
    KEY `idx_msg_remitente` (`remitente_id`),
    CONSTRAINT `fk_msg_conversacion` FOREIGN KEY (`conversacion_id`) REFERENCES `conversaciones` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_msg_remitente` FOREIGN KEY (`remitente_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `mensaje_lecturas` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `mensaje_id` INT NOT NULL,
    `usuario_id` INT NOT NULL,
    `fecha_lectura` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_mensaje_usuario` (`mensaje_id`, `usuario_id`),
    CONSTRAINT `fk_ml_mensaje` FOREIGN KEY (`mensaje_id`) REFERENCES `mensajes` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_ml_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `mensaje_eliminados_usuario` (
    `mensaje_id` INT NOT NULL,
    `usuario_id` INT NOT NULL,
    `eliminado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`mensaje_id`, `usuario_id`),
    KEY `idx_meu_usuario` (`usuario_id`),
    CONSTRAINT `fk_meu_mensaje` FOREIGN KEY (`mensaje_id`) REFERENCES `mensajes` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_meu_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 14. NOTIFICACIONES INTERNAS (Reemplazos, Certificados y Alertas)
-- ----------------------------------------------------------------------------
CREATE TABLE `notificaciones` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `usuario_id` INT NOT NULL,
    `tipo` ENUM('REEMPLAZO', 'CERTIFICADO', 'ALERTA', 'SISTEMA') NOT NULL DEFAULT 'SISTEMA',
    `titulo` VARCHAR(150) NOT NULL,
    `mensaje` VARCHAR(500) NOT NULL,
    `url` VARCHAR(255) DEFAULT NULL,
    `leida` TINYINT(1) NOT NULL DEFAULT 0,
    `creada_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_notif_usuario_leida` (`usuario_id`, `leida`, `creada_at`),
    CONSTRAINT `fk_notif_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 15. REPORTES GENERADOS
-- ----------------------------------------------------------------------------
CREATE TABLE `reportes` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `tipo` VARCHAR(60) NOT NULL,
    `generado_por_usuario_id` INT NOT NULL,
    `curso_id` INT DEFAULT NULL,
    `parametros` TEXT DEFAULT NULL,
    `fecha_generacion` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_rep_usuario` (`generado_por_usuario_id`),
    KEY `idx_rep_curso` (`curso_id`),
    CONSTRAINT `fk_reporte_usuario` FOREIGN KEY (`generado_por_usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_reporte_curso` FOREIGN KEY (`curso_id`) REFERENCES `cursos` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 16. LOGS DE AUDITORÍA
-- ----------------------------------------------------------------------------
CREATE TABLE `logs_auditoria` (
    `id` INT NOT NULL AUTO_INCREMENT,
    `usuario_id` INT DEFAULT NULL,
    `accion` VARCHAR(100) NOT NULL,
    `tabla_afectada` VARCHAR(80) NOT NULL,
    `registro_id` INT DEFAULT NULL,
    `valor_anterior` TEXT DEFAULT NULL,
    `valor_nuevo` TEXT DEFAULT NULL,
    `detalles` TEXT DEFAULT NULL,
    `ip_address` VARCHAR(45) DEFAULT NULL,
    `fecha_hora` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_log_usuario` (`usuario_id`),
    KEY `idx_log_tabla` (`tabla_afectada`),
    KEY `idx_log_fecha` (`fecha_hora`),
    CONSTRAINT `fk_log_usuario` FOREIGN KEY (`usuario_id`) REFERENCES `usuarios` (`id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 16b. PERMISOS GRANULARES POR USUARIO (CONTROL EXCLUSIVO DEL ADMINISTRADOR)
-- ----------------------------------------------------------------------------
CREATE TABLE `usuario_permisos` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- 16c. DATOS DEMO AMPLIADOS (USUARIOS, CURSOS, MATERIAS, HORARIOS Y VÍNCULOS)
-- Contraseña de todos los usuarios demo ampliados: 123456
-- ----------------------------------------------------------------------------
INSERT IGNORE INTO `usuarios` (`id`, `username`, `password_hash`, `email`, `nombre`, `apellido`, `dni`, `rol_id`, `activo`, `estado_cuenta`) VALUES
('19', 'dir_ferreira', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'silvia.ferreira@gedecon.edu.ar', 'Silvia', 'Ferreira', '24112233', '2', '1', 'activo'),
('20', 'dir_morales', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'gustavo.morales@gedecon.edu.ar', 'Gustavo', 'Morales', '23445566', '2', '1', 'activo'),
('21', 'dir_castellano', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'patricia.castellano@gedecon.edu.ar', 'Patricia', 'Castellano', '25778899', '2', '1', 'activo'),
('22', 'prec_rodriguez', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'lucia.rodriguez@gedecon.edu.ar', 'Lucía', 'Rodríguez', '31223344', '3', '1', 'activo'),
('23', 'prec_benitez', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'diego.benitez@gedecon.edu.ar', 'Diego', 'Benítez', '32334455', '3', '1', 'activo'),
('24', 'prec_sosa', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'valeria.sosa@gedecon.edu.ar', 'Valeria', 'Sosa', '33445566', '3', '1', 'activo'),
('25', 'prec_medina', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'federico.medina@gedecon.edu.ar', 'Federico', 'Medina', '34556677', '3', '1', 'activo'),
('26', 'prec_acosta', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'mariana.acosta@gedecon.edu.ar', 'Mariana', 'Acosta', '35667788', '3', '1', 'activo'),
('27', 'prof_alvarez', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'sebastian.alvarez@gedecon.edu.ar', 'Sebastián', 'Álvarez', '28101101', '6', '1', 'activo'),
('28', 'prof_romero', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'carolina.romero@gedecon.edu.ar', 'Carolina', 'Romero', '29202202', '6', '1', 'activo'),
('29', 'prof_suarez', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'nicolas.suarez@gedecon.edu.ar', 'Nicolás', 'Suárez', '30303303', '6', '1', 'activo'),
('30', 'prof_pereyra', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'andrea.pereyra@gedecon.edu.ar', 'Andrea', 'Pereyra', '27404404', '6', '1', 'activo'),
('31', 'prof_cabrera', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'hernan.cabrera@gedecon.edu.ar', 'Hernán', 'Cabrera', '26505505', '6', '1', 'activo'),
('32', 'prof_molina', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'veronica.molina@gedecon.edu.ar', 'Verónica', 'Molina', '31606606', '6', '1', 'activo'),
('33', 'prof_ruiz', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'matias.ruiz@gedecon.edu.ar', 'Matías', 'Ruiz', '32707707', '6', '1', 'activo'),
('34', 'prof_silva', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'florencia.silva@gedecon.edu.ar', 'Florencia', 'Silva', '33808808', '6', '1', 'activo'),
('35', 'prof_castro', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'javier.castro@gedecon.edu.ar', 'Javier', 'Castro', '25909909', '6', '1', 'activo'),
('36', 'prof_ortiz', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'natalia.ortiz@gedecon.edu.ar', 'Natalia', 'Ortiz', '34101010', '6', '1', 'activo'),
('37', 'alu_gomez_t', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_gomez_t@gedecon.edu.ar', 'Tomás', 'Gómez', '47100101', '4', '1', 'activo'),
('38', 'alu_fernandez_v', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_fernandez_v@gedecon.edu.ar', 'Valentina', 'Fernández', '47100102', '4', '1', 'activo'),
('39', 'alu_diaz_m', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_diaz_m@gedecon.edu.ar', 'Mateo', 'Díaz', '47100103', '4', '1', 'activo'),
('40', 'alu_lopez_s', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_lopez_s@gedecon.edu.ar', 'Sofía', 'López', '47100104', '4', '1', 'activo'),
('41', 'alu_perez_b', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_perez_b@gedecon.edu.ar', 'Benjamín', 'Pérez', '47100105', '4', '1', 'activo'),
('42', 'alu_garcia_c', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_garcia_c@gedecon.edu.ar', 'Camila', 'García', '47100106', '4', '1', 'activo'),
('43', 'alu_sanchez_j', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_sanchez_j@gedecon.edu.ar', 'Joaquín', 'Sánchez', '47100107', '4', '1', 'activo'),
('44', 'alu_ramirez_m', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_ramirez_m@gedecon.edu.ar', 'Martina', 'Ramírez', '47100108', '4', '1', 'activo'),
('45', 'alu_torres_s', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_torres_s@gedecon.edu.ar', 'Santino', 'Torres', '47100109', '4', '1', 'activo'),
('46', 'alu_flores_j', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_flores_j@gedecon.edu.ar', 'Julieta', 'Flores', '47100110', '4', '1', 'activo'),
('47', 'alu_rivera_t', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_rivera_t@gedecon.edu.ar', 'Thiago', 'Rivera', '47100111', '4', '1', 'activo'),
('48', 'alu_navarro_m', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_navarro_m@gedecon.edu.ar', 'Mía', 'Navarro', '47100112', '4', '1', 'activo'),
('49', 'alu_herrera_l', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_herrera_l@gedecon.edu.ar', 'Lucas', 'Herrera', '47100113', '4', '1', 'activo'),
('50', 'alu_gimenez_a', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_gimenez_a@gedecon.edu.ar', 'Agustina', 'Giménez', '47100114', '4', '1', 'activo'),
('51', 'alu_vargas_b', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_vargas_b@gedecon.edu.ar', 'Bautista', 'Vargas', '47100115', '4', '1', 'activo'),
('52', 'alu_castillo_e', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_castillo_e@gedecon.edu.ar', 'Emilia', 'Castillo', '47100116', '4', '1', 'activo'),
('53', 'alu_mendez_i', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_mendez_i@gedecon.edu.ar', 'Ignacio', 'Méndez', '47100117', '4', '1', 'activo'),
('54', 'alu_vega_l', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_vega_l@gedecon.edu.ar', 'Lola', 'Vega', '47100118', '4', '1', 'activo'),
('55', 'alu_reyes_f', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_reyes_f@gedecon.edu.ar', 'Franco', 'Reyes', '47100119', '4', '1', 'activo'),
('56', 'alu_moreno_c', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_moreno_c@gedecon.edu.ar', 'Catalina', 'Moreno', '47100120', '4', '1', 'activo'),
('57', 'alu_ramos_r', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_ramos_r@gedecon.edu.ar', 'Ramiro', 'Ramos', '47100121', '4', '1', 'activo'),
('58', 'alu_dominguez_d', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_dominguez_d@gedecon.edu.ar', 'Delfina', 'Domínguez', '47100122', '4', '1', 'activo'),
('59', 'alu_aguirre_f', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_aguirre_f@gedecon.edu.ar', 'Facundo', 'Aguirre', '47100123', '4', '1', 'activo'),
('60', 'alu_cardenas_z', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_cardenas_z@gedecon.edu.ar', 'Zoe', 'Cárdenas', '47100124', '4', '1', 'activo'),
('61', 'alu_salazar_l', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_salazar_l@gedecon.edu.ar', 'Lautaro', 'Salazar', '47100125', '4', '1', 'activo'),
('62', 'alu_ponce_m', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_ponce_m@gedecon.edu.ar', 'Milagros', 'Ponce', '47100126', '4', '1', 'activo'),
('63', 'alu_ibanez_t', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_ibanez_t@gedecon.edu.ar', 'Tobías', 'Ibáñez', '47100127', '4', '1', 'activo'),
('64', 'alu_correa_a', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_correa_a@gedecon.edu.ar', 'Alma', 'Correa', '47100128', '4', '1', 'activo'),
('65', 'alu_ledezma_j', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_ledezma_j@gedecon.edu.ar', 'Jeremías', 'Ledezma', '47100129', '4', '1', 'activo'),
('66', 'alu_barrios_a', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'alu_barrios_a@gedecon.edu.ar', 'Abril', 'Barrios', '47100130', '4', '1', 'activo'),
('67', 'tutor_gomez', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_gomez@gedecon.edu.ar', 'Roberto', 'Gómez', '22100201', '5', '1', 'activo'),
('68', 'tutor_diaz', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_diaz@gedecon.edu.ar', 'Laura', 'Díaz', '23100202', '5', '1', 'activo'),
('69', 'tutor_perez', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_perez@gedecon.edu.ar', 'Marcelo', 'Pérez', '24100203', '5', '1', 'activo'),
('70', 'tutor_sanchez', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_sanchez@gedecon.edu.ar', 'Claudia', 'Sánchez', '25100204', '5', '1', 'activo'),
('71', 'tutor_torres', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_torres@gedecon.edu.ar', 'Alejandro', 'Torres', '26100205', '5', '1', 'activo'),
('72', 'tutor_rivera', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_rivera@gedecon.edu.ar', 'Mónica', 'Rivera', '27100206', '5', '1', 'activo'),
('73', 'tutor_herrera', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_herrera@gedecon.edu.ar', 'Sergio', 'Herrera', '28100207', '5', '1', 'activo'),
('74', 'tutor_vargas', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_vargas@gedecon.edu.ar', 'Gabriela', 'Vargas', '29100208', '5', '1', 'activo'),
('75', 'tutor_mendez', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_mendez@gedecon.edu.ar', 'Fernando', 'Méndez', '22100209', '5', '1', 'activo'),
('76', 'tutor_reyes', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_reyes@gedecon.edu.ar', 'Silvina', 'Reyes', '23100210', '5', '1', 'activo'),
('77', 'tutor_ramos', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_ramos@gedecon.edu.ar', 'Daniel', 'Ramos', '24100211', '5', '1', 'activo'),
('78', 'tutor_aguirre', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_aguirre@gedecon.edu.ar', 'Natalia', 'Aguirre', '25100212', '5', '1', 'activo'),
('79', 'tutor_salazar', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_salazar@gedecon.edu.ar', 'Jorge', 'Salazar', '26100213', '5', '1', 'activo'),
('80', 'tutor_ibanez', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_ibanez@gedecon.edu.ar', 'Andrea', 'Ibáñez', '27100214', '5', '1', 'activo'),
('81', 'tutor_ledezma', '$2y$12$IK/5XO1v30I/Pv6Gy6R1V.UlwrXbWDDKmvIXqdH.e3R/DbRHC3RZG', 'tutor_ledezma@gedecon.edu.ar', 'Pablo', 'Ledezma', '28100215', '5', '1', 'activo');

INSERT IGNORE INTO `cursos` (`id`, `anio`, `division`, `especialidad`, `ciclo_lectivo`, `turno`, `activo`) VALUES
('3', '1', '1', 'Ciclo Básico', '2026', 'Mañana', '1'),
('4', '1', '2', 'Ciclo Básico', '2026', 'Tarde', '1'),
('5', '2', '1', 'Ciclo Básico', '2026', 'Mañana', '1'),
('6', '3', '1', 'Ciclo Básico', '2026', 'Tarde', '1'),
('7', '4', '1', 'Electrónica', '2026', 'Mañana', '1'),
('8', '4', '2', 'Programación', '2026', 'Tarde', '1'),
('9', '6', '1', 'Electromecánica', '2026', 'Mañana y Tarde', '1'),
('10', '6', '2', 'Maestro Mayor de Obras', '2026', 'Tarde', '1');

INSERT IGNORE INTO `asignaciones_preceptores` (`id`, `curso_id`, `preceptor_id`, `tipo`, `fecha_inicio`, `fecha_fin`, `activo`, `asignado_por_usuario_id`) VALUES
('3', '3', '22', 'Titular', '2026-03-01', NULL, '1', '19'),
('4', '4', '23', 'Titular', '2026-03-01', NULL, '1', '19'),
('5', '5', '24', 'Titular', '2026-03-01', NULL, '1', '19'),
('6', '6', '25', 'Titular', '2026-03-01', NULL, '1', '19'),
('7', '7', '26', 'Titular', '2026-03-01', NULL, '1', '19'),
('8', '8', '14', 'Titular', '2026-03-01', NULL, '1', '19'),
('9', '9', '18', 'Titular', '2026-03-01', NULL, '1', '19'),
('10', '10', '22', 'Titular', '2026-03-01', NULL, '1', '19');

INSERT IGNORE INTO `alumnos` (`id`, `usuario_id`, `legajo`, `fecha_nacimiento`, `estado`) VALUES
('2', '37', 'L-2026-001', '2009-04-12', 'Activo'),
('3', '38', 'L-2026-002', '2009-07-19', 'Activo'),
('4', '39', 'L-2026-003', '2009-11-03', 'Activo'),
('5', '40', 'L-2026-004', '2008-02-25', 'Activo'),
('6', '41', 'L-2026-005', '2008-05-14', 'Activo'),
('7', '42', 'L-2026-006', '2008-09-30', 'Activo'),
('8', '43', 'L-2026-007', '2012-03-11', 'Activo'),
('9', '44', 'L-2026-008', '2012-06-22', 'Activo'),
('10', '45', 'L-2026-009', '2012-10-08', 'Activo'),
('11', '46', 'L-2026-010', '2012-01-17', 'Activo'),
('12', '47', 'L-2026-011', '2012-08-29', 'Activo'),
('13', '48', 'L-2026-012', '2012-12-04', 'Activo'),
('14', '49', 'L-2026-013', '2011-04-06', 'Activo'),
('15', '50', 'L-2026-014', '2011-07-15', 'Activo'),
('16', '51', 'L-2026-015', '2011-11-21', 'Activo'),
('17', '52', 'L-2026-016', '2010-02-18', 'Activo'),
('18', '53', 'L-2026-017', '2010-05-27', 'Activo'),
('19', '54', 'L-2026-018', '2010-09-09', 'Activo'),
('20', '55', 'L-2026-019', '2009-03-14', 'Activo'),
('21', '56', 'L-2026-020', '2009-06-28', 'Activo'),
('22', '57', 'L-2026-021', '2009-10-19', 'Activo'),
('23', '58', 'L-2026-022', '2009-01-23', 'Activo'),
('24', '59', 'L-2026-023', '2009-08-05', 'Activo'),
('25', '60', 'L-2026-024', '2009-12-11', 'Activo'),
('26', '61', 'L-2026-025', '2008-03-07', 'Activo'),
('27', '62', 'L-2026-026', '2008-06-16', 'Activo'),
('28', '63', 'L-2026-027', '2008-10-25', 'Activo'),
('29', '64', 'L-2026-028', '2008-04-30', 'Activo'),
('30', '65', 'L-2026-029', '2008-07-08', 'Activo'),
('31', '66', 'L-2026-030', '2008-11-15', 'Activo');

INSERT IGNORE INTO `alumno_curso` (`id`, `alumno_id`, `curso_id`, `fecha_inicio`, `fecha_fin`, `es_actual`) VALUES
('2', '2', '1', '2026-03-01', NULL, '1'),
('3', '3', '1', '2026-03-01', NULL, '1'),
('4', '4', '1', '2026-03-01', NULL, '1'),
('5', '5', '2', '2026-03-01', NULL, '1'),
('6', '6', '2', '2026-03-01', NULL, '1'),
('7', '7', '2', '2026-03-01', NULL, '1'),
('8', '8', '3', '2026-03-01', NULL, '1'),
('9', '9', '3', '2026-03-01', NULL, '1'),
('10', '10', '3', '2026-03-01', NULL, '1'),
('11', '11', '4', '2026-03-01', NULL, '1'),
('12', '12', '4', '2026-03-01', NULL, '1'),
('13', '13', '4', '2026-03-01', NULL, '1'),
('14', '14', '5', '2026-03-01', NULL, '1'),
('15', '15', '5', '2026-03-01', NULL, '1'),
('16', '16', '5', '2026-03-01', NULL, '1'),
('17', '17', '6', '2026-03-01', NULL, '1'),
('18', '18', '6', '2026-03-01', NULL, '1'),
('19', '19', '6', '2026-03-01', NULL, '1'),
('20', '20', '7', '2026-03-01', NULL, '1'),
('21', '21', '7', '2026-03-01', NULL, '1'),
('22', '22', '7', '2026-03-01', NULL, '1'),
('23', '23', '8', '2026-03-01', NULL, '1'),
('24', '24', '8', '2026-03-01', NULL, '1'),
('25', '25', '8', '2026-03-01', NULL, '1'),
('26', '26', '9', '2026-03-01', NULL, '1'),
('27', '27', '9', '2026-03-01', NULL, '1'),
('28', '28', '9', '2026-03-01', NULL, '1'),
('29', '29', '10', '2026-03-01', NULL, '1'),
('30', '30', '10', '2026-03-01', NULL, '1'),
('31', '31', '10', '2026-03-01', NULL, '1');

INSERT IGNORE INTO `tutores` (`id`, `usuario_id`, `telefono`, `direccion`, `foto`) VALUES
('2', '67', '11-5100-1001', 'Av. Maipú 1240, Vicente López', NULL),
('3', '68', '11-5100-1002', 'San Martín 845, Florida', NULL),
('4', '69', '11-5100-1003', 'Mitre 2310, Munro', NULL),
('5', '70', '11-5100-1004', 'Belgrano 512, Olivos', NULL),
('6', '71', '11-5100-1005', 'Paraná 3420, Martínez', NULL),
('7', '72', '11-5100-1006', 'Libertador 1890, V. López', NULL),
('8', '73', '11-5100-1007', 'Yrigoyen 670, Florida', NULL),
('9', '74', '11-5100-1008', 'Laprida 1420, Villa Martelli', NULL),
('10', '75', '11-5100-1009', 'Vélez Sarsfield 910, Munro', NULL),
('11', '76', '11-5100-1010', 'Pelliza 2150, Olivos', NULL),
('12', '77', '11-5100-1011', 'Santa Fe 1630, Martínez', NULL),
('13', '78', '11-5100-1012', 'Lavalle 480, Vicente López', NULL),
('14', '79', '11-5100-1013', 'Sarmiento 1190, Florida', NULL),
('15', '80', '11-5100-1014', 'Melo 2740, Villa Adelina', NULL),
('16', '81', '11-5100-1015', 'Villate 3120, Olivos', NULL);

INSERT IGNORE INTO `alumno_tutor` (`id`, `alumno_id`, `tutor_id`, `parentesco`, `autorizado_retiro`, `es_principal`) VALUES
('2', '2', '2', 'Padre', '1', '1'),
('3', '3', '2', 'Padre', '1', '1'),
('4', '4', '3', 'Madre', '1', '1'),
('5', '5', '3', 'Madre', '1', '1'),
('6', '6', '4', 'Padre', '1', '1'),
('7', '7', '4', 'Padre', '1', '1'),
('8', '8', '5', 'Madre', '1', '1'),
('9', '9', '5', 'Madre', '1', '1'),
('10', '10', '6', 'Padre', '1', '1'),
('11', '11', '6', 'Padre', '1', '1'),
('12', '12', '7', 'Madre', '1', '1'),
('13', '13', '7', 'Madre', '1', '1'),
('14', '14', '8', 'Padre', '1', '1'),
('15', '15', '8', 'Padre', '1', '1'),
('16', '16', '9', 'Madre', '1', '1'),
('17', '17', '9', 'Madre', '1', '1'),
('18', '18', '10', 'Padre', '1', '1'),
('19', '19', '10', 'Padre', '1', '1'),
('20', '20', '11', 'Madre', '1', '1'),
('21', '21', '11', 'Madre', '1', '1'),
('22', '22', '12', 'Padre', '1', '1'),
('23', '23', '12', 'Padre', '1', '1'),
('24', '24', '13', 'Madre', '1', '1'),
('25', '25', '13', 'Madre', '1', '1'),
('26', '26', '14', 'Padre', '1', '1'),
('27', '27', '14', 'Padre', '1', '1'),
('28', '28', '15', 'Madre', '1', '1'),
('29', '29', '15', 'Madre', '1', '1'),
('30', '30', '16', 'Tutor', '1', '1'),
('31', '31', '16', 'Tutor', '1', '1');

INSERT IGNORE INTO `materias` (`id`, `nombre`, `codigo`, `ciclo`, `especialidad_objetivo`, `activo`) VALUES
('5', 'Lengua y Literatura', 'LEN', 'Todos', NULL, '1'),
('6', 'Física', 'FIS', 'Todos', NULL, '1'),
('7', 'Química', 'QUI', 'Todos', NULL, '1'),
('8', 'Inglés Técnico', 'ING', 'Ciclo Superior', NULL, '1'),
('9', 'Educación Física', 'EDF', 'Todos', NULL, '1'),
('10', 'Geografía', 'GEO', 'Todos', NULL, '1'),
('11', 'Formación Ética y Ciudadana', 'FEC', 'Todos', NULL, '1'),
('12', 'Dibujo Técnico', 'DIB', 'Todos', NULL, '1'),
('13', 'Sistemas Digitales', 'SDI', 'Ciclo Superior', 'Electrónica, Programación', '1'),
('14', 'Bases de Datos', 'BDD', 'Ciclo Superior', 'Programación', '1'),
('15', 'Redes y Telecomunicaciones', 'RED', 'Ciclo Superior', 'Electrónica, Programación', '1'),
('16', 'Desarrollo Web', 'DWB', 'Ciclo Superior', 'Programación', '1'),
('17', 'Análisis Matemático', 'AMA', 'Ciclo Superior', NULL, '1'),
('18', 'Taller de Electricidad', 'TEL', 'Ciclo Superior', 'Electrónica, Electromecánica', '1'),
('19', 'Seguridad e Higiene', 'SEH', 'Ciclo Superior', NULL, '1'),
('20', 'Proyecto Tecnológico', 'PTE', 'Ciclo Superior', NULL, '1'),
('21', 'Inglés', 'INGB', 'Ciclo Básico', NULL, '1');

INSERT IGNORE INTO `curso_materia` (`id`, `curso_id`, `materia_id`, `profesor_id`, `aula`, `activo`) VALUES
('5', '1', '8', '29', 'Aula 104', '1'),
('6', '2', '5', '28', 'Aula 103', '1'),
('7', '2', '6', '29', 'Aula 104', '1'),
('8', '2', '7', '30', 'Aula 201', '1'),
('9', '3', '1', '28', 'Aula 103', '1'),
('10', '3', '21', '29', 'Aula 104', '1'),
('11', '3', '9', '30', 'Aula 201', '1'),
('12', '3', '10', '31', 'Aula 202', '1'),
('13', '4', '10', '29', 'Aula 104', '1'),
('14', '4', '11', '30', 'Aula 201', '1'),
('15', '4', '12', '31', 'Aula 202', '1'),
('16', '4', '5', '32', 'Aula 103', '1'),
('17', '5', '1', '30', 'Aula 201', '1'),
('18', '5', '2', '31', 'Aula 202', '1'),
('19', '5', '6', '32', 'Aula 103', '1'),
('20', '5', '21', '33', 'Aula 104', '1'),
('21', '6', '5', '31', 'Aula 202', '1'),
('22', '6', '7', '32', 'Aula 103', '1'),
('23', '6', '12', '33', 'Taller 1', '1'),
('24', '6', '11', '34', 'Aula 104', '1'),
('25', '7', '19', '32', 'Laboratorio 1', '1'),
('26', '7', '20', '33', 'Laboratorio 2', '1'),
('27', '7', '1', '34', 'Laboratorio Electrónica', '1'),
('28', '7', '2', '35', 'Taller 1', '1'),
('29', '8', '2', '33', 'Laboratorio 2', '1'),
('30', '8', '3', '34', 'Laboratorio Electrónica', '1'),
('31', '8', '4', '35', 'Taller 1', '1'),
('32', '8', '5', '36', 'Aula 101', '1'),
('33', '9', '5', '34', 'Laboratorio Electrónica', '1'),
('34', '9', '6', '35', 'Taller 1', '1'),
('35', '9', '7', '36', 'Aula 101', '1'),
('36', '9', '8', '15', 'Aula 102', '1'),
('37', '10', '8', '35', 'Taller 1', '1'),
('38', '10', '9', '36', 'Aula 101', '1'),
('39', '10', '10', '15', 'Aula 102', '1'),
('40', '10', '11', '27', 'Aula 103', '1');

INSERT IGNORE INTO `horarios_materia` (`curso_materia_id`, `dia_semana`, `hora_inicio`, `hora_fin`, `aula`) VALUES
('5', '4', '1', '2', 'Aula 104'),
('5', '1', '1', '2', 'Aula 104'),
('6', '2', '3', '4', 'Aula 103'),
('6', '4', '3', '4', 'Aula 103'),
('7', '3', '5', '6', 'Aula 104'),
('7', '5', '5', '6', 'Aula 104'),
('8', '4', '1', '2', 'Aula 201'),
('8', '1', '1', '2', 'Aula 201'),
('9', '1', '1', '2', 'Aula 103'),
('9', '3', '1', '2', 'Aula 103'),
('10', '2', '3', '4', 'Aula 104'),
('10', '4', '3', '4', 'Aula 104'),
('11', '3', '5', '6', 'Aula 201'),
('11', '5', '5', '6', 'Aula 201'),
('12', '4', '1', '2', 'Aula 202'),
('12', '1', '1', '2', 'Aula 202'),
('13', '1', '7', '8', 'Aula 104'),
('13', '3', '7', '8', 'Aula 104'),
('14', '2', '9', '10', 'Aula 201'),
('14', '4', '9', '10', 'Aula 201'),
('15', '3', '11', '12', 'Aula 202'),
('15', '5', '11', '12', 'Aula 202'),
('16', '4', '7', '8', 'Laboratorio 1'),
('16', '1', '7', '8', 'Laboratorio 1'),
('17', '1', '1', '2', 'Aula 201'),
('17', '3', '1', '2', 'Aula 201'),
('18', '2', '3', '4', 'Aula 202'),
('18', '4', '3', '4', 'Aula 202'),
('19', '3', '5', '6', 'Laboratorio 1'),
('19', '5', '5', '6', 'Laboratorio 1'),
('20', '4', '1', '2', 'Laboratorio 2'),
('20', '1', '1', '2', 'Laboratorio 2'),
('21', '1', '7', '8', 'Aula 202'),
('21', '3', '7', '8', 'Aula 202'),
('22', '2', '9', '10', 'Laboratorio 1'),
('22', '4', '9', '10', 'Laboratorio 1'),
('23', '3', '11', '12', 'Laboratorio 2'),
('23', '5', '11', '12', 'Laboratorio 2'),
('24', '4', '7', '8', 'Laboratorio Electrónica'),
('24', '1', '7', '8', 'Laboratorio Electrónica'),
('25', '1', '1', '2', 'Laboratorio 1'),
('25', '3', '1', '2', 'Laboratorio 1'),
('26', '2', '3', '4', 'Laboratorio 2'),
('26', '4', '3', '4', 'Laboratorio 2'),
('27', '3', '5', '6', 'Laboratorio Electrónica'),
('27', '5', '5', '6', 'Laboratorio Electrónica'),
('28', '4', '1', '2', 'Taller 1'),
('28', '1', '1', '2', 'Taller 1'),
('29', '1', '7', '8', 'Laboratorio 2'),
('29', '3', '7', '8', 'Laboratorio 2'),
('30', '2', '9', '10', 'Laboratorio Electrónica'),
('30', '4', '9', '10', 'Laboratorio Electrónica'),
('31', '3', '11', '12', 'Taller 1'),
('31', '5', '11', '12', 'Taller 1'),
('32', '4', '7', '8', 'Aula 101'),
('32', '1', '7', '8', 'Aula 101'),
('33', '1', '1', '2', 'Laboratorio Electrónica'),
('33', '3', '1', '2', 'Laboratorio Electrónica'),
('34', '2', '3', '4', 'Taller 1'),
('34', '4', '3', '4', 'Taller 1'),
('35', '3', '5', '6', 'Aula 101'),
('35', '5', '5', '6', 'Aula 101'),
('36', '4', '1', '2', 'Aula 102'),
('36', '1', '1', '2', 'Aula 102'),
('37', '1', '7', '8', 'Taller 1'),
('37', '3', '7', '8', 'Taller 1'),
('38', '2', '9', '10', 'Aula 101'),
('38', '4', '9', '10', 'Aula 101'),
('39', '3', '11', '12', 'Aula 102'),
('39', '5', '11', '12', 'Aula 102'),
('40', '4', '7', '8', 'Aula 103'),
('40', '1', '7', '8', 'Aula 103');

-- ----------------------------------------------------------------------------
-- 17. VISTAS DE CONSULTA
-- ----------------------------------------------------------------------------
CREATE OR REPLACE VIEW `vw_curso_actual_alumno` AS
SELECT
    ac.alumno_id,
    ac.curso_id,
    c.anio,
    c.division,
    c.especialidad,
    c.ciclo_lectivo,
    c.turno
FROM alumno_curso ac
INNER JOIN cursos c ON c.id = ac.curso_id
WHERE ac.es_actual = 1;

CREATE OR REPLACE VIEW `vw_preceptores_actuales` AS
SELECT
    ap.id AS asignacion_id,
    ap.curso_id,
    ap.preceptor_id,
    ap.tipo,
    ap.fecha_inicio,
    ap.fecha_fin,
    c.anio,
    c.division,
    c.especialidad,
    c.ciclo_lectivo,
    u.nombre,
    u.apellido
FROM asignaciones_preceptores ap
INNER JOIN cursos c ON c.id = ap.curso_id AND c.activo = 1
INNER JOIN usuarios u ON u.id = ap.preceptor_id AND u.activo = 1
WHERE ap.activo = 1;

-- Las faltas justificadas (justificada = 1) NO computan en faltas_acumuladas
CREATE OR REPLACE VIEW `vw_resumen_asistencia_alumno` AS
SELECT
    a.id AS alumno_id,
    u.nombre,
    u.apellido,
    a.legajo,
    COUNT(asist.id) AS registros_asistencia,
    COALESCE(SUM(CASE WHEN asist.justificada = 0 THEN asist.valor_falta ELSE 0.00 END), 0.00) AS faltas_acumuladas,
    COALESCE(SUM(CASE WHEN asist.justificada = 1 THEN asist.valor_falta ELSE 0.00 END), 0.00) AS faltas_justificadas,
    COALESCE(SUM(CASE WHEN asist.estado IN ('Ausente', 'Ausente con Presente') AND asist.justificada = 0 THEN 1 ELSE 0 END), 0) AS ausencias,
    COALESCE(SUM(CASE WHEN asist.estado = 'Llegada Tarde' AND asist.justificada = 0 THEN 1 ELSE 0 END), 0) AS llegadas_tarde,
    COALESCE(SUM(CASE WHEN asist.justificada = 1 THEN 1 ELSE 0 END), 0) AS registros_justificados
FROM alumnos a
INNER JOIN usuarios u ON u.id = a.usuario_id
LEFT JOIN asistencias asist ON asist.alumno_id = a.id
GROUP BY a.id, u.nombre, u.apellido, a.legajo;
