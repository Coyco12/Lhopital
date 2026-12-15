<?php
// modulos/recepcionista.php
// Vista y lógica completa del portal de recepcionista (cargado desde portal_recepcionista.php)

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
$erroresCitaR = [];
$exitoCitaR   = '';
$erroresCita  = [];
$exitoCita    = '';

// Inspección de esquema de tablas en LHOPITAL
$esqUsuario       = obtenerEsquemaTabla($conn, 'USUARIO');
$esqEmpleado      = obtenerEsquemaTabla($conn, 'EMPLEADO');
$esqDoctor        = obtenerEsquemaTabla($conn, 'DOCTOR');
$esqRecep         = obtenerEsquemaTabla($conn, 'RECEPCIONISTA');
$esqEspecialidad  = obtenerEsquemaTabla($conn, 'ESPECIALIDAD');
$esqConsultorio   = obtenerEsquemaTabla($conn, 'CONSULTORIO');
$esqCita          = obtenerEsquemaTabla($conn, 'CITA');
$esqPaciente      = obtenerEsquemaTabla($conn, 'PACIENTE');
$esqHorario       = obtenerEsquemaTabla($conn, 'HORARIO');
$esqPagoCita      = obtenerEsquemaTabla($conn, 'PAGO_CITA');
$esqCitaCancelada = obtenerEsquemaTabla($conn, 'CITA_CANCELADA');

$colsUsuario       = array_column($esqUsuario, 'COLUMN_NAME');
$colsEmpleado      = array_column($esqEmpleado, 'COLUMN_NAME');
$colsDoctor        = array_column($esqDoctor, 'COLUMN_NAME');
$colsRecep         = array_column($esqRecep, 'COLUMN_NAME');
$colsEspecialidad  = array_column($esqEspecialidad, 'COLUMN_NAME');
$colsConsultorio   = array_column($esqConsultorio, 'COLUMN_NAME');
$colsCita          = array_column($esqCita, 'COLUMN_NAME');
$colsPaciente      = array_column($esqPaciente, 'COLUMN_NAME');
$colsHorario       = array_column($esqHorario, 'COLUMN_NAME');
$colsPagoCita      = array_column($esqPagoCita, 'COLUMN_NAME');
$colsCitaCancelada = array_column($esqCitaCancelada, 'COLUMN_NAME');

// Columnas USUARIO
$colUsrId     = buscarColumna($colsUsuario, ['id_usuario', 'id']) ?? 'id_usuario';
$colUsrNick   = buscarColumna($colsUsuario, ['nombre_usuario', 'usuario']) ?? 'nombre_usuario';
$colUsrPass   = buscarColumna($colsUsuario, ['password', 'contraseña', 'contrasena']) ?? 'password';
$colUsrCurp   = buscarColumna($colsUsuario, ['curp']) ?? 'curp';
$colUsrCorreo = buscarColumna($colsUsuario, ['correo', 'email']) ?? 'correo';
$colUsrTel    = buscarColumna($colsUsuario, ['telefono', 'tel']) ?? 'telefono';
$colUsrEdad   = buscarColumna($colsUsuario, ['edad']) ?? 'edad';

// Columnas EMPLEADO
$colEmpNum     = buscarColumna($colsEmpleado, ['num_empleado']) ?? 'num_empleado';
$colEmpUsrFk   = buscarColumna($colsEmpleado, ['id_usuario']);
$colEmpRfc     = buscarColumna($colsEmpleado, ['rfc']) ?? 'RFC';
$colEmpNom1    = buscarColumna($colsEmpleado, ['primer_nombre']) ?? 'primer_nombre';
$colEmpNom2    = buscarColumna($colsEmpleado, ['segundo_nombre']) ?? 'segundo_nombre';
$colEmpApPat   = buscarColumna($colsEmpleado, ['apellido_paterno']) ?? 'apellido_paterno';
$colEmpApMat   = buscarColumna($colsEmpleado, ['apellido_materno']) ?? 'apellido_materno';
$colEmpStatus  = buscarColumna($colsEmpleado, ['status', 'estatus', 'estado', 'activo']) ?? 'status';
$colEstatusEmp = $colEmpStatus;
$colEmpSueldo  = buscarColumna($colsEmpleado, ['sueldo']) ?? 'sueldo';

// Columnas DOCTOR / RECEPCIONISTA / ESPECIALIDAD / CONSULTORIO
$colDocCedula = buscarColumna($colsDoctor, ['cedula_profesional', 'cedula']) ?? 'cedula_profesional';
$colDocEspFk  = buscarColumna($colsDoctor, ['id_especialidad', 'especialidad']) ?? 'id_especialidad';
$colDocCons   = buscarColumna($colsDoctor, ['num_consultorio', 'consultorio']) ?? 'num_consultorio';
$colDocEmpFk  = buscarColumna($colsDoctor, ['num_empleado']) ?? 'num_empleado';

$colRecepId    = buscarColumna($colsRecep, ['id_recepcionista']) ?? 'id_recepcionista';
$colRecepEmpFk = buscarColumna($colsRecep, ['num_empleado']) ?? 'num_empleado';

$colEspId     = buscarColumna($colsEspecialidad, ['id_especialidad', 'id']) ?? 'id_especialidad';
$colEspNombre = buscarColumna($colsEspecialidad, ['nombre_especialidad', 'nombre']) ?? 'nombre_especialidad';
$colCostoEsp  = buscarColumna($colsEspecialidad, ['costo', 'precio', 'tarifa', 'monto']);

$colConsNum    = buscarColumna($colsConsultorio, ['num_consultorio', 'consultorio', 'id']) ?? 'num_consultorio';
$colConsActivo = buscarColumna($colsConsultorio, ['activo', 'estatus', 'estado']);

// Columnas PACIENTE / CITA / HORARIO / PAGO_CITA / CITA_CANCELADA
$colPacId       = buscarColumna($colsPaciente, ['id_paciente', 'id']) ?? 'id_paciente';
$colFolioCita   = buscarColumna($colsCita, ['folio_cita', 'folio', 'id_cita']) ?? ($colsCita[0] ?? 'folio_cita');
$colPacCita     = buscarColumna($colsCita, ['id_paciente', 'paciente']) ?? 'id_paciente';
$colDocCita     = buscarColumna($colsCita, ['cedula_profesional', 'cedula', 'doctor', 'medico']) ?? 'cedula_profesional';
$colFechaAgend  = buscarColumna($colsCita, ['fecha_agendada', 'agendada', 'registro', 'creacion']);
$colFechaCita   = buscarColumna($colsCita, ['fecha_realizacion', 'fecha_cita', 'fecha'], 'agendada') ?? 'fecha_cita';
$colHoraCita    = buscarColumna($colsCita, ['hora_cita', 'hora']) ?? 'hora_cita';
$colEstatusCita = buscarColumna($colsCita, ['estatus_cita', 'estatus', 'estado']);

