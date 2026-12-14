<?php
require_once __DIR__.'/empleado_auth.php';
empleadoSesion();
require_once __DIR__.'/conexion.php';
$error=''; $usuario='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $usuario=is_string($_POST['usuario']??null)?trim($_POST['usuario']):'';
    $clave=$_POST['clave']??null;
    if (!empleadoCsrf($_POST['csrf']??null)) { http_response_code(403); $error='Solicitud no válida. Recargue la página.'; }
    elseif (time() < (int)($_SESSION['empleado_bloqueo']??0)) { $error='Demasiados intentos. Intente en un minuto.'; }
    else {
        try {
            $cuenta=$usuario!=='' && strlen($usuario)<=200 && is_string($clave) && strlen($clave)<=1024
                ? empleadoIdentidad($conn,'nombre_usuario',$usuario) : null;
            if ($cuenta && is_string($cuenta['hash']) && password_verify($clave,$cuenta['hash'])) {
                empleadoIniciar($cuenta); header('Location: '.empleadoDestino($cuenta['rol'])); exit;
            }
            $_SESSION['empleado_intentos']=(int)($_SESSION['empleado_intentos']??0)+1;
            if ($_SESSION['empleado_intentos']>=5) { $_SESSION['empleado_bloqueo']=time()+60; $_SESSION['empleado_intentos']=0; }
            $error='Credenciales incorrectas o acceso no autorizado.';
        } catch(Throwable $e) { error_log($e->getMessage()); $error='No se pudo verificar la cuenta. Consulte al administrador.'; }
    }
}
?>
<!doctype html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Acceso empleados | LHOPITAL</title><link rel="stylesheet" href="estilos.css"><link rel="stylesheet" href="medico.css"></head><body>
<header><h1>LHOPITAL · Acceso empleados</h1><p>Doctores y recepcionistas</p></header>
<main class="medico-main"><section class="card medico-login"><h2>Iniciar sesión</h2><p>Ingrese las credenciales de su cuenta de empleado.</p>
<?php if($error):?><div class="alert alert-error" role="alert"><?=empleadoH($error)?></div><?php endif;?>
<form method="post" action="login_empleado.php"><input type="hidden" name="csrf" value="<?=empleadoH($_SESSION['empleado_csrf'])?>">
<div class="form-group"><label for="usuario">Nombre de usuario</label><input id="usuario" name="usuario" value="<?=empleadoH($usuario)?>" autocomplete="username" required maxlength="50"></div>
<div class="form-group"><label for="clave">Contraseña</label><input id="clave" name="clave" type="password" autocomplete="current-password" required></div>
<button type="submit">Iniciar sesión</button></form><p><a href="index.php">← Volver al inicio</a></p></section></main></body></html>
