# Informe Técnico de Revisión y Corrección Integral — GEdeCon

**Fecha:** 27/11/2026  
**Entorno validado:** PHP 8.2.12 (XAMPP) · MariaDB 10.4.32 · Apache / PHP Built-in Server  
**Carpeta final entregable:** `GEdeCon/` (lista para copiar en `C:\xampp\htdocs\GEdeCon`)

---

## 1. Resumen Ejecutivo

Se realizó la revisión integral del sistema **GEdeCon (Gestión de Asistencias Escolares)** contrastando el código fuente original (`Demo-GEdeCon-main.zip`) contra la documentación oficial (`Errores.pdf`, `Informe de Relevamiento.pdf`, `Manual-Programador-GEdeCon.pdf`, `Informe - Sistema de Gestión de Asistencias (1).pdf` y diagramas).

Se resolvieron **los 3 errores críticos documentados en `Errores.pdf`** y **todos los desfasajes estructurales y de negocio adicionales** detectados entre el módulo Preceptor, el esquema normalizado de base de datos, el módulo faltante de Alumno, el control de permisos y la mensajería bidireccional.

El ZIP original y toda la documentación de `Asistencia grupo 2/` se conservaron intactos.

---

## 2. Errores Reportados en `Errores.pdf` y Soluciones Aplicadas

### 2.1. Toma de asistencia cada hora en lugar de por cada nueva materia
- **Causa identificada:**
  - `preceptor/horarios_helper.php` definía bloques duplicados por cada `hora_catedra` con IDs estáticos de ejemplo (`1..4`).
  - `preceptor/cursos.php` generaba una tarjeta repetida por cada hora cátedra de la misma materia en el día.
  - `preceptor/tomar_asistencia.php` obligaba a seleccionar y guardar por `hora_catedra` (`1°` a `6°`) en lugar de registrar por cambio de materia.
- **Solución aplicada:**
  - Se incorporó la tabla normalizada `horarios_materia` en `database/asistencias.sql`, donde cada fila representa un bloque continuo de materia (`dia_semana`, `hora_inicio`, `hora_fin`, `aula`).
  - Se reescribió `preceptor/horarios_helper.php` para leer los bloques reales desde `horarios_materia` (con respaldo automático si una materia todavía no tiene horarios cargados).
  - Se actualizó `preceptor/cursos.php` para mostrar **una sola tarjeta por materia por día** con su rango horario completo (ej. `07:30 - 09:00 (1ª a 2ª hora)`), indicador de asistencia ya cargada y etiqueta de cobertura por reemplazo.
  - Se actualizó `preceptor/tomar_asistencia.php` para trabajar por `curso_materia_id` y fecha (con restricción única `uk_asistencia_materia(alumno_id, curso_materia_id, fecha)`), permitiendo cambiar de materia del curso sin repetir tomas por hora.
  - Se creó `directivo/asignar_materias.php` para que Administradores y Directivos puedan crear materias, asignarlas a cursos y configurar sus bloques horarios.

### 2.2. Dificultades para alojarlo en hosting y PWA incompleta
- **Causas identificadas:**
  - Rutas absolutas desde `/` (`/manifest.json`, `/service-worker.js`, `/images/...`, `/index.php`) que fallaban al ejecutar el proyecto en subcarpetas (como `http://localhost/GEdeCon/` o hosting compartido).
  - Carpeta `images/` vacía (sin íconos PNG ni capturas declaradas en `manifest.json`).
  - Solo `index.php` incluía metadatos PWA; ningún panel interno registraba el manifest ni el Service Worker.
  - `service-worker.js` cacheaba endpoints con sesión (`/auth.php`, `/logout.php`, `/index.php`) mediante *stale-while-revalidate*, generando riesgos de sesiones obsoletas o cierre de sesión fallido.
  - `conexion.php` tenía credenciales fijas y no existía el script SQL ni configuración externa/entorno.