$colEmpHorario = buscarColumna($colsHorario, ['num_empleado', 'empleado', 'cedula', 'doctor']) ?? 'num_empleado';
$colDiaHorario = buscarColumna($colsHorario, ['dia_semana', 'dia']) ?? 'dia_semana';
$colEntradaHor = buscarColumna($colsHorario, ['hora_entrada', 'entrada', 'inicio', 'abre']) ?? 'hora_entrada';
$colSalidaHor  = buscarColumna($colsHorario, ['hora_salida', 'salida', 'fin', 'cierra']) ?? 'hora_salida';

$colPagoId      = buscarColumna($colsPagoCita, ['id_pago_cita', 'id_pago', 'id']);
$colPagoFolio   = buscarColumna($colsPagoCita, ['folio_cita', 'folio', 'id_cita']);
$colPagoMonto   = buscarColumna($colsPagoCita, ['monto', 'total', 'importe', 'cantidad']);
$colPagoEstatus = buscarColumna($colsPagoCita, ['estatus', 'estado', 'pagado']);
$colPagoFecha   = buscarColumna($colsPagoCita, ['fecha_pago', 'fecha']);

$colCancId      = buscarColumna($colsCitaCancelada, ['id_cancelacion', 'id']);
$colCancFolio   = buscarColumna($colsCitaCancelada, ['folio_cita', 'folio', 'id_cita']);
$colCancPagoFk  = buscarColumna($colsCitaCancelada, ['id_pago_cita', 'id_pago']);
$colCancMontoB  = buscarColumna($colsCitaCancelada, ['monto_base', 'base']);
$colCancPorc    = buscarColumna($colsCitaCancelada, ['porcentaje_devolucion', 'porcentaje']);
$colCancMontoD  = buscarColumna($colsCitaCancelada, ['monto_devuelto', 'devolucion', 'reembolso']);
$colCancFecha   = buscarColumna($colsCitaCancelada, ['fecha_cancelacion', 'fecha']);
$colCancMotivo  = buscarColumna($colsCitaCancelada, ['motivo', 'observacion']);

