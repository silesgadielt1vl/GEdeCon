# Reporte de Pruebas de Caja Blanca — GEdeCon

**Fecha:** 27/11/2026  
**Entorno de ejecución:** PHP 8.2.12 · MariaDB 10.4.32 · Instancia aislada bajo `/GEdeCon/`  
**Resultado global:** **67 / 67 pruebas aprobadas (0 fallidas)** · **60 / 60 archivos `.php` sin errores de sintaxis**

---

## 1. Hallazgos detectados durante la inspección de caja blanca y corregidos

| # | Severidad | Componente | Hallazgo (Caja Blanca) | Corrección aplicada |
|---|---|---|---|---|
| 1 | **Alta (IDOR)** | `preceptor/retiros.php` | El `POST` no verificaba que `alumno_id` perteneciera a los cursos a cargo del preceptor. | Validación server-side contra `alumno_curso` (`es_actual = 1`) y `$curso_ids` del preceptor antes de insertar. |
| 2 | **Alta (IDOR / Duplicados)** | `preceptor/alertas.php` | El `POST notificar_alerta` no verificaba si la alerta pertenecía a un curso del preceptor ni si ya había sido notificada (`notificado = 1`). | Validación de pertenencia al curso del preceptor y bloqueo de doble notificación. |
| 3 | **Alta (IDOR)** | `preceptor/tomar_asistencia.php` | Al guardar `$_POST['asistencia']`, no se filtraban `alumno_id` externos al curso seleccionado. | Precarga de alumnos activos inscriptos en `$curso_id` e ignorado de cualquier `alumno_id` ajeno. |
| 4 | **Media (Privacidad / Integridad)** | `directivo/mensajes.php`, `preceptor/mensajeria.php`, `tutor/mensajes.php` | Se permitía seleccionar o enviar mensajes manipulados hacia roles sin mensajería (`Alumno` / `Profesor`) o a cuentas no habilitadas. | Validación centralizada en `includes/mensajeria_helper.php` exigiendo lista blanca de roles con mensajería (`Administrador`, `Directivo`, `Preceptor`, `Tutor`), cuenta activa (`activo = 1` y `estado_cuenta = 'activo'`) y bloqueo explícito de auto-envíos (`u.id <> usuario_actual`). |
| 5 | **Media (Validación)** | `directivo/reemplazos.php` | Permitía cargar `fecha_fin <= fecha_inicio` y usuarios que no tenían rol `Preceptor`. | Validación de rango temporal y verificación de que ambos usuarios sean preceptores activos. |
| 6 | **Media (Validación)** | `directivo/crear_usuario.php`, `directivo/editar_usuario.php` | No validaban `email` duplicado antes del `INSERT`/`UPDATE`, exponiendo error crudo de MySQL. | Validación previa de `dni` y `email` duplicados con mensaje controlado. |
| 7 | **Media (RBAC)** | `directivo/dashboard.php`, `tutor/dashboard.php` | Verificaban rol con `if` manual en lugar de `protegerRol()`, devolviendo `302` en vez de `403` ante acceso indebido de otro rol. | Estandarización a `protegerRol(...)` en todas las vistas protegidas. |
| 8 | **Baja (Seguridad hosting)** | `.htaccess` | Scripts auxiliares de desarrollo (`hash.php`, `prueba.php`, `generate-icons.php`) quedaban accesibles vía web. | Bloqueo de acceso HTTP mediante `<FilesMatch>` en `.htaccess` sin eliminar los archivos. |
| 9 | **Visual (UI)** | `directivo/auditoria.php`, `includes/auditoria_helper.php` | La tabla de auditoría mostraba una columna técnica `IP` con valor crudo `::1`. | Se normalizó `::1` → `127.0.0.1` en BD y se removió la columna técnica `IP` de la tabla visual de auditoría. |
| 10 | **Visual (UI)** | `css/style.css`, `css/crear_usuario.css`, `css/preceptor_reportes.css` | Botones de filtro (`Buscar`, `Limpiar`, `Generar Reporte`) y botones de formulario (`Guardar` / `Cancelar`) quedaban desalineados verticalmente ("subidos"). | Igualación exacta a `height: 42px; min-height: 42px; margin: 0` en `.filter-buttons`, `.filter-grid` y `.form-box`. |

---

