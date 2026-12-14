<?php
// Adaptador del módulo médico probado. El login ahora es común a empleados.
// Este archivo es una dependencia, no una página de login independiente.
if (!isset($conn)) { header('Location: login_empleado.php'); exit; }
require_once __DIR__.'/empleado_auth.php';
empleadoSesion();
$identidad=empleadoExigir($conn,'doctor');
$_SESSION['medico_csrf'] ??= bin2hex(random_bytes(32));
function medicoConsulta(PDO $db, string $sql, array $params=[]): array { return empleadoFilas($db,$sql,$params); }
function medicoH($v): string { return empleadoH($v); }
// Compatibilidad con los formularios de cierre de sesión de medico.php y medico_consultas.php.
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['salir_medico'])) {
    if (!empleadoCsrf($_POST['csrf']??null,'medico_csrf')) { http_response_code(403); exit('Solicitud no válida.'); }
    require __DIR__.'/logout.php'; exit;
}
