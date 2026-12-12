# GEdeCon — Sistema de Gestión de Asistencias Escolares

Aplicación web progresiva (PWA) desarrollada en PHP nativo + MySQL/MariaDB para la gestión integral de asistencias, retiros anticipados, alertas de telecomunicados, reemplazos de preceptores y mensajería institucional.

## Estructura del proyecto
- `admin/` — Panel del Administrador (usuarios, gestión y edición de cursos/divisiones, pase de año alumno por alumno, reemplazos, mensajería, reportes y auditoría).
- `directivo/` — Panel Directivo (usuarios, alta de alumnos, tutores, gestión y edición de cursos/divisiones, pase de año, materias y horarios, reemplazos, reportes, mensajería y auditoría).
- `preceptor/` — Panel Preceptor (cursos y toma de asistencia por materia, retiros anticipados, reemplazos, mensajería privada/grupal, reportes con historial y alertas).
- `profesor/` — Panel Profesor (toma y consulta de asistencia en sus materias asignadas; sin mensajería).
- `alumno/` — Panel del Alumno (consulta de perfil, historial de asistencias por materia, certificados y retiros; sin mensajería).
- `tutor/` — Panel de Padre/Tutor (alumnos a cargo, asistencias, certificados, alertas y mensajería bidireccional con Preceptoría y Dirección).
- `includes/` — Sidebars unificados, metadatos PWA y helpers de auditoría, fechas, mensajería, notificaciones y reglas de asistencia.
- `database/asistencias.sql` — Script SQL normalizado listo para importar en XAMPP / MySQL.
- `docs/INSTALACION_XAMPP.md` — Paso a paso para instalar y ejecutar en XAMPP local o hosting.
- `docs/INFORME_TECNICO_CORRECCIONES.md` — Detalle completo de los errores corregidos y pruebas ejecutadas.

## Inicio rápido en XAMPP
1. Copiar esta carpeta `GEdeCon` en `C:\xampp\htdocs\GEdeCon`.
2. Iniciar Apache y MySQL en XAMPP.
3. Importar `database/asistencias.sql` desde `http://localhost/phpmyadmin`.
4. Abrir `http://localhost/GEdeCon/`.
