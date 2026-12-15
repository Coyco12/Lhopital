<?php
// recepcion_agendar_cita.php
// Módulo independiente para que Recepción agende citas a pacientes

require_once __DIR__ . '/empleado_auth.php';
empleadoSesion();
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/helpers.php';

$identidadRecepcion = empleadoExigir($conn, 'recepcionista');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empleadoCsrf($_POST['csrf_recepcion'] ?? null)) {
    http_response_code(403);
    exit('Solicitud no válida. Vuelva al portal de recepción.');
}

if (!function_exists('agendarRecepH')) {
    function agendarRecepH($val): string {
        return htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
    }
}

date_default_timezone_set('America/Mexico_City');

$csrfRecep   = $_SESSION['empleado_csrf'] ?? '';
$erroresCita = [];
$exitoCita   = '';

$esqCita         = obtenerEsquemaTabla($conn, 'CITA') ?? [];
$esqPaciente     = obtenerEsquemaTabla($conn, 'PACIENTE') ?? [];
$esqEmpleado     = obtenerEsquemaTabla($conn, 'EMPLEADO') ?? [];
$esqDoctor       = obtenerEsquemaTabla($conn, 'DOCTOR') ?? [];
$esqEspecialidad = obtenerEsquemaTabla($conn, 'ESPECIALIDAD') ?? [];
$esqHorario      = obtenerEsquemaTabla($conn, 'HORARIO') ?? [];

$colsCita         = array_column($esqCita, 'COLUMN_NAME');
$colsPaciente     = array_column($esqPaciente, 'COLUMN_NAME');
$colsEmpleado     = array_column($esqEmpleado, 'COLUMN_NAME');
$colsDoctor       = array_column($esqDoctor, 'COLUMN_NAME');
$colsEspecialidad = array_column($esqEspecialidad, 'COLUMN_NAME');
$colsHorario      = array_column($esqHorario, 'COLUMN_NAME');

$colFolioCita   = buscarColumna($colsCita, ['folio_cita', 'folio', 'id_cita']) ?? ($colsCita[0] ?? 'folio_cita');
$colPacCita     = buscarColumna($colsCita, ['id_paciente', 'paciente']) ?? 'id_paciente';
$colDocCita     = buscarColumna($colsCita, ['cedula_profesional', 'cedula', 'doctor', 'medico']) ?? 'cedula_profesional';
$colFechaRegC   = buscarColumna($colsCita, ['fecha_cita_registro', 'fecha_registro', 'registro', 'creacion']);
$colFechaCita   = buscarColumna($colsCita, ['fecha_cita_agendada', 'fecha_realizacion', 'fecha_cita', 'agendada'], 'registro')
    ?? buscarColumna($colsCita, ['fecha'], 'registro')
    ?? 'fecha_cita_agendada';
$colHoraCita    = buscarColumna($colsCita, ['hora_cita', 'hora']) ?? 'hora_cita';
$colEstatusCita = buscarColumna($colsCita, ['estatus_cita', 'estatus', 'estado']);

$colPacId       = buscarColumna($colsPaciente, ['id_paciente', 'id']) ?? 'id_paciente';
$colEmpNum      = buscarColumna($colsEmpleado, ['num_empleado']) ?? 'num_empleado';
$colEstatusEmp  = buscarColumna($colsEmpleado, ['status', 'estatus', 'estado', 'activo']);
$colEmpStatus   = $colEstatusEmp;

$colFolioCita   = buscarColumna($colsCita, ['folio_cita', 'folio', 'id_cita']) ?? ($colsCita[0] ?? 'folio_cita');
$colPacCita     = buscarColumna($colsCita, ['id_paciente', 'paciente']) ?? 'id_paciente';
$colDocCita     = buscarColumna($colsCita, ['cedula_profesional', 'cedula', 'doctor', 'medico']) ?? 'cedula_profesional';
$colFechaRegC   = buscarColumna($colsCita, ['fecha_cita_registro', 'fecha_registro', 'registro', 'creacion']);
$colFechaCita   = buscarColumna($colsCita, ['fecha_cita_agendada', 'fecha_realizacion', 'fecha_cita', 'agendada'], 'registro')
    ?? buscarColumna($colsCita, ['fecha'], 'registro')
    ?? 'fecha_cita_agendada';
$colFechaAgend  = $colFechaRegC ?? $colFechaCita;
$colHoraCita    = buscarColumna($colsCita, ['hora_cita', 'hora']) ?? 'hora_cita';
$colEstatusCita = buscarColumna($colsCita, ['estatus_cita', 'estatus', 'estado']);

