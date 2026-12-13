<?php
// index.php (Portal de Paciente con sesión activa)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Exigir sesión de paciente para acceder a esta vista
if (empty($_SESSION['id_paciente']) || ($_SESSION['rol'] ?? '') !== 'paciente') {
    header('Location: login_paciente.php');
    exit;
}

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/helpers.php';
date_default_timezone_set('America/Mexico_City');

// 1. Inspección de esquema y funciones de reembolso
$esqUsuario       = obtenerEsquemaTabla($conn, 'USUARIO');
$esqPaciente      = obtenerEsquemaTabla($conn, 'PACIENTE');
$esqEmpleado      = obtenerEsquemaTabla($conn, 'EMPLEADO');
$esqEspecialidad  = obtenerEsquemaTabla($conn, 'ESPECIALIDAD');
$esqCita          = obtenerEsquemaTabla($conn, 'CITA');
$esqHorario       = obtenerEsquemaTabla($conn, 'HORARIO');
$esqCitaCancelada = obtenerEsquemaTabla($conn, 'CITA_CANCELADA');

$colsUsuario       = array_column($esqUsuario, 'COLUMN_NAME');
$colsPaciente      = array_column($esqPaciente, 'COLUMN_NAME');
$colsEmpleado      = array_column($esqEmpleado, 'COLUMN_NAME');
$colsEspecialidad  = array_column($esqEspecialidad, 'COLUMN_NAME');
$colsCita          = array_column($esqCita, 'COLUMN_NAME');
$colsHorario       = array_column($esqHorario, 'COLUMN_NAME');
$colsCitaCancelada = array_column($esqCitaCancelada, 'COLUMN_NAME');

$tieneFnPorcentaje = existeFuncionEscalar($conn, 'dbo.fn_CalcularPorcentajeReembolso');
$tieneFnMonto      = existeFuncionEscalar($conn, 'dbo.fn_CalcularMontoDevolucion');

// 2. Detección de columnas clave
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
$colPacCurp   = buscarColumna($colsUsuario, ['curp']) ? buscarColumna($colsPaciente, ['curp']) : null;
$colPacTel    = buscarColumna($colsPaciente, ['telefono', 'tel']);
$colPacGenero = buscarColumna($colsPaciente, ['genero', 'sexo']);
$colPacCorreo = buscarColumna($colsPaciente, ['correo', 'correo_electronico', 'email']);
$colPacFnac   = buscarColumna($colsPaciente, ['nacimiento', 'fecha']);
$colPacEdad   = buscarColumna($colsPaciente, ['edad']);

$colEstatusEmp = buscarColumna($colsEmpleado, ['estatus', 'estado', 'activo']);
$colCostoEsp   = buscarColumna($colsEspecialidad, ['costo', 'precio', 'tarifa', 'monto']);

$colFolioCita   = buscarColumna($colsCita, ['folio', 'id_cita']) ?? ($colsCita[0] ?? 'folio_cita');
$colPacCita     = buscarColumna($colsCita, ['id_paciente', 'paciente']) ?? 'id_paciente';
$colDocCita     = buscarColumna($colsCita, ['cedula', 'doctor', 'medico']) ?? 'cedula_profesional';
$colFechaAgend  = buscarColumna($colsCita, ['agendada', 'registro', 'creacion']);
$colFechaCita   = buscarColumna($colsCita, ['realizacion', 'fecha_cita', 'fecha'], 'agendada') ?? 'fecha_cita';
$colHoraCita    = buscarColumna($colsCita, ['hora']) ?? 'hora_cita';
$colEstatusCita = buscarColumna($colsCita, ['estatus', 'estado']);

$colEmpHorario = buscarColumna($colsHorario, ['num_empleado', 'empleado', 'cedula', 'doctor']) ?? 'num_empleado';
$colDiaHorario = buscarColumna($colsHorario, ['dia']) ?? 'dia_semana';
$colEntradaHor = buscarColumna($colsHorario, ['entrada', 'inicio', 'abre']) ?? 'hora_entrada';
$colSalidaHor  = buscarColumna($colsHorario, ['salida', 'fin', 'cierra']) ?? 'hora_salida';

