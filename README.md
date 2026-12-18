# GEdeCon — Sistema de Gestión de Asistencias Escolares

Aplicación web progresiva (**PWA**) desarrollada en **PHP 8.2+ nativo** y **MySQL / MariaDB (InnoDB)** para la gestión integral de asistencias por materia, tardanzas, retiros anticipados, certificados médicos privados, alertas de telecomunicados configurables, reemplazos de preceptores, permisos granulares, reportes institucionales/individuales y mensajería escolar.

## Roles y módulos del sistema
- `admin/` — **Panel del Administrador**: control total de usuarios, gestión de **permisos granulares por usuario** (`permisos.php`), gestión de cursos y pase de año, materias/horarios, toma de asistencia, alta de alumnos y tutores, reemplazos, mensajería, reportes, reglas institucionales y auditoría.
- `directivo/` — **Panel Directivo**: gestión de usuarios (excepto Administradores), alta de alumnos y tutores, **Gestión de Cursos y Pase de Año** (`gestion_cursos.php`, con divisiones alfanuméricas y reglas de Ciclo Básico 1°–3° / Ciclo Superior 4°–7°), **Materias y Horarios** (`asignar_materias.php`, filtrado por ciclo/especialidad y turno del curso), toma de asistencia, reemplazos, mensajería, reportes institucionales e individuales (impresión y Excel `.xlsx`), **Alertas y Reglas Institucionales** (`configuracion_alertas.php`) y auditoría.
- `preceptor/` — **Panel Preceptor (Titular y Suplente)**: cursos propios y suplencias vigentes, toma de asistencia rápida por materia con botones `P` / `T` / `AP` / `A` y regla de 15 minutos, validación de certificados médicos privados, retiros anticipados con comprobante imprimible, reemplazos, mensajería privada/grupal, reportes (por curso o individual) y alertas.
- `profesor/` — **Panel Profesor**: consulta de materias asignadas, toma de asistencia sincronizada con Preceptoría y seguimiento de regularidad del 75% por materia (sin mensajería).
- `alumno/` — **Panel del Alumno**: resumen personal de asistencias y porcentaje del 75% por materia, subida de certificados médicos e historial de retiros anticipados (sin mensajería y sin bloqueo automático de cuenta por límite de faltas).
- `tutor/` — **Panel de Padre / Tutor**: inicio resumido con indicadores, alertas y accesos rápidos; sección unificada `Mis Alumnos` con métricas por estudiante; historial de asistencias; subida de certificados médicos; alertas y mensajería bidireccional con Preceptoría y Dirección.
- `api/` — Endpoints autenticados: `notificaciones.php` (JSON en vivo sin caché), `ver_certificado.php` (descarga privada anti-IDOR y anti-Path-Traversal) y `buscar_alumnos.php` (búsqueda bajo demanda con control de alcance por rol).
- `includes/` — 20 helpers y componentes compartidos: sidebars unificados con navegación móvil, íconos SVG, metadatos PWA, `asistencia_helper.php`, `curso_helper.php`, `permisos_helper.php`, `config_institucional_helper.php`, `reporte_alumno_helper.php`, `excel_helper.php`, `auditoria_helper.php`, `notificaciones_helper.php`, `mensajeria_helper.php`, `fecha_helper.php`, `validacion_helper.php` y `mail_helper.php`.
- `database/` — Esquema SQL normalizado (`asistencias.sql`, 27 tablas InnoDB + 3 vistas SQL) e instalador CLI seguro (`instalar_bd.php`).

## Documentación disponible
- `docs/INSTALACION_XAMPP.md` — Guía paso a paso de instalación en XAMPP local o hosting compartido.
- `docs/INFORME_TECNICO_CORRECCIONES.md` — Historial técnico consolidado de correcciones y auditorías.
- `docs/PRUEBAS_CAJA_BLANCA.md` — Casos de prueba de caja blanca y verificación de reglas.
- `documentacion/Manuales/Manual del Usuario - GEdeCon.pdf` — Manual unificado de usuario para los 6 roles.
- `documentacion/Manuales/Manual del Programador - GEdeCon.pdf` — Manual técnico de arquitectura, base de datos y módulos.
- `documentacion/PDF/Informe - Sistema de Gestión de Asistencias.pdf` — Informe institucional completo del proyecto.
- `documentacion/PDF/Cambios_y_Correcciones_GEdeCon.pdf` — Registro ordenado de cambios y correcciones aplicadas.

## Inicio rápido en XAMPP
1. Copiar esta carpeta `GEdeCon` en `C:\xampp\htdocs\GEdeCon`.
2. Iniciar **Apache** y **MySQL** en el Panel de Control de XAMPP.
3. Importar la base de datos desde consola CLI (`C:\xampp\php\php.exe C:\xampp\htdocs\GEdeCon\database\instalar_bd.php`) o importar `database/asistencias.sql` desde `http://localhost/phpmyadmin`.
4. Abrir `http://localhost/GEdeCon/` en Chrome o Edge (credenciales demo en `usuarios.txt`).