- **Solución aplicada:**
  - Se generaron los 7 archivos PNG requeridos en `images/`: `icon-96x96.png`, `icon-192x192.png`, `icon-512x512.png`, `icon-maskable-192x192.png`, `icon-maskable-512x512.png`, `screenshot-540x720.png` y `screenshot-1280x720.png`.
  - Se convirtieron todas las rutas de `manifest.json`, `service-worker.js`, `offline.html` e `includes/pwa-meta.php` a **rutas relativas** (`./...` / `../...`).
  - Se actualizó `js/pwa-register.js` para calcular dinámicamente la ruta base de la aplicación y registrar el Service Worker con el `scope` correcto tanto en raíz como en subcarpeta.
  - Se corrigió la estrategia de `service-worker.js`: **Network-First sin caché** para todas las páginas `.php` y navegaciones (con fallback a `./offline.html` únicamente si no hay red) y caché exclusivo para recursos estáticos (`.css`, `.js`, imágenes).
  - Se incluyó `includes/pwa-meta.php` en todas las vistas del sistema (Admin, Directivo, Preceptor, Tutor, Alumno y Login).
  - Se crearon `config.php`, `config.local.example.php`, `.htaccess` y `database/asistencias.sql` para despliegue inmediato en XAMPP local y portabilidad directa a cualquier hosting PHP/MySQL.

### 2.3. El sidebar se movía al entrar a otro módulo
- **Causas identificadas:**
  - `css/style.css` definía `.sidebar` en flujo flex (`width: 250px` sin `flex-shrink: 0`), permitiendo que tablas anchas lo comprimieran.
  - `css/preceptor_sidebar.css` redefinía `.sidebar` como `position: fixed` con `.main { margin-left: 250px }`, mientras `css/preceptor.css` lo volvía a redefinir con `gap: 10px` y `includes/sidebar_tutor.php` usaba clases distintas sin estilos.
  - Solo algunas pantallas cargaban `preceptor_sidebar.css`, causando saltos visibles de posición, ancho y espaciado al cambiar de pantalla.
- **Solución aplicada:**
  - Se centralizó el layout y el diseño completo del sidebar en `css/style.css` como única fuente de verdad (`.sidebar` fijo de `250px`, `.main` con `margin-left: 250px; min-width: 0`, más menú móvil responsive con botón hamburguesa).
  - Se eliminaron las redefiniciones conflictivas en `css/preceptor_sidebar.css` y `css/preceptor.css`.
  - Se unificaron los 5 sidebars (`sidebar_admin.php`, `sidebar_directivo.php`, `sidebar_preceptor.php`, `sidebar_tutor.php`, `sidebar_alumno.php`) con la misma estructura HTML, marcado automático de pestaña activa y ubicación uniforme de `Cerrar Sesión` al pie (corrigiendo `sidebar_preceptor.php`, donde `Crear Tutor` aparecía debajo de `Cerrar Sesión`).

---

## 3. Problemas Adicionales Detectados y Corregidos

