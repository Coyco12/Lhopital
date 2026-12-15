<?php
// modulos/recepcionista.php
// Vista ligera de Recepción: alta/baja de empleados y accesos a Agendar cita, Cancelar cita y Farmacia

if (!defined('RECEPCION_PORTAL_AUTORIZADO')) {
    http_response_code(403);
    exit('Acceso directo no permitido.');
}

if (!function_exists('aUtf8')) {
    require_once __DIR__ . '/../helpers.php';
}
if (!function_exists('empleadoH')) {
    function empleadoH($val): string {
        return htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
    }
}

date_default_timezone_set('America/Mexico_City');

$csrfRecep = $_SESSION['empleado_csrf'] ?? '';
$erroresRecep = [];
$exitoRecep   = '';

$esqUsuario      = obtenerEsquemaTabla($conn, 'USUARIO') ?? [];
$esqEmpleado     = obtenerEsquemaTabla($conn, 'EMPLEADO') ?? [];
$esqDoctor       = obtenerEsquemaTabla($conn, 'DOCTOR') ?? [];
$esqRecep        = obtenerEsquemaTabla($conn, 'RECEPCIONISTA') ?? [];
$esqEspecialidad = obtenerEsquemaTabla($conn, 'ESPECIALIDAD') ?? [];
$esqConsultorio  = obtenerEsquemaTabla($conn, 'CONSULTORIO') ?? [];
$esqCita         = obtenerEsquemaTabla($conn, 'CITA') ?? [];

$colsUsuario      = array_column($esqUsuario, 'COLUMN_NAME');
$colsEmpleado     = array_column($esqEmpleado, 'COLUMN_NAME');
$colsDoctor       = array_column($esqDoctor, 'COLUMN_NAME');
$colsRecep        = array_column($esqRecep, 'COLUMN_NAME');
$colsEspecialidad = array_column($esqEspecialidad, 'COLUMN_NAME');
$colsConsultorio  = array_column($esqConsultorio, 'COLUMN_NAME');
$colsCita         = array_column($esqCita, 'COLUMN_NAME');

$colUsrId     = buscarColumna($colsUsuario, ['id_usuario', 'id']) ?? 'id_usuario';
$colUsrNick   = buscarColumna($colsUsuario, ['nombre_usuario', 'usuario']) ?? 'nombre_usuario';
$colUsrPass   = buscarColumna($colsUsuario, ['password', 'contraseña', 'contrasena']) ?? 'password';
$colUsrCurp   = buscarColumna($colsUsuario, ['curp']) ?? 'curp';
$colUsrCorreo = buscarColumna($colsUsuario, ['correo', 'email']) ?? 'correo';
$colUsrTel    = buscarColumna($colsUsuario, ['telefono', 'tel']) ?? 'telefono';
$colUsrEdad   = buscarColumna($colsUsuario, ['edad']) ?? 'edad';

$colEmpNum    = buscarColumna($colsEmpleado, ['num_empleado']) ?? 'num_empleado';
$colEmpUsrFk  = buscarColumna($colsEmpleado, ['id_usuario']);
$colEmpRfc    = buscarColumna($colsEmpleado, ['rfc']) ?? 'RFC';
$colEmpNom1   = buscarColumna($colsEmpleado, ['primer_nombre']) ?? 'primer_nombre';
$colEmpNom2   = buscarColumna($colsEmpleado, ['segundo_nombre']) ?? 'segundo_nombre';
$colEmpApPat  = buscarColumna($colsEmpleado, ['apellido_paterno']) ?? 'apellido_paterno';
$colEmpApMat  = buscarColumna($colsEmpleado, ['apellido_materno']) ?? 'apellido_materno';
$colEmpStatus = buscarColumna($colsEmpleado, ['status', 'estatus', 'estado', 'activo']) ?? 'status';
$colEmpSueldo = buscarColumna($colsEmpleado, ['sueldo']) ?? 'sueldo';