## 2. Detalle de la Suite de Pruebas Ejecutada (67 casos)

### A. Análisis estático y entorno (3/3 PASS)
- Sintaxis PHP (`php -l`) sobre los 60 archivos `.php` del proyecto (0 errores).
- Inicialización limpia de MariaDB 10.4.32 e importación completa de `database/asistencias.sql`.
- Arranque de servidor PHP 8.2.12 y respuesta de `ping.php`.

### B. Pruebas unitarias y valores límite (26/26 PASS)
- `calcularValorFalta()`: `Presente` (`0.00`), `Llegada Tarde` (`0.25`), `Ausente con Presente` (`0.50`), `Ausente` (`1.00`), fallback inválido (`0.00`).
- `resolverEstadoPorDemora()` (regla de 15 minutos): `null`, `0`, `1 min` → `Llegada Tarde`, **`15 min` (límite exacto)** → `Llegada Tarde`, **`16 min` (límite+1)** → `Ausente con Presente`, `60 min` → `Ausente con Presente`.
- `esFechaEditableMesActual()` (bloqueo mensual): primer día del mes actual (`true`), último día del mes actual (`true`), último día del mes anterior (`false`), primer día del mes siguiente (`false`), fecha inválida (`false`).
- `obtenerRangoBloque()` y `obtenerHorariosCursoMateria()`: lectura real desde `horarios_materia` y respaldo determinista para materias sin cronograma.
- `registrarAuditoria()`: normalización de IPv6 `::1` → `127.0.0.1`.
- `evaluarYGenerarAlertas()` (umbrales acumulados): `9.75` (sin alerta), `10.00` (crea `10 Faltas`), idempotencia sin duplicados, `20.00` (crea `20 Faltas`), `28.00` (crea `28 Faltas`).
- `contarMensajesNoLeidos(null)`: retorno seguro `0`.

### C. Autenticación y matriz RBAC (17/17 PASS)
- Inyección SQL `' OR '1'='1` en login rechazada.
- Contraseña incorrecta rechazada.
- Cuenta desactivada (`activo = 0`) bloqueada en login.
- Usuarios no autenticados redirigidos (`302`) en `admin/`, `preceptor/`, `alumno/`, `tutor/` y rechazados con `401` en `api/notificaciones.php`.
- Acceso cruzado bloqueado con `403`: Directivo → Admin, Preceptor → Directivo/Tutor, Alumno → Directivo/Preceptor/Tutor, Tutor → Preceptor/Alumno.

### D. Seguridad, anti-IDOR, validaciones y lógica de negocio (16/16 PASS)
- Escalamiento de privilegios bloqueado (`Directivo` intentando `rol_id = 1` en `crear_usuario.php`).
- Validación controlada de email duplicado en `directivo/crear_usuario.php`.
- Bloqueo de envío de mensajes manipulados hacia `Alumno`, `Profesor`, cuentas inactivas/bloqueadas o hacia el propio usuario en `directivo/mensajes.php`, `preceptor/mensajeria.php` y `tutor/mensajes.php` (solo roles con mensajería habilitada: `Administrador`, `Directivo`, `Preceptor` y `Tutor`).
- Validación de rango de fechas y rol `Preceptor` en `directivo/reemplazos.php`.
- Anti-IDOR en `preceptor/tomar_asistencia.php` (redirección a cursos si no tiene el curso asignado; descarte de `alumno_id` ajenos en `POST`), `preceptor/retiros.php` y `preceptor/alertas.php`.
- Prevención de doble notificación en `preceptor/alertas.php`.
- Regla de retiros por edad: rechazo de menor de 18 años sin tutor autorizado; registro válido de alumno mayor de 18 años por sus propios medios (`es_mayor_edad = 1`, `tutor_autorizado_id = NULL`).
- Anti-IDOR en `tutor/asistencia.php` al solicitar `alumno_id` no vinculado al tutor.

### E. Regresión de UI y CSS (5/5 PASS)
- `directivo/auditoria.php` sin columna `IP`, sin `::1` y sin warnings/notices PHP.
- `css/style.css` con `--font-sans` unificado y botones de filtro nivelados a `42px`.
- `directivo/reportes.php` con tabla dentro de tarjeta + `.table-wrapper`.
- `admin/usuarios.php` con `.filter-box` y badges unificados.
