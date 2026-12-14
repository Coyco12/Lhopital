<?php
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/helpers.php';
// registro_paciente.php - Auto-registro exclusivo para pacientes
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/helpers.php';
date_default_timezone_set('America/Mexico_City');

// Si ya inició sesión como paciente, llevarlo a su portal
$rolActual = strtolower(trim((string)($_SESSION['rol'] ?? '')));
if (!empty($_SESSION['id_paciente']) && $rolActual === 'paciente') {
    header('Location: portal_paciente.php');
    exit;
}

$esqUsuario  = obtenerEsquemaTabla($conn, 'USUARIO');
$esqPaciente = obtenerEsquemaTabla($conn, 'PACIENTE');

$colsUsuario  = array_column($esqUsuario, 'COLUMN_NAME');
$colsPaciente = array_column($esqPaciente, 'COLUMN_NAME');

$colUsrId     = buscarColumna($colsUsuario, ['id_usuario', 'id']) ?? 'id_usuario';
$colUsrNick   = buscarColumna($colsUsuario, ['nombre_usuario', 'usuario', 'username']);
$colUsrPass   = buscarColumna($colsUsuario, ['hash', 'password', 'clave']);
$colUsrCurp   = buscarColumna($colsUsuario, ['curp']);
$colUsrCorreo = buscarColumna($colsUsuario, ['correo', 'email']);
$colUsrTel    = buscarColumna($colsUsuario, ['telefono', 'tel', 'celular']);
$colUsrFnac   = buscarColumna($colsUsuario, ['nacimiento', 'fecha']);
$colUsrEdad   = buscarColumna($colsUsuario, ['edad']);

$colPacId     = buscarColumna($colsPaciente, ['id_paciente', 'id']) ?? 'id_paciente';
$colPacUsrFk  = buscarColumna($colsPaciente, ['id_usuario', 'usuario']);
$colPacNombre = buscarColumna($colsPaciente, ['nombre'], 'apellido') ?? 'nombre_paciente';
$colPacApPat  = buscarColumna($colsPaciente, ['paterno', 'apellido']) ?? 'apellido_paterno_paciente';
$colPacApMat  = buscarColumna($colsPaciente, ['materno']);
$colPacCurp   = buscarColumna($colsPaciente, ['curp']);
$colPacTel    = buscarColumna($colsPaciente, ['telefono', 'tel']);
$colPacGenero = buscarColumna($colsPaciente, ['genero', 'sexo']);
$colPacCorreo = buscarColumna($colsPaciente, ['correo', 'correo_electronico', 'email']);
$colPacFnac   = buscarColumna($colsPaciente, ['nacimiento', 'fecha']);
$colPacEdad   = buscarColumna($colsPaciente, ['edad']);

require_once __DIR__ . '/modulos/registrar_paciente.php';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Registro de Paciente — Hospital LHOPITAL</title>
    <link rel="stylesheet" href="estilos.css">
</head>
<body>

<header>
    <h1>Hospital LHOPITAL</h1>
    <p>Registro de Nuevo Paciente</p>
</header>

