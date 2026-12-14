<?php
require_once __DIR__.'/empleado_auth.php';
empleadoSesion();
require_once __DIR__.'/conexion.php';
$identidadRecepcion=empleadoExigir($conn,'recepcionista');
if ($_SERVER['REQUEST_METHOD']==='POST' && !empleadoCsrf($_POST['csrf_recepcion']??null)) {
    http_response_code(403); exit('Solicitud no válida. Vuelva al portal de recepción.');
}
define('RECEPCION_PORTAL_AUTORIZADO', true);
require __DIR__.'/modulos/recepcionista.php';