$colDocCedula = buscarColumna($colsDoctor, ['cedula_profesional', 'cedula']) ?? 'cedula_profesional';
$colDocEspFk  = buscarColumna($colsDoctor, ['id_especialidad', 'especialidad']) ?? 'id_especialidad';
$colDocCons   = buscarColumna($colsDoctor, ['num_consultorio', 'consultorio']) ?? 'num_consultorio';
$colDocEmpFk  = buscarColumna($colsDoctor, ['num_empleado']) ?? 'num_empleado';

$colRecepId    = buscarColumna($colsRecep, ['id_recepcionista']) ?? 'id_recepcionista';
$colRecepEmpFk = buscarColumna($colsRecep, ['num_empleado']) ?? 'num_empleado';

$colEspId     = buscarColumna($colsEspecialidad, ['id_especialidad', 'id']) ?? 'id_especialidad';
$colEspNombre = buscarColumna($colsEspecialidad, ['nombre_especialidad', 'nombre']) ?? 'nombre_especialidad';

$colConsNum    = buscarColumna($colsConsultorio, ['num_consultorio', 'consultorio', 'id']) ?? 'num_consultorio';
$colConsActivo = buscarColumna($colsConsultorio, ['activo', 'estatus', 'estado']);

$colDocCita     = buscarColumna($colsCita, ['cedula_profesional', 'cedula', 'doctor', 'medico']) ?? 'cedula_profesional';
$colEstatusCita = buscarColumna($colsCita, ['estatus_cita', 'estatus', 'estado']);

