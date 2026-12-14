<?php
// Acceso médico provisional, compatible con el contrato de sesión propuesto para el login común: rol=doctor e id_usuario. No confía en cédulas del navegador.
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params(['httponly'=>true,'samesite'=>'Lax','secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off']);
    session_start();
}
header('Cache-Control: no-store');
$_SESSION['medico_csrf'] ??= bin2hex(random_bytes(32));
function medicoConsulta(PDO $db, string $sql, array $params=[]): array {
    $s=$db->prepare($sql); $s->execute($params); $rows=$s->fetchAll(PDO::FETCH_ASSOC); $s->closeCursor(); return $rows;
}
function medicoIdentidad(PDO $db, string $campo, $valor): ?array {
    if (!in_array($campo,['id_usuario','nombre_usuario'],true)) throw new LogicException('Campo no permitido');
    $rows=medicoConsulta($db,"SELECT u.id_usuario,u.nombre_usuario,u.[password] AS hash,e.status,d.cedula_profesional,
        LTRIM(RTRIM(CONCAT(e.primer_nombre, ' ', NULLIF(LTRIM(RTRIM(e.segundo_nombre)), '') + ' ', e.apellido_paterno, ' ' + NULLIF(LTRIM(RTRIM(e.apellido_materno)), '')))) AS nombre
        FROM dbo.USUARIO u JOIN dbo.EMPLEADO e ON e.id_usuario=u.id_usuario
        JOIN dbo.DOCTOR d ON d.num_empleado=e.num_empleado
        WHERE u.[$campo]=? AND (SELECT COUNT(*) FROM dbo.USUARIO uu WHERE uu.nombre_usuario=u.nombre_usuario)=1",[$valor]);
    // Una identidad inequívoca y activa; denegar si hay duplicados.
    return count($rows)===1 && (int)$rows[0]['status']===1 ? $rows[0] : null;
}
function medicoH($v): string { return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function medicoCsrf(): bool { return is_string($_POST['csrf']??null) && hash_equals($_SESSION['medico_csrf'],$_POST['csrf']); }
function medicoSalir(): void { $_SESSION=[]; session_regenerate_id(true); $_SESSION['medico_csrf']=bin2hex(random_bytes(32)); }
$errorAcceso=''; $identidad=null;
try {
    if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['salir_medico'])) {
        if (!medicoCsrf()) throw new RuntimeException('Solicitud no válida.');
        medicoSalir(); header('Location: medico.php'); exit;
    }
    if (($_SESSION['rol']??'')==='doctor' && isset($_SESSION['id_usuario'],$_SESSION['medico_ultimo']) && time()-(int)$_SESSION['medico_ultimo']>1800) medicoSalir();
    if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['entrar_medico'])) {
        if (!medicoCsrf()) throw new RuntimeException('Solicitud no válida.');
        if (time() < (int)($_SESSION['medico_bloqueo']??0)) throw new RuntimeException('Demasiados intentos. Intente más tarde.');
        $usuario=$_POST['usuario']??''; $clave=$_POST['clave']??'';
        $cuenta=is_string($usuario)&&strlen($usuario)<=200&&is_string($clave)&&strlen($clave)<=1024 ? medicoIdentidad($conn,'nombre_usuario',trim($usuario)) : null;
        if (!$cuenta || !password_verify($clave,$cuenta['hash'])) {
            $_SESSION['medico_intentos']=(int)($_SESSION['medico_intentos']??0)+1;
            if($_SESSION['medico_intentos']>=5){$_SESSION['medico_bloqueo']=time()+60;$_SESSION['medico_intentos']=0;}
            throw new RuntimeException('Credenciales incorrectas o acceso no autorizado.');
        }
        session_regenerate_id(true); $_SESSION=[]; $_SESSION['rol']='doctor'; $_SESSION['id_usuario']=(int)$cuenta['id_usuario']; $_SESSION['usuario_login']=$cuenta['nombre_usuario']; $_SESSION['medico_ultimo']=time();
        $_SESSION['medico_csrf']=bin2hex(random_bytes(32)); unset($_SESSION['medico_intentos'],$_SESSION['medico_bloqueo']);
        header('Location: medico.php'); exit;
    }
    if (($_SESSION['rol']??'')==='doctor' && isset($_SESSION['id_usuario'])) {
        $identidad=medicoIdentidad($conn,'id_usuario',$_SESSION['id_usuario']);
        if (!$identidad) { medicoSalir(); $errorAcceso='La cuenta médica ya no está habilitada.'; }
        else { $_SESSION['medico_ultimo']=time(); unset($identidad['hash']); }
    }
} catch(Throwable $e) {
    if ($e instanceof PDOException) { error_log($e->getMessage()); $errorAcceso='No se pudo verificar la cuenta. Revise la conexión y el esquema.'; }
    else $errorAcceso=$e->getMessage();
    $identidad=null;
}
if (!$identidad) {
    ?><!doctype html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Acceso médico | LHOPITAL</title><link rel="stylesheet" href="estilos.css"><link rel="stylesheet" href="medico.css"></head><body>
    <header><h1>LHOPITAL · Acceso médico</h1><p>Agenda y emisión de recetas</p></header>
    <main class="medico-main"><section class="card medico-login"><h2>Iniciar sesión</h2><p>Ingrese las credenciales de su cuenta médica.</p>
    <?php if($errorAcceso):?><div class="alert alert-error"><?=medicoH($errorAcceso)?></div><?php endif;?>
    <form method="post" action="medico.php"><input type="hidden" name="csrf" value="<?=medicoH($_SESSION['medico_csrf'])?>"><div class="form-group"><label for="usuario">Nombre de usuario</label><input id="usuario" name="usuario" autocomplete="username" required maxlength="50"></div><div class="form-group"><label for="clave">Contraseña</label><input id="clave" name="clave" type="password" autocomplete="current-password" required></div><button name="entrar_medico" value="1">Iniciar sesión</button></form></section></main></body></html><?php
    exit;
}