| # | Problema detectado | Causa raíz | Solución aplicada |
|---|---|---|---|
| 1 | Desfasaje completo del esquema SQL en `preceptor/` | Consultaba columnas/tablas obsoletas (`cursos.preceptor_titular_id`, `materias.curso_id`, `alumnos.curso_id`, `asistencias.materia_id`, `alertas_telecomunicados`, `mensajes.destinatario_id`) | Migración completa de todo `preceptor/` al esquema normalizado (`asignaciones_preceptores`, `reemplazos_preceptores`, `alumno_curso`, `curso_materia`, `alertas_asistencia`, `conversaciones`/`mensajes`) con consultas preparadas. |
| 2 | Llegada Tarde asignaba `0.00` en vez de `0.25` | `preceptor/tomar_asistencia.php` no contemplaba el peso `0.25` para demoras de hasta 15 minutos | Regla centralizada en `includes/asistencia_helper.php`: Presente = `0.00`, Llegada Tarde (≤ 15 min) = `0.25`, Ausente con Presente (> 15 min) = `0.50`, Ausente = `1.00`, con cálculo automático al ingresar minutos de demora. |
| 3 | Sin bloqueo de edición de meses cerrados | No se validaba el mes de la fecha seleccionada | Validación en UI y servidor (`esFechaEditableMesActual()`): solo permite modificar asistencias dentro del mes en curso. |
| 4 | Sin generación automática de alertas ni auditoría | Al guardar asistencias no se evaluaban los umbrales ni se escribía en `logs_auditoria` | `evaluarYGenerarAlertas()` crea alertas automáticas en `alertas_asistencia` por Llegada Tarde y al alcanzar 10, 20 y 28 faltas. `registrarAuditoria()` registra acciones críticas en `logs_auditoria`. |
| 5 | Rol Alumno daba error 404 al iniciar sesión | `index.php` redirigía a `alumno/dashboard.php`, pero la carpeta `alumno/` no existía | Creación completa de `alumno/dashboard.php`, `alumno/asistencias.php`, `alumno/retiros.php` e `includes/sidebar_alumno.php` (solo consulta personal, con seguimiento del requisito del 75% por materia y sin mensajería). |
| 6 | Mensajes no leídos en Tutor siempre en 0 y sin inicio de conversación | `tutor/mensajes.php` usaba `INNER JOIN mensaje_lecturas ... AND ml.id IS NULL` y carecía de formulario de envío | Cambio a `LEFT JOIN` para contar correctamente mensajes no leídos e incorporación de formulario para iniciar consultas hacia el preceptor del curso o directivos. |
| 7 | Violación de FK en `directivo/reportes.php` con "Todos los cursos" | Insertaba `0` en `reportes.curso_id` cuando `curso_id = 0` | Envío de `NULL` cuando `curso_id === 0`. |
| 8 | Sidebar incorrecto en `admin/alta_alumno.php` | `directivo/alta_alumno.php` incluía fijo `sidebar_directivo.php` | Selección dinámica de `sidebar_admin.php` para Administradores y redirección al script actual. |
| 9 | Excepción fatal y riesgo de SQLi en `admin/crear_usuario.php` | Consultas concatenadas sin preparar ni validación de duplicados en PHP 8.2 | Reescritura con consultas preparadas, verificación de usuario/email/DNI duplicado y roles cargados desde BD. |
| 10 | Directivo podía editar o desactivar a un Administrador | `directivo/editar_usuario.php` y `cambiar_estado_usuario.php` no verificaban si el usuario objetivo era Administrador | Protección en backend y ocultamiento de acciones en `directivo/usuarios.php` para cuentas con rol Administrador. |
| 11 | Sin pantalla de gestión de reemplazos para Directivos | `preceptor/reemplazos.php` indicaba que los reemplazos se asignan desde Directivo, pero la vista no existía | Creación de `directivo/reemplazos.php` (asignación y finalización con auditoría) e integración automática de cursos cubiertos en todo `preceptor/`. |
| 12 | Retiros de alumnos mayores de edad | `preceptor/retiros.php` exigía siempre un tutor sin distinguir mayoría de edad | Validación según `fecha_nacimiento`: menores de 18 años exigen tutor con `autorizado_retiro = 1`; mayores de 18 permiten retiro propio o con tutor autorizado. |

---

## 4. Archivos Creados y Modificados