$tipoAltaSel = $_POST['tipo_empleado_alta'] ?? 'doctor';
$tipoBajaSel = $_POST['tipo_empleado_baja'] ?? 'doctor';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // 1. REGISTRAR EMPLEADO (DOCTOR o RECEPCIONISTA)
        if (isset($_POST['registrar_empleado'])) {
            $tipoAlta      = strtolower(trim($_POST['tipo_empleado_alta'] ?? ''));
            $nombreUsuario = trim($_POST['nombre_usuario'] ?? '');
            $passwordPlano = $_POST['password'] ?? '';
            $correoUsr     = trim($_POST['correo'] ?? '');
            $telefonoUsr   = trim($_POST['telefono'] ?? '');
            $curpUsr       = strtoupper(trim($_POST['curp'] ?? ''));
            $edadUsr       = trim($_POST['edad'] ?? '');

            $primerNombre  = trim($_POST['primer_nombre'] ?? '');
            $segundoNombre = trim($_POST['segundo_nombre'] ?? '');
            $apPaterno     = trim($_POST['apellido_paterno'] ?? '');
            $apMaterno     = trim($_POST['apellido_materno'] ?? '');
            $rfcEmp        = strtoupper(trim($_POST['rfc'] ?? ''));
            $sueldoEmp     = trim($_POST['sueldo'] ?? '0');

            $cedulaDoc = trim($_POST['cedula_profesional'] ?? '');
            $idEspDoc  = trim($_POST['id_especialidad'] ?? '');

            if (!in_array($tipoAlta, ['doctor', 'recepcionista'], true)) {
                $erroresRecep[] = 'Seleccione si el empleado es Doctor o Recepcionista.';
            }
            if ($primerNombre === '' || $apPaterno === '' || $rfcEmp === '') {
                $erroresRecep[] = 'Complete primer nombre, apellido paterno y RFC del empleado.';
            }
            if ($nombreUsuario === '' || strlen($passwordPlano) < 4 || !filter_var($correoUsr, FILTER_VALIDATE_EMAIL)) {
                $erroresRecep[] = 'Complete usuario, contraseña (mín. 4 caracteres) y correo válido.';
            }
            if ($curpUsr === '' || strlen($curpUsr) !== 18) {
                $erroresRecep[] = 'Ingrese una CURP válida de 18 caracteres.';
            }
            if ($edadUsr === '' || !ctype_digit($edadUsr) || (int)$edadUsr < 18 || (int)$edadUsr > 100) {
                $erroresRecep[] = 'Ingrese una edad válida (18 a 100 años).';
            }
            if (!is_numeric($sueldoEmp) || (float)$sueldoEmp < 0) {
                $erroresRecep[] = 'Ingrese un sueldo válido (0 o mayor).';
            }
            if ($tipoAlta === 'doctor') {
                if ($cedulaDoc === '' || !ctype_digit($cedulaDoc)) {
                    $erroresRecep[] = 'Para Doctor, ingrese una cédula profesional numérica válida.';
                }
                if ($idEspDoc === '' || !ctype_digit($idEspDoc)) {
                    $erroresRecep[] = 'Para Doctor, seleccione una especialidad.';
                }
            }

            if (empty($erroresRecep)) {
                $stmtDup = $conn->prepare("
                    SELECT COUNT(*) FROM USUARIO
                    WHERE [$colUsrNick] = :usr OR [$colUsrCorreo] = :correo OR [$colUsrCurp] = :curp
                ");
                $stmtDup->execute([
                    ':usr'    => $nombreUsuario,
                    ':correo' => $correoUsr,
                    ':curp'   => $curpUsr
                ]);
                if ((int)$stmtDup->fetchColumn() > 0) {
                    $erroresRecep[] = 'Ya existe un usuario con ese nombre de usuario, correo o CURP.';
                }
            }

            if (empty($erroresRecep) && $tipoAlta === 'doctor') {
                $stmtCed = $conn->prepare("SELECT COUNT(*) FROM DOCTOR WHERE [$colDocCedula] = :ced");
                $stmtCed->execute([':ced' => (int)$cedulaDoc]);
                if ((int)$stmtCed->fetchColumn() > 0) {
                    $erroresRecep[] = 'La cédula profesional #' . $cedulaDoc . ' ya está registrada.';
                }
            }

            $consultorioAsignado = null;
            if (empty($erroresRecep) && $tipoAlta === 'doctor') {
                if (empty($colsConsultorio)) {
                    $erroresRecep[] = 'No existe la tabla CONSULTORIO en la base de datos.';
                } else {
                    $filtroConsActivo = $colConsActivo
                        ? "WHERE UPPER(LTRIM(RTRIM(CAST([$colConsActivo] AS VARCHAR(20))))) IN ('1', 'ACTIVO', 'A', 'TRUE')"
                        : "";
                    $sqlLibre = "
                        SELECT TOP 1 [$colConsNum]
                        FROM CONSULTORIO c
                        $filtroConsActivo
                        " . ($filtroConsActivo ? "AND" : "WHERE") . " [$colConsNum] NOT IN (
                            SELECT d.[$colDocCons]
                            FROM DOCTOR d
                            INNER JOIN EMPLEADO e ON d.[$colDocEmpFk] = e.[$colEmpNum]
                            WHERE e.[$colEmpStatus] = 1 AND d.[$colDocCons] IS NOT NULL
                        )
                        ORDER BY NEWID()
                    ";
                    $consultorioAsignado = $conn->query($sqlLibre)->fetchColumn();
                    if ($consultorioAsignado === false || $consultorioAsignado === null) {
                        $consultorioAsignado = $conn->query("
                            SELECT TOP 1 [$colConsNum] FROM CONSULTORIO $filtroConsActivo ORDER BY NEWID()
                        ")->fetchColumn();
                    }
                    if ($consultorioAsignado === false || $consultorioAsignado === null) {
                        $erroresRecep[] = 'No hay consultorios registrados en dbo.CONSULTORIO para asignar al doctor.';
                    }
                }
            }

            if (empty($erroresRecep)) {
                $conn->beginTransaction();

                $usrEsIdentity = false;
                foreach ($esqUsuario as $m) {
                    if ($m['COLUMN_NAME'] === $colUsrId && (int)$m['IS_IDENTITY'] === 1) {
                        $usrEsIdentity = true;
                        break;
                    }
                }

                $uCols = []; $uVals = []; $uParams = []; $idUsrNuevo = null;
                if (!$usrEsIdentity) {
                    $idUsrNuevo = obtenerSiguienteId($conn, 'USUARIO', $colUsrId);
                    $uCols[] = "[$colUsrId]"; $uVals[] = ":id_usr"; $uParams[':id_usr'] = $idUsrNuevo;
                }
                $uCols[] = "[$colUsrNick]";   $uVals[] = ":nick";   $uParams[':nick']   = $nombreUsuario;
                $uCols[] = "[$colUsrPass]";   $uVals[] = ":pass";   $uParams[':pass']   = password_hash($passwordPlano, PASSWORD_BCRYPT);
                $uCols[] = "[$colUsrCorreo]"; $uVals[] = ":correo"; $uParams[':correo'] = $correoUsr;
                $uCols[] = "[$colUsrCurp]";   $uVals[] = ":curp";   $uParams[':curp']   = $curpUsr;
                $uCols[] = "[$colUsrEdad]";   $uVals[] = ":edad";   $uParams[':edad']   = (int)$edadUsr;
                $uCols[] = "[$colUsrTel]";    $uVals[] = ":tel";    $uParams[':tel']    = ($telefonoUsr !== '') ? $telefonoUsr : null;

                $conn->prepare("INSERT INTO USUARIO (" . implode(', ', $uCols) . ") VALUES (" . implode(', ', $uVals) . ")")
                     ->execute($uParams);

                if ($usrEsIdentity || !$idUsrNuevo) {
                    $idUsrNuevo = (int)obtenerUltimoIdTabla($conn, 'USUARIO', $colUsrId);
                }

                $empEsIdentity = false;
                foreach ($esqEmpleado as $m) {
                    if ($m['COLUMN_NAME'] === $colEmpNum && (int)$m['IS_IDENTITY'] === 1) {
                        $empEsIdentity = true;
                        break;
                    }
                }

                $eCols = []; $eVals = []; $eParams = []; $numEmpNuevo = null;
                if (!$empEsIdentity) {
                    $numEmpNuevo = obtenerSiguienteId($conn, 'EMPLEADO', $colEmpNum);
                    $eCols[] = "[$colEmpNum]"; $eVals[] = ":num_emp"; $eParams[':num_emp'] = $numEmpNuevo;
                }
                if ($colEmpUsrFk) {
                    $eCols[] = "[$colEmpUsrFk]"; $eVals[] = ":id_usr_fk"; $eParams[':id_usr_fk'] = $idUsrNuevo;
                }
                $eCols[] = "[$colEmpRfc]";    $eVals[] = ":rfc";    $eParams[':rfc']    = $rfcEmp;
                $eCols[] = "[$colEmpNom1]";   $eVals[] = ":nom1";   $eParams[':nom1']   = $primerNombre;
                $eCols[] = "[$colEmpNom2]";   $eVals[] = ":nom2";   $eParams[':nom2']   = ($segundoNombre !== '') ? $segundoNombre : null;
                $eCols[] = "[$colEmpApPat]";  $eVals[] = ":appat";  $eParams[':appat']  = $apPaterno;
                $eCols[] = "[$colEmpApMat]";  $eVals[] = ":apmat";  $eParams[':apmat']  = ($apMaterno !== '') ? $apMaterno : null;
                $eCols[] = "[$colEmpStatus]"; $eVals[] = "1";
                $eCols[] = "[$colEmpSueldo]"; $eVals[] = ":sueldo"; $eParams[':sueldo'] = (float)$sueldoEmp;

                $conn->prepare("INSERT INTO EMPLEADO (" . implode(', ', $eCols) . ") VALUES (" . implode(', ', $eVals) . ")")
                     ->execute($eParams);

                if ($empEsIdentity || !$numEmpNuevo) {
                    $numEmpNuevo = (int)obtenerUltimoIdTabla($conn, 'EMPLEADO', $colEmpNum);
                }

                if ($tipoAlta === 'doctor') {
                    $conn->prepare("
                        INSERT INTO DOCTOR ([$colDocCedula], [$colDocEspFk], [$colDocCons], [$colDocEmpFk])
                        VALUES (:ced, :esp, :cons, :emp)
                    ")->execute([
                        ':ced'  => (int)$cedulaDoc,
                        ':esp'  => (int)$idEspDoc,
                        ':cons' => (int)$consultorioAsignado,
                        ':emp'  => $numEmpNuevo
                    ]);
                    $exitoRecep = "Doctor registrado correctamente (Cédula #$cedulaDoc, Consultorio #$consultorioAsignado, Empleado #$numEmpNuevo).";
                } else {
                    $conn->prepare("INSERT INTO RECEPCIONISTA ([$colRecepEmpFk]) VALUES (:emp)")
                         ->execute([':emp' => $numEmpNuevo]);
                    $idRecepNuevo = obtenerUltimoIdTabla($conn, 'RECEPCIONISTA', $colRecepId);
                    $exitoRecep = "Recepcionista registrada correctamente (ID Recepcionista #$idRecepNuevo, Empleado #$numEmpNuevo).";
                }

                $conn->commit();
            }
        }

        // 2. DAR DE BAJA EMPLEADO (BAJA LÓGICA)
        if (isset($_POST['dar_baja_empleado'])) {
            $tipoBaja = strtolower(trim($_POST['tipo_empleado_baja'] ?? ''));

            if ($tipoBaja === 'recepcionista') {
                $idRecepBaja = trim($_POST['id_recepcionista_baja'] ?? '');
                if ($idRecepBaja === '' || !ctype_digit($idRecepBaja)) {
                    $erroresRecep[] = 'Ingrese o seleccione un ID de recepcionista válido.';
                } else {
                    $stmtR = $conn->prepare("
                        SELECT [$colRecepId] AS id_recep, [$colRecepEmpFk] AS num_emp
                        FROM RECEPCIONISTA WHERE [$colRecepId] = :id_recep
                    ");
                    $stmtR->execute([':id_recep' => (int)$idRecepBaja]);
                    $rowRecep = $stmtR->fetch();

                    if (!$rowRecep) {
                        $erroresRecep[] = "No existe una recepcionista con ID #$idRecepBaja.";
                    } else {
                        $conn->beginTransaction();
                        $conn->prepare("UPDATE EMPLEADO SET [$colEmpStatus] = 0 WHERE [$colEmpNum] = :num_emp")
                             ->execute([':num_emp' => (int)$rowRecep['num_emp']]);
                        $conn->commit();
                        $exitoRecep = "Baja lógica aplicada a Recepcionista ID #$idRecepBaja (Empleado #" . $rowRecep['num_emp'] . ").";
                    }
                }
            } elseif ($tipoBaja === 'doctor') {
                $cedulaBaja = trim($_POST['cedula_doctor_baja'] ?? '');
                if ($cedulaBaja === '' || !ctype_digit($cedulaBaja)) {
                    $erroresRecep[] = 'Ingrese o seleccione una cédula profesional válida.';
                } else {
                    $stmtD = $conn->prepare("
                        SELECT [$colDocCedula] AS cedula, [$colDocEmpFk] AS num_emp
                        FROM DOCTOR WHERE [$colDocCedula] = :ced
                    ");
                    $stmtD->execute([':ced' => (int)$cedulaBaja]);
                    $rowDoc = $stmtD->fetch();

                    if (!$rowDoc) {
                        $erroresRecep[] = "No existe un doctor con cédula profesional #$cedulaBaja.";
                    } else {
                        $stmtCitas = $conn->prepare("
                            SELECT COUNT(*) FROM CITA
                            WHERE [$colDocCita] = :ced
                              AND [$colEstatusCita] NOT IN ('Cancelada', 'Cancelada paciente', 'Cancelada doctor', 'Cancelada falta de pago', 'Atendida', 'No acudió')
                        ");
                        $stmtCitas->execute([':ced' => (int)$cedulaBaja]);
                        $citasPend = (int)$stmtCitas->fetchColumn();

                        if ($citasPend > 0) {
                            $erroresRecep[] = "No se puede dar de baja al doctor con cédula #$cedulaBaja porque tiene $citasPend cita(s) activa(s).";
                        } else {
                            $conn->beginTransaction();
                            $conn->prepare("UPDATE EMPLEADO SET [$colEmpStatus] = 0 WHERE [$colEmpNum] = :num_emp")
                                 ->execute([':num_emp' => (int)$rowDoc['num_emp']]);
                            $conn->commit();
                            $exitoRecep = "Baja lógica aplicada al Doctor con cédula #$cedulaBaja (Empleado #" . $rowDoc['num_emp'] . ").";
                        }
                    }
                }
            } else {
                $erroresRecep[] = 'Seleccione si desea dar de baja a un Doctor o Recepcionista.';
            }
        }
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        $erroresRecep[] = 'Error en SQL Server: ' . $e->getMessage();
    }
}

$especialidades = $conn->query("
    SELECT [$colEspId] AS id_especialidad, [$colEspNombre] AS nombre_especialidad
    FROM ESPECIALIDAD
    ORDER BY [$colEspNombre]
")->fetchAll();

$exprNombreEmp = construirExpresionNombre($colsEmpleado, 'e', $colEmpNum);

$doctoresActivos = $conn->query("
    SELECT d.[$colDocCedula] AS cedula_profesional,
           d.[$colDocEmpFk] AS num_empleado,
           d.[$colDocCons] AS num_consultorio,
           $exprNombreEmp AS nombre_completo,
           esp.[$colEspNombre] AS especialidad
    FROM DOCTOR d
    INNER JOIN EMPLEADO e ON d.[$colDocEmpFk] = e.[$colEmpNum]
    INNER JOIN ESPECIALIDAD esp ON d.[$colDocEspFk] = esp.[$colEspId]
    WHERE e.[$colEmpStatus] = 1
    ORDER BY d.[$colDocCedula]
")->fetchAll();

$recepcionistasActivas = $conn->query("
    SELECT r.[$colRecepId] AS id_recepcionista,
           r.[$colRecepEmpFk] AS num_empleado,
           $exprNombreEmp AS nombre_completo
    FROM RECEPCIONISTA r
    INNER JOIN EMPLEADO e ON r.[$colRecepEmpFk] = e.[$colEmpNum]
    WHERE e.[$colEmpStatus] = 1
    ORDER BY r.[$colRecepId]
")->fetchAll();

$nombreSesionRecep = aUtf8((string)($identidadRecepcion['nombre'] ?? ($_SESSION['empleado_usuario'] ?? 'Recepcionista')));
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Portal Recepcionista — LHOPITAL</title>
    <link rel="stylesheet" href="estilos.css">
    <style>
        .accesos-recep {
            max-width: 1020px;
            margin: 1.25rem auto 0;
            padding: 0 1rem;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 0.85rem;
        }
        .btn-acceso-modulo {
            display: block;
            text-align: center;
            text-decoration: none;
            background: #0b5ed7;
            color: #fff;
            font-weight: 600;
            padding: 0.85rem 1rem;
            border-radius: 8px;
        }
        .btn-acceso-modulo:hover {
            background: #094db1;
        }
    </style>
</head>
<body>

<header>
    <h1>Hospital LHOPITAL — Portal Recepcionista</h1>
    <p>Sesión activa: <strong><?= empleadoH($nombreSesionRecep) ?></strong> · <a href="logout.php">Cerrar sesión</a></p>
</header>

<!-- 3 Accesos a otros módulos -->
<nav class="accesos-recep" aria-label="Accesos rápidos de recepción">
    <a href="recepcion_agendar_cita.php" class="btn-acceso-modulo">Agendar cita</a>
    <a href="recepcion_cancelar_cita.php" class="btn-acceso-modulo">Cancelar cita</a>
    <a href="farmacia_ticket.php" class="btn-acceso-modulo">Farmacia</a>
    <a href="recepcion_inventario_medicamentos.php" class="btn-acceso-modulo">Inventario / Medicamentos</a>
</nav>

<div class="container">
    <!-- Registrar Empleado -->
    <div class="card">
        <h2>Registrar Empleado</h2>

        <?php if (!empty($exitoRecep)): ?>
            <div class="alert alert-success">
                <?= empleadoH(aUtf8($exitoRecep)) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($erroresRecep)): ?>
            <div class="alert alert-error">
                <strong>Revisa lo siguiente:</strong>
                <ul>
                    <?php foreach ($erroresRecep as $err): ?>
                        <li><?= empleadoH(aUtf8($err)) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="POST" action="portal_recepcionista.php">
            <input type="hidden" name="csrf_recepcion" value="<?= empleadoH($csrfRecep) ?>">

            <div class="form-group">
                <label for="tipo_empleado_alta">Tipo de Empleado *</label>
                <select name="tipo_empleado_alta" id="tipo_empleado_alta" onchange="toggleCamposAlta()" required>
                    <option value="doctor" <?= ($tipoAltaSel === 'doctor') ? 'selected' : '' ?>>Doctor</option>
                    <option value="recepcionista" <?= ($tipoAltaSel === 'recepcionista') ? 'selected' : '' ?>>Recepcionista</option>
                </select>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
                <div class="form-group">
                    <label for="primer_nombre">Primer Nombre *</label>
                    <input type="text" name="primer_nombre" id="primer_nombre" required>
                </div>
                <div class="form-group">
                    <label for="segundo_nombre">Segundo Nombre</label>
                    <input type="text" name="segundo_nombre" id="segundo_nombre">
                </div>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
                <div class="form-group">
                    <label for="apellido_paterno">Apellido Paterno *</label>
                    <input type="text" name="apellido_paterno" id="apellido_paterno" required>
                </div>
                <div class="form-group">
                    <label for="apellido_materno">Apellido Materno</label>
                    <input type="text" name="apellido_materno" id="apellido_materno">
                </div>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr 0.7fr; gap:0.75rem;">
                <div class="form-group">
                    <label for="curp">CURP *</label>
                    <input type="text" name="curp" id="curp" maxlength="18" style="text-transform:uppercase;" required>
                </div>
                <div class="form-group">
                    <label for="rfc">RFC *</label>
                    <input type="text" name="rfc" id="rfc" maxlength="13" style="text-transform:uppercase;" required>
                </div>
                <div class="form-group">
                    <label for="edad">Edad *</label>
                    <input type="number" name="edad" id="edad" min="18" max="100" required>
                </div>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
                <div class="form-group">
                    <label for="correo">Correo Electrónico *</label>
                    <input type="email" name="correo" id="correo" required>
                </div>
                <div class="form-group">
                    <label for="telefono">Teléfono</label>
                    <input type="text" name="telefono" id="telefono" maxlength="15">
                </div>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:0.75rem;">
                <div class="form-group">
                    <label for="nombre_usuario">Usuario *</label>
                    <input type="text" name="nombre_usuario" id="nombre_usuario" required>
                </div>
                <div class="form-group">
                    <label for="password">Contraseña *</label>
                    <input type="password" name="password" id="password" required>
                </div>
                <div class="form-group">
                    <label for="sueldo">Sueldo *</label>
                    <input type="number" step="0.01" min="0" name="sueldo" id="sueldo" value="0" required>
                </div>
            </div>

            <div id="camposDoctor" class="horario-box" style="margin-bottom:1rem;">
                <strong>Datos de Doctor</strong>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem; margin-top:0.6rem;">
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="cedula_profesional_alta">Cédula Profesional *</label>
                        <input type="number" name="cedula_profesional" id="cedula_profesional_alta">
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label for="id_especialidad">Especialidad *</label>
                        <select name="id_especialidad" id="id_especialidad">
                            <option value="">-- Seleccione --</option>
                            <?php foreach ($especialidades as $esp): ?>
                                <option value="<?= empleadoH((string)$esp['id_especialidad']) ?>">
                                    <?= empleadoH(aUtf8($esp['nombre_especialidad'])) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
            </div>

            <button type="submit" name="registrar_empleado" style="background-color:#10b981;">Registrar Empleado</button>
        </form>
    </div>

    <!-- Dar de Baja Empleado -->
    <div class="card" style="align-self:flex-start;">
        <h2>Dar de Baja Empleado</h2>

        <form method="POST" action="portal_recepcionista.php"
              onsubmit="return confirm('¿Aplicar baja lógica a este empleado?');">
            <input type="hidden" name="csrf_recepcion" value="<?= empleadoH($csrfRecep) ?>">

            <div class="form-group">
                <label for="tipo_empleado_baja">Tipo de Empleado *</label>
                <select name="tipo_empleado_baja" id="tipo_empleado_baja" onchange="toggleCamposBaja()" required>
                    <option value="doctor" <?= ($tipoBajaSel === 'doctor') ? 'selected' : '' ?>>Doctor</option>
                    <option value="recepcionista" <?= ($tipoBajaSel === 'recepcionista') ? 'selected' : '' ?>>Recepcionista</option>
                </select>
            </div>

            <div id="campoBajaDoctor" class="form-group">
                <label for="cedula_doctor_baja">Cédula Profesional del Doctor *</label>
                <input type="number" name="cedula_doctor_baja" id="cedula_doctor_baja"
                       list="listaCedulasDoctores" placeholder="Ej. 1001 o seleccione">
                <datalist id="listaCedulasDoctores">
                    <?php foreach ($doctoresActivos as $doc): ?>
                        <option value="<?= empleadoH((string)$doc['cedula_profesional']) ?>">
                            <?= empleadoH(aUtf8($doc['nombre_completo'])) ?> (<?= empleadoH(aUtf8($doc['especialidad'])) ?> · Cons. <?= empleadoH((string)$doc['num_consultorio']) ?>)
                        </option>
                    <?php endforeach; ?>
                </datalist>
            </div>

            <div id="campoBajaRecepcionista" class="form-group" style="display:none;">
                <label for="id_recepcionista_baja">ID Recepcionista *</label>
                <input type="number" name="id_recepcionista_baja" id="id_recepcionista_baja"
                       list="listaIdsRecepcionistas" placeholder="Ej. 1 o seleccione">
                <datalist id="listaIdsRecepcionistas">
                    <?php foreach ($recepcionistasActivas as $rec): ?>
                        <option value="<?= empleadoH((string)$rec['id_recepcionista']) ?>">
                            <?= empleadoH(aUtf8($rec['nombre_completo'])) ?> (Emp. #<?= empleadoH((string)$rec['num_empleado']) ?>)
                        </option>
                    <?php endforeach; ?>
                </datalist>
            </div>

            <button type="submit" name="dar_baja_empleado" style="background-color:#ef4444;">Dar de Baja Empleado</button>
        </form>
    </div>
</div>

<script>
function toggleCamposAlta() {
    const tipo = document.getElementById('tipo_empleado_alta')?.value || 'doctor';
    const boxDoc = document.getElementById('camposDoctor');
    const ced = document.getElementById('cedula_profesional_alta');
    const esp = document.getElementById('id_especialidad');
    const esDoctor = (tipo === 'doctor');
    if (boxDoc) boxDoc.style.display = esDoctor ? 'block' : 'none';
    if (ced) ced.required = esDoctor;
    if (esp) esp.required = esDoctor;
}

function toggleCamposBaja() {
    const tipo = document.getElementById('tipo_empleado_baja')?.value || 'doctor';
    const divDoc = document.getElementById('campoBajaDoctor');
    const divRec = document.getElementById('campoBajaRecepcionista');
    const inpCed = document.getElementById('cedula_doctor_baja');
    const inpRec = document.getElementById('id_recepcionista_baja');
    const esDoctor = (tipo === 'doctor');
    if (divDoc) divDoc.style.display = esDoctor ? 'block' : 'none';
    if (divRec) divRec.style.display = esDoctor ? 'none' : 'block';
    if (inpCed) inpCed.required = esDoctor;
    if (inpRec) inpRec.required = !esDoctor;
}

document.addEventListener('DOMContentLoaded', () => {
    toggleCamposAlta();
    toggleCamposBaja();
});
</script>

</body>
</html>