$colCancId     = buscarColumna($colsCitaCancelada, ['id_cancelacion', 'id']);
$colCancFolio  = buscarColumna($colsCitaCancelada, ['folio', 'id_cita', 'cita']);
$colCancMontoB = buscarColumna($colsCitaCancelada, ['monto_base', 'base', 'pagado', 'total']);
$colCancPorc   = buscarColumna($colsCitaCancelada, ['porcentaje', 'pct']);
$colCancMontoD = buscarColumna($colsCitaCancelada, ['monto_devuelto', 'devolucion', 'reembolso']);
$colCancFecha  = buscarColumna($colsCitaCancelada, ['fecha', 'cancelacion']);
$colCancMotivo = buscarColumna($colsCitaCancelada, ['motivo', 'observacion']);

// Preseleccionar al paciente en sesión por defecto
$id_paciente_sel = $_SESSION['id_paciente'];

// 3. Ejecutar módulos de paciente y citas (sin incluir recepcionista.php aquí)
require_once __DIR__ . '/modulos/registrar_paciente.php';
require_once __DIR__ . '/modulos/agendar_cita.php';
require_once __DIR__ . '/modulos/cancelar_cita.php';

if (empty($id_paciente_sel)) {
    $id_paciente_sel = $_SESSION['id_paciente'];
}