### Archivos nuevos
- `database/asistencias.sql` — Esquema completo normalizado, vistas (`vw_curso_actual_alumno`, `vw_preceptores_actuales`, `vw_resumen_asistencia_alumno`) y datos demo con contraseñas hasheadas en `bcrypt`.
- `config.php` y `config.local.example.php` — Configuración centralizada compatible con XAMPP local y hosting.
- `.htaccess` — Reglas Apache para PWA, MIME types y protección de archivos sensibles.
- `includes/auditoria_helper.php` — Registro centralizado en `logs_auditoria`.
- `includes/asistencia_helper.php` — Regla de 15 minutos (`0.25`/`0.50`), bloqueo mensual, cursos con reemplazos y alertas automáticas.
- `includes/sidebar_alumno.php` — Navegación del rol Alumno.
- `alumno/dashboard.php`, `alumno/asistencias.php`, `alumno/retiros.php` — Módulo completo del Alumno.
- `directivo/reemplazos.php` — Asignación y cierre de reemplazos de preceptores.
- `directivo/asignar_materias.php` — Gestión de materias y bloques horarios por curso.
- `preceptor/conversacion.php` — Vista de hilo y respuesta para mensajería del Preceptor.
- `images/icon-96x96.png`, `icon-192x192.png`, `icon-512x512.png`, `icon-maskable-192x192.png`, `icon-maskable-512x512.png`, `screenshot-540x720.png`, `screenshot-1280x720.png`.
- `docs/INFORME_TECNICO_CORRECCIONES.md` y `docs/INSTALACION_XAMPP.md`.

### Archivos modificados
- Raíz y PWA: `conexion.php`, `index.php`, `logout.php`, `manifest.json`, `service-worker.js`, `offline.html`, `js/pwa-register.js`, `includes/pwa-meta.php`, `README.md`.
- Estilos y sidebars: `css/style.css`, `css/preceptor_sidebar.css`, `css/preceptor.css`, `includes/sidebar_admin.php`, `includes/sidebar_directivo.php`, `includes/sidebar_preceptor.php`, `includes/sidebar_tutor.php`.
- Módulo Preceptor: `preceptor/horarios_helper.php`, `preceptor/dashboard.php`, `preceptor/cursos.php`, `preceptor/tomar_asistencia.php`, `preceptor/retiros.php`, `preceptor/reemplazos.php`, `preceptor/mensajeria.php`, `preceptor/reportes.php`, `preceptor/alertas.php`.
- Módulos Admin / Directivo / Tutor: `admin/dashboard.php`, `admin/usuarios.php`, `admin/crear_usuario.php`, `directivo/dashboard.php`, `directivo/usuarios.php`, `directivo/crear_usuario.php`, `directivo/editar_usuario.php`, `directivo/cambiar_estado_usuario.php`, `directivo/alta_alumno.php`, `directivo/crear_tutor.php`, `directivo/crear_curso.php`, `directivo/reportes.php`, `directivo/auditoria.php`, `directivo/mensajes.php`, `directivo/conversacion.php`, `tutor/dashboard.php`, `tutor/alumnos.php`, `tutor/asistencia.php`, `tutor/alertas.php`, `tutor/mensajes.php`, `tutor/conversacion.php`.

---

## 5. Pruebas Ejecutadas y Resultados

### 5.1. Validación sintáctica PHP 8.2.12
- Comando ejecutado: `php -l` sobre todos los archivos `.php` dentro de `GEdeCon/`.
- Resultado: **58 archivos analizados, 0 errores de sintaxis.**

### 5.2. Pruebas integrales E2E (PHP 8.2.12 + MariaDB 10.4.32 en subcarpeta `/GEdeCon/`)
Se levantó una instancia aislada de MariaDB 10.4.32 y el servidor PHP sirviendo la aplicación bajo la subcarpeta `/GEdeCon/` (simulando `http://localhost/GEdeCon/` en XAMPP). Se ejecutaron **57 verificaciones automáticas** con **57 aprobadas y 0 fallidas**:

