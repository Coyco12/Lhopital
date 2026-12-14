<?php
require_once __DIR__.'/empleado_auth.php';
empleadoSesion();
require_once __DIR__.'/conexion.php';
empleadoExigir($conn,'doctor');
header('Location: medico.php'); exit;
