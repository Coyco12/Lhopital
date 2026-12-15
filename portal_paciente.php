<?php
// portal_paciente.php - Panel del paciente: crear citas, pagar citas, ver citas, cancelar citas y cerrar sesión

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/helpers.php';

date_default_timezone_set('America/Mexico_City');

$rol = strtolower(trim((string)($_SESSION['rol'] ?? '')));
$idPaciente = $_SESSION['id_paciente'] ?? null;

if (empty($idPaciente) || $rol !== 'paciente') {
    if (file_exists(__DIR__ . '/login_paciente.php')) {
        header('Location: login_paciente.php');
        exit;
    }
    header('Location: index.php');
    exit;
}

$idPacienteInt  = is_numeric($idPaciente) ? (int)$idPaciente : 0;
$nombrePaciente = $_SESSION['nombre_paciente'] ?? ($_SESSION['usuario'] ?? 'Paciente');

$erroresCita = [];
$exitoCita   = '';
$erroresPago = [];
$exitoPago   = '';
$erroresCanc = [];
$exitoCanc   = '';
$errorCarga  = '';

$citas          = [];
$doctores       = [];
$horariosStruct = [];
$horariosTexto  = [];
$citasOcupadas  = [];

if (!function_exists('sincronizarEstatusCitasPortal')) {
    function sincronizarEstatusCitasPortal(
        PDO $conn,
        ?string $colEstatusCita,
        string $colFolioCita,
        string $colFechaCita,
        string $colHoraCita,
        ?string $colFechaReg,
        array $esqCitaCancelada,
        ?string $colCancId,
        ?string $colCancFolio,
        ?string $colCancMontoB,
        ?string $colCancPorc,
        ?string $colCancMontoD,
        ?string $colCancFecha,
        ?string $colCancMotivo
    ): void {
        if (!$colEstatusCita) {
            return;
        }

        $exprFhCita = function_exists('construirExpresionFechaHoraCita')
            ? construirExpresionFechaHoraCita('c', $colFechaCita, $colHoraCita)
            : "DATEADD(SECOND, DATEDIFF(SECOND, 0, CAST(c.[$colHoraCita] AS TIME)), CAST(CAST(c.[$colFechaCita] AS DATE) AS DATETIME))";

        // 1) Citas vencidas (+30 min de tolerancia) sin cancelar ni atender -> 'No acudió'
        $conn->exec("
            UPDATE c
            SET c.[$colEstatusCita] = 'No acudió'
            FROM CITA c
            WHERE LOWER(LTRIM(RTRIM(CAST(c.[$colEstatusCita] AS VARCHAR(50))))) NOT LIKE 'cancelad%'
              AND LOWER(LTRIM(RTRIM(CAST(c.[$colEstatusCita] AS VARCHAR(50))))) NOT IN ('atendida', 'no acudió', 'no acudio')
              AND DATEADD(MINUTE, 30, $exprFhCita) < GETDATE()
        ");

        // 2) Pendientes de pago con 8 horas o más desde su creación -> 'Cancelada falta de pago'
        if ($colFechaReg) {
            $stmtVencPago = $conn->query("
                SELECT c.[$colFolioCita] AS folio_cita
                FROM CITA c
                WHERE LOWER(LTRIM(RTRIM(CAST(c.[$colEstatusCita] AS VARCHAR(50))))) IN ('agendada pendiente de pago', 'pendiente de pago', 'pendiente')
                  AND c.[$colFechaReg] IS NOT NULL
                  AND DATEADD(HOUR, 8, CAST(c.[$colFechaReg] AS DATETIME)) <= GETDATE()
            ");
            $foliosFaltaPago = $stmtVencPago ? $stmtVencPago->fetchAll(PDO::FETCH_COLUMN) : [];

            foreach ($foliosFaltaPago as $folFP) {
                $folInt = (int)$folFP;
                $conn->beginTransaction();
                try {
                    $conn->prepare("
                        UPDATE CITA
                        SET [$colEstatusCita] = 'Cancelada falta de pago'
                        WHERE [$colFolioCita] = :folio
                          AND LOWER(LTRIM(RTRIM(CAST([$colEstatusCita] AS VARCHAR(50))))) IN ('agendada pendiente de pago', 'pendiente de pago', 'pendiente')
                    ")->execute([':folio' => $folInt]);

                    if (!empty($esqCitaCancelada) && $colCancFolio) {
                        $stmtYaCC = $conn->prepare("SELECT COUNT(*) FROM CITA_CANCELADA WHERE [$colCancFolio] = :folio");
                        $stmtYaCC->execute([':folio' => $folInt]);
                        if ((int)$stmtYaCC->fetchColumn() === 0) {
                            $colsCalc = function_exists('obtenerColumnasCalculadas')
                                ? array_flip(obtenerColumnasCalculadas($conn, 'CITA_CANCELADA'))
                                : [];
                            $ccCols = [];
                            $ccVals = [];
                            $ccParams = [];
                            $k = 0;

                            foreach ($esqCitaCancelada as $meta) {
                                $cName = $meta['COLUMN_NAME'];
                                $cLow  = strtolower($cName);
                                $dType = strtolower($meta['DATA_TYPE']);
                                $isNull = ($meta['IS_NULLABLE'] === 'YES');
                                $hasDef = ($meta['COLUMN_DEFAULT'] !== null);
                                $isIdent = ((int)$meta['IS_IDENTITY'] === 1);

                                if ($isIdent || isset($colsCalc[$cLow])) {
                                    continue;
                                }

                                $val = null;
                                $incluir = false;

                                if ($colCancId && $cName === $colCancId && function_exists('obtenerSiguienteId')) {
                                    $val = obtenerSiguienteId($conn, 'CITA_CANCELADA', $colCancId);
                                    $incluir = true;
                                } elseif ($cName === $colCancFolio) {
                                    $val = $folInt;
                                    $incluir = true;
                                } elseif ($colCancMontoB && $cName === $colCancMontoB) {
                                    $val = 0.00;
                                    $incluir = true;
                                } elseif ($colCancPorc && $cName === $colCancPorc) {
                                    $val = 0.00;
                                    $incluir = true;
                                } elseif ($colCancMontoD && $cName === $colCancMontoD && !$hasDef) {
                                    $val = 0.00;
                                    $incluir = true;
                                } elseif ($colCancFecha && $cName === $colCancFecha) {
                                    $val = date('Y-m-d H:i:s');
                                    $incluir = true;
                                } elseif ($colCancMotivo && $cName === $colCancMotivo) {
                                    $val = 'Cancelada automáticamente por falta de pago tras 8 horas.';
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
                                    $pKey = ":cc_fp_" . ($k++);
                                    $ccCols[] = "[$cName]";
                                    $ccVals[] = $pKey;
                                    $ccParams[$pKey] = $val;
                                }
                            }

                            if (!empty($ccCols)) {
                                $conn->prepare("INSERT INTO CITA_CANCELADA (" . implode(', ', $ccCols) . ") VALUES (" . implode(', ', $ccVals) . ")")
                                     ->execute($ccParams);
                            }
                        }
                    }

                    $conn->commit();
                } catch (Throwable $e) {
                    if ($conn->inTransaction()) {
                        $conn->rollBack();
                    }
                }
            }
        }
    }
}

try {
    $esqCita          = obtenerEsquemaTabla($conn, 'CITA') ?? [];
    $esqPaciente      = obtenerEsquemaTabla($conn, 'PACIENTE') ?? [];
    $esqDoctor        = obtenerEsquemaTabla($conn, 'DOCTOR') ?? [];
    $esqEmpleado      = obtenerEsquemaTabla($conn, 'EMPLEADO') ?? [];
    $esqEspecialidad  = obtenerEsquemaTabla($conn, 'ESPECIALIDAD') ?? [];
    $esqHorario       = obtenerEsquemaTabla($conn, 'HORARIO') ?? [];
    $esqPagoCita      = obtenerEsquemaTabla($conn, 'PAGO_CITA') ?? [];
    $esqCitaCancelada = obtenerEsquemaTabla($conn, 'CITA_CANCELADA') ?? [];

    $colsCita         = array_column($esqCita, 'COLUMN_NAME');
    $colsPaciente     = array_column($esqPaciente, 'COLUMN_NAME');
    $colsDoctor       = array_column($esqDoctor, 'COLUMN_NAME');
    $colsEmpleado     = array_column($esqEmpleado, 'COLUMN_NAME');
    $colsEspecialidad = array_column($esqEspecialidad, 'COLUMN_NAME');
    $colsHorario      = array_column($esqHorario, 'COLUMN_NAME');
    $colsPagoCita     = array_column($esqPagoCita, 'COLUMN_NAME');
    $colsCanc         = array_column($esqCitaCancelada, 'COLUMN_NAME');

    $findCol = function (array $cols, array $candidates, ?string $exclude = null): ?string {
        foreach ($candidates as $cand) {
            foreach ($cols as $col) {
                if ($exclude && stripos($col, $exclude) !== false) continue;
                if (strcasecmp($col, $cand) === 0) return $col;
            }
        }
        foreach ($candidates as $cand) {
            foreach ($cols as $col) {
                if ($exclude && stripos($col, $exclude) !== false) continue;
                if (stripos($col, $cand) !== false) return $col;
            }
        }
        return null;
    };

    $colFolioCita    = $findCol($colsCita, ['folio_cita', 'folio', 'id_cita', 'id']) ?? 'folio_cita';
    $colPacCita      = $findCol($colsCita, ['id_paciente', 'paciente_id', 'paciente']) ?? 'id_paciente';
    $colDocCita      = $findCol($colsCita, ['cedula_profesional', 'cedula', 'id_medico', 'id_doctor', 'doctor', 'medico']) ?? 'cedula_profesional';
    $colFechaReg     = $findCol($colsCita, ['fecha_cita_registro', 'fecha_registro', 'registro', 'creacion']);
    $colFechaCita    = $findCol($colsCita, ['fecha_cita_agendada', 'fecha_realizacion', 'fecha_cita', 'agendada', 'fecha'], 'registro') ?? 'fecha_cita_agendada';
    $colHoraCita     = $findCol($colsCita, ['hora_cita', 'hora']) ?? 'hora_cita';
    $colEstatusCita  = $findCol($colsCita, ['estatus_cita', 'estatus', 'estado', 'situacion']);

    $colPacId        = $findCol($colsPaciente, ['id_paciente', 'id']) ?? 'id_paciente';
    $colDocCedula    = $findCol($colsDoctor, ['cedula_profesional', 'cedula']) ?? 'cedula_profesional';
    $colDocEmpFk     = $findCol($colsDoctor, ['num_empleado', 'id_empleado']) ?? 'num_empleado';
    $colDocEspFk     = $findCol($colsDoctor, ['id_especialidad', 'especialidad']) ?? 'id_especialidad';
    $colDocCons      = $findCol($colsDoctor, ['num_consultorio', 'consultorio']) ?? 'num_consultorio';

    $colEmpNum       = $findCol($colsEmpleado, ['num_empleado', 'id_empleado']) ?? 'num_empleado';
    $colEmpNom1      = $findCol($colsEmpleado, ['primer_nombre', 'nombre']) ?? 'primer_nombre';
    $colEmpApPat     = $findCol($colsEmpleado, ['apellido_paterno', 'apellido']) ?? 'apellido_paterno';
    $colEmpStatus    = $findCol($colsEmpleado, ['status', 'estatus', 'activo']);

    $colEspId        = $findCol($colsEspecialidad, ['id_especialidad', 'id']) ?? 'id_especialidad';
    $colEspNombre    = $findCol($colsEspecialidad, ['nombre_especialidad', 'nombre']) ?? 'nombre_especialidad';
    $colCostoEsp     = $findCol($colsEspecialidad, ['costo', 'precio', 'tarifa', 'monto']);

    $colHorEmpFk     = $findCol($colsHorario, ['num_empleado', 'cedula_profesional', 'cedula', 'doctor']) ?? 'num_empleado';
    $colHorDia       = $findCol($colsHorario, ['dia_semana', 'dia']);
    $colHorEntrada   = $findCol($colsHorario, ['hora_entrada', 'entrada']);
    $colHorSalida    = $findCol($colsHorario, ['hora_salida', 'salida']);

    $colPagoId       = $findCol($colsPagoCita, ['id_pago_cita', 'id_pago', 'folio_pago', 'id']);
    $colPagoFolio    = $findCol($colsPagoCita, ['folio_cita', 'folio', 'id_cita']);
    $colPagoPacFk    = $findCol($colsPagoCita, ['id_paciente', 'paciente_id', 'paciente']);
    $colPagoMonto    = $findCol($colsPagoCita, ['monto', 'monto_pagado', 'total', 'importe']);
    $colPagoEstatus  = $findCol($colsPagoCita, ['estatus_pago', 'estatus', 'estado']);
    $colPagoFecha    = $findCol($colsPagoCita, ['fecha_pago', 'fecha', 'registro']);
    $colPagoMetodo   = $findCol($colsPagoCita, ['metodo_de_pago', 'metodo_pago', 'metodo']);

    $colCancId       = $findCol($colsCanc, ['id_cita_cancelada', 'id_cancelacion', 'id']);
    $colCancFolio    = $findCol($colsCanc, ['folio_cita', 'folio', 'id_cita']);
    $colCancMontoB   = $findCol($colsCanc, ['monto_base', 'base', 'costo']);
    $colCancPorc     = $findCol($colsCanc, ['porcentaje_devolucion', 'porcentaje', 'reembolso']);
    $colCancMontoD   = $findCol($colsCanc, ['monto_devuelto', 'devolucion']);
    $colCancFecha    = $findCol($colsCanc, ['fecha_cancelacion', 'fecha']);
    $colCancMotivo   = $findCol($colsCanc, ['motivo', 'observacion']);

    $tieneFnPorcentaje = function_exists('existeFuncionEscalar') ? existeFuncionEscalar($conn, 'dbo.fn_CalcularPorcentajeReembolso') : false;
    $tieneFnMonto      = function_exists('existeFuncionEscalar') ? existeFuncionEscalar($conn, 'dbo.fn_CalcularMontoDevolucion') : false;

    $exprBase = $colCostoEsp ? "CAST(ISNULL(esp.[$colCostoEsp], 0) AS DECIMAL(10,2))" : "CAST(0 AS DECIMAL(10,2))";

    if ($idPacienteInt <= 0) {
        $errorCarga = "No se encontró un ID de paciente válido en la sesión actual.";
    }

    sincronizarEstatusCitasPortal(
        $conn,
        $colEstatusCita,
        $colFolioCita,
        $colFechaCita,
        $colHoraCita,
        $colFechaReg,
        $esqCitaCancelada,
        $colCancId,
        $colCancFolio,
        $colCancMontoB,
        $colCancPorc,
        $colCancMontoD,
        $colCancFecha,
        $colCancMotivo
    );

    // =========================================================================
    // 1. CREAR CITA DESDE EL PORTAL DEL PACIENTE
    // =========================================================================
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['agendar_cita']) && $idPacienteInt > 0) {
        $cedulaProf = trim($_POST['cedula_profesional'] ?? '');
        $fechaCita  = trim($_POST['fecha_cita'] ?? '');
        $horaCita   = trim($_POST['hora_cita'] ?? '');

        if ($fechaCita === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaCita)) {
            $erroresCita[] = "Seleccione una fecha válida.";
        }
        if ($horaCita === '' || !preg_match('/^(?:[01]\d|2[0-3]):00(?::00)?$/', $horaCita)) {
            $erroresCita[] = "Solo se permiten citas en horas exactas (minutos en :00, por ejemplo 09:00).";
        }
        if ($cedulaProf === '') {
            $erroresCita[] = "Seleccione un médico disponible.";
        }

        if (empty($erroresCita)) {
            $dtCita = DateTime::createFromFormat('Y-m-d H:i', $fechaCita . ' ' . substr($horaCita, 0, 5));
            $ahora  = new DateTime();

            if (!$dtCita) {
                $erroresCita[] = "La fecha y hora no son válidas.";
            } elseif ($dtCita <= $ahora) {
                $erroresCita[] = "No puede agendar una cita en una fecha u hora pasada.";
            } else {
                $horasAnt = ($dtCita->getTimestamp() - $ahora->getTimestamp()) / 3600.0;
                $limite3M = (clone $ahora)->modify('+3 months');
                if ($horasAnt < 48.0) {
                    $erroresCita[] = "La cita debe solicitarse con al menos 48 horas de anticipación.";
                } elseif ($dtCita > $limite3M) {
                    $erroresCita[] = "La cita no puede agendarse con más de 3 meses de anticipación.";
                }
            }
        }

        if (empty($erroresCita)) {
            $stmtPac = $conn->prepare("SELECT COUNT(*) FROM PACIENTE WHERE [$colPacId] = :id_pac");
            $stmtPac->execute([':id_pac' => $idPacienteInt]);
            if ((int)$stmtPac->fetchColumn() === 0) {
                $erroresCita[] = "El paciente no existe en la base de datos.";
            }

            $filtroNoCanc = $colEstatusCita ? "AND LOWER([$colEstatusCita]) NOT LIKE 'cancelad%'" : "";
            $stmtEmpDoc = $conn->prepare("
                SELECT COUNT(*) FROM CITA
                WHERE CAST([$colDocCita] AS VARCHAR(50)) = :ced
                  AND CAST([$colFechaCita] AS DATE) = :fecha
                  AND CONVERT(VARCHAR(5), [$colHoraCita], 108) = :hora
                  $filtroNoCanc
            ");
            $stmtEmpDoc->execute([
                ':ced'   => $cedulaProf,
                ':fecha' => $fechaCita,
                ':hora'  => substr($horaCita, 0, 5)
            ]);
            if ((int)$stmtEmpDoc->fetchColumn() > 0) {
                $erroresCita[] = "El médico ya tiene una cita ocupada en esa fecha y hora.";
            }

            $stmtEmpPac = $conn->prepare("
                SELECT COUNT(*) FROM CITA
                WHERE [$colPacCita] = :id_pac
                  AND CAST([$colFechaCita] AS DATE) = :fecha
                  AND CONVERT(VARCHAR(5), [$colHoraCita], 108) = :hora
                  $filtroNoCanc
            ");
            $stmtEmpPac->execute([
                ':id_pac' => $idPacienteInt,
                ':fecha'  => $fechaCita,
                ':hora'   => substr($horaCita, 0, 5)
            ]);
            if ((int)$stmtEmpPac->fetchColumn() > 0) {
                $erroresCita[] = "Ya tienes una cita agendada exactamente a esa fecha y hora.";
            }
        }

        if (empty($erroresCita)) {
            try {
                $conn->beginTransaction();

                $colsCalcCita = function_exists('obtenerColumnasCalculadas')
                    ? array_flip(obtenerColumnasCalculadas($conn, 'CITA'))
                    : [];

                $mapInsert  = [];
                $paramsIns  = [];
                $folioNuevo = null;

                foreach ($esqCita as $meta) {
                    $cName   = $meta['COLUMN_NAME'];
                    $cLow    = strtolower($cName);
                    $dType   = strtolower($meta['DATA_TYPE']);
                    $isNull  = ($meta['IS_NULLABLE'] === 'YES');
                    $hasDef  = ($meta['COLUMN_DEFAULT'] !== null);
                    $isIdent = ((int)$meta['IS_IDENTITY'] === 1);

                    if ($isIdent || isset($colsCalcCita[$cLow]) || isset($mapInsert[$cLow])) {
                        continue;
                    }

                    if ($cLow === strtolower($colFolioCita)) {
                        if (function_exists('obtenerSiguienteId')) {
                            $folioNuevo = obtenerSiguienteId($conn, 'CITA', $colFolioCita);
                            $mapInsert[$cLow] = ["[$cName]", ":folio"];
                            $paramsIns[':folio'] = $folioNuevo;
                        }
                    } elseif ($cLow === strtolower($colPacCita)) {
                        $mapInsert[$cLow] = ["[$cName]", ":id_pac"];
                        $paramsIns[':id_pac'] = $idPacienteInt;
                    } elseif ($cLow === strtolower($colDocCita)) {
                        $mapInsert[$cLow] = ["[$cName]", ":ced"];
                        $paramsIns[':ced'] = $cedulaProf;
                    } elseif ($cLow === strtolower($colFechaCita)) {
                        $mapInsert[$cLow] = ["[$cName]", ":fecha"];
                        $paramsIns[':fecha'] = $fechaCita;
                    } elseif ($colFechaReg && $cLow === strtolower($colFechaReg)) {
                        $mapInsert[$cLow] = ["[$cName]", "GETDATE()"];
                    } elseif ($cLow === strtolower($colHoraCita)) {
                        $mapInsert[$cLow] = ["[$cName]", ":hora"];
                        $paramsIns[':hora'] = substr($horaCita, 0, 5) . ':00';
                    } elseif ($colEstatusCita && $cLow === strtolower($colEstatusCita)) {
                        $mapInsert[$cLow] = ["[$cName]", "'Agendada pendiente de pago'"];
                    } elseif (!$isNull && !$hasDef) {
                        $pKey = ":extra_" . count($paramsIns);
                        if (in_array($dType, ['int', 'bigint', 'smallint', 'tinyint', 'decimal', 'numeric', 'float', 'real'])) {
                            $paramsIns[$pKey] = 0;
                        } elseif ($dType === 'bit') {
                            $paramsIns[$pKey] = 1;
                        } elseif (strpos($dType, 'date') !== false || strpos($dType, 'time') !== false) {
                            $paramsIns[$pKey] = date('Y-m-d H:i:s');
                        } else {
                            $paramsIns[$pKey] = 'N/A';
                        }
                        $mapInsert[$cLow] = ["[$cName]", $pKey];
                    }
                }

                $colsIns = array_map(fn($p) => $p[0], array_values($mapInsert));
                $valsIns = array_map(fn($p) => $p[1], array_values($mapInsert));

                $sqlIns = "INSERT INTO CITA (" . implode(', ', $colsIns) . ") VALUES (" . implode(', ', $valsIns) . ")";
                $conn->prepare($sqlIns)->execute($paramsIns);

                if (!$folioNuevo && function_exists('obtenerUltimoIdTabla')) {
                    $folioNuevo = obtenerUltimoIdTabla($conn, 'CITA', $colFolioCita);
                }

                $conn->commit();
                $exitoCita = "Cita agendada correctamente" . ($folioNuevo ? " (Folio #$folioNuevo)." : ".");
            } catch (Throwable $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                $erroresCita[] = "Error al guardar la cita: " . $e->getMessage();
            }
        }
    }

    // =========================================================================
    // 1B. PAGAR CITA DESDE EL PORTAL DEL PACIENTE
    // =========================================================================
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pagar_cita']) && $idPacienteInt > 0) {
        $folioPago = trim($_POST['folio_cita'] ?? '');
        $metodoPago = trim($_POST['metodo_pago'] ?? 'Tarjeta');
        if ($metodoPago === '') {
            $metodoPago = 'Tarjeta';
        }

        if ($folioPago === '') {
            $erroresPago[] = "Debe indicar el folio de la cita a pagar.";
        } else {
            try {
                $selEstP = $colEstatusCita ? "c.[$colEstatusCita] AS estatus_cita" : "'Agendada pendiente de pago' AS estatus_cita";
                $stmtCP = $conn->prepare("
                    SELECT TOP 1
                           c.[$colFolioCita] AS folio_cita,
                           $selEstP,
                           $exprBase AS monto_consulta
                    FROM CITA c
                    LEFT JOIN DOCTOR d ON CAST(c.[$colDocCita] AS VARCHAR(50)) = CAST(d.[$colDocCedula] AS VARCHAR(50))
                    LEFT JOIN ESPECIALIDAD esp ON d.[$colDocEspFk] = esp.[$colEspId]
                    WHERE CAST(c.[$colFolioCita] AS VARCHAR(50)) = :folio
                      AND c.[$colPacCita] = :id_pac
                ");
                $stmtCP->execute([':folio' => $folioPago, ':id_pac' => $idPacienteInt]);
                $citaPago = $stmtCP->fetch();

                if (!$citaPago) {
                    $erroresPago[] = "No se encontró la cita #$folioPago asociada a tu cuenta.";
                } else {
                    $estLowP = strtolower(trim((string)$citaPago['estatus_cita']));
                    if (strpos($estLowP, 'cancelad') === 0 || $estLowP === 'atendida' || $estLowP === 'no acudió' || $estLowP === 'no acudio') {
                        $erroresPago[] = "No se puede pagar la cita #$folioPago por su estado actual ('" . $citaPago['estatus_cita'] . "').";
                    } elseif (strpos($estLowP, 'pagad') === 0) {
                        $erroresPago[] = "La cita #$folioPago ya se encuentra pagada.";
                    } else {
                        $montoPagar = (float)($citaPago['monto_consulta'] ?? 0.0);

                        $conn->beginTransaction();

                        if ($colEstatusCita) {
                            $conn->prepare("
                                UPDATE CITA
                                SET [$colEstatusCita] = 'Pagada pendiente por atender'
                                WHERE CAST([$colFolioCita] AS VARCHAR(50)) = :folio
                                  AND [$colPacCita] = :id_pac
                            ")->execute([':folio' => $folioPago, ':id_pac' => $idPacienteInt]);
                        }

                        if (!empty($colsPagoCita) && $colPagoFolio) {
                            $stmtExP = $conn->prepare("SELECT COUNT(*) FROM PAGO_CITA WHERE CAST([$colPagoFolio] AS VARCHAR(50)) = :folio");
                            $stmtExP->execute([':folio' => $folioPago]);
                            $yaExistePago = ((int)$stmtExP->fetchColumn() > 0);

                            if ($yaExistePago) {
                                $setsP = [];
                                $paramsUP = [':folio' => $folioPago];
                                if ($colPagoMonto) {
                                    $setsP[] = "[$colPagoMonto] = :monto";
                                    $paramsUP[':monto'] = $montoPagar;
                                }
                                if ($colPagoEstatus) {
                                    $setsP[] = "[$colPagoEstatus] = 'Pagada'";
                                }
                                if ($colPagoFecha) {
                                    $setsP[] = "[$colPagoFecha] = GETDATE()";
                                }
                                if ($colPagoMetodo) {
                                    $setsP[] = "[$colPagoMetodo] = :metodo";
                                    $paramsUP[':metodo'] = $metodoPago;
                                }
                                if (!empty($setsP)) {
                                    $conn->prepare("UPDATE PAGO_CITA SET " . implode(', ', $setsP) . " WHERE CAST([$colPagoFolio] AS VARCHAR(50)) = :folio")
                                         ->execute($paramsUP);
                                }
                            } else {
                                $colsCalcP = function_exists('obtenerColumnasCalculadas')
                                    ? array_flip(obtenerColumnasCalculadas($conn, 'PAGO_CITA'))
                                    : [];
                                $mapP = [];
                                $paramsIP = [];
                                $idxP = 0;

                                foreach ($esqPagoCita as $metaP) {
                                    $cName = $metaP['COLUMN_NAME'];
                                    $cLow  = strtolower($cName);
                                    if (isset($mapP[$cLow])) continue;

                                    $dType   = strtolower($metaP['DATA_TYPE']);
                                    $isNull  = ($metaP['IS_NULLABLE'] === 'YES');
                                    $hasDef  = ($metaP['COLUMN_DEFAULT'] !== null);
                                    $isIdent = ((int)$metaP['IS_IDENTITY'] === 1);

                                    if ($isIdent || isset($colsCalcP[$cLow])) {
                                        continue;
                                    }

                                    $valP = null;
                                    $incP = false;

                                    if ($colPagoId && $cName === $colPagoId && function_exists('obtenerSiguienteId')) {
                                        $valP = obtenerSiguienteId($conn, 'PAGO_CITA', $colPagoId);
                                        $incP = true;
                                    } elseif ($cName === $colPagoFolio) {
                                        $valP = $citaPago['folio_cita'];
                                        $incP = true;
                                    } elseif ($colPagoPacFk && $cName === $colPagoPacFk) {
                                        $valP = $idPacienteInt;
                                        $incP = true;
                                    } elseif ($colPagoMonto && $cName === $colPagoMonto) {
                                        $valP = $montoPagar;
                                        $incP = true;
                                    } elseif ($colPagoEstatus && $cName === $colPagoEstatus) {
                                        $valP = 'Pagada';
                                        $incP = true;
                                    } elseif ($colPagoFecha && $cName === $colPagoFecha) {
                                        $valP = date('Y-m-d H:i:s');
                                        $incP = true;
                                    } elseif ($colPagoMetodo && $cName === $colPagoMetodo) {
                                        $valP = $metodoPago;
                                        $incP = true;
                                    } elseif (!$isNull && !$hasDef) {
                                        if (in_array($dType, ['int', 'bigint', 'smallint', 'tinyint', 'decimal', 'numeric', 'float', 'real'])) {
                                            $valP = 0;
                                        } elseif ($dType === 'bit') {
                                            $valP = 1;
                                        } elseif (strpos($dType, 'date') !== false || strpos($dType, 'time') !== false) {
                                            $valP = date('Y-m-d H:i:s');
                                        } else {
                                            $valP = $metodoPago;
                                        }
                                        $incP = true;
                                    }

                                    if ($incP) {
                                        $pKey = ":pg_" . ($idxP++);
                                        $mapP[$cLow] = ["[$cName]", $pKey];
                                        $paramsIP[$pKey] = $valP;
                                    }
                                }

                                if (!empty($mapP)) {
                                    $pCols = array_map(fn($p) => $p[0], array_values($mapP));
                                    $pVals = array_map(fn($p) => $p[1], array_values($mapP));
                                    $conn->prepare("INSERT INTO PAGO_CITA (" . implode(', ', $pCols) . ") VALUES (" . implode(', ', $pVals) . ")")
                                         ->execute($paramsIP);
                                }
                            }
                        }

                        $conn->commit();
                        $exitoPago = sprintf("Cita #%s pagada por $%.2f (%s).", $folioPago, $montoPagar, $metodoPago);
                    }
                }
            } catch (Throwable $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                $erroresPago[] = "Error al registrar el pago: " . $e->getMessage();
            }
        }
    }

    // =========================================================================
    // 2. CANCELAR CITA DEL PACIENTE CON CÁLCULO DE REEMBOLSO
    // =========================================================================
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancelar_cita']) && $idPacienteInt > 0) {
        $folioCanc  = trim($_POST['folio_cita'] ?? '');
        $motivoCanc = trim($_POST['motivo_cancelacion'] ?? '');

        if ($folioCanc === '') {
            $erroresCanc[] = "Debe indicar el folio de la cita a cancelar.";
        } else {
            try {
                $selEst = $colEstatusCita ? "c.[$colEstatusCita] AS estatus_cita" : "'Agendada pendiente de pago' AS estatus_cita";

                $stmtC = $conn->prepare("
                    SELECT TOP 1
                           c.[$colFolioCita] AS folio_cita,
                           CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha_cita,
                           CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora_cita,
                           $selEst,
                           $exprBase AS monto_base
                    FROM CITA c
                    LEFT JOIN DOCTOR d ON CAST(c.[$colDocCita] AS VARCHAR(50)) = CAST(d.[$colDocCedula] AS VARCHAR(50))
                    LEFT JOIN ESPECIALIDAD esp ON d.[$colDocEspFk] = esp.[$colEspId]
                    WHERE CAST(c.[$colFolioCita] AS VARCHAR(50)) = :folio
                      AND c.[$colPacCita] = :id_pac
                ");
                $stmtC->execute([':folio' => $folioCanc, ':id_pac' => $idPacienteInt]);
                $citaRow = $stmtC->fetch();

                if (!$citaRow) {
                    $erroresCanc[] = "No se encontró la cita #$folioCanc asociada a tu cuenta.";
                } else {
                    $estLow = strtolower(trim((string)$citaRow['estatus_cita']));
                    if (strpos($estLow, 'cancelad') === 0) {
                        $erroresCanc[] = "La cita #$folioCanc ya está cancelada.";
                    } elseif ($estLow === 'atendida' || $estLow === 'no acudió' || $estLow === 'no acudio') {
                        $erroresCanc[] = "No se puede cancelar una cita con estatus '" . $citaRow['estatus_cita'] . "'.";
                    } else {
                        $montoBase = (float)($citaRow['monto_base'] ?? 0.0);
                        $estaPagada = (strpos($estLow, 'pagad') === 0);

                        if (!empty($colsPagoCita) && $colPagoFolio && $colPagoMonto) {
                            $stmtPag = $conn->prepare("
                                SELECT TOP 1 CAST(ISNULL([$colPagoMonto], 0) AS DECIMAL(10,2)) AS monto_pag
                                FROM PAGO_CITA
                                WHERE CAST([$colPagoFolio] AS VARCHAR(50)) = :folio
                                ORDER BY " . ($colPagoId ? "[$colPagoId] DESC" : "[$colPagoFolio]")
                            );
                            $stmtPag->execute([':folio' => $folioCanc]);
                            $pagVal = $stmtPag->fetchColumn();
                            if ($pagVal !== false && $pagVal !== null) {
                                $montoBase = (float)$pagVal;
                                $estaPagada = ($montoBase > 0 || strpos($estLow, 'pagad') === 0);
                            }
                        }

                        if (!$estaPagada) {
                            $montoBase = 0.0;
                            $porcentajeDev = 0.0;
                            $montoDevuelto = 0.0;
                        } else {
                            $dtCitaObj = DateTime::createFromFormat('Y-m-d H:i', $citaRow['fecha_cita'] . ' ' . substr((string)$citaRow['hora_cita'], 0, 5));
                            $ahoraObj  = new DateTime();

                            if ($tieneFnPorcentaje && $tieneFnMonto && $dtCitaObj) {
                                $stmtFn = $conn->prepare("
                                    SELECT
                                        CAST(dbo.fn_CalcularPorcentajeReembolso(:fh_cita, :fh_ref) AS DECIMAL(5,2)) AS pct,
                                        CAST(dbo.fn_CalcularMontoDevolucion(:base_m, :fh_cita2, :fh_ref2) AS DECIMAL(10,2)) AS monto_dev
                                ");
                                $fhCitaStr = $dtCitaObj->format('Y-m-d H:i:s');
                                $fhRefStr  = $ahoraObj->format('Y-m-d H:i:s');
                                $stmtFn->execute([
                                    ':fh_cita'  => $fhCitaStr,
                                    ':fh_ref'   => $fhRefStr,
                                    ':base_m'   => $montoBase,
                                    ':fh_cita2' => $fhCitaStr,
                                    ':fh_ref2'  => $fhRefStr
                                ]);
                                $fnRes = $stmtFn->fetch();
                                $porcentajeDev = (float)($fnRes['pct'] ?? 0.0);
                                $montoDevuelto = (float)($fnRes['monto_dev'] ?? 0.0);
                            } elseif (function_exists('calcularReembolsoPorAnticipacion')) {
                                $calc = calcularReembolsoPorAnticipacion($montoBase, $dtCitaObj ?: null, $ahoraObj);
                                $porcentajeDev = (float)$calc['porcentaje'];
                                $montoDevuelto = (float)$calc['monto_devuelto'];
                            } else {
                                $horasAnt = $dtCitaObj ? (($dtCitaObj->getTimestamp() - $ahoraObj->getTimestamp()) / 3600.0) : 0.0;
                                $porcentajeDev = ($horasAnt >= 48.0) ? 100.0 : (($horasAnt >= 24.0) ? 50.0 : 0.0);
                                $montoDevuelto = round($montoBase * ($porcentajeDev / 100.0), 2);
                            }
                        }

                        $conn->beginTransaction();

                        if ($colEstatusCita) {
                            $conn->prepare("
                                UPDATE CITA
                                SET [$colEstatusCita] = 'Cancelada paciente'
                                WHERE CAST([$colFolioCita] AS VARCHAR(50)) = :folio
                                  AND [$colPacCita] = :id_pac
                            ")->execute([':folio' => $folioCanc, ':id_pac' => $idPacienteInt]);
                        }

                        if (!empty($esqCitaCancelada) && $colCancFolio) {
                            $colsCalc = function_exists('obtenerColumnasCalculadas')
                                ? array_flip(obtenerColumnasCalculadas($conn, 'CITA_CANCELADA'))
                                : [];
                            $mapCanc = [];
                            $paramsCanc = [];
                            $idx = 0;

                            foreach ($esqCitaCancelada as $meta) {
                                $cName   = $meta['COLUMN_NAME'];
                                $cLow    = strtolower($cName);
                                if (isset($mapCanc[$cLow])) continue;

                                $dType   = strtolower($meta['DATA_TYPE']);
                                $isNull  = ($meta['IS_NULLABLE'] === 'YES');
                                $hasDef  = ($meta['COLUMN_DEFAULT'] !== null);
                                $isIdent = ((int)$meta['IS_IDENTITY'] === 1);

                                if ($isIdent || isset($colsCalc[$cLow])) {
                                    continue;
                                }

                                $val = null;
                                $incluir = false;

                                if ($colCancId && $cName === $colCancId && function_exists('obtenerSiguienteId')) {
                                    $val = obtenerSiguienteId($conn, 'CITA_CANCELADA', $colCancId);
                                    $incluir = true;
                                } elseif ($cName === $colCancFolio) {
                                    $val = $citaRow['folio_cita'];
                                    $incluir = true;
                                } elseif ($colCancMontoB && $cName === $colCancMontoB) {
                                    $val = $montoBase;
                                    $incluir = true;
                                } elseif ($colCancPorc && $cName === $colCancPorc) {
                                    $val = $porcentajeDev;
                                    $incluir = true;
                                } elseif ($colCancMontoD && $cName === $colCancMontoD && !$hasDef) {
                                    $val = $montoDevuelto;
                                    $incluir = true;
                                } elseif ($colCancFecha && $cName === $colCancFecha) {
                                    $val = date('Y-m-d H:i:s');
                                    $incluir = true;
                                } elseif ($colCancMotivo && $cName === $colCancMotivo) {
                                    $val = ($motivoCanc !== '') ? $motivoCanc : 'Cancelada por paciente desde portal.';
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
                                    $pKey = ":cc_" . ($idx++);
                                    $mapCanc[$cLow] = ["[$cName]", $pKey];
                                    $paramsCanc[$pKey] = $val;
                                }
                            }

                            if (!empty($mapCanc)) {
                                $ccCols = array_map(fn($p) => $p[0], array_values($mapCanc));
                                $ccVals = array_map(fn($p) => $p[1], array_values($mapCanc));
                                $sqlCC = "INSERT INTO CITA_CANCELADA (" . implode(', ', $ccCols) . ") VALUES (" . implode(', ', $ccVals) . ")";
                                $conn->prepare($sqlCC)->execute($paramsCanc);
                            }
                        }

                        $conn->commit();

                        $exitoCanc = sprintf(
                            "Cita #%s cancelada. Reembolso: %.0f%% ($%.2f sobre $%.2f).",
                            $folioCanc,
                            $porcentajeDev,
                            $montoDevuelto,
                            $montoBase
                        );
                    }
                }
            } catch (Throwable $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                $erroresCanc[] = "Error al cancelar la cita: " . $e->getMessage();
            }
        }
    }

    // =========================================================================
    // 3. CONSULTAR DOCTORES, HORARIOS, CITAS OCUPADAS Y MIS CITAS
    // =========================================================================
    if ($idPacienteInt > 0) {
        $whereAct = $colEmpStatus
            ? "WHERE UPPER(LTRIM(RTRIM(CAST(e.[$colEmpStatus] AS VARCHAR(20))))) IN ('1', 'ACTIVO', 'A', 'TRUE')"
            : "";
        $selCosto = $colCostoEsp ? "CAST(ISNULL(esp.[$colCostoEsp], 0) AS FLOAT) AS costo_esp" : "0.0 AS costo_esp";
        $selCons  = (!empty($colsDoctor) && $colDocCons) ? "d.[$colDocCons] AS num_consultorio" : "'N/A' AS num_consultorio";

        $doctores = $conn->query("
            SELECT d.[$colDocCedula] AS cedula_profesional,
                   d.[$colDocEmpFk] AS num_empleado,
                   e.[$colEmpNom1] AS primer_nombre,
                   e.[$colEmpApPat] AS apellido_paterno,
                   esp.[$colEspNombre] AS nombre_especialidad,
                   $selCosto,
                   $selCons
            FROM DOCTOR d
            INNER JOIN EMPLEADO e ON d.[$colDocEmpFk] = e.[$colEmpNum]
            INNER JOIN ESPECIALIDAD esp ON d.[$colDocEspFk] = esp.[$colEspId]
            $whereAct
            ORDER BY esp.[$colEspNombre], e.[$colEmpNom1]
        ")->fetchAll();

        if (!empty($colsHorario) && $colHorEntrada && $colHorSalida) {
            $joinHor = (stripos($colHorEmpFk, 'cedula') !== false)
                ? "ON CAST(h.[$colHorEmpFk] AS VARCHAR(50)) = CAST(d.[$colDocCedula] AS VARCHAR(50))"
                : "ON CAST(h.[$colHorEmpFk] AS VARCHAR(50)) = CAST(d.[$colDocEmpFk] AS VARCHAR(50))";
            $selDia = $colHorDia ? "h.[$colHorDia] AS dia_semana," : "'' AS dia_semana,";

            $rowsH = $conn->query("
                SELECT d.[$colDocCedula] AS cedula,
                       $selDia
                       CONVERT(VARCHAR(5), h.[$colHorEntrada], 108) AS entrada,
                       CONVERT(VARCHAR(5), h.[$colHorSalida], 108) AS salida
                FROM HORARIO h
                INNER JOIN DOCTOR d $joinHor
            ")->fetchAll();

            foreach ($rowsH as $h) {
                $ced = trim((string)$h['cedula']);
                $diaRaw = trim((string)$h['dia_semana']);
                $diaIso = function_exists('normalizarDiaISO') ? normalizarDiaISO($diaRaw) : 0;
                $horariosStruct[$ced][] = [
                    'dia_iso' => $diaIso,
                    'entrada' => $h['entrada'],
                    'salida'  => $h['salida']
                ];
                $horariosTexto[$ced][] = ($diaRaw !== '' ? "$diaRaw " : "") . "{$h['entrada']}-{$h['salida']}";
            }
        }

        $filtroActivas = $colEstatusCita ? "AND LOWER(c.[$colEstatusCita]) NOT LIKE 'cancelad%' AND LOWER(c.[$colEstatusCita]) NOT IN ('no acudió', 'no acudio')" : "";
        $rowsOcup = $conn->query("
            SELECT c.[$colDocCita] AS cedula,
                   c.[$colPacCita] AS id_paciente,
                   CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha,
                   CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora
            FROM CITA c
            WHERE CAST(c.[$colFechaCita] AS DATE) >= CAST(GETDATE() AS DATE)
              $filtroActivas
        ")->fetchAll();

        foreach ($rowsOcup as $ro) {
            $citasOcupadas[] = [
                'cedula'      => trim((string)$ro['cedula']),
                'id_paciente' => (string)$ro['id_paciente'],
                'fecha'       => $ro['fecha'],
                'hora'        => $ro['hora']
            ];
        }

        $selEstCita = $colEstatusCita ? "c.[$colEstatusCita] AS estatus_cita" : "'Agendada pendiente de pago' AS estatus_cita";
        $sqlMisCitas = "
            SELECT c.[$colFolioCita] AS folio_cita,
                   CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha_cita,
                   CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora_cita,
                   $selEstCita,
                   $exprBase AS costo_consulta,
                   e.[$colEmpNom1] AS doc_nombre,
                   e.[$colEmpApPat] AS doc_paterno,
                   esp.[$colEspNombre] AS nombre_especialidad
            FROM CITA c
            LEFT JOIN DOCTOR d ON CAST(c.[$colDocCita] AS VARCHAR(50)) = CAST(d.[$colDocCedula] AS VARCHAR(50))
            LEFT JOIN EMPLEADO e ON d.[$colDocEmpFk] = e.[$colEmpNum]
            LEFT JOIN ESPECIALIDAD esp ON d.[$colDocEspFk] = esp.[$colEspId]
            WHERE c.[$colPacCita] = :id_pac
            ORDER BY c.[$colFolioCita] DESC
        ";
        $stmtMis = $conn->prepare($sqlMisCitas);
        $stmtMis->execute([':id_pac' => $idPacienteInt]);
        $citas = $stmtMis->fetchAll();
    }
} catch (Throwable $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    $errorCarga = "Error en base de datos: " . $e->getMessage();
}

$doctoresUtf8       = function_exists('aUtf8') ? aUtf8($doctores) : $doctores;
$horariosStructUtf8 = function_exists('aUtf8') ? aUtf8($horariosStruct) : $horariosStruct;
$horariosTextoUtf8  = function_exists('aUtf8') ? aUtf8($horariosTexto) : $horariosTexto;
$citasOcupadasUtf8  = function_exists('aUtf8') ? aUtf8($citasOcupadas) : $citasOcupadas;
$nombreSaludo       = function_exists('aUtf8') ? aUtf8((string)$nombrePaciente) : (string)$nombrePaciente;
$horaSelPac         = substr((string)($_POST['hora_cita'] ?? ''), 0, 5);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Portal del Paciente - Hospital LHOPITAL</title>
    <link rel="stylesheet" href="estilos.css">
    <style>
        .portal-topbar {
            max-width: 1080px;
            margin: 2rem auto 1rem;
            padding: 1.25rem 1.5rem;
            background: #0b5ed7;
            color: #fff;
            border-radius: 10px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 1rem;
            flex-wrap: wrap;
        }
        .portal-topbar h1 {
            margin: 0;
            font-size: 1.4rem;
        }
        .portal-topbar p {
            margin: 0.25rem 0 0;
            opacity: 0.9;
            font-size: 0.95rem;
        }
        .btn-logout {
            background: #ffffff;
            color: #0b5ed7;
            text-decoration: none;
            padding: 0.55rem 1rem;
            border-radius: 6px;
            font-weight: 600;
        }
        .btn-logout:hover {
            background: #e9f1ff;
        }
        .portal-contenedor {
            max-width: 1080px;
            margin: 0 auto 2.5rem;
            background: #fff;
            padding: 1.5rem;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.06);
        }
        .alerta-error {
            background: #fdecec;
            color: #842029;
            padding: 0.85rem 1rem;
            border-radius: 6px;
            margin-bottom: 1rem;
        }
        .alerta-exito {
            background: #e8f8ee;
            color: #146c43;
            padding: 0.85rem 1rem;
            border-radius: 6px;
            margin-bottom: 1rem;
        }
        .alerta-vacio {
            background: #f4f6f9;
            color: #333;
            padding: 1rem;
            border-radius: 6px;
        }
        .form-grid-cita {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
            gap: 0.85rem;
            margin-bottom: 1rem;
        }
        .campo-grupo {
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
        }
        .campo-grupo label {
            font-weight: 600;
            font-size: 0.9rem;
        }
        .campo-grupo input,
        .campo-grupo select {
            padding: 0.55rem 0.65rem;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
        }
        .btn-primario {
            background: #0b5ed7;
            color: #fff;
            border: none;
            padding: 0.65rem 1.2rem;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-pagar-cita {
            background: #16a34a;
            color: #fff;
            border: none;
            padding: 0.4rem 0.75rem;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
            font-size: 0.85rem;
        }
        .btn-cancelar-cita {
            background: #dc2626;
            color: #fff;
            border: none;
            padding: 0.4rem 0.75rem;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
            font-size: 0.85rem;
        }
        .tabla-citas {
            width: 100%;
            border-collapse: collapse;
            margin-top: 1rem;
        }
        .tabla-citas th,
        .tabla-citas td {
            border-bottom: 1px solid #e5e7eb;
            padding: 0.75rem;
            text-align: left;
            vertical-align: middle;
        }
        .tabla-citas th {
            background: #f8fafc;
            font-weight: 600;
        }
    </style>
</head>
<body>
    <header class="portal-topbar">
        <div>
            <h1>Portal del Paciente</h1>
            <p>Bienvenido/a, <?= htmlspecialchars($nombreSaludo, ENT_QUOTES, 'UTF-8') ?></p>
        </div>
        <div>
            <a href="index.php" class="btn-logout" style="margin-right: 0.5rem;">Inicio</a>
            <a href="logout.php" class="btn-logout">Cerrar sesión</a>
        </div>
    </header>

    <main class="portal-contenedor">
        <?php if ($errorCarga !== ''): ?>
            <div class="alerta-error">
                <?= htmlspecialchars($errorCarga, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <section style="margin-bottom: 2rem;">
            <h2>Crear cita</h2>

            <?php if ($exitoCita !== ''): ?>
                <div class="alerta-exito"><?= htmlspecialchars($exitoCita, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <?php if (!empty($erroresCita)): ?>
                <div class="alerta-error">
                    <strong>No se pudo crear la cita:</strong>
                    <ul style="margin: 0.4rem 0 0 1.2rem;">
                        <?php foreach ($erroresCita as $err): ?>
                            <li><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="POST" action="portal_paciente.php">
                <div class="form-grid-cita">
                    <div class="campo-grupo">
                        <label for="fecha_cita">Fecha *</label>
                        <input type="date" name="fecha_cita" id="fecha_cita"
                               min="<?= date('Y-m-d') ?>"
                               value="<?= htmlspecialchars($_POST['fecha_cita'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required>
                    </div>

                    <div class="campo-grupo">
                        <label for="hora_cita">Hora (horas exactas) *</label>
                        <select name="hora_cita" id="hora_cita" required>
                            <option value="">-- Seleccione hora --</option>
                            <?php for ($h = 7; $h <= 20; $h++): ?>
                                <?php $hhmm = sprintf('%02d:00', $h); ?>
                                <option value="<?= htmlspecialchars($hhmm, ENT_QUOTES, 'UTF-8') ?>"
                                        <?= ($horaSelPac === $hhmm) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($hhmm, ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <div class="campo-grupo">
                        <label for="filtro_especialidad">Especialidad</label>
                        <select id="filtro_especialidad" onchange="actualizarDoctoresDisponibles()">
                            <option value="">-- Todas las especialidades --</option>
                        </select>
                    </div>

                    <div class="campo-grupo">
                        <label for="cedula_profesional">Médico disponible *</label>
                        <select name="cedula_profesional" id="cedula_profesional" required>
                            <option value="">-- Seleccione fecha y hora --</option>
                        </select>
                    </div>
                </div>

                <p id="textoDisponibilidad" style="font-size: 0.9rem; color: #475569; margin-bottom: 0.85rem;">
                    Seleccione <strong>fecha</strong> y <strong>hora</strong> para mostrar médicos disponibles.
                </p>

                <button type="submit" name="agendar_cita" class="btn-primario">Crear cita</button>
            </form>
        </section>

        <hr style="border: 0; border-top: 1px solid #e5e7eb; margin: 1.5rem 0;">

        <section>
            <h2>Mis citas</h2>

            <?php if ($exitoPago !== ''): ?>
                <div class="alerta-exito"><?= htmlspecialchars($exitoPago, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <?php if (!empty($erroresPago)): ?>
                <div class="alerta-error">
                    <strong>No se pudo procesar el pago:</strong>
                    <ul style="margin: 0.4rem 0 0 1.2rem;">
                        <?php foreach ($erroresPago as $err): ?>
                            <li><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($exitoCanc !== ''): ?>
                <div class="alerta-exito"><?= htmlspecialchars($exitoCanc, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <?php if (!empty($erroresCanc)): ?>
                <div class="alerta-error">
                    <strong>No se pudo cancelar la cita:</strong>
                    <ul style="margin: 0.4rem 0 0 1.2rem;">
                        <?php foreach ($erroresCanc as $err): ?>
                            <li><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if (empty($citas) && $errorCarga === ''): ?>
                <div class="alerta-vacio">
                    No tienes citas registradas por el momento.
                </div>
            <?php elseif (!empty($citas)): ?>
                <div style="overflow-x: auto;">
                    <table class="tabla-citas">
                        <thead>
                            <tr>
                                <th># Cita</th>
                                <th>Fecha</th>
                                <th>Hora</th>
                                <th>Médico / Especialidad</th>
                                <th>Monto</th>
                                <th>Estado</th>
                                <th>Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($citas as $cita): ?>
                                <?php
                                    $folioTxt   = (string)($cita['folio_cita'] ?? '');
                                    $estTxt     = (string)($cita['estatus_cita'] ?? '');
                                    $estLow     = strtolower(trim($estTxt));
                                    $costoNum   = (float)($cita['costo_consulta'] ?? 0.0);
                                    $esCerrada  = (strpos($estLow, 'cancelad') === 0 || $estLow === 'atendida' || $estLow === 'no acudió' || $estLow === 'no acudio');
                                    $yaPagada   = (strpos($estLow, 'pagad') === 0);
                                    $puedePagar = (!$esCerrada && !$yaPagada && $folioTxt !== '');
                                    $puedeCanc  = (!$esCerrada && $folioTxt !== '');

                                    $docNom = trim((string)($cita['doc_nombre'] ?? '') . ' ' . (string)($cita['doc_paterno'] ?? ''));
                                    $espNom = (string)($cita['nombre_especialidad'] ?? '');
                                    $docDisplay = $docNom !== '' ? ("Dr(a). " . $docNom . ($espNom !== '' ? " · " . $espNom : "")) : "—";
                                    if (function_exists('aUtf8')) {
                                        $docDisplay = aUtf8($docDisplay);
                                        $estTxt = aUtf8($estTxt);
                                    }
                                ?>
                                <tr>
                                    <td><strong>#<?= htmlspecialchars($folioTxt, ENT_QUOTES, 'UTF-8') ?></strong></td>
                                    <td><?= htmlspecialchars((string)($cita['fecha_cita'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string)($cita['hora_cita'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($docDisplay, ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>$<?= number_format($costoNum, 2) ?></td>
                                    <td><?= htmlspecialchars($estTxt, ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <div style="display: flex; flex-wrap: wrap; gap: 0.4rem; align-items: center;">
                                            <?php if ($puedePagar): ?>
                                                <form method="POST" action="portal_paciente.php"
                                                      onsubmit="return confirm('¿Confirmar pago de $<?= number_format($costoNum, 2) ?> para la cita #<?= htmlspecialchars($folioTxt, ENT_QUOTES, 'UTF-8') ?>?');"
                                                      style="display: inline-flex; gap: 0.35rem; align-items: center; margin: 0;">
                                                    <input type="hidden" name="folio_cita" value="<?= htmlspecialchars($folioTxt, ENT_QUOTES, 'UTF-8') ?>">
                                                    <select name="metodo_pago" style="padding: 0.35rem 0.45rem; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.85rem;">
                                                        <option value="Tarjeta">Tarjeta</option>
                                                        <option value="Efectivo">Efectivo</option>
                                                        <option value="Transferencia">Transferencia</option>
                                                    </select>
                                                    <button type="submit" name="pagar_cita" class="btn-pagar-cita">Pagar</button>
                                                </form>
                                            <?php endif; ?>

                                            <?php if ($puedeCanc): ?>
                                                <form method="POST" action="portal_paciente.php"
                                                      onsubmit="return confirm('¿Seguro que deseas cancelar la cita #<?= htmlspecialchars($folioTxt, ENT_QUOTES, 'UTF-8') ?>?');"
                                                      style="display: inline-flex; gap: 0.35rem; align-items: center; margin: 0;">
                                                    <input type="hidden" name="folio_cita" value="<?= htmlspecialchars($folioTxt, ENT_QUOTES, 'UTF-8') ?>">
                                                    <input type="text" name="motivo_cancelacion" placeholder="Motivo (opcional)"
                                                           style="padding: 0.35rem 0.5rem; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.85rem; width: 130px;">
                                                    <button type="submit" name="cancelar_cita" class="btn-cancelar-cita">Cancelar</button>
                                                </form>
                                            <?php elseif (!$puedePagar): ?>
                                                <span style="color: #64748b; font-size: 0.85rem;">—</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </main>

    <script>
    const todosDoctores  = <?= json_encode($doctoresUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
    const horariosStruct = <?= json_encode($horariosStructUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?>;
    const citasOcupadas  = <?= json_encode($citasOcupadasUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
    const idPacActual    = <?= json_encode((string)$idPacienteInt, JSON_UNESCAPED_UNICODE) ?>;

    function llenarEspecialidades() {
        const selEsp = document.getElementById('filtro_especialidad');
        if (!selEsp || !Array.isArray(todosDoctores)) return;
        const esps = [...new Set(
            todosDoctores.map(d => String(d.nombre_especialidad || '').trim()).filter(Boolean)
        )].sort();
        selEsp.innerHTML = '<option value="">-- Todas las especialidades --</option>';
        esps.forEach(esp => {
            const opt = document.createElement('option');
            opt.value = esp;
            opt.textContent = esp;
            selEsp.appendChild(opt);
        });
    }

    function doctorDisponibleEn(cedula, fechaStr, horaStr) {
        const ced = String(cedula || '').trim();
        const fechaObj = new Date(fechaStr + 'T00:00:00');
        const jsDay = fechaObj.getDay();
        const diaISO = (jsDay === 0) ? 7 : jsDay;
        const horaHHMM = String(horaStr || '').substring(0, 5);

        const ocupado = (citasOcupadas || []).some(c =>
            String(c.cedula || '').trim() === ced && c.fecha === fechaStr && c.hora === horaHHMM
        );
        if (ocupado) return false;

        const yaConDoc = (citasOcupadas || []).some(c =>
            String(c.cedula || '').trim() === ced && String(c.id_paciente || '').trim() === idPacActual
        );
        if (yaConDoc) return false;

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
        const fecha = String(document.getElementById('fecha_cita')?.value || '').trim();
        const hora  = String(document.getElementById('hora_cita')?.value || '').trim();
        const esp   = String(document.getElementById('filtro_especialidad')?.value || '').trim();
        const sel   = document.getElementById('cedula_profesional');
        const txt   = document.getElementById('textoDisponibilidad');
        if (!sel || !txt) return;

        sel.innerHTML = '';
        if (!Array.isArray(todosDoctores) || todosDoctores.length === 0) {
            sel.innerHTML = '<option value="">-- Sin doctores registrados --</option>';
            txt.textContent = 'No hay doctores registrados en la base de datos.';
            return;
        }

        if (!fecha || !hora) {
            sel.innerHTML = '<option value="">-- Seleccione fecha y hora --</option>';
            txt.innerHTML = 'Seleccione <strong>fecha</strong> y <strong>hora</strong> para mostrar médicos disponibles.';
            return;
        }

        if (!/^(?:[01]\d|2[0-3]):00$/.test(hora.substring(0, 5))) {
            sel.innerHTML = '<option value="">-- Seleccione una hora exacta (:00) --</option>';
            txt.innerHTML = '<span style="color:#b91c1c;">Solo se permiten citas en <strong>horas exactas</strong> (:00).</span>';
            return;
        }

        const disp = todosDoctores.filter(d => {
            if (!doctorDisponibleEn(d.cedula_profesional, fecha, hora)) return false;
            if (esp && String(d.nombre_especialidad || '').trim() !== esp) return false;
            return true;
        });

        if (disp.length === 0) {
            sel.innerHTML = '<option value="">-- Ningún médico disponible --</option>';
            txt.innerHTML = '<span style="color:#b91c1c;">No hay médicos disponibles para <strong>' + fecha + '</strong> a las <strong>' + hora + '</strong>.</span>';
            return;
        }

        txt.innerHTML = '<span style="color:#15803d;"><strong>' + disp.length + ' médico(s) disponible(s)</strong> para ' + fecha + ' a las ' + hora + ':</span>';
        const opt0 = document.createElement('option');
        opt0.value = '';
        opt0.textContent = '-- Seleccione un médico --';
        sel.appendChild(opt0);

        disp.forEach(d => {
            const opt = document.createElement('option');
            opt.value = String(d.cedula_profesional || '').trim();
            const costo = parseFloat(d.costo_esp || 0).toFixed(2);
            opt.textContent = 'Dr(a). ' + (d.primer_nombre || '') + ' ' + (d.apellido_paterno || '') + ' — ' + (d.nombre_especialidad || '') + ' ($' + costo + ' | Cons. ' + (d.num_consultorio || '') + ')';
            sel.appendChild(opt);
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        llenarEspecialidades();
        document.getElementById('fecha_cita')?.addEventListener('change', actualizarDoctoresDisponibles);
        document.getElementById('hora_cita')?.addEventListener('change', actualizarDoctoresDisponibles);
        actualizarDoctoresDisponibles();
    });
    </script>
</body>
</html>
