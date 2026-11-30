<?php 
if (session_status() === PHP_SESSION_NONE) { 
    session_start(); 
} 

if (!isset($_SESSION['rol']) || $_SESSION['rol'] != 'Administrador') { 
    header("Location: ../index.php"); 
    exit; 
} 

require_once("../directivo/crear_curso.php");