<div style="max-width: 620px; margin: 2rem auto; padding: 0 1.25rem;">
    <div class="card">
        <h2>Crear Cuenta de Paciente</h2>

        <?php if (!empty($exitoPac)): ?>
            <div class="alert alert-success">
                <?= htmlspecialchars(aUtf8($exitoPac)) ?><br>
                <a href="login_paciente.php" style="font-weight: 600;">Ir a iniciar sesión &rarr;</a>
            </div>
        <?php endif; ?>

        <?php if (!empty($erroresPac)): ?>
            <div class="alert alert-error">
                <strong>No se pudo completar el registro:</strong>
                <ul>
                    <?php foreach ($erroresPac as $err): ?>
                        <li><?= htmlspecialchars(aUtf8($err)) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="POST" action="formulario_registro_pacientes.php">
            <div class="form-group">
                <label for="nombre_paciente">Nombre(s) *</label>
                <input type="text" name="nombre_paciente" id="nombre_paciente"
                       value="<?= htmlspecialchars(aUtf8($pac_nombre_val)) ?>" placeholder="Ej. Alexander" required>
            </div>

            <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                <div class="form-group">
                    <label for="apellido_paterno">Apellido Paterno *</label>
                    <input type="text" name="apellido_paterno" id="apellido_paterno"
                           value="<?= htmlspecialchars(aUtf8($pac_ap_pat_val)) ?>" placeholder="Ej. Moreno" required>
                </div>
                <div class="form-group">
                    <label for="apellido_materno">Apellido Materno</label>
                    <input type="text" name="apellido_materno" id="apellido_materno"
                           value="<?= htmlspecialchars(aUtf8($pac_ap_mat_val)) ?>" placeholder="Ej. Miranda">
                </div>
            </div>

            <div style="display:grid; grid-template-columns: 1.2fr 0.7fr 1fr; gap: 0.75rem; align-items: end;">
                <div class="form-group">
                    <label for="fecha_nacimiento">Fecha de Nacimiento *</label>
                    <input type="date" name="fecha_nacimiento" id="fecha_nacimiento"
                     max="<?= date('Y-m-d') ?>"
                    value="<?= htmlspecialchars(aUtf8($pac_fnac_val)) ?>"
                    onchange="calcularEdadCliente()" required>
            </div>

            <div class="form-group">
                <label>Edad</label>
                <div id="edadTexto"
                style="padding: 0.65rem 0.75rem; border: 1px solid var(--border, #d0d7de); border-radius: 6px; background-color: #f8fafc; font-weight: 600; min-height: 42px; display: flex; align-items: center;">
                <?= ($pac_edad_val !== '') ? htmlspecialchars(aUtf8($pac_edad_val)) . ((int)$pac_edad_val === 1 ? ' año' : ' años') : '—' ?>
            </div>
                <input type="hidden" name="edad" id="edad" value="<?= htmlspecialchars(aUtf8($pac_edad_val)) ?>">
            </div>

            <div class="form-group">
                <label for="genero">Género *</label>
                <select name="genero" id="genero" required>
                <option value="">Seleccionar</option>
                <option value="F" <?= (($_POST['genero'] ?? '') === 'F') ? 'selected' : '' ?>>Femenino (F)</option>
                <option value="M" <?= (($_POST['genero'] ?? '') === 'M') ? 'selected' : '' ?>>Masculino (M)</option>
                </select>
            </div>
        </div>

            <div class="form-group">
                <label for="curp">CURP (18 caracteres)</label>
                <input type="text" name="curp" id="curp" maxlength="18" style="text-transform:uppercase;"
                       value="<?= htmlspecialchars(aUtf8($pac_curp_val)) ?>" placeholder="XXXX000000XXXXXX00">
            </div>

            <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                <div class="form-group">
                    <label for="correo">Correo Electrónico *</label>
                    <input type="email" name="correo" id="correo"
                           value="<?= htmlspecialchars(aUtf8($pac_correo_val)) ?>" placeholder="paciente@correo.com" required>
                </div>
                <div class="form-group">
                    <label for="telefono">Teléfono</label>
                    <input type="text" name="telefono" id="telefono" maxlength="15"
                           value="<?= htmlspecialchars(aUtf8($pac_telefono_val)) ?>" placeholder="5512345678">
                </div>
            </div>

            <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                <div class="form-group">
                    <label for="nombre_usuario">Usuario de Acceso *</label>
                    <input type="text" name="nombre_usuario" id="nombre_usuario"
                           value="<?= htmlspecialchars(aUtf8($pac_usuario_val)) ?>" placeholder="Ej. alex_m" required>
                </div>
                <div class="form-group">
                    <label for="password">Contraseña *</label>
                    <input type="password" name="password" id="password"
                           placeholder="Mínimo 6 caracteres" required>
                </div>
            </div>

            <button type="submit" name="registrar_paciente" style="background-color: #10b981;">Crear Cuenta de Paciente</button>
        </form>

        <p style="margin-top: 1rem; text-align: center; font-size: 0.9rem;">
            ¿Ya tienes cuenta? <a href="login_paciente.php">Inicia sesión aquí</a> ·
            <a href="index.php">Volver al inicio</a>
        </p>
    </div>
</div>

<script>
function calcularEdadCliente() {
    const fnac = document.getElementById('fecha_nacimiento').value;
    const inputEdad = document.getElementById('edad');
    const textoEdad = document.getElementById('edadTexto');

    if (!fnac) {
        if (inputEdad) inputEdad.value = '';
        if (textoEdad) textoEdad.textContent = '—';
        return;
    }

    const hoy = new Date();
    const nac = new Date(fnac + 'T00:00:00');
    let edad = hoy.getFullYear() - nac.getFullYear();
    const mes = hoy.getMonth() - nac.getMonth();
    if (mes < 0 || (mes === 0 && hoy.getDate() < nac.getDate())) {
        edad--;
    }

    if (edad >= 0) {
        if (inputEdad) inputEdad.value = edad;
        if (textoEdad) textoEdad.textContent = edad + (edad === 1 ? ' año' : ' años');
    }
}
</script>

</body>
</html>