// 4. Consultas para selectores, disponibilidad y tabla de citas
$exprNombrePac = construirExpresionNombre($colsPaciente, 'p', $colPacId);
$pacientes = $conn->query("
    SELECT p.[$colPacId] AS id_paciente,
           $exprNombrePac AS nombre_completo
    FROM PACIENTE p
    ORDER BY p.[$colPacId] DESC
")->fetchAll();

$exprNombreDoc = construirExpresionNombre($colsEmpleado, 'e', 'num_empleado');
$selectCosto   = $colCostoEsp ? "CAST(esp.[$colCostoEsp] AS FLOAT) AS costo_esp" : "0.0 AS costo_esp";

$whereActivo = $colEstatusEmp
    ? "WHERE UPPER(LTRIM(RTRIM(CAST(e.[$colEstatusEmp] AS VARCHAR(20))))) IN ('1', 'ACTIVO', 'A', 'TRUE')"
    : "";

$doctores = $conn->query("
    SELECT d.cedula_profesional,
           d.num_empleado,
           $exprNombreDoc AS nombre_doctor,
           esp.nombre_especialidad,
           $selectCosto,
           d.num_consultorio
    FROM DOCTOR d
    INNER JOIN EMPLEADO e ON d.num_empleado = e.num_empleado
    INNER JOIN ESPECIALIDAD esp ON d.id_especialidad = esp.id_especialidad
    $whereActivo
    ORDER BY esp.nombre_especialidad, d.cedula_profesional
")->fetchAll();

if (count($doctores) === 0) {
    $doctores = $conn->query("
        SELECT d.cedula_profesional,
               d.num_empleado,
               $exprNombreDoc AS nombre_doctor,
               esp.nombre_especialidad,
               $selectCosto,
               d.num_consultorio
        FROM DOCTOR d
        INNER JOIN EMPLEADO e ON d.num_empleado = e.num_empleado
        INNER JOIN ESPECIALIDAD esp ON d.id_especialidad = esp.id_especialidad
        ORDER BY esp.nombre_especialidad, d.cedula_profesional
    ")->fetchAll();
}

$horariosStruct = [];
$horariosTexto  = [];

if (!empty($colsHorario)) {
    $joinHorario = (stripos($colEmpHorario, 'cedula') !== false)
        ? "ON CAST(h.[$colEmpHorario] AS VARCHAR(50)) = CAST(d.cedula_profesional AS VARCHAR(50))"
        : "ON CAST(h.[$colEmpHorario] AS VARCHAR(50)) = CAST(d.num_empleado AS VARCHAR(50))";

    $horariosRaw = $conn->query("
        SELECT d.cedula_profesional,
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
        $ced = trim((string)$h['cedula_profesional']);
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

$filtroActivas = $colEstatusCita ? "AND c.[$colEstatusCita] NOT LIKE 'Cancelada%'" : "";
$citasOcupadasRaw = $conn->query("
    SELECT c.[$colDocCita] AS cedula,
           CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha,
           CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora
    FROM CITA c
    WHERE CAST(c.[$colFechaCita] AS DATE) >= CAST(GETDATE() AS DATE)
      $filtroActivas
")->fetchAll();

$citasOcupadas = [];
foreach ($citasOcupadasRaw as $co) {
    $citasOcupadas[] = [
        'cedula' => trim((string)$co['cedula']),
        'fecha'  => $co['fecha'],
        'hora'   => $co['hora']
    ];
}

$selectEstatusCita = $colEstatusCita ? "c.[$colEstatusCita] AS estatus_cita" : "'Agendada pendiente de pago' AS estatus_cita";
$exprBaseTabla     = $colCostoEsp ? "CAST(ISNULL(esp.[$colCostoEsp], 0) AS DECIMAL(12,2))" : "CAST(0 AS DECIMAL(12,2))";
$exprFechaHoraTbl  = construirExpresionFechaHoraCita('c', $colFechaCita, $colHoraCita);

$selectPctTabla   = $tieneFnPorcentaje
    ? "CAST(dbo.fn_CalcularPorcentajeReembolso($exprFechaHoraTbl, GETDATE()) AS FLOAT) AS pct_reembolso"
    : "CAST(0 AS FLOAT) AS pct_reembolso";

$selectMontoTabla = $tieneFnMonto
    ? "CAST(dbo.fn_CalcularMontoDevolucion($exprBaseTabla, $exprFechaHoraTbl, GETDATE()) AS FLOAT) AS monto_reembolso"
    : "CAST(0 AS FLOAT) AS monto_reembolso";

$citas = $conn->query("
    SELECT TOP 15
           c.[$colFolioCita] AS folio_cita,
           $exprNombrePac AS paciente,
           $exprNombreDoc AS doctor,
           esp.nombre_especialidad,
           $selectCosto,
           d.num_consultorio,
           CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha_cita,
           CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora,
           $selectEstatusCita,
           $selectPctTabla,
           $selectMontoTabla
    FROM CITA c
    INNER JOIN PACIENTE p ON c.[$colPacCita] = p.[$colPacId]
    INNER JOIN DOCTOR d ON c.[$colDocCita] = d.cedula_profesional
    INNER JOIN EMPLEADO e ON d.num_empleado = e.num_empleado
    INNER JOIN ESPECIALIDAD esp ON d.id_especialidad = esp.id_especialidad
    ORDER BY c.[$colFolioCita] DESC
")->fetchAll();

if (!$tieneFnPorcentaje || !$tieneFnMonto) {
    $ahoraRef = new DateTime();
    foreach ($citas as &$citaItem) {
        $dtCita = DateTime::createFromFormat('Y-m-d H:i', $citaItem['fecha_cita'] . ' ' . substr((string)$citaItem['hora'], 0, 5));
        $fb = calcularReembolsoPorAnticipacion((float)($citaItem['costo_esp'] ?? 0.0), $dtCita ?: null, $ahoraRef);
        $citaItem['pct_reembolso']   = $fb['porcentaje'];
        $citaItem['monto_reembolso'] = $fb['monto_devuelto'];
    }
    unset($citaItem);
}

$doctoresUtf8       = aUtf8($doctores);
$horariosStructUtf8 = aUtf8($horariosStruct);
$horariosTextoUtf8  = aUtf8($horariosTexto);
$citasOcupadasUtf8  = aUtf8($citasOcupadas);
$cedulaPreviaUtf8   = aUtf8($cedula_sel);
$nombreSesionPac    = $_SESSION['nombre_paciente'] ?? 'Paciente';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Portal de Paciente - Sistema de Gestión Clínica</title>
    <link rel="stylesheet" href="estilos.css">
</head>
<body>

<header style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:1rem;">
    <div>
        <h1>Sistema de Gestión Clínica — Portal de Paciente</h1>
        <p>Sesión activa: <strong><?= htmlspecialchars(aUtf8($nombreSesionPac)) ?></strong> (#<?= htmlspecialchars((string)$_SESSION['id_paciente']) ?>)</p>
    </div>
    <div>
        <a href="logout.php" style="color:#ffffff; background:rgba(255,255,255,0.18); padding:0.5rem 0.9rem; border-radius:6px; text-decoration:none; font-weight:600;">
            Cerrar sesión
        </a>
    </div>
</header>

<div class="container">
    <!-- Columna izquierda: Registro de Paciente + Agendar Cita -->
    <div>
        <!-- Tarjeta 1: Registrar Paciente -->
        <div class="card">
            <h2>1. Registrar Nuevo Paciente</h2>

            <?php if (!empty($exitoPac)): ?>
                <div class="alert alert-success">
                    <?= htmlspecialchars(aUtf8($exitoPac)) ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($erroresPac)): ?>
                <div class="alert alert-error">
                    <strong>No se pudo registrar el paciente:</strong>
                    <ul>
                        <?php foreach ($erroresPac as $err): ?>
                            <li><?= htmlspecialchars(aUtf8($err)) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="POST" action="index.php">
                <div class="form-group">
                    <label for="nombre_paciente">Nombre(s) *</label>
                    <input type="text" name="nombre_paciente" id="nombre_paciente"
                           value="<?= htmlspecialchars($pac_nombre_val) ?>" placeholder="Ej. Alexander" required>
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                    <div class="form-group">
                        <label for="apellido_paterno">Apellido Paterno *</label>
                        <input type="text" name="apellido_paterno" id="apellido_paterno"
                               value="<?= htmlspecialchars($pac_ap_pat_val) ?>" placeholder="Ej. Moreno" required>
                    </div>
                    <div class="form-group">
                        <label for="apellido_materno">Apellido Materno</label>
                        <input type="text" name="apellido_materno" id="apellido_materno"
                               value="<?= htmlspecialchars($pac_ap_mat_val) ?>" placeholder="Ej. Miranda">
                    </div>
                </div>

                <div style="display:grid; grid-template-columns: 1.3fr 0.7fr; gap: 0.75rem;">
                    <div class="form-group">
                        <label for="fecha_nacimiento">Fecha de Nacimiento *</label>
                        <input type="date" name="fecha_nacimiento" id="fecha_nacimiento"
                               max="<?= date('Y-m-d') ?>"
                               value="<?= htmlspecialchars($pac_fnac_val) ?>"
                               onchange="calcularEdadCliente()" required>
                    </div>
                    <div class="form-group">
                        <label for="edad">Edad *</label>
                        <div id="edadTexto" style="padding:0.75rem; border:1px solid var (--border); border-radius: 6px;background-color: #f8fafc; font-weight: 600; min-height: 46px; display: flex; align-items: center;">
                            <?= ($pac_edad_val !== '') ? htmlspecialchars($pac_edad_val) . ' años' : '—' ?>
                        </div>
                        <input type="hidden" name="edad" id="edad" min="0" max="120"
                               value="<?= htmlspecialchars($pac_edad_val) ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label for="genero">Género *</label>
                    <select name="genero" id="genero" required>
                        <option value="">-- Seleccione --</option>
                        <option value="F" <?= (($_POST['genero'] ?? '') === 'F') ? 'selected' : '' ?>>Femenino (F)</option>
                        <option value="M" <?= (($_POST['genero'] ?? '') === 'M') ? 'selected' : '' ?>>Masculino (M)</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="curp">CURP (18 caracteres)</label>
                    <input type="text" name="curp" id="curp" maxlength="18" style="text-transform:uppercase;"
                           value="<?= htmlspecialchars($pac_curp_val) ?>" placeholder="XXXX000000XXXXXX00">
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                    <div class="form-group">
                        <label for="correo">Correo Electrónico *</label>
                        <input type="email" name="correo" id="correo"
                               value="<?= htmlspecialchars($pac_correo_val) ?>" placeholder="paciente@correo.com" required>
                    </div>
                    <div class="form-group">
                        <label for="telefono">Teléfono</label>
                        <input type="text" name="telefono" id="telefono" maxlength="15"
                               value="<?= htmlspecialchars($pac_telefono_val) ?>" placeholder="5512345678">
                    </div>
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                    <div class="form-group">
                        <label for="nombre_usuario">Usuario de Acceso *</label>
                        <input type="text" name="nombre_usuario" id="nombre_usuario"
                               value="<?= htmlspecialchars($pac_usuario_val) ?>" placeholder="Ej. alex_m" required>
                    </div>
                    <div class="form-group">
                        <label for="password">Contraseña *</label>
                        <input type="password" name="password" id="password"
                               placeholder="Mínimo 6 caracteres" required>
                    </div>
                </div>

                <button type="submit" name="registrar_paciente" style="background-color: #10b981;">Registrar Paciente</button>
            </form>
        </div>

        <!-- Tarjeta 2: Agendar Nueva Cita -->
        <div class="card">
            <h2>2. Agendar Nueva Cita</h2>

            <?php if (!empty($exitoCita)): ?>
                <div class="alert alert-success">
                    <?= htmlspecialchars(aUtf8($exitoCita)) ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($erroresCita)): ?>
                <div class="alert alert-error">
                    <strong>No se pudo agendar la cita por las siguientes validaciones:</strong>
                    <ul>
                        <?php foreach ($erroresCita as $err): ?>
                            <li><?= htmlspecialchars(aUtf8($err)) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="POST" action="index.php" id="formCita">
                <div class="form-group">
                    <label for="id_paciente">Paciente *</label>
                    <select name="id_paciente" id="id_paciente" required>
                        <option value="">-- Seleccione un paciente --</option>
                        <?php foreach ($pacientes as $pac): ?>
                            <option value="<?= $pac['id_paciente'] ?>" <?= ($id_paciente_sel == $pac['id_paciente']) ? 'selected' : '' ?>>
                                #<?= $pac['id_paciente'] ?> — <?= htmlspecialchars(aUtf8($pac['nombre_completo'])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                    <div class="form-group">
                        <label for="fecha_realizacion_cita">1. Fecha de la Cita *</label>
                        <input type="date" name="fecha_realizacion_cita" id="fecha_realizacion_cita"
                               min="<?= date('Y-m-d') ?>"
                               value="<?= htmlspecialchars($fecha_sel) ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="hora_cita">2. Hora de la Cita *</label>
                        <input type="time" name="hora_cita" id="hora_cita"
                               value="<?= htmlspecialchars($hora_sel) ?>" required>
                    </div>
                </div>

                <div id="resumenDisponibilidad" class="horario-box" style="margin-bottom: 1rem;">
                    <span id="textoDisponibilidad">Seleccione primero la <strong>fecha</strong> y la <strong>hora</strong> para mostrar los médicos disponibles.</span>
                </div>

                <div class="form-group">
                    <label for="filtro_especialidad">3. Especialidad *</label>
                    <select id="filtro_especialidad" onchange="actualizarDoctoresDisponibles()">
                        <option value="">-- Todas las especialidades --</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="cedula_profesional">4. Médico Disponible *</label>
                    <select name="cedula_profesional" id="cedula_profesional" required onchange="mostrarHorarioDoctor()">
                        <option value="">-- Primero elija fecha y hora --</option>
                    </select>
                </div>

                <div id="infoHorario" class="horario-box" style="display:none;">
                    <strong>Turnos del médico seleccionado:</strong>
                    <div id="textoHorario" style="margin-top: 4px;"></div>
                </div>

                <button type="submit" name="agendar_cita" id="btnAgendar">Validar y Agendar Cita</button>
            </form>
        </div>
    </div>

    <!-- Columna derecha: Listado y Cancelación de Citas -->
    <div>
        <div class="card">
            <h2>3. Citas Médicas y Cancelación con Reembolso</h2>

            <?php if (!empty($exitoCanc)): ?>
                <div class="alert alert-success">
                    <?= htmlspecialchars(aUtf8($exitoCanc)) ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($erroresCanc)): ?>
                <div class="alert alert-error">
                    <strong>No se pudo cancelar la cita:</strong>
                    <ul>
                        <?php foreach ($erroresCanc as $err): ?>
                            <li><?= htmlspecialchars(aUtf8($err)) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <div style="overflow-x: auto;">
                <table>
                    <thead>
                        <tr>
                            <th>Folio</th>
                            <th>Paciente</th>
                            <th>Doctor / Esp.</th>
                            <th>Fecha y Hora</th>
                            <th>Reembolso</th>
                            <th>Estatus</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($citas) > 0): ?>
                            <?php foreach ($citas as $cita): ?>
                                <?php
                                    $estLower = strtolower(trim((string)$cita['estatus_cita']));
                                    $claseBadge = 'badge-agendada';
                                    if ($estLower === 'atendida') $claseBadge = 'badge-atendida';
                                    if (strpos($estLower, 'cancelad') === 0) $claseBadge = 'badge-cancelada';
                                    $puedeCancelar = (strpos($estLower, 'cancelad') !== 0 && $estLower !== 'atendida');
                                ?>
                                <tr>
                                    <td><strong>#<?= htmlspecialchars($cita['folio_cita']) ?></strong></td>
                                    <td><?= htmlspecialchars(aUtf8($cita['paciente'])) ?></td>
                                    <td>
                                        <?= htmlspecialchars(aUtf8($cita['doctor'])) ?><br>
                                        <small><?= htmlspecialchars(aUtf8($cita['nombre_especialidad'])) ?> (Cons. <?= htmlspecialchars($cita['num_consultorio']) ?>)</small>
                                    </td>
                                    <td><?= htmlspecialchars($cita['fecha_cita']) ?> — <?= htmlspecialchars($cita['hora']) ?></td>
                                    <td>
                                        <?php if ($puedeCancelar): ?>
                                            <strong><?= number_format((float)$cita['pct_reembolso'], 0) ?>%</strong>
                                            ($<?= number_format((float)$cita['monto_reembolso'], 2) ?>)
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge <?= $claseBadge ?>"><?= htmlspecialchars(aUtf8($cita['estatus_cita'])) ?></span></td>
                                    <td>
                                        <?php if ($puedeCancelar): ?>
                                            <form method="POST" action="index.php"
                                                  onsubmit="return confirm('¿Cancelar cita #<?= htmlspecialchars($cita['folio_cita']) ?>? Reembolso: <?= number_format((float)$cita['pct_reembolso'], 0) ?>% ($<?= number_format((float)$cita['monto_reembolso'], 2) ?>).');">
                                                <input type="hidden" name="folio_cita" value="<?= htmlspecialchars($cita['folio_cita']) ?>">
                                                <button type="submit" name="cancelar_cita"
                                                        style="background-color: #ef4444; padding: 0.35rem 0.65rem; font-size: 0.85rem;">
                                                    Cancelar
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span style="color: var(--muted); font-size: 0.85rem;">Sin acción</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" style="text-align:center; color: var(--muted);">No hay citas registradas aún.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
    const todosDoctores  = <?= json_encode($doctoresUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
    const horariosStruct = <?= json_encode($horariosStructUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?>;
    const horariosTexto  = <?= json_encode($horariosTextoUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?>;
    const citasOcupadas  = <?= json_encode($citasOcupadasUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
    const cedulaPrevia   = <?= json_encode($cedulaPreviaUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '""' ?>;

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

    function doctorDisponibleEn(cedula, fechaStr, horaStr) {
        const ced = String(cedula).trim();
        const fechaObj = new Date(fechaStr + 'T00:00:00');
        const jsDay = fechaObj.getDay();
        const diaISO = (jsDay === 0) ? 7 : jsDay;
        const horaHHMM = horaStr.substring(0, 5);

        const ocupado = citasOcupadas.some(c =>
            String(c.cedula).trim() === ced && c.fecha === fechaStr && c.hora === horaHHMM
        );
        if (ocupado) return false;

        const turnos = horariosStruct[ced] || [];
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

    function llenarEspecialidades() {
        const selectEsp = document.getElementById('filtro_especialidad');
        const especialidades = [...new Set(
            todosDoctores
                .map(d => (d.nombre_especialidad || '').trim())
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

    function actualizarDoctoresDisponibles() {
        const fecha      = document.getElementById('fecha_realizacion_cita').value;
        const hora       = document.getElementById('hora_cita').value;
        const espSel     = document.getElementById('filtro_especialidad').value;
        const selectDoc  = document.getElementById('cedula_profesional');
        const txtDisp    = document.getElementById('textoDisponibilidad');
        const boxHorario = document.getElementById('infoHorario');

        boxHorario.style.display = 'none';
        selectDoc.innerHTML = '';

        if (!Array.isArray(todosDoctores) || todosDoctores.length === 0) {
            selectDoc.innerHTML = '<option value="">-- No hay médicos registrados en DOCTOR --</option>';
            txtDisp.innerHTML = '<span style="color:#b91c1c;">No se encontraron registros en la tabla <strong>DOCTOR</strong>.</span>';
            return;
        }

        if (!fecha || !hora) {
            selectDoc.innerHTML = '<option value="">-- Primero elija fecha y hora --</option>';
            txtDisp.innerHTML = 'Seleccione primero la <strong>fecha</strong> y la <strong>hora</strong> para mostrar los médicos disponibles.';
            return;
        }

        const seleccionada = new Date(fecha + 'T' + hora);
        if (seleccionada <= new Date()) {
            selectDoc.innerHTML = '<option value="">-- Fecha u hora pasada --</option>';
            txtDisp.innerHTML = '<span style="color:#b91c1c;"><strong>Atención:</strong> La fecha y hora seleccionadas ya pasaron.</span>';
            return;
        }

        const disponibles = todosDoctores.filter(doc => {
            if (!doctorDisponibleEn(doc.cedula_profesional, fecha, hora)) return false;
            if (espSel && (doc.nombre_especialidad || '').trim() !== espSel) return false;
            return true;
        });

        if (disponibles.length === 0) {
            selectDoc.innerHTML = '<option value="">-- Ningún médico disponible --</option>';
            txtDisp.innerHTML = '<span style="color:#b91c1c;">Ningún médico disponible para <strong>' + fecha + '</strong> a las <strong>' + hora + '</strong>' + (espSel ? ' en <strong>' + espSel + '</strong>' : '') + '.</span>';
            return;
        }

        txtDisp.innerHTML = '<span style="color:#065f46;"><strong>' + disponibles.length + ' médico(s) disponible(s)</strong> para el ' + fecha + ' a las ' + hora + ':</span>';

        const optDefault = document.createElement('option');
        optDefault.value = '';
        optDefault.textContent = '-- Seleccione un médico (' + disponibles.length + ') --';
        selectDoc.appendChild(optDefault);

        disponibles.forEach(doc => {
            const opt = document.createElement('option');
            opt.value = String(doc.cedula_profesional).trim();
            const costo = parseFloat(doc.costo_esp || 0).toFixed(2);
            opt.textContent = `Dr(a). ${doc.nombre_doctor} ($${costo} · Cons. ${doc.num_consultorio})`;
            if (cedulaPrevia && String(cedulaPrevia).trim() === opt.value) {
                opt.selected = true;
            }
            selectDoc.appendChild(opt);
        });

        if (selectDoc.value) {
            mostrarHorarioDoctor();
        }
    }

    function mostrarHorarioDoctor() {
        const selectDoc = document.getElementById('cedula_profesional');
        const box = document.getElementById('infoHorario');
        const texto = document.getElementById('textoHorario');
        const cedula = String(selectDoc.value).trim();

        if (cedula && horariosTexto[cedula]) {
            texto.innerHTML = horariosTexto[cedula].join('<br>');
            box.style.display = 'block';
        } else if (cedula) {
            texto.innerHTML = '<em>Disponible.</em>';
            box.style.display = 'block';
        } else {
            box.style.display = 'none';
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        llenarEspecialidades();
        const inputFecha = document.getElementById('fecha_realizacion_cita');
        const inputHora  = document.getElementById('hora_cita');
        ['input', 'change', 'keyup', 'blur'].forEach(evt => {
            inputFecha.addEventListener(evt, actualizarDoctoresDisponibles);
            inputHora.addEventListener(evt, actualizarDoctoresDisponibles);
        });
        actualizarDoctoresDisponibles();
    });
</script>

</body>
</html>