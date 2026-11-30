<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['rol']) || $_SESSION['rol'] != 'Administrador') {
    header("Location: ../index.php");
    exit;
}
// Reutiliza la lógica del directivo (ya soporta el rol Administrador)
require_once("../directivo/crear_tutor.php");