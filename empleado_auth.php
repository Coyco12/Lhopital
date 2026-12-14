<?php
// Funciones comunes: no generan HTML ni abren una conexión por su cuenta.
function empleadoSesion(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        ini_set('session.use_strict_mode', '1');
        session_set_cookie_params(['httponly'=>true, 'samesite'=>'Lax',
            'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off']);
        session_start();
    }
    header('Cache-Control: no-store');
    $_SESSION['empleado_csrf'] ??= bin2hex(random_bytes(32));
}
function empleadoH($valor): string {
    return htmlspecialchars((string)$valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function empleadoCsrf($valor, string $campo='empleado_csrf'): bool {
    return is_string($valor) && isset($_SESSION[$campo]) && hash_equals($_SESSION[$campo], $valor);
}
function empleadoFilas(PDO $conn, string $sql, array $params=[]): array {
    $stmt=$conn->prepare($sql); $stmt->execute($params);
    $filas=$stmt->fetchAll(PDO::FETCH_ASSOC); $stmt->closeCursor(); return $filas;
}
// El rol se deriva de DOCTOR y RECEPCIONISTA, nunca de un campo del formulario.
function empleadoIdentidad(PDO $conn, string $campo, $valor): ?array {
    if (!in_array($campo, ['id_usuario','nombre_usuario'], true)) throw new LogicException('Campo inválido');
    $filas=empleadoFilas($conn,"SELECT u.id_usuario,u.nombre_usuario,u.[password] AS hash,
        e.num_empleado,e.status,
        LTRIM(RTRIM(CONCAT(e.primer_nombre,' ',NULLIF(LTRIM(RTRIM(e.segundo_nombre)),'')+' ',e.apellido_paterno,' '+NULLIF(LTRIM(RTRIM(e.apellido_materno)),'')))) AS nombre,
        (SELECT COUNT(*) FROM dbo.DOCTOR d WHERE d.num_empleado=e.num_empleado) AS n_doctor,
        (SELECT MAX(d.cedula_profesional) FROM dbo.DOCTOR d WHERE d.num_empleado=e.num_empleado) AS cedula_profesional,
        (SELECT COUNT(*) FROM dbo.RECEPCIONISTA r WHERE r.num_empleado=e.num_empleado) AS n_recepcion,
        (SELECT MAX(r.id_recepcionista) FROM dbo.RECEPCIONISTA r WHERE r.num_empleado=e.num_empleado) AS id_recepcionista
        FROM dbo.USUARIO u JOIN dbo.EMPLEADO e ON e.id_usuario=u.id_usuario
        WHERE u.[$campo]=? AND (SELECT COUNT(*) FROM dbo.USUARIO x WHERE x.nombre_usuario=u.nombre_usuario)=1",[$valor]);
    if (count($filas)!==1 || (int)$filas[0]['status']!==1) return null;
    $fila=$filas[0];
    $d=(int)$fila['n_doctor']; $r=(int)$fila['n_recepcion'];
    if ($d===1 && $r===0) $fila['rol']='doctor';
    elseif ($r===1 && $d===0) $fila['rol']='recepcionista';
    else return null; // Sin perfil o con perfiles ambiguos: denegar.
    return $fila;
}
function empleadoDestino(string $rol): string {
    return match($rol) {'doctor'=>'portal_doctor.php','recepcionista'=>'portal_recepcionista.php',default=>'index.php'};
}
function empleadoIniciar(array $cuenta): void {
    session_regenerate_id(true); $_SESSION=[];
    $_SESSION['rol']=$cuenta['rol'];
    $_SESSION['id_usuario']=(int)$cuenta['id_usuario'];
    $_SESSION['id_empleado']=(int)$cuenta['num_empleado'];
    $_SESSION['num_empleado']=(int)$cuenta['num_empleado'];
    $_SESSION['usuario_login']=$cuenta['nombre_usuario'];
    $_SESSION['nombre_empleado']=$cuenta['nombre'];
    if ($cuenta['rol']==='doctor') $_SESSION['cedula_profesional']=(int)$cuenta['cedula_profesional'];
    else $_SESSION['id_recepcionista']=(int)$cuenta['id_recepcionista'];
    $_SESSION['empleado_ultimo']=time();
    $_SESSION['empleado_csrf']=bin2hex(random_bytes(32));
    $_SESSION['medico_csrf']=bin2hex(random_bytes(32));
}
function empleadoBorrarSesion(): void {
    $_SESSION=[]; session_regenerate_id(true);
}
// Cada portal comprueba nuevamente identidad, rol y estatus en la BD.
function empleadoExigir(PDO $conn, string $rol): array {
    empleadoSesion();
    if (($_SESSION['rol']??'')!==$rol || empty($_SESSION['id_usuario'])) {
        header('Location: login_empleado.php'); exit;
    }
    if (!isset($_SESSION['empleado_ultimo']) || time()-(int)$_SESSION['empleado_ultimo']>1800) {
        empleadoBorrarSesion(); header('Location: login_empleado.php'); exit;
    }
    try { $cuenta=empleadoIdentidad($conn,'id_usuario',$_SESSION['id_usuario']); }
    catch(Throwable $e) { error_log($e->getMessage()); http_response_code(503); exit('No se pudo verificar la cuenta.'); }
    if (!$cuenta || $cuenta['rol']!==$rol) {
        empleadoBorrarSesion(); header('Location: login_empleado.php'); exit;
    }
    $_SESSION['empleado_ultimo']=time(); unset($cuenta['hash']); return $cuenta;
}
