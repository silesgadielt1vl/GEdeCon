<?php
require_once("../auth.php");
require_once("../conexion.php");
require_once("../includes/permisos_helper.php");
protegerRol(["Administrador", "Directivo"]);
requerirPermiso($conn, 'gestion_cursos');
header("Location: gestion_cursos.php#editar-curso");
exit;
