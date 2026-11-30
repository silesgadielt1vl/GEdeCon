# Guía de Instalación Local en XAMPP — GEdeCon

## 1. Copiar el proyecto a XAMPP
1. Copiá la carpeta completa **`GEdeCon`** dentro de:
   ```
   C:\xampp\htdocs\GEdeCon
   ```
2. Abrí el **Panel de Control de XAMPP** e iniciá los servicios **Apache** y **MySQL**.

---

## 2. Crear e importar la base de datos
1. Abrí en tu navegador: [http://localhost/phpmyadmin](http://localhost/phpmyadmin)
2. Hacé clic en la pestaña **Importar** (o en **SQL**).
   > **Nota:** No hace falta crear la base manualmente antes, ya que el archivo incluye `CREATE DATABASE IF NOT EXISTS asistencias` y `USE asistencias`. Si ya tenías una base `asistencias` anterior y querés conservar una copia, exportala primero como respaldo.
3. Seleccioná el archivo:
   ```
   C:\xampp\htdocs\GEdeCon\database\asistencias.sql
   ```
4. Hacé clic en **Importar / Continuar** al pie de la página.
5. Verificá que aparezca la base **`asistencias`** con sus 14 tablas y 3 vistas.

---

## 3. Configuración de conexión
Por defecto, `config.php` ya viene configurado para XAMPP local:
- **Host:** `localhost`
- **Puerto:** `3306`
- **Usuario:** `root`
- **Contraseña:** *(vacía)*
- **Base de datos:** `asistencias`

Si en el futuro subís el proyecto a un **hosting compartido**:
1. Copiá `config.local.example.php` como `config.local.php`.
2. Completá el host, usuario, contraseña y nombre de base de datos provistos por el hosting.
3. Importá `database/asistencias.sql` en el phpMyAdmin del hosting (en algunos hostings compartidos debés seleccionar tu base creada y omitir las líneas `CREATE DATABASE` / `USE`).

---

## 4. Acceder al sistema y usuarios de prueba
Ingresá en tu navegador a:
```
http://localhost/GEdeCon/
```

### Usuarios demo incluidos en `database/asistencias.sql`
| Rol | Usuario | Contraseña | Detalle |
|---|---|---|---|
| Administrador | `admin` | `123456` | Control total del sistema |
| Directivo | `ENZO_91231` | `123` | Gestión escolar, reportes, reemplazos |
| Directivo | `Gadigol` | `gastax` | Gestión escolar |
| Preceptor (Titular 5° 1ª) | `Martin` | `tincho` | Preceptor de 5° 1ª Electrónica |
| Preceptor (Suplente / 7° 2ª) | `suplente1` | `123456` | Útil para probar reemplazos |
| Alumno (5° 1ª) | `Lautaro` | `toro` | Consulta personal de asistencias y retiros |
| Padre / Tutor (de Lautaro) | `tutor_martinez` | `123456` | Seguimiento, alertas y mensajería |
| Profesor | `Messi` | `Messi` | Docente asignado a materias |

---

## 5. Probar la PWA en local
1. Abrí `http://localhost/GEdeCon/` en Google Chrome o Microsoft Edge.
2. Presioná `F12` → pestaña **Application** → revisá **Manifest** y **Service Workers** (deben figurar activos y sin errores).
3. En la barra de direcciones o en la pantalla de login aparecerá la opción para **Instalar aplicación (PWA)**.
