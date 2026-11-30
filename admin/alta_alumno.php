<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['rol']) || $_SESSION['rol'] != 'Administrador') {
    header("Location: ../index.php");
    exit;
}
// Reutiliza la lógica del directivo (hay que ajustar alta_alumno para aceptar admin)
require_once("../directivo/alta_alumno.php");