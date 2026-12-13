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
    `division` TINYINT NOT NULL,
    `especialidad` VARCHAR(100) NOT NULL,
    `ciclo_lectivo` SMALLINT NOT NULL,
    `turno` VARCHAR(40) NOT NULL DEFAULT 'Mañana',
    `activo` TINYINT(1) NOT NULL DEFAULT 1,
    `creado_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_curso_ciclo` (`anio`, `division`, `especialidad`, `ciclo_lectivo`),
    CONSTRAINT `chk_curso_anio` CHECK (`anio` BETWEEN 1 AND 7),
    CONSTRAINT `chk_curso_division` CHECK (`division` >= 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `cursos` (`id`, `anio`, `division`, `especialidad`, `ciclo_lectivo`, `turno`, `activo`) VALUES
(1, 5, 1, 'Electrónica',  2026, 'Mañana', 1),
(2, 7, 2, 'Programación', 2026, 'Mañana y Tarde', 1);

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
    `activo` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_materias_nombre` (`nombre`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `materias` (`id`, `nombre`, `codigo`, `activo`) VALUES
(1, 'Matemática', 'MAT', 1),
(2, 'Historia', 'HIS', 1),
(3, 'Electrónica Digital', 'EDI', 1),
(4, 'Programación Móvil', 'PMO', 1);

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
('bloqueo_automatico_activo', '1'),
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