$colDocCedula = buscarColumna($colsDoctor, ['cedula_profesional', 'cedula']) ?? 'cedula_profesional';
$colDocEspFk  = buscarColumna($colsDoctor, ['id_especialidad', 'especialidad']) ?? 'id_especialidad';
$colDocCons   = buscarColumna($colsDoctor, ['num_consultorio', 'consultorio']) ?? 'num_consultorio';
$colDocEmpFk  = buscarColumna($colsDoctor, ['num_empleado']) ?? 'num_empleado';

$colEspId     = buscarColumna($colsEspecialidad, ['id_especialidad', 'id']) ?? 'id_especialidad';
$colEspNombre = buscarColumna($colsEspecialidad, ['nombre_especialidad', 'nombre']) ?? 'nombre_especialidad';
$colCostoEsp  = buscarColumna($colsEspecialidad, ['costo', 'precio', 'tarifa', 'monto']);

$colEmpHorario = buscarColumna($colsHorario, ['num_empleado', 'empleado', 'cedula', 'doctor']) ?? 'num_empleado';
$colDiaHorario = buscarColumna($colsHorario, ['dia_semana', 'dia']) ?? 'dia_semana';
$colEntradaHor = buscarColumna($colsHorario, ['hora_entrada', 'entrada', 'inicio', 'abre']) ?? 'hora_entrada';
$colSalidaHor  = buscarColumna($colsHorario, ['hora_salida', 'salida', 'fin', 'cierra']) ?? 'hora_salida';

$id_paciente_sel = $_POST['id_paciente'] ?? '';
$cedula_sel      = $_POST['cedula_profesional'] ?? '';
$fecha_sel       = $_POST['fecha_realizacion_cita'] ?? '';
$hora_sel        = $_POST['hora_cita'] ?? '';

if (file_exists(__DIR__ . '/modulos/agendar_cita.php')) {
    require __DIR__ . '/modulos/agendar_cita.php';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['agendar_cita']) && empty($exitoCita) && empty($erroresCita)) {
    $idPacPost = trim($_POST['id_paciente'] ?? '');
    $cedPost   = trim($_POST['cedula_profesional'] ?? '');
    $fechaPost = trim($_POST['fecha_realizacion_cita'] ?? '');
    $horaPost  = trim($_POST['hora_cita'] ?? '');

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

            if ($colFechaRegC && strtolower($colFechaRegC) !== strtolower($colFechaCita)) {
                $cCols[] = "[$colFechaRegC]"; $cVals[] = "GETDATE()";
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
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $erroresCita[] = 'Error al guardar la cita: ' . $e->getMessage();
        }
    }
}

$exprNombrePac = construirExpresionNombre($colsPaciente, 'p', $colPacId);
$pacientes = $conn->query("
    SELECT p.[$colPacId] AS id_paciente,
           $exprNombrePac AS nombre_completo
    FROM PACIENTE p
    ORDER BY p.[$colPacId] DESC
")->fetchAll();

$exprNombreDoc = construirExpresionNombre($colsEmpleado, 'e', $colEmpNum);
$selectCosto   = $colCostoEsp ? "CAST(ISNULL(esp.[$colCostoEsp], 0) AS FLOAT) AS costo_esp" : "0.0 AS costo_esp";
$whereActivo   = $colEmpStatus
    ? "WHERE UPPER(LTRIM(RTRIM(CAST(e.[$colEmpStatus] AS VARCHAR(20))))) IN ('1', 'ACTIVO', 'A', 'TRUE')"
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
    <title>Agendar Cita — Recepción LHOPITAL</title>
    <link rel="stylesheet" href="estilos.css">
    <style>
        .barra-superior-modulo {
            max-width: 760px;
            margin: 1.25rem auto 0;
            padding: 0 1rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 0.75rem;
        }
        .btn-volver-recep {
            display: inline-block;
            text-decoration: none;
            background: #334155;
            color: #fff;
            font-weight: 600;
            padding: 0.55rem 0.95rem;
            border-radius: 6px;
        }
    </style>
</head>
<body>

<header>
    <h1>Hospital LHOPITAL — Agendar Cita</h1>
    <p>Recepción: <strong><?= agendarRecepH($nombreSesionRecep) ?></strong> · <a href="logout.php">Cerrar sesión</a></p>
</header>

<div class="barra-superior-modulo">
    <a href="portal_recepcionista.php" class="btn-volver-recep">← Volver a Recepción</a>
</div>

<div class="container" style="grid-template-columns: 1fr; max-width: 760px; margin-top: 1rem;">
    <div class="card" style="align-self: start;">
        <h2>Crear Cita para Paciente</h2>

        <?php if (!empty($exitoCita)): ?>
            <div class="alert alert-success">
                <?= agendarRecepH(aUtf8($exitoCita)) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($erroresCita)): ?>
            <div class="alert alert-error">
                <strong>No se pudo agendar la cita:</strong>
                <ul>
                    <?php foreach ($erroresCita as $err): ?>
                        <li><?= agendarRecepH(aUtf8($err)) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <form method="POST" action="recepcion_agendar_cita.php" id="formCitaRecep" onsubmit="return validarFormularioCita()">
            <input type="hidden" name="csrf_recepcion" value="<?= agendarRecepH($csrfRecep) ?>">

            <div class="form-group">
                <label for="id_paciente">Paciente *</label>
                <select name="id_paciente" id="id_paciente" required>
                    <option value="">-- Seleccione un paciente --</option>
                    <?php foreach ($pacientes as $pac): ?>
                        <option value="<?= agendarRecepH((string)$pac['id_paciente']) ?>" <?= ((string)$id_paciente_sel === (string)$pac['id_paciente']) ? 'selected' : '' ?>>
                            #<?= agendarRecepH((string)$pac['id_paciente']) ?> — <?= agendarRecepH(aUtf8($pac['nombre_completo'])) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
                <div class="form-group">
                    <label for="fecha_realizacion_cita">Fecha *</label>
                    <input type="date" name="fecha_realizacion_cita" id="fecha_realizacion_cita"
                           min="<?= date('Y-m-d') ?>"
                           value="<?= agendarRecepH($fecha_sel) ?>" required>
                </div>

                <div class="form-group">
                    <div class="form-group">
                 <label for="hora_cita">Hora de la Cita *</label>
                  <select name="hora_cita" id="hora_cita" required onchange="actualizarDoctoresDisponibles()">
                    <option value="">-- Seleccione una hora --</option>
                    <?php
                       $horaPrevia = substr((string)($hora_sel ?? ''), 0, 5);
                      for ($h = 7; $h <= 20; $h++):
                      $hhmm = sprintf('%02d:00', $h);
                        $selected = ($horaPrevia === $hhmm) ? 'selected' : '';
                   ?>
                <option value="<?= $hhmm ?>" <?= $selected ?>><?= $hhmm ?></option>
                      <?php endfor; ?>
                  </select>
                </div>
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

<script>
const todosDoctores  = <?= json_encode($doctoresUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
const horariosStruct = <?= json_encode($horariosStructUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?>;
const horariosTexto  = <?= json_encode($horariosTextoUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?>;
const citasOcupadas  = <?= json_encode($citasOcupadasUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
const cedulaPrevia   = <?= json_encode($cedulaPreviaUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '""' ?>;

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

    const fecha  = fechaEl ? String(fechaEl.value || '').trim() : '';
    const hora   = horaEl ? String(horaEl.value || '').trim() : '';
    const espSel = espEl ? String(espEl.value || '').trim() : '';

    if (boxHorario) boxHorario.style.display = 'none';
    selectDoc.innerHTML = '';

    if (!Array.isArray(todosDoctores) || todosDoctores.length === 0) {
        selectDoc.innerHTML = '<option value="">-- No hay médicos registrados --</option>';
        txtDisp.innerHTML = '<span style="color:#b91c1c;">No se encontraron médicos en la base de datos.</span>';
        return;
    }

    if (!fecha || !hora) {
        selectDoc.innerHTML = '<option value="">-- Primero elija fecha y hora (' + todosDoctores.length + ' médicos) --</option>';
        txtDisp.innerHTML = 'Seleccione <strong>fecha</strong> y <strong>hora</strong> para mostrar médicos disponibles (' + todosDoctores.length + ' cargados).';
        return;
    }

    const esHoraExacta = /^(?:[01]\d|2[0-3]):00$/.test(hora.substring(0, 5));
    if (!esHoraExacta) {
        selectDoc.innerHTML = '<option value="">-- Seleccione una hora exacta (:00) --</option>';
        txtDisp.innerHTML = '<span style="color:#b91c1c;">Las citas solo se pueden agendar en <strong>horas exactas</strong> (por ejemplo <strong>09:00</strong> o <strong>14:00</strong>, nunca 6:23).</span>';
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