- **Base de datos:** Importación limpia de `database/asistencias.sql`, creación de tablas, claves foráneas, vistas y datos demo (`PASS`).
- **PWA y recursos estáticos:** Validación JSON de `manifest.json`, rutas relativas en `service-worker.js` y `offline.html`, ausencia de caché en `logout.php`, respuesta HTTP 200 en los 7 archivos PNG de `images/` (`PASS`).
- **Administrador:** Login, dashboard, usuarios, manejo sin errores fatales de duplicados en `admin/crear_usuario.php`, sidebar correcto en `admin/alta_alumno.php`, acceso a materias, reemplazos y auditoría (`PASS`).
- **Directivo:** Login, bloqueo efectivo para editar/desactivar al Administrador, generación de reporte con "Todos los cursos" insertando `NULL` en `reportes.curso_id`, creación de reemplazo activo para `suplente1` (`PASS`).
- **Preceptor:** Login, verificación de **1 sola tarjeta por materia por día** en `cursos.php`, regla de 15 minutos verificada en BD (`10 min` → `Llegada Tarde` = `0.25`; `20 min` → `Ausente con Presente` = `0.50`), rechazo de modificación en mes cerrado, generación automática de alerta en `alertas_asistencia`, notificación de alerta al tutor, registro de retiro autorizado, envío de aviso grupal a tutores del curso y consulta de reportes (`PASS`).
- **Preceptor Suplente (`suplente1`):** Visualización automática del curso cubierto (`5° 1ª`) con indicador `Reemplazo` en `preceptor/cursos.php` (`PASS`).
- **Alumno (`Lautaro`):** Login sin 404 hacia `alumno/dashboard.php`, consulta de `alumno/asistencias.php` (porcentaje por materia) y `alumno/retiros.php`, bloqueo HTTP 403 al intentar acceder a `preceptor/dashboard.php` (`PASS`).
- **Tutor (`tutor_martinez`):** Login, consulta de hijos, asistencias y alertas notificadas, visualización de aviso grupal con contador `1 nuevo(s)` (confirmando corrección del `LEFT JOIN`), registro de lectura en `mensaje_lecturas` al abrir conversación, envío de mensaje nuevo al preceptor y cierre de sesión con invalidación de cookie (`PASS`).
- **Auditoría:** Registro verificado en `logs_auditoria` de logins y operaciones realizadas (`PASS`).

### 5.3. Limitaciones de entorno documentadas
- La instalación de la PWA en un dispositivo móvil real requiere servir la aplicación bajo **HTTPS** (en `http://localhost/...` los navegadores modernos sí permiten registrar el Service Worker e instalar la PWA en local para pruebas).
- No se verificó despliegue directo en un servidor externo de hosting por no contar con credenciales de hosting en este entorno; no obstante, el sistema quedó preparado con rutas relativas, `.htaccess` y `config.local.example.php`.

---

## 6. Actualización Visual (CSS Unificado) y Notificaciones de Mensajería

### 6.1. Unificación integral de CSS y tipografía
- **Tipografía única (`--font-sans`):** Se unificó toda la aplicación bajo la misma familia tipográfica y escala de tamaños (`h1`, `h2`, `h3`, `.page-header`, `label`, `input`, `select`, `table`) en `css/style.css`, eliminando el cambio de fuente que producía `css/crear_curso.css`.
- **Corrección de `<select>` recortados:** Se estableció `line-height: 1.45; min-height: 42px; padding: 9px 12px` para todos los `<input>` y `<select>`, evitando recortes verticales de letras descendentes (`p`, `g`).
- **Tablas estilizadas globalmente:** Se incorporaron estilos globales para `.table-wrapper`, `.table-container` y `table` (encabezado azul institucional, espaciado y hover) en `css/style.css`, corrigiendo la tabla sin estilos de `directivo/reportes.php` y unificando las de `directivo/asignar_materias.php`, `directivo/reemplazos.php`, `admin/usuarios.php`, `tutor/asistencia.php` y `alumno/*`.
- **Panel Admin organizado:** Se unificaron `admin/dashboard.php` (tarjetas `.dashboard-grid`), `admin/usuarios.php` (barra de filtros por texto/rol/estado y badges de rol), `admin/crear_usuario.php` (grilla de 2 columnas), `admin/crear_curso.php` (alineación y botón coherente) y el enlace `Cancelar` de `directivo/editar_usuario.php` cuando es usado por un Administrador.

### 6.2. Notificaciones de mensajes sin leer en tiempo real
- Se creó `includes/notificaciones_helper.php` (`contarMensajesNoLeidos()`) y el endpoint autenticado `api/notificaciones.php`.
- Los 4 sidebars con mensajería (`sidebar_admin.php`, `sidebar_directivo.php`, `sidebar_preceptor.php`, `sidebar_tutor.php`) y la barra inferior móvil del Preceptor ahora remarcan el botón **Mensajes / Mensajería** (`.has-unread`) y muestran un badge numérico (`1`, `2`, ..., `99+`) con la cantidad exacta de mensajes sin leer.
- `js/pwa-register.js` consulta `api/notificaciones.php` cada 10 segundos y al volver a la pestaña, actualizando el badge, el resaltado del botón y el título de la pestaña `(N) ...` automáticamente sin recargar la página.
- Se sumaron badges por conversación en `directivo/mensajes.php` y se centralizaron las reglas de destinatarios en `includes/mensajeria_helper.php`: únicamente los roles con módulo de mensajería activos (`Administrador`, `Directivo`, `Preceptor` y `Tutor` / Padre-Tutor) figuran como destinatarios y pueden recibir mensajes (excluyendo explícitamente `Profesor`, `Alumno`, cuentas inactivas/bloqueadas y el auto-envío al usuario actual; en `tutor/mensajes.php` se mantiene restringido a Preceptores de sus hijos y Directivos activos).
- **Resultado de revalidación:** **60/60 archivos `.php` sin errores de sintaxis** y **65/65 pruebas E2E aprobadas** (incluyendo validación de `401` sin sesión en `api/notificaciones.php`, aparición del badge antes de entrar al módulo y descuento inmediato al leer la conversación).


---

## 7. Evolución Funcional, Auditoría QA, Responsive y Reglas Académicas (Diciembre 2026)

### 7.1. Nuevos módulos y reglas de negocio
- **Permisos granulares (`admin/permisos.php`, `includes/permisos_helper.php`, tabla `usuario_permisos`):** El Administrador puede habilitar o restringir módulos individuales para cuentas de `Directivo`, `Preceptor` y `Profesor` con validación en cada vista (`requerirPermiso()`) y filtrado dinámico del menú lateral.
- **Alertas y Reglas Institucionales (`directivo/configuracion_alertas.php`, `includes/config_institucional_helper.php`, tabla `configuracion_institucional`):** Umbrales de faltas (Nivel 1, 2 y 3), etiquetas, tolerancia de llegada tarde, porcentaje mínimo de asistencia (75%) y ponderación decimal editables desde el sistema.
- **Eliminación del bloqueo automático por faltas:** Al superar el límite configurado (por defecto 28 faltas), el alumno **no es deshabilitado ni bloqueado**; el sistema emite alertas y notificaciones automáticas al alumno y a sus padres/tutores informando que adeuda todas las materias con menos del 75% de asistencia. Se retiró también el filtro obsoleto `Bloqueados` de las vistas de usuarios.
- **Gestión de Cursos, Divisiones genéricas y Reglas de Ciclo (`directivo/gestion_cursos.php`, `includes/curso_helper.php`):**
  - Columna `cursos.division` migrada a `VARCHAR(20)` (acepta `1`, `2`, `A`, `B`, `C`, `Única`).
  - **Ciclo Básico (`1°` a `3°` año):** especialidad bloqueada/normalizada en `Ciclo Básico` y turnos restringidos a `Mañana`, `Tarde` y `Mañana y Tarde` (prohíbe `Vespertino` y `Tarde y Noche`) tanto en UI como en servidor.
  - **Ciclo Superior (`4°` a `7°` año):** todos los turnos habilitados y especialidad técnica obligatoria (rechaza `Ciclo Básico`).
  - **Pase de Año consecutivo alumno por alumno:** `1°`–`5°` solo promueve al año siguiente (o `Sin cambios`), `6°` permite promover a `7°` o marcar `Egresado` (secundaria común) y `7°` marca `Egresado` (escuela técnica).
- **Materias y Horarios coherentes (`directivo/asignar_materias.php`):**
  - Clasificación por `ciclo` (`Todos`, `Ciclo Básico`, `Ciclo Superior`) y `especialidad_objetivo` (ej. `Inglés Técnico` bloqueado en Ciclo Básico, `Inglés` habilitado en Ciclo Básico).
  - Coherencia al crear materias nuevas (`Ciclo Básico` sin especialidad técnica; una especialidad técnica exige `Ciclo Superior`).
  - Restricción estricta de bloques horarios al **turno del curso** (en JS y PHP, tanto en alta como en edición), además de control anti-superposición por curso, profesor y aula.
- **Reportes individuales y exportación Excel (`.xlsx`) (`directivo/reportes.php`, `preceptor/reportes.php`, `includes/reporte_alumno_helper.php`, `includes/excel_helper.php`):** Reporte individual de un alumno con buscador bajo demanda (`api/buscar_alumnos.php`), presets de tiempo (7 días, 30 días, ciclo completo) sin desfasaje UTC y exportación en Excel estructurado con formato.

### 7.2. Optimización UX, Carga bajo demanda, Responsive, Modo Oscuro, Accesibilidad y PWA
- **Carga bajo demanda y botón `Ocultar`:** Todos los listados masivos (`usuarios`, `permisos`, `auditoría`, `cursos`, `cronograma`, `reemplazos`, `alertas`, `certificados`, `retiros`, combobox de alumnos) cargan únicamente tras buscar o elegir un filtro rápido, con paginación estándar `.ged-pagination`, botón unificado **`Ocultar`** y sin botones redundantes en los cuadros vacíos.
- **Toma de asistencia unificada:** Los 3 roles habilitados (`Directivo`, `Preceptor`, `Profesor`) usan botones directos **`P` / `T` / `AP` / `A`** posicionados en la columna derecha (sin desplegables), diseño móvil adaptado sin colisión CSS, protección anti doble clic y modal accesible (`role="dialog"`, `Escape`, trap de foco). Se incorporó el acceso a `Tomar Asistencia` en `sidebar_admin.php`.
- **Panel Padre / Tutor sin redundancia:** Se quitó el listado duplicado de alumnos en `tutor/dashboard.php` (reemplazado por `Accesos rápidos`) y se unificaron los datos personales, métricas de faltas y botones directos en `tutor/alumnos.php`.
- **Validaciones y patrón PRG:** Se corrigieron rangos de fechas sin bloqueo mutuo en reportes y certificados, preservación de datos ante error en formularios (`alta_alumno.php`, `crear_usuario.php`), botón ver/ocultar contraseña en login (`index.php`), y resguardo de `$_GET['ok']` en 10 pantallas `POST` para que un error nunca quede tapado por un cartel verde previo.
- **Modo oscuro, contraste, accesibilidad y PWA `v12`:** Contraste corregido en `.btn-submit:hover` (retiros), `:focus` restaurado en inputs, `.alert-info` y `.badge-reemplazo` definidos, impresión en modo oscuro reparada (`comprobante_retiro.php`), `prefers-color-scheme: dark` en `theme.js`, bucle infinito offline eliminado en `offline.html` y `service-worker.js` (`gedecon-static-v12`, `ASSET_VER = 20261218a`), `manifest.json` con `orientation: "any"`, polling único en `pwa-register.js` y eliminación de 4 archivos CSS/JS sin uso.
- **Verificación integral:** `85/85` archivos `.php` con `php -l` sin errores, `node --check` sin errores en scripts JS, `9/9` pruebas unitarias de coherencia académica aprobadas y auditoría de BD con `0` cursos inválidos, `0` materias incompatibles y `0` horarios fuera de turno.
