<?php
// login_paciente.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/helpers.php';
date_default_timezone_set('America/Mexico_City');

// Si ya hay un paciente autenticado, pasar directo a portal_paciente.php
if (!empty($_SESSION['id_paciente']) && ($_SESSION['rol'] ?? '') === 'paciente') {
    header('Location: portal_paciente.php');
    exit;
}

$esqUsuario  = obtenerEsquemaTabla($conn, 'USUARIO');
$esqPaciente = obtenerEsquemaTabla($conn, 'PACIENTE');

$colsUsuario  = array_column($esqUsuario, 'COLUMN_NAME');
$colsPaciente = array_column($esqPaciente, 'COLUMN_NAME');

$colUsrId     = buscarColumna($colsUsuario, ['id_usuario', 'id']) ?? 'id_usuario';
$colUsrNick   = buscarColumna($colsUsuario, ['nombre_usuario', 'usuario', 'username']);
$colUsrPass   = buscarColumna($colsUsuario, ['password', 'hash', 'clave']);
$colUsrCorreo = buscarColumna($colsUsuario, ['correo', 'email']);

$colPacId     = buscarColumna($colsPaciente, ['id_paciente', 'id']) ?? 'id_paciente';
$colPacUsrFk  = buscarColumna($colsPaciente, ['id_usuario', 'usuario']);
$colPacNombre = buscarColumna($colsPaciente, ['nombre'], 'apellido') ?? 'nombre_paciente';
$colPacApPat  = buscarColumna($colsPaciente, ['paterno', 'apellido']) ?? 'apellido_paterno';

$errorLogin = '';
$identificadorVal = trim($_POST['identificador'] ?? '');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login_paciente'])) {
    $claveIngresada = $_POST['password'] ?? '';
    var_dump($identificadorVal, $claveIngresada); // Debugging line to check values
    if ($identificadorVal === '' || $claveIngresada === '') {
        $errorLogin = 'Ingrese su usuario o correo electrónico y su contraseña.';
    } elseif (!$colUsrPass) {
        $errorLogin = 'No se encontró una columna de contraseña en la tabla USUARIO.';
    } else {
        $condiciones = [];
        $params = [];

        if ($colUsrNick) {
            $condiciones[] = "[$colUsrNick] = :nick";
            $params[':nick'] = $identificadorVal;
        }
        if ($colUsrCorreo) {
            $condiciones[] = "[$colUsrCorreo] = :correo";
            $params[':correo'] = $identificadorVal;
        }

        if (empty($condiciones)) {
            $errorLogin = 'No se encontraron columnas de usuario o correo en USUARIO.';
        } else {
            $whereSql = implode(' OR ', $condiciones);
            $stmtUsr = $conn->prepare("SELECT TOP 1 * FROM USUARIO WHERE ($whereSql)");
            $stmtUsr->execute($params);
            $usuarioRow = $stmtUsr->fetch(PDO::FETCH_ASSOC);

            $hashGuardado = $usuarioRow[$colUsrPass] ?? null;

            if ($usuarioRow && is_string($hashGuardado) && password_verify($claveIngresada, $hashGuardado)) {
                $idUsuario = $usuarioRow[$colUsrId] ?? null;

                // Verificar que este usuario corresponda a un PACIENTE
                $pacienteRow = null;
                if ($colPacUsrFk && $idUsuario !== null) {
                    $exprNombrePac = construirExpresionNombre($colsPaciente, 'p', $colPacId);
                    $stmtPac = $conn->prepare("
                        SELECT TOP 1 p.[$colPacId] AS id_paciente,
                               $exprNombrePac AS nombre_paciente
                        FROM PACIENTE p
                        WHERE p.[$colPacUsrFk] = :id_usuario
                    ");
                    $stmtPac->execute([':id_usuario' => $idUsuario]);
                    $pacienteRow = $stmtPac->fetch(PDO::FETCH_ASSOC);
                }

                if (!$pacienteRow) {
                    $errorLogin = 'Esta cuenta no está registrada como paciente.';
                } else {
                    session_regenerate_id(true);
                    $_SESSION['rol']             = 'paciente';
                    $_SESSION['id_usuario']      = $idUsuario;
                    $_SESSION['id_paciente']     = $pacienteRow['id_paciente'];
                    $_SESSION['nombre_paciente'] = aUtf8($pacienteRow['nombre_paciente'] ?? $identificadorVal);
                    $_SESSION['usuario_login']   = aUtf8($identificadorVal);

                    header('Location: portal_paciente.php');
                    exit;
                }
            } else {
                $errorLogin = 'Usuario/correo o contraseña incorrectos.';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login de Paciente - Sistema de Gestión Clínica</title>
    <link rel="stylesheet" href="estilos.css">
</head>
<body>

<header>
    <h1>Sistema de Gestión Clínica</h1>
    <p>Acceso de Pacientes</p>
</header>

<div style="max-width: 460px; margin: 2.5rem auto; padding: 0 1.25rem;">
    <div class="card">
        <h2>Iniciar Sesión (Paciente)</h2>

        <?php if (!empty($errorLogin)): ?>
            <div class="alert alert-error">
                <?= htmlspecialchars(aUtf8($errorLogin)) ?>
            </div>
        <?php endif; ?>
        <form method="POST" action="login_paciente.php">
            <div class="form-group">
                <label for="identificador">Usuario o Correo Electrónico *</label>
                <input type="text" name="identificador" id="identificador"
                       value="<?= htmlspecialchars(aUtf8($identificadorVal)) ?>"
                       placeholder="Ej. alex_m o paciente@correo.com" required>
            </div>

            <div class="form-group">
                <label for="contrasena">Contraseña *</label>
                <input type="password" name="contrasena" id="contrasena"
                       placeholder="Ingrese su contraseña" required>
            </div>

            <button type="submit" name="login_paciente">Entrar como Paciente</button>
        </form>

        <!-- Texto con enlace hacia registro_paciente.php -->
        <p style="margin-top: 1rem; text-align: center; font-size: 0.9rem;">
            ¿Aún no tienes cuenta? <a href="formulario_registro_pacientes.php" style="font-weight: 600;">Crea tu cuenta de paciente aquí</a>
        </p>

           <p style="text-align: center; margin-top: 0.75rem;">
           <a href="index.php">← Volver al inicio</a>
        </p>
    </div>
</div>

</body>
</html>