$tipoAltaSel     = $_POST['tipo_empleado_alta'] ?? 'doctor';
$tipoBajaSel     = $_POST['tipo_empleado_baja'] ?? 'doctor';
$id_paciente_sel = $_POST['id_paciente'] ?? '';
$cedula_sel      = $_POST['cedula_profesional'] ?? '';
$fecha_sel       = $_POST['fecha_realizacion_cita'] ?? '';
$hora_sel        = $_POST['hora_cita'] ?? '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // =====================================================================
        // 1. REGISTRAR EMPLEADO (DOCTOR o RECEPCIONISTA)
        // =====================================================================
        if (isset($_POST['registrar_empleado'])) {
            $tipoAlta = strtolower(trim($_POST['tipo_empleado_alta'] ?? ''));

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
                            SELECT TOP 1 [$colConsNum]
                            FROM CONSULTORIO
                            $filtroConsActivo
                            ORDER BY NEWID()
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

        // =====================================================================
        // 2. DAR DE BAJA EMPLEADO
        // =====================================================================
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
                        $stmtUpd = $conn->prepare("UPDATE EMPLEADO SET [$colEmpStatus] = 0 WHERE [$colEmpNum] = :num_emp");
                        $stmtUpd->execute([':num_emp' => (int)$rowRecep['num_emp']]);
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
                            $stmtUpd = $conn->prepare("UPDATE EMPLEADO SET [$colEmpStatus] = 0 WHERE [$colEmpNum] = :num_emp");
                            $stmtUpd->execute([':num_emp' => (int)$rowDoc['num_emp']]);
                            $conn->commit();
                            $exitoRecep = "Baja lógica aplicada al Doctor con cédula #$cedulaBaja (Empleado #" . $rowDoc['num_emp'] . ").";
                        }
                    }
                }
            } else {
                $erroresRecep[] = 'Seleccione si desea dar de baja a un Doctor o Recepcionista.';
            }
        }

        // =====================================================================
        // 3. CONFIRMAR PAGO DE CITA PENDIENTE
        // =====================================================================
       // =====================================================================
        // 3. CONFIRMAR PAGO DE CITA PENDIENTE
        // =====================================================================
        if (isset($_POST['confirmar_pago_cita'])) {
            $folioPago = trim($_POST['folio_cita'] ?? '');

            if ($folioPago === '' || !ctype_digit($folioPago)) {
                $erroresCitaR[] = 'Folio de cita inválido para confirmar pago.';
            } else {
                $selCostoPago = $colCostoEsp
                    ? "CAST(ISNULL(esp.[$colCostoEsp], 0) AS DECIMAL(12,2)) AS monto_esp"
                    : "CAST(0 AS DECIMAL(12,2)) AS monto_esp";

                $stmtCP = $conn->prepare("
                    SELECT TOP 1
                           c.[$colFolioCita] AS folio_cita,
                           c.[$colPacCita] AS id_paciente_cita,
                           c.[$colEstatusCita] AS estatus_cita,
                           $selCostoPago
                    FROM CITA c
                    INNER JOIN DOCTOR d ON c.[$colDocCita] = d.[$colDocCedula]
                    INNER JOIN ESPECIALIDAD esp ON d.[$colDocEspFk] = esp.[$colEspId]
                    WHERE c.[$colFolioCita] = :folio
                ");
                $stmtCP->execute([':folio' => (int)$folioPago]);
                $citaPago = $stmtCP->fetch();

                if (!$citaPago) {
                    $erroresCitaR[] = "No se encontró la cita #$folioPago.";
                } else {
                    $estLower = mb_strtolower(trim((string)$citaPago['estatus_cita']), 'UTF-8');
                    if (strpos($estLower, 'cancelad') === 0 || $estLower === 'atendida' || $estLower === 'no acudió') {
                        $erroresCitaR[] = "No se puede confirmar pago en la cita #$folioPago porque tiene estatus '" . $citaPago['estatus_cita'] . "'.";
                    } elseif (strpos($estLower, 'pagad') === 0) {
                        $erroresCitaR[] = "La cita #$folioPago ya se encuentra pagada.";
                    } else {
                        $montoConfirmado = (float)($citaPago['monto_esp'] ?? 0.0);

                        // Verificar que el id_paciente exista en dbo.PACIENTE para no violar FK_PagoCita_Paciente
                        $idPacValido = null;
                        $idPacCitaRaw = $citaPago['id_paciente_cita'] ?? null;
                        if ($idPacCitaRaw !== null && $idPacCitaRaw !== '') {
                            $stmtCheckPac = $conn->prepare("SELECT TOP 1 [$colPacId] FROM PACIENTE WHERE [$colPacId] = :id_p");
                            $stmtCheckPac->execute([':id_p' => (int)$idPacCitaRaw]);
                            $foundPac = $stmtCheckPac->fetchColumn();
                            if ($foundPac !== false && $foundPac !== null) {
                                $idPacValido = (int)$foundPac;
                            }
                        }

                        // Respaldo: si el id_paciente de la cita no existe en PACIENTE, tomar un paciente existente
                        if ($idPacValido === null && !empty($colsPaciente)) {
                            $foundAnyPac = $conn->query("SELECT TOP 1 [$colPacId] FROM PACIENTE ORDER BY [$colPacId] ASC")->fetchColumn();
                            if ($foundAnyPac !== false && $foundAnyPac !== null) {
                                $idPacValido = (int)$foundAnyPac;
                            }
                        }

                        $conn->beginTransaction();

                        $conn->prepare("
                            UPDATE CITA
                            SET [$colEstatusCita] = 'Pagada pendiente por atender'
                            WHERE [$colFolioCita] = :folio
                        ")->execute([':folio' => (int)$folioPago]);

                        if (!empty($colsPagoCita) && $colPagoFolio && $idPacValido !== null) {
                            $colPagoPacFk = buscarColumna($colsPagoCita, ['id_paciente', 'paciente']);
                            $colPagoMetodo = buscarColumna($colsPagoCita, ['metodo_de_pago', 'metodo_pago', 'metodo']);

                            $stmtExistePago = $conn->prepare("SELECT COUNT(*) FROM PAGO_CITA WHERE [$colPagoFolio] = :folio");
                            $stmtExistePago->execute([':folio' => (int)$folioPago]);
                            $yaTienePago = ((int)$stmtExistePago->fetchColumn() > 0);

                            if ($yaTienePago) {
                                $setsPago = [];
                                $paramsUpdPago = [':folio' => (int)$folioPago];
                                if ($colPagoMonto) {
                                    $setsPago[] = "[$colPagoMonto] = :monto";
                                    $paramsUpdPago[':monto'] = $montoConfirmado;
                                }
                                if ($colPagoEstatus) {
                                    $setsPago[] = "[$colPagoEstatus] = 'Pagada'";
                                }
                                if ($colPagoFecha) {
                                    $setsPago[] = "[$colPagoFecha] = GETDATE()";
                                }
                                if ($colPagoPacFk) {
                                    $setsPago[] = "[$colPagoPacFk] = :id_pac";
                                    $paramsUpdPago[':id_pac'] = $idPacValido;
                                }
                                if (!empty($setsPago)) {
                                    $conn->prepare("
                                        UPDATE PAGO_CITA
                                        SET " . implode(', ', $setsPago) . "
                                        WHERE [$colPagoFolio] = :folio
                                    ")->execute($paramsUpdPago);
                                }
                            } else {
                                $colsCalcPago = array_flip(obtenerColumnasCalculadas($conn, 'PAGO_CITA'));
                                $pCols = []; $pVals = []; $pParams = []; $idxP = 0;

                                foreach ($esqPagoCita as $metaP) {
                                    $cName   = $metaP['COLUMN_NAME'];
                                    $dType   = strtolower($metaP['DATA_TYPE']);
                                    $isNull  = ($metaP['IS_NULLABLE'] === 'YES');
                                    $hasDef  = ($metaP['COLUMN_DEFAULT'] !== null);
                                    $isIdent = ((int)$metaP['IS_IDENTITY'] === 1);

                                    if ($isIdent || isset($colsCalcPago[strtolower($cName)])) {
                                        continue;
                                    }

                                    $valP = null;
                                    $incluirP = false;

                                    if ($colPagoId && $cName === $colPagoId) {
                                        $valP = obtenerSiguienteId($conn, 'PAGO_CITA', $colPagoId);
                                        $incluirP = true;
                                    } elseif ($cName === $colPagoFolio) {
                                        $valP = (int)$folioPago;
                                        $incluirP = true;
                                    } elseif ($colPagoPacFk && $cName === $colPagoPacFk) {
                                        $valP = $idPacValido;
                                        $incluirP = true;
                                    } elseif ($colPagoMonto && $cName === $colPagoMonto) {
                                        $valP = $montoConfirmado;
                                        $incluirP = true;
                                    } elseif ($colPagoEstatus && $cName === $colPagoEstatus) {
                                        $valP = 'Pagada';
                                        $incluirP = true;
                                    } elseif ($colPagoFecha && $cName === $colPagoFecha) {
                                        $valP = date('Y-m-d H:i:s');
                                        $incluirP = true;
                                    } elseif ($colPagoMetodo && $cName === $colPagoMetodo) {
                                        $valP = 'Ventanilla';
                                        $incluirP = true;
                                    } elseif (!$isNull && !$hasDef) {
                                        if (in_array($dType, ['int', 'bigint', 'smallint', 'tinyint', 'decimal', 'numeric', 'float', 'real'])) {
                                            $valP = 0;
                                        } elseif ($dType === 'bit') {
                                            $valP = 1;
                                        } elseif (strpos($dType, 'date') !== false || strpos($dType, 'time') !== false) {
                                            $valP = date('Y-m-d H:i:s');
                                        } else {
                                            $valP = 'Ventanilla';
                                        }
                                        $incluirP = true;
                                    }

                                    if ($incluirP) {
                                        $keyP = ":pc_p" . ($idxP++);
                                        $pCols[] = "[$cName]";
                                        $pVals[] = $keyP;
                                        $pParams[$keyP] = $valP;
                                    }
                                }

                                if (!empty($pCols)) {
                                    $conn->prepare("INSERT INTO PAGO_CITA (" . implode(', ', $pCols) . ") VALUES (" . implode(', ', $pVals) . ")")
                                         ->execute($pParams);
                                }
                            }
                        }

                        $conn->commit();

                        $exitoCitaR = sprintf(
                            "Pago confirmado para la cita #%s por $%.2f. Nuevo estatus: 'Pagada pendiente por atender'.",
                            $folioPago,
                            $montoConfirmado
                        );
                    }
                }
            }
        }
        // =====================================================================
        // 4. CANCELAR CITA (APROBACIÓN DE DOCTOR o CANCELACIÓN POR PACIENTE)
        // =====================================================================
        if (isset($_POST['cancelar_cita_recep'])) {
            $folioCanc  = trim($_POST['folio_cita'] ?? '');
            $origenCanc = trim($_POST['origen_cancelacion'] ?? 'doctor');
            $motivoForm = trim($_POST['motivo_cancelacion'] ?? '');

            if ($folioCanc === '' || !ctype_digit($folioCanc)) {
                $erroresCitaR[] = 'Folio de cita inválido.';
            } else {
                $stmtC = $conn->prepare("
                    SELECT TOP 1
                           c.[$colFolioCita] AS folio_cita,
                           CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha_cita,
                           CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora_cita,
                           c.[$colEstatusCita] AS estatus_cita
                    FROM CITA c
                    WHERE c.[$colFolioCita] = :folio
                ");
                $stmtC->execute([':folio' => (int)$folioCanc]);
                $citaRow = $stmtC->fetch();

                if (!$citaRow) {
                    $erroresCitaR[] = "No se encontró la cita #$folioCanc.";
                } else {
                    $estLower = mb_strtolower(trim((string)$citaRow['estatus_cita']), 'UTF-8');
                    if (strpos($estLower, 'cancelad') === 0 || $estLower === 'atendida' || $estLower === 'no acudió') {
                        $erroresCitaR[] = "La cita #$folioCanc ya tiene estatus '" . $citaRow['estatus_cita'] . "' y no puede cancelarse.";
                    } else {
                        $idPagoCita = null;
                        $montoBase  = 0.00;
                        $estaPagada = false;

                        if (!empty($colsPagoCita) && $colPagoFolio) {
                            $selPagoId    = $colPagoId ? "[$colPagoId] AS id_pago" : "NULL AS id_pago";
                            $selPagoMonto = $colPagoMonto ? "CAST(ISNULL([$colPagoMonto], 0) AS DECIMAL(12,2)) AS monto_pagado" : "CAST(0 AS DECIMAL(12,2)) AS monto_pagado";
                            $wherePagoOk  = $colPagoEstatus
                                ? "AND UPPER(LTRIM(RTRIM(CAST([$colPagoEstatus] AS VARCHAR(30))))) IN ('1', 'PAGADO', 'PAGADA', 'COMPLETADO', 'APROBADO')"
                                : "";

                            $stmtP = $conn->prepare("
                                SELECT TOP 1 $selPagoId, $selPagoMonto
                                FROM PAGO_CITA
                                WHERE [$colPagoFolio] = :folio
                                $wherePagoOk
                                ORDER BY " . ($colPagoId ? "[$colPagoId] DESC" : "[$colPagoFolio]")
                            );
                            $stmtP->execute([':folio' => (int)$folioCanc]);
                            $pagoRow = $stmtP->fetch();
                            if ($pagoRow) {
                                $idPagoCita = $pagoRow['id_pago'];
                                $montoBase  = (float)$pagoRow['monto_pagado'];
                                $estaPagada = ($montoBase > 0);
                            }
                        }

                        if (strpos($estLower, 'pendiente de pago') !== false && !$estaPagada) {
                            $montoBase = 0.00;
                        }

                        if ($origenCanc === 'doctor') {
                            $nuevoEstatus = 'Cancelada doctor';
                            $porcDev = ($estaPagada && $montoBase > 0) ? 100.00 : 0.00;
                            $motivoFinal = ($motivoForm !== '')
                                ? "Aprobada por recepción (solicitud doctor): $motivoForm"
                                : (($porcDev > 0)
                                    ? "Cancelación de doctor aprobada por recepción (100% reembolso)."
                                    : "Cancelación de doctor aprobada por recepción (cita pendiente de pago, $0.00 reembolso).");
                        } else {
                            $nuevoEstatus = 'Cancelada paciente';
                            $dtCita = DateTime::createFromFormat('Y-m-d H:i', $citaRow['fecha_cita'] . ' ' . substr((string)$citaRow['hora_cita'], 0, 5));
                            $calc   = calcularReembolsoPorAnticipacion($montoBase, $dtCita ?: null, new DateTime());
                            $porcDev = ($estaPagada && $montoBase > 0) ? (float)$calc['porcentaje'] : 0.00;
                            $motivoFinal = ($motivoForm !== '')
                                ? $motivoForm
                                : "Cancelada por paciente en recepción (" . describirTramoReembolsoHoras($calc['horas']) . ").";
                        }

                        $montoDevuelto = round($montoBase * ($porcDev / 100.0), 2);

                        $conn->beginTransaction();

                        $conn->prepare("UPDATE CITA SET [$colEstatusCita] = :est WHERE [$colFolioCita] = :folio")
                             ->execute([
                                 ':est'   => $nuevoEstatus,
                                 ':folio' => (int)$folioCanc
                             ]);

                        if (!empty($esqCitaCancelada) && $colCancFolio) {
                            $colsCalc = array_flip(obtenerColumnasCalculadas($conn, 'CITA_CANCELADA'));
                            $ccCols = []; $ccVals = []; $ccParams = []; $k = 0;

                            foreach ($esqCitaCancelada as $meta) {
                                $cName   = $meta['COLUMN_NAME'];
                                $dType   = strtolower($meta['DATA_TYPE']);
                                $isNull  = ($meta['IS_NULLABLE'] === 'YES');
                                $hasDef  = ($meta['COLUMN_DEFAULT'] !== null);
                                $isIdent = ((int)$meta['IS_IDENTITY'] === 1);

                                if ($isIdent || isset($colsCalc[strtolower($cName)])) {
                                    continue;
                                }

                                $val = null;
                                $incluir = false;

                                if ($colCancId && $cName === $colCancId) {
                                    $val = obtenerSiguienteId($conn, 'CITA_CANCELADA', $colCancId);
                                    $incluir = true;
                                } elseif ($cName === $colCancFolio) {
                                    $val = (int)$folioCanc;
                                    $incluir = true;
                                } elseif ($colCancPagoFk && $cName === $colCancPagoFk) {
                                    $val = $idPagoCita;
                                    $incluir = true;
                                } elseif ($colCancMontoB && $cName === $colCancMontoB) {
                                    $val = $montoBase;
                                    $incluir = true;
                                } elseif ($colCancPorc && $cName === $colCancPorc) {
                                    $val = $porcDev;
                                    $incluir = true;
                                } elseif ($colCancMontoD && $cName === $colCancMontoD && !$hasDef) {
                                    $val = $montoDevuelto;
                                    $incluir = true;
                                } elseif ($colCancFecha && $cName === $colCancFecha) {
                                    $val = date('Y-m-d H:i:s');
                                    $incluir = true;
                                } elseif ($colCancMotivo && $cName === $colCancMotivo) {
                                    $val = $motivoFinal;
                                    $incluir = true;
                                } elseif (!$isNull && !$hasDef) {
                                    if (in_array($dType, ['int', 'bigint', 'smallint', 'tinyint', 'decimal', 'numeric', 'float', 'real'])) {
                                        $val = 0;
                                    } elseif ($dType === 'bit') {
                                        $val = 1;
                                    } elseif (strpos($dType, 'date') !== false || strpos($dType, 'time') !== false) {
                                        $val = date('Y-m-d H:i:s');
                                    } else {
                                        $val = 'N/A';
                                    }
                                    $incluir = true;
                                }

                                if ($incluir) {
                                    $pKey = ":cc_p" . ($k++);
                                    $ccCols[] = "[$cName]";
                                    $ccVals[] = $pKey;
                                    $ccParams[$pKey] = $val;
                                }
                            }

                            if (!empty($ccCols)) {
                                $sqlCC = "INSERT INTO CITA_CANCELADA (" . implode(', ', $ccCols) . ") VALUES (" . implode(', ', $ccVals) . ")";
                                $conn->prepare($sqlCC)->execute($ccParams);
                            }
                        }

                        $conn->commit();

                        $exitoCitaR = sprintf(
                            "Cita #%s actualizada a '%s'. Base pagada: $%.2f | Reembolso: %.0f%% ($%.2f).",
                            $folioCanc,
                            $nuevoEstatus,
                            $montoBase,
                            $porcDev,
                            $montoDevuelto
                        );
                    }
                }
            }
        }
    } catch (Throwable $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        if (isset($_POST['cancelar_cita_recep']) || isset($_POST['confirmar_pago_cita'])) {
            $erroresCitaR[] = 'Error en SQL Server: ' . $e->getMessage();
        } else {
            $erroresRecep[] = 'Error en SQL Server: ' . $e->getMessage();
        }
    }
}

// =========================================================================
// 5. AGENDAR CITA PARA PACIENTE (PROCESA $_POST['agendar_cita'])
// =========================================================================
if (file_exists(__DIR__ . '/agendar_cita.php')) {
    require __DIR__ . '/agendar_cita.php';
}

// Si agendar_cita.php no definió $exitoCita/$erroresCita o si queremos respaldo directo:
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['agendar_cita']) && empty($exitoCita) && empty($erroresCita)) {
    $idPacPost  = trim($_POST['id_paciente'] ?? '');
    $cedPost    = trim($_POST['cedula_profesional'] ?? '');
    $fechaPost  = trim($_POST['fecha_realizacion_cita'] ?? '');
    $horaPost   = trim($_POST['hora_cita'] ?? '');

    if ($idPacPost === '' || !ctype_digit($idPacPost)) {
        $erroresCita[] = 'Seleccione un paciente válido.';
    }
    if ($fechaPost === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaPost)) {
        $erroresCita[] = 'Seleccione una fecha válida.';
    }
    if ($horaPost === '' || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $horaPost)) {
        $erroresCita[] = 'Seleccione una hora válida.';
    }
    if ($cedPost === '' || !ctype_digit($cedPost)) {
        $erroresCita[] = 'Seleccione un médico disponible.';
    }

    if (empty($erroresCita)) {
        try {
            $conn->beginTransaction();
            $citaEsIdentity = false;
            foreach ($esqCita as $meta) {
                if ($meta['COLUMN_NAME'] === $colFolioCita && (int)$meta['IS_IDENTITY'] === 1) {
                    $citaEsIdentity = true;
                    break;
                }
            }
            $cCols = []; $cVals = []; $cParams = [];
            $folioNuevo = null;
            if (!$citaEsIdentity) {
                $folioNuevo = obtenerSiguienteId($conn, 'CITA', $colFolioCita);
                $cCols[] = "[$colFolioCita]"; $cVals[] = ":folio"; $cParams[':folio'] = $folioNuevo;
            }
            $cCols[] = "[$colPacCita]";   $cVals[] = ":pac";   $cParams[':pac']   = (int)$idPacPost;
            $cCols[] = "[$colDocCita]";   $cVals[] = ":doc";   $cParams[':doc']   = (int)$cedPost;
            $cCols[] = "[$colFechaCita]"; $cVals[] = ":fecha"; $cParams[':fecha'] = $fechaPost;
            $cCols[] = "[$colHoraCita]";  $cVals[] = ":hora";  $cParams[':hora']  = substr($horaPost, 0, 5) . ':00';
            if ($colFechaAgend) {
                $cCols[] = "[$colFechaAgend]"; $cVals[] = "GETDATE()";
            }
            if ($colEstatusCita) {
                $cCols[] = "[$colEstatusCita]"; $cVals[] = "'Agendada pendiente de pago'";
            }
            $conn->prepare("INSERT INTO CITA (" . implode(', ', $cCols) . ") VALUES (" . implode(', ', $cVals) . ")")
                 ->execute($cParams);
            if ($citaEsIdentity || !$folioNuevo) {
                $folioNuevo = obtenerUltimoIdTabla($conn, 'CITA', $colFolioCita);
            }
            $conn->commit();
            $exitoCita = "Cita agendada correctamente" . ($folioNuevo ? " (Folio #$folioNuevo)" : "") . ".";
            $id_paciente_sel = $cedula_sel = $fecha_sel = $hora_sel = '';
        } catch (Throwable $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            $erroresCita[] = 'Error al guardar la cita: ' . $e->getMessage();
        }
    }
}

// Consultas para selectores y tablas
$especialidades = $conn->query("
    SELECT [$colEspId] AS id_especialidad, [$colEspNombre] AS nombre_especialidad
    FROM ESPECIALIDAD
    ORDER BY [$colEspNombre]
")->fetchAll();

$exprNombreEmp = construirExpresionNombre($colsEmpleado, 'e', $colEmpNum);
$exprNombrePac = construirExpresionNombre($colsPaciente, 'p', $colPacId);

$pacientes = $conn->query("
    SELECT p.[$colPacId] AS id_paciente,
           $exprNombrePac AS nombre_completo
    FROM PACIENTE p
    ORDER BY p.[$colPacId] DESC
")->fetchAll();

$exprNombreDoc = construirExpresionNombre($colsEmpleado, 'e', $colEmpNum);
$selectCosto   = $colCostoEsp ? "CAST(ISNULL(esp.[$colCostoEsp], 0) AS FLOAT) AS costo_esp" : "0.0 AS costo_esp";
$whereActivo   = $colEstatusEmp
    ? "WHERE UPPER(LTRIM(RTRIM(CAST(e.[$colEstatusEmp] AS VARCHAR(20))))) IN ('1', 'ACTIVO', 'A', 'TRUE')"
    : "";

$doctores = $conn->query("
    SELECT d.[$colDocCedula] AS cedula_profesional,
           d.[$colDocEmpFk] AS num_empleado,
           $exprNombreDoc AS nombre_doctor,
           esp.[$colEspNombre] AS nombre_especialidad,
           $selectCosto,
           d.[$colDocCons] AS num_consultorio
    FROM DOCTOR d
    INNER JOIN EMPLEADO e ON d.[$colDocEmpFk] = e.[$colEmpNum]
    INNER JOIN ESPECIALIDAD esp ON d.[$colDocEspFk] = esp.[$colEspId]
    $whereActivo
    ORDER BY esp.[$colEspNombre], d.[$colDocCedula]
")->fetchAll();

if (count($doctores) === 0) {
    $doctores = $conn->query("
        SELECT d.[$colDocCedula] AS cedula_profesional,
               d.[$colDocEmpFk] AS num_empleado,
               $exprNombreDoc AS nombre_doctor,
               esp.[$colEspNombre] AS nombre_especialidad,
               $selectCosto,
               d.[$colDocCons] AS num_consultorio
        FROM DOCTOR d
        INNER JOIN EMPLEADO e ON d.[$colDocEmpFk] = e.[$colEmpNum]
        INNER JOIN ESPECIALIDAD esp ON d.[$colDocEspFk] = esp.[$colEspId]
        ORDER BY esp.[$colEspNombre], d.[$colDocCedula]
    ")->fetchAll();
}

$horariosStruct = [];
$horariosTexto  = [];
if (!empty($colsHorario)) {
    $joinHorario = (stripos($colEmpHorario, 'cedula') !== false)
        ? "ON CAST(h.[$colEmpHorario] AS VARCHAR(50)) = CAST(d.[$colDocCedula] AS VARCHAR(50))"
        : "ON CAST(h.[$colEmpHorario] AS VARCHAR(50)) = CAST(d.[$colDocEmpFk] AS VARCHAR(50))";

    $horariosRaw = $conn->query("
        SELECT d.[$colDocCedula] AS cedula_profesional,
               h.[$colDiaHorario] AS dia_semana,
               CONVERT(VARCHAR(5), h.[$colEntradaHor], 108) AS entrada,
               CONVERT(VARCHAR(5), h.[$colSalidaHor], 108) AS salida
        FROM HORARIO h
        INNER JOIN DOCTOR d $joinHorario
        ORDER BY h.[$colDiaHorario], h.[$colEntradaHor]
    ")->fetchAll();

    $diasNombre = [
        1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles',
        4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'
    ];

    foreach ($horariosRaw as $h) {
        $ced    = trim((string)$h['cedula_profesional']);
        $diaISO = normalizarDiaISO($h['dia_semana']);
        $diaNom = $diaISO > 0 ? $diasNombre[$diaISO] : aUtf8((string)$h['dia_semana']);

        $horariosStruct[$ced][] = [
            'dia_iso' => $diaISO,
            'entrada' => $h['entrada'],
            'salida'  => $h['salida']
        ];
        $horariosTexto[$ced][] = "$diaNom ({$h['entrada']} - {$h['salida']})";
    }
}

$filtroActivas    = $colEstatusCita ? "AND c.[$colEstatusCita] NOT LIKE 'Cancelada%'" : "";
$citasOcupadasRaw = $conn->query("
    SELECT c.[$colDocCita] AS cedula,
           c.[$colPacCita] AS id_paciente,
           CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha,
           CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora
    FROM CITA c
    WHERE CAST(c.[$colFechaCita] AS DATE) >= CAST(GETDATE() AS DATE)
      $filtroActivas
")->fetchAll();

$citasOcupadas = [];
foreach ($citasOcupadasRaw as $co) {
    $citasOcupadas[] = [
        'cedula'      => trim((string)$co['cedula']),
        'id_paciente' => (string)$co['id_paciente'],
        'fecha'       => $co['fecha'],
        'hora'        => $co['hora']
    ];
}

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

$selectEstTab = $colEstatusCita ? "c.[$colEstatusCita] AS estatus_cita" : "'Agendada pendiente de pago' AS estatus_cita";
$citasGestion = $conn->query("
    SELECT TOP 25
           c.[$colFolioCita] AS folio_cita,
           $exprNombrePac AS paciente,
           $exprNombreEmp AS doctor,
           esp.[$colEspNombre] AS especialidad,
           $selectCosto,
           d.[$colDocCons] AS num_consultorio,
           CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha_cita,
           CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora_cita,
           $selectEstTab
    FROM CITA c
    INNER JOIN PACIENTE p ON c.[$colPacCita] = p.[$colPacId]
    INNER JOIN DOCTOR d ON c.[$colDocCita] = d.[$colDocCedula]
    INNER JOIN EMPLEADO e ON d.[$colDocEmpFk] = e.[$colEmpNum]
    INNER JOIN ESPECIALIDAD esp ON d.[$colDocEspFk] = esp.[$colEspId]
    ORDER BY c.[$colFolioCita] DESC
")->fetchAll();

$doctoresUtf8       = aUtf8($doctores);
$horariosStructUtf8 = aUtf8($horariosStruct);
$horariosTextoUtf8  = aUtf8($horariosTexto);
$citasOcupadasUtf8  = aUtf8($citasOcupadas);
$cedulaPreviaUtf8   = aUtf8($cedula_sel);
$nombreSesionRecep  = aUtf8((string)($identidadRecepcion['nombre'] ?? ($_SESSION['empleado_usuario'] ?? 'Recepcionista')));
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Portal Recepcionista — LHOPITAL</title>
    <link rel="stylesheet" href="estilos.css">
</head>
<body>

<header>
    <h1>Hospital LHOPITAL — Portal Recepcionista</h1>
    <p>Sesión activa: <strong><?= empleadoH($nombreSesionRecep) ?></strong> · <a href="logout.php">Cerrar sesión</a></p>
</header>

<div class="container">
    <!-- Columna 1: Registrar Empleado -->
    <div class="card">
        <h2>1. Registrar Empleado</h2>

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
                <small style="display:block; margin-top:0.5rem; color:var(--muted, #57606a);">
                    El consultorio se asignará automáticamente al azar entre los consultorios registrados.
                </small>
            </div>

            <button type="submit" name="registrar_empleado" style="background-color:#10b981;">Registrar Empleado</button>
        </form>
    </div>

    <!-- Columna 2: Dar de Baja Empleado y Crear Cita para Paciente -->
    <div style="display:flex; flex-direction:column; gap:1.5rem;">
        <div class="card">
            <h2>2. Dar de Baja Empleado</h2>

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

        <div class="card">
            <h2>3. Crear Cita para Paciente</h2>

            <?php if (!empty($exitoCita)): ?>
                <div class="alert alert-success">
                    <?= empleadoH(aUtf8($exitoCita)) ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($erroresCita)): ?>
                <div class="alert alert-error">
                    <strong>No se pudo crear la cita:</strong>
                    <ul>
                        <?php foreach ($erroresCita as $err): ?>
                            <li><?= empleadoH(aUtf8($err)) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="POST" action="portal_recepcionista.php" id="formCitaRecep" onsubmit="return validarFormularioCita()">
                <input type="hidden" name="csrf_recepcion" value="<?= empleadoH($csrfRecep) ?>">

                <div class="form-group">
                    <label for="id_paciente">Paciente *</label>
                    <select name="id_paciente" id="id_paciente" required>
                        <option value="">-- Seleccione un paciente --</option>
                        <?php foreach ($pacientes as $pac): ?>
                            <option value="<?= empleadoH((string)$pac['id_paciente']) ?>" <?= ((string)$id_paciente_sel === (string)$pac['id_paciente']) ? 'selected' : '' ?>>
                                #<?= empleadoH((string)$pac['id_paciente']) ?> — <?= empleadoH(aUtf8($pac['nombre_completo'])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
                    <div class="form-group">
                        <label for="fecha_realizacion_cita">Fecha *</label>
                        <input type="date" name="fecha_realizacion_cita" id="fecha_realizacion_cita"
                               min="<?= date('Y-m-d') ?>"
                               value="<?= empleadoH($fecha_sel) ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="hora_cita">Hora *</label>
                        <input type="time" name="hora_cita" id="hora_cita"
                               value="<?= empleadoH($hora_sel) ?>" required>
                    </div>
                </div>

                <div class="form-group">
                    <label for="filtro_especialidad">Especialidad</label>
                    <select id="filtro_especialidad" onchange="actualizarDoctoresDisponibles()">
                        <option value="">-- Todas las especialidades --</option>
                    </select>
                </div>

                <div id="resumenDisponibilidad" class="horario-box" style="margin-bottom:1rem;">
                    <span id="textoDisponibilidad">Seleccione <strong>fecha</strong> y <strong>hora</strong> para mostrar médicos disponibles.</span>
                </div>

                <div class="form-group">
                    <label for="cedula_profesional">Médico Disponible *</label>
                    <select name="cedula_profesional" id="cedula_profesional" required onchange="mostrarHorarioDoctor()">
                        <option value="">-- Primero elija fecha y hora --</option>
                    </select>
                </div>

                <div id="infoHorario" class="horario-box" style="display:none; margin-bottom:1rem;">
                    <strong>Turnos del médico seleccionado:</strong>
                    <div id="textoHorario" style="margin-top:4px;"></div>
                </div>

                <button type="submit" name="agendar_cita">Crear Cita</button>
            </form>
        </div>
    </div>
</div>

<!-- Tabla ancha abajo: Confirmar Pagos y Cancelación de Citas -->
<div class="container" style="grid-template-columns: 1fr; margin-top: 1.5rem;">
    <div class="card">
        <h2>4. Confirmar Citas Pendientes de Pago y Cancelaciones</h2>
        <p style="font-size:0.9rem; color:var(--muted, #57606a); margin-bottom:0.85rem;">
            Usa <strong>Confirmar Pago</strong> para pasar una cita pendiente a <strong>Pagada pendiente por atender</strong>.
            Si una cita está <strong>agendada y pendiente de pago</strong>, su reembolso por cancelación de doctor es <strong>$0.00 (0%)</strong>.
        </p>

        <?php if (!empty($exitoCitaR)): ?>
            <div class="alert alert-success">
                <?= empleadoH(aUtf8($exitoCitaR)) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($erroresCitaR)): ?>
            <div class="alert alert-error">
                <strong>No se pudo procesar la acción:</strong>
                <ul>
                    <?php foreach ($erroresCitaR as $err): ?>
                        <li><?= empleadoH(aUtf8($err)) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div style="overflow-x:auto;">
            <table>
                <thead>
                    <tr>
                        <th>Folio</th>
                        <th>Paciente</th>
                        <th>Doctor / Especialidad</th>
                        <th>Fecha y Hora</th>
                        <th>Monto</th>
                        <th>Estatus</th>
                        <th>Confirmar Pago / Cancelar</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($citasGestion) > 0): ?>
                        <?php foreach ($citasGestion as $c): ?>
                            <?php
                                $estRaw   = aUtf8((string)$c['estatus_cita']);
                                $estLower = mb_strtolower(trim($estRaw), 'UTF-8');
                                $esCerrada = (strpos($estLower, 'cancelad') === 0 || $estLower === 'atendida' || $estLower === 'no acudió');
                                $puedeConfirmarPago = (!$esCerrada && strpos($estLower, 'pagad') !== 0);
                                $puedeCancelar = !$esCerrada;

                                $badgeClass = 'badge-agendada';
                                if ($estLower === 'atendida' || strpos($estLower, 'pagad') === 0) $badgeClass = 'badge-atendida';
                                if (strpos($estLower, 'cancelad') === 0) $badgeClass = 'badge-cancelada';
                            ?>
                            <tr>
                                <td><strong>#<?= empleadoH((string)$c['folio_cita']) ?></strong></td>
                                <td><?= empleadoH(aUtf8($c['paciente'])) ?></td>
                                <td>
                                    <?= empleadoH(aUtf8($c['doctor'])) ?><br>
                                    <small><?= empleadoH(aUtf8($c['especialidad'])) ?> (Cons. <?= empleadoH((string)$c['num_consultorio']) ?>)</small>
                                </td>
                                <td><?= empleadoH((string)$c['fecha_cita']) ?> — <?= empleadoH((string)$c['hora_cita']) ?></td>
                                <td>$<?= number_format((float)($c['costo_esp'] ?? 0), 2) ?></td>
                                <td><span class="badge <?= $badgeClass ?>"><?= empleadoH($estRaw) ?></span></td>
                                <td>
                                    <?php if ($puedeConfirmarPago || $puedeCancelar): ?>
                                        <div style="display:flex; flex-direction:column; gap:0.45rem;">
                                            <?php if ($puedeConfirmarPago): ?>
                                                <form method="POST" action="portal_recepcionista.php"
                                                      style="display:inline-flex; align-items:center; gap:0.4rem;"
                                                      onsubmit="return confirm('¿Confirmar pago de $<?= number_format((float)($c['costo_esp'] ?? 0), 2) ?> para la cita #<?= empleadoH((string)$c['folio_cita']) ?>?');">
                                                    <input type="hidden" name="csrf_recepcion" value="<?= empleadoH($csrfRecep) ?>">
                                                    <input type="hidden" name="folio_cita" value="<?= empleadoH((string)$c['folio_cita']) ?>">
                                                    <button type="submit" name="confirmar_pago_cita"
                                                            style="width:auto; background-color:#10b981; padding:0.35rem 0.65rem; font-size:0.85rem;">
                                                        Confirmar Pago
                                                    </button>
                                                </form>
                                            <?php endif; ?>

                                            <?php if ($puedeCancelar): ?>
                                                <form method="POST" action="portal_recepcionista.php"
                                                      style="display:flex; flex-wrap:wrap; gap:0.4rem; align-items:center;"
                                                      onsubmit="return confirm('¿Confirmar cancelación de la cita #<?= empleadoH((string)$c['folio_cita']) ?>?');">
                                                    <input type="hidden" name="csrf_recepcion" value="<?= empleadoH($csrfRecep) ?>">
                                                    <input type="hidden" name="folio_cita" value="<?= empleadoH((string)$c['folio_cita']) ?>">
                                                    <select name="origen_cancelacion" style="width:auto; padding:0.35rem 0.5rem; font-size:0.85rem;">
                                                        <option value="doctor">Aprobar cancelación Doctor (100% pagada / $0 pendiente)</option>
                                                        <option value="paciente">Cancelar por Paciente (según anticipación)</option>
                                                    </select>
                                                    <input type="text" name="motivo_cancelacion" placeholder="Motivo (opcional)"
                                                           style="width:160px; padding:0.35rem 0.5rem; font-size:0.85rem;">
                                                    <button type="submit" name="cancelar_cita_recep"
                                                            style="width:auto; background-color:#ef4444; padding:0.35rem 0.65rem; font-size:0.85rem;">
                                                        Cancelar Cita
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php else: ?>
                                        <span style="color:var(--muted, #57606a); font-size:0.85rem;">Cerrada</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="7" style="text-align:center; color:var(--muted, #57606a);">No hay citas registradas.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
const todosDoctores  = <?= json_encode($doctoresUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
const horariosStruct = <?= json_encode($horariosStructUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?>;
const horariosTexto  = <?= json_encode($horariosTextoUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?>;
const citasOcupadas  = <?= json_encode($citasOcupadasUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
const cedulaPrevia   = <?= json_encode($cedulaPreviaUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '""' ?>;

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

function llenarEspecialidades() {
    const selectEsp = document.getElementById('filtro_especialidad');
    if (!selectEsp || !Array.isArray(todosDoctores)) return;

    const especialidades = [...new Set(
        todosDoctores
            .map(d => String(d.nombre_especialidad || '').trim())
            .filter(e => e !== '')
    )].sort();

    selectEsp.innerHTML = '<option value="">-- Todas las especialidades --</option>';
    especialidades.forEach(esp => {
        const opt = document.createElement('option');
        opt.value = esp;
        opt.textContent = esp;
        selectEsp.appendChild(opt);
    });
}

function doctorDisponibleEn(cedula, fechaStr, horaStr) {
    const ced    = String(cedula || '').trim();
    const pacSel = String(document.getElementById('id_paciente')?.value || '').trim();
    const fechaObj = new Date(fechaStr + 'T00:00:00');
    const jsDay  = fechaObj.getDay();
    const diaISO = (jsDay === 0) ? 7 : jsDay;
    const horaHHMM = String(horaStr || '').substring(0, 5);

    const ocupado = (citasOcupadas || []).some(c =>
        String(c.cedula || '').trim() === ced && c.fecha === fechaStr && c.hora === horaHHMM
    );
    if (ocupado) return false;

    if (pacSel) {
        const yaTieneCitaConDoc = (citasOcupadas || []).some(c =>
            String(c.cedula || '').trim() === ced && String(c.id_paciente || '').trim() === pacSel
        );
        if (yaTieneCitaConDoc) return false;
    }

    const turnos = (horariosStruct && horariosStruct[ced]) ? horariosStruct[ced] : [];
    if (turnos.length === 0) return true;

    return turnos.some(t => {
        if (t.dia_iso > 0 && t.dia_iso !== diaISO) return false;
        if (t.entrada <= t.salida) {
            return (horaHHMM >= t.entrada) && (horaHHMM < t.salida);
        } else {
            return (horaHHMM >= t.entrada) || (horaHHMM < t.salida);
        }
    });
}

function actualizarDoctoresDisponibles() {
    const fechaEl    = document.getElementById('fecha_realizacion_cita');
    const horaEl     = document.getElementById('hora_cita');
    const espEl      = document.getElementById('filtro_especialidad');
    const selectDoc  = document.getElementById('cedula_profesional');
    const txtDisp    = document.getElementById('textoDisponibilidad');
    const boxHorario = document.getElementById('infoHorario');

    if (!selectDoc || !txtDisp) return;

    if (boxHorario) boxHorario.style.display = 'none';
    selectDoc.innerHTML = '';

    if (!Array.isArray(todosDoctores) || todosDoctores.length === 0) {
        selectDoc.innerHTML = '<option value="">-- No hay médicos registrados --</option>';
        txtDisp.innerHTML = '<span style="color:#b91c1c;">No se encontraron médicos en la base de datos.</span>';
        return;
    }

    const fecha  = fechaEl ? String(fechaEl.value || '').trim() : '';
    const hora   = horaEl ? String(horaEl.value || '').trim() : '';
    const espSel = espEl ? String(espEl.value || '').trim() : '';

    if (!fecha || !hora) {
        selectDoc.innerHTML = '<option value="">-- Primero elija fecha y hora (' + todosDoctores.length + ' médicos) --</option>';
        txtDisp.innerHTML = 'Seleccione <strong>fecha</strong> y <strong>hora</strong> para mostrar médicos disponibles (' + todosDoctores.length + ' cargados).';
        return;
    }

    const disponibles = todosDoctores.filter(doc => {
        if (!doctorDisponibleEn(doc.cedula_profesional, fecha, hora)) return false;
        if (espSel && String(doc.nombre_especialidad || '').trim() !== espSel) return false;
        return true;
    });

    if (disponibles.length === 0) {
        selectDoc.innerHTML = '<option value="">-- Sin médicos disponibles --</option>';
        txtDisp.innerHTML = '<span style="color:#b91c1c;">No hay médicos libres para <strong>' + fecha + '</strong> a las <strong>' + hora + '</strong>' + (espSel ? ' en <strong>' + espSel + '</strong>' : '') + '.</span>';
    } else {
        txtDisp.innerHTML = '<span style="color:#065f46;"><strong>' + disponibles.length + ' médico(s) disponible(s)</strong>:</span>';

        const optDefault = document.createElement('option');
        optDefault.value = '';
        optDefault.textContent = '-- Seleccione un médico (' + disponibles.length + ') --';
        selectDoc.appendChild(optDefault);

        disponibles.forEach(doc => {
            const opt = document.createElement('option');
            opt.value = String(doc.cedula_profesional || '').trim();
            const costo = parseFloat(doc.costo_esp || 0).toFixed(2);
            opt.textContent = 'Dr(a). ' + (doc.nombre_doctor || '') + ' — ' + (doc.nombre_especialidad || '') + ' ($' + costo + ' | Cons. ' + (doc.num_consultorio || '') + ')';
            if (cedulaPrevia && String(cedulaPrevia).trim() === opt.value) {
                opt.selected = true;
            }
            selectDoc.appendChild(opt);
        });

        if (selectDoc.value) {
            mostrarHorarioDoctor();
        }
    }
}

function mostrarHorarioDoctor() {
    const selectDoc = document.getElementById('cedula_profesional');
    const box = document.getElementById('infoHorario');
    const texto = document.getElementById('textoHorario');
    if (!selectDoc || !box || !texto) return;

    const cedula = String(selectDoc.value || '').trim();
    if (cedula && horariosTexto[cedula]) {
        texto.innerHTML = horariosTexto[cedula].join('<br>');
        box.style.display = 'block';
    } else if (cedula) {
        texto.innerHTML = '<em>Disponible (sin restricción en HORARIO).</em>';
        box.style.display = 'block';
    } else {
        box.style.display = 'none';
    }
}

function validarFormularioCita() {
    const pac   = document.getElementById('id_paciente')?.value || '';
    const fecha = document.getElementById('fecha_realizacion_cita')?.value || '';
    const hora  = document.getElementById('hora_cita')?.value || '';
    const doc   = document.getElementById('cedula_profesional')?.value || '';

    if (!pac || !fecha || !hora || !doc) {
        alert('Seleccione paciente, fecha, hora y un médico disponible.');
        return false;
    }
    return true;
}

document.addEventListener('DOMContentLoaded', () => {
    toggleCamposAlta();
    toggleCamposBaja();
    llenarEspecialidades();

    const inputFecha = document.getElementById('fecha_realizacion_cita');
    const inputHora  = document.getElementById('hora_cita');
    const selectPac  = document.getElementById('id_paciente');

    if (inputFecha) {
        ['input', 'change', 'blur'].forEach(evt => inputFecha.addEventListener(evt, actualizarDoctoresDisponibles));
    }
    if (inputHora) {
        ['input', 'change', 'blur'].forEach(evt => inputHora.addEventListener(evt, actualizarDoctoresDisponibles));
    }
    if (selectPac) {
        selectPac.addEventListener('change', actualizarDoctoresDisponibles);
    }

    actualizarDoctoresDisponibles();
});
</script>

</body>
</html>