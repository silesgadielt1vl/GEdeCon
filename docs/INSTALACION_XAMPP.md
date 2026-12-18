# Guía de Instalación Local en XAMPP y Hosting — GEdeCon

## 1. Copiar el proyecto a XAMPP
1. Copiá la carpeta completa **`GEdeCon`** dentro de:
   ```
   C:\xampp\htdocs\GEdeCon
   ```
2. Abrí el **Panel de Control de XAMPP** e iniciá los servicios **Apache** y **MySQL**.

---

## 2. Crear e importar la base de datos
Podés elegir cualquiera de las dos opciones:

### Opción A — Instalador automático por consola (recomendado)
Ejecutá desde PowerShell o símbolo del sistema:
```powershell
C:\xampp\php\php.exe C:\xampp\htdocs\GEdeCon\database\instalar_bd.php
```
*(El script está protegido con `PHP_SAPI === 'cli'`, por lo que nunca puede ejecutarse desde el navegador web.)*

### Opción B — Importación manual desde phpMyAdmin
1. Abrí en tu navegador: [http://localhost/phpmyadmin](http://localhost/phpmyadmin)
2. Hacé clic en la pestaña **Importar** (o en **SQL**).
   > **Nota:** No hace falta crear la base manualmente antes, ya que el archivo incluye `CREATE DATABASE IF NOT EXISTS asistencias` y `USE asistencias`. Si ya tenías una base `asistencias` anterior y querés conservar una copia, exportala primero como respaldo.
3. Seleccioná el archivo:
   ```
   C:\xampp\htdocs\GEdeCon\database\asistencias.sql
   ```
4. Hacé clic en **Importar / Continuar** al pie de la página.
5. Verificá que aparezca la base **`asistencias`** (con sus **27 tablas InnoDB** y **3 vistas SQL**; las tablas `configuracion_institucional`, `usuario_permisos` y columnas extendidas de `cursos`/`materias` también se aseguran automáticamente al iniciar).

---

## 3. Configuración de conexión
Por defecto, `config.php` ya viene configurado para XAMPP local (con zona horaria `America/Argentina/Buenos_Aires` y charset `utf8mb4`):
- **Host:** `localhost`
- **Puerto:** `3306`
- **Usuario:** `root`
- **Contraseña:** *(vacía)*
- **Base de datos:** `asistencias`

Si subís el proyecto a un **hosting compartido**:
1. Copiá `config.local.example.php` como `config.local.php` (protegido por `.gitignore`).
2. Completá el host, usuario, contraseña y nombre de base de datos provistos por el hosting (o configurá las variables de entorno `GEDEC_DB_*`).
3. Importá `database/asistencias.sql` en el phpMyAdmin del hosting (si tu hosting no permite `CREATE DATABASE`, seleccioná tu base ya creada y omití las líneas `CREATE DATABASE` / `USE`).
4. Verificá permisos de escritura en `uploads/certificados/` para guardar certificados médicos privados.
5. Serví el sitio bajo **HTTPS** para habilitar la instalación PWA en Android/iOS y el atributo `Secure` automático en cookies de sesión.

---

## 4. Acceder al sistema y usuarios de prueba
Ingresá en tu navegador a:
```
http://localhost/GEdeCon/
```

### Usuarios demo principales (ver listado ampliado en `usuarios.txt`)
| Rol | Usuario | Contraseña | Detalle |
|---|---|---|---|
| Administrador | `admin` | `123456` | Control total del sistema y permisos granulares |
| Directivo | `ENZO_91231` | `123` | Gestión escolar, cursos, reportes, alertas y reglas |
| Directivo | `Gadigol` | `gastax` | Gestión escolar |
| Preceptor (Titular 5° 1ª) | `Martin` | `tincho` | Preceptor de 5° 1ª Electrónica |
| Preceptor (Suplente / 7° 2ª) | `suplente1` | `123456` | Útil para probar reemplazos |
| Profesor | `Messi` | `Messi` | Docente asignado a materias |
| Alumno (5° 1ª) | `Lautaro` | `toro` | Consulta personal de asistencias, certificados y retiros |
| Padre / Tutor (de Lautaro) | `tutor_martinez` | `123456` | Seguimiento, alertas, certificados y mensajería |

---

## 5. Probar la PWA en local
1. Abrí `http://localhost/GEdeCon/` en Google Chrome o Microsoft Edge.
2. Presioná `F12` → pestaña **Application** → revisá **Manifest** (`orientation: any`, rutas relativas) y **Service Workers** (`gedecon-static-v12`, activos y sin caché de sesiones `.php`).
3. En la barra de direcciones aparecerá el botón para **Instalar aplicación (PWA)**.
