<?php
// modulos/agendar_cita.php
// Procesa el agendamiento de citas médicas con validaciones de tiempo, jornada y empalmes

$erroresCita = $erroresCita ?? [];
$exitoCita   = $exitoCita ?? "";

$id_paciente_sel = $_POST['id_paciente'] ?? ($id_paciente_sel ?? '');
$cedula_sel      = $_POST['cedula_profesional'] ?? '';
$fecha_sel       = $_POST['fecha_realizacion_cita'] ?? '';
$hora_sel        = $_POST['hora_cita'] ?? '';

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["agendar_cita"])) {
    $id_paciente        = trim($_POST["id_paciente"] ?? '');
    $cedula_profesional = trim($_POST["cedula_profesional"] ?? '');
    $fecha_realizacion  = trim($_POST["fecha_realizacion_cita"] ?? '');
    $hora_cita          = trim($_POST["hora_cita"] ?? '');

    if ($id_paciente === '' || !ctype_digit($id_paciente)) {
        $erroresCita[] = "Debe seleccionar un paciente válido.";
    }
    if ($fecha_realizacion === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fecha_realizacion)) {
        $erroresCita[] = "Debe ingresar una fecha válida (AAAA-MM-DD).";
    }
    if ($hora_cita === '' || !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $hora_cita)) {
        $erroresCita[] = "Debe ingresar una hora válida (HH:MM).";
    }
    if ($cedula_profesional === '') {
        $erroresCita[] = "Debe seleccionar un médico disponible para la fecha y hora elegidas.";
    }

    $fechaHoraCita = null;
    if (empty($erroresCita)) {
        $fechaHoraCita   = DateTime::createFromFormat('Y-m-d H:i', $fecha_realizacion . ' ' . substr($hora_cita, 0, 5));
        $fechaHoraActual = new DateTime();

        if (!$fechaHoraCita) {
            $erroresCita[] = "La combinación de fecha y hora no es válida.";
        } elseif ($fechaHoraCita <= $fechaHoraActual) {
            $erroresCita[] = "No es posible agendar una cita en una fecha u hora pasada.";
        } else {
            $horasAnticipacion = ($fechaHoraCita->getTimestamp() - $fechaHoraActual->getTimestamp()) / 3600.0;
            $limiteMaximo      = (clone $fechaHoraActual)->modify('+3 months');

            if ($horasAnticipacion < 48.0) {
                $erroresCita[] = "La cita debe solicitarse con al menos 48 horas de anticipación.";
            } elseif ($fechaHoraCita > $limiteMaximo) {
                $erroresCita[] = "La cita no puede agendarse con más de 3 meses de anticipación.";
            }
        }
    }

    $doctorData = null;
    if (empty($erroresCita)) {
        $stmtPac = $conn->prepare("SELECT COUNT(*) FROM PACIENTE WHERE [$colPacId] = :id_paciente");
        $stmtPac->execute([':id_paciente' => $id_paciente]);
        if ((int)$stmtPac->fetchColumn() === 0) {
            $erroresCita[] = "El paciente seleccionado no existe en la base de datos.";
        }

        $selectEstatus = $colEstatusEmp ? "CAST(e.[$colEstatusEmp] AS VARCHAR(20)) AS estatus_emp" : "'1' AS estatus_emp";
        $stmtDoc = $conn->prepare("
            SELECT d.num_empleado, $selectEstatus
            FROM DOCTOR d
            INNER JOIN EMPLEADO e ON d.num_empleado = e.num_empleado
            WHERE d.cedula_profesional = :cedula
        ");
        $stmtDoc->execute([':cedula' => $cedula_profesional]);
        $doctorData = $stmtDoc->fetch();

        if (!$doctorData) {
            $erroresCita[] = "El médico seleccionado no existe.";
        } else {
            $est = strtoupper(trim((string)$doctorData['estatus_emp']));
            if (!in_array($est, ['1', 'ACTIVO', 'A', 'TRUE'])) {
                $erroresCita[] = "El médico seleccionado se encuentra inactivo.";
            }
        }
    }

    if (empty($erroresCita) && !empty($colsHorario) && $doctorData) {
        $valorRefHorario = (stripos($colEmpHorario, 'cedula') !== false) ? $cedula_profesional : $doctorData['num_empleado'];
        $stmtTurnosDoc = $conn->prepare("
            SELECT [$colDiaHorario] AS dia,
                   CONVERT(VARCHAR(5), [$colEntradaHor], 108) AS entrada,
                   CONVERT(VARCHAR(5), [$colSalidaHor], 108) AS salida
            FROM HORARIO
            WHERE [$colEmpHorario] = :ref_empleado
        ");
        $stmtTurnosDoc->execute([':ref_empleado' => $valorRefHorario]);
        $turnosDoc = $stmtTurnosDoc->fetchAll();

        if (count($turnosDoc) > 0) {
            $diaSemana = (int)date('N', strtotime($fecha_realizacion));
            $horaHHMM  = substr($hora_cita, 0, 5);
            $enHorario = false;

            foreach ($turnosDoc as $t) {
                $diaTurno = normalizarDiaISO($t['dia']);
                if ($diaTurno === $diaSemana) {
                    if ($t['entrada'] <= $t['salida']) {
                        if ($horaHHMM >= $t['entrada'] && $horaHHMM < $t['salida']) $enHorario = true;
                    } else {
                        if ($horaHHMM >= $t['entrada'] || $horaHHMM < $t['salida']) $enHorario = true;
                    }
                }
            }

            if (!$enHorario) {
                $erroresCita[] = "El médico seleccionado no labora en ese día u horario.";
            }
        }
    }

    if (empty($erroresCita)) {
        $filtroEstatus = $colEstatusCita ? "AND [$colEstatusCita] NOT LIKE 'Cancelada%'" : "";
        $stmtEmpalmeDoc = $conn->prepare("
            SELECT COUNT(*)
            FROM CITA
            WHERE [$colDocCita] = :cedula
              AND CAST([$colFechaCita] AS DATE) = :fecha
              AND CONVERT(VARCHAR(5), [$colHoraCita], 108) = :hora
              $filtroEstatus
        ");
        $stmtEmpalmeDoc->execute([
            ':cedula' => $cedula_profesional,
            ':fecha'  => $fecha_realizacion,
            ':hora'   => substr($hora_cita, 0, 5)
        ]);

        if ((int)$stmtEmpalmeDoc->fetchColumn() > 0) {
            $erroresCita[] = "El médico ya tiene una cita agendada en esa fecha y hora.";
        }
    }

    if (empty($erroresCita)) {
        $filtroEstatus = $colEstatusCita ? "AND [$colEstatusCita] NOT LIKE 'Cancelada%'" : "";
        $stmtEmpalmePac = $conn->prepare("
            SELECT COUNT(*)
            FROM CITA
            WHERE [$colPacCita] = :id_paciente
              AND CAST([$colFechaCita] AS DATE) = :fecha
              AND CONVERT(VARCHAR(5), [$colHoraCita], 108) = :hora
              $filtroEstatus
        ");
        $stmtEmpalmePac->execute([
            ':id_paciente' => $id_paciente,
            ':fecha'       => $fecha_realizacion,
            ':hora'        => substr($hora_cita, 0, 5)
        ]);

        if ((int)$stmtEmpalmePac->fetchColumn() > 0) {
            $erroresCita[] = "El paciente ya tiene otra cita agendada exactamente a esa misma fecha y hora.";
        }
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

            $camposInsert  = [];
            $valoresInsert = [];
            $paramsInsert  = [
                ':id_paciente'       => $id_paciente,
                ':cedula'            => $cedula_profesional,
                ':fecha_realizacion' => $fecha_realizacion,
                ':hora_cita'         => substr($hora_cita, 0, 5) . ':00'
            ];

            $folioGenerado = null;
            if (!$citaEsIdentity) {
                $folioGenerado = obtenerSiguienteId($conn, 'CITA', $colFolioCita);
                $camposInsert[]  = "[$colFolioCita]";
                $valoresInsert[] = ":folio_cita";
                $paramsInsert[':folio_cita'] = $folioGenerado;
            }

            $camposInsert[]  = "[$colPacCita]";
            $valoresInsert[] = ":id_paciente";

            $camposInsert[]  = "[$colDocCita]";
            $valoresInsert[] = ":cedula";

            $camposInsert[]  = "[$colFechaCita]";
            $valoresInsert[] = ":fecha_realizacion";

            $camposInsert[]  = "[$colHoraCita]";
            $valoresInsert[] = ":hora_cita";

            if ($colFechaAgend) {
                $camposInsert[]  = "[$colFechaAgend]";
                $valoresInsert[] = "GETDATE()";
            }
            if ($colEstatusCita) {
                $camposInsert[]  = "[$colEstatusCita]";
                $valoresInsert[] = "'Agendada pendiente de pago'";
            }

            $sqlInsert = "INSERT INTO CITA (" . implode(', ', $camposInsert) . ") VALUES (" . implode(', ', $valoresInsert) . ")";
            $stmtInsert = $conn->prepare($sqlInsert);
            $stmtInsert->execute($paramsInsert);

            if ($citaEsIdentity || !$folioGenerado) {
                $folioGenerado = obtenerUltimoIdTabla($conn, 'CITA', $colFolioCita);
            }
            $conn->commit();

            $exitoCita = "Cita agendada con éxito" . ($folioGenerado ? ". Folio asignado: #" . $folioGenerado : "") . ". Plazo de pago: 8 horas.";
            $id_paciente_sel = $cedula_sel = $fecha_sel = $hora_sel = '';
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $erroresCita[] = "Error al guardar en SQL Server: " . $e->getMessage();
        }
    }
}
