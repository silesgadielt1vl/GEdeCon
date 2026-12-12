<?php
require_once("../auth.php");
protegerRol(["Administrador"]);
header("Location: ../directivo/gestion_cursos.php#editar-curso");
exit;
