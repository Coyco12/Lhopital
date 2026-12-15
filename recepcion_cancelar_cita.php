<?php
// recepcion_cancelar_cita.php
// Módulo independiente para que Recepción gestione y cancele citas

require_once __DIR__ . '/empleado_auth.php';
empleadoSesion();
require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/helpers.php';

$identidadRecepcion = empleadoExigir($conn, 'recepcionista');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empleadoCsrf($_POST['csrf_recepcion'] ?? null)) {
    http_response_code(403);
    exit('Solicitud no válida. Vuelva al portal de recepción.');
}

if (!function_exists('cancelarRecepH')) {
    function cancelarRecepH($val): string {
        return htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
    }
}

date_default_timezone_set('America/Mexico_City');

$csrfRecep   = $_SESSION['empleado_csrf'] ?? '';
$erroresCanc = [];
$exitoCanc   = '';

$esqCita          = obtenerEsquemaTabla($conn, 'CITA') ?? [];
$esqPaciente      = obtenerEsquemaTabla($conn, 'PACIENTE') ?? [];
$esqEmpleado      = obtenerEsquemaTabla($conn, 'EMPLEADO') ?? [];
$esqDoctor        = obtenerEsquemaTabla($conn, 'DOCTOR') ?? [];
$esqEspecialidad  = obtenerEsquemaTabla($conn, 'ESPECIALIDAD') ?? [];
$esqPagoCita      = obtenerEsquemaTabla($conn, 'PAGO_CITA') ?? [];
$esqCitaCancelada = obtenerEsquemaTabla($conn, 'CITA_CANCELADA') ?? [];

$colsCita         = array_column($esqCita, 'COLUMN_NAME');
$colsPaciente     = array_column($esqPaciente, 'COLUMN_NAME');
$colsEmpleado     = array_column($esqEmpleado, 'COLUMN_NAME');
$colsDoctor       = array_column($esqDoctor, 'COLUMN_NAME');
$colsEspecialidad = array_column($esqEspecialidad, 'COLUMN_NAME');
$colsPagoCita     = array_column($esqPagoCita, 'COLUMN_NAME');
$colsCitaCanc     = array_column($esqCitaCancelada, 'COLUMN_NAME');

$colFolioCita   = buscarColumna($colsCita, ['folio_cita', 'folio', 'id_cita']) ?? ($colsCita[0] ?? 'folio_cita');
$colPacCita     = buscarColumna($colsCita, ['id_paciente', 'paciente']) ?? 'id_paciente';
$colDocCita     = buscarColumna($colsCita, ['cedula_profesional', 'cedula', 'doctor', 'medico']) ?? 'cedula_profesional';
$colFechaRegC   = buscarColumna($colsCita, ['fecha_cita_registro', 'fecha_registro', 'registro', 'creacion']);
$colFechaCita   = buscarColumna($colsCita, ['fecha_cita_agendada', 'fecha_realizacion', 'fecha_cita', 'agendada'], 'registro')
    ?? buscarColumna($colsCita, ['fecha'], 'registro')
    ?? 'fecha_cita_agendada';
$colHoraCita    = buscarColumna($colsCita, ['hora_cita', 'hora']) ?? 'hora_cita';
$colEstatusCita = buscarColumna($colsCita, ['estatus_cita', 'estatus', 'estado']);

$colPacId  = buscarColumna($colsPaciente, ['id_paciente', 'id']) ?? 'id_paciente';
$colEmpNum = buscarColumna($colsEmpleado, ['num_empleado']) ?? 'num_empleado';

$colDocCedula = buscarColumna($colsDoctor, ['cedula_profesional', 'cedula']) ?? 'cedula_profesional';
$colDocEspFk  = buscarColumna($colsDoctor, ['id_especialidad', 'especialidad']) ?? 'id_especialidad';
$colDocEmpFk  = buscarColumna($colsDoctor, ['num_empleado']) ?? 'num_empleado';

$colEspId     = buscarColumna($colsEspecialidad, ['id_especialidad', 'id']) ?? 'id_especialidad';
$colEspNombre = buscarColumna($colsEspecialidad, ['nombre_especialidad', 'nombre']) ?? 'nombre_especialidad';
$colCostoEsp  = buscarColumna($colsEspecialidad, ['costo', 'precio', 'tarifa', 'monto']);

$colPagoId      = buscarColumna($colsPagoCita, ['id_pago', 'folio_pago', 'id']);
$colPagoFolio   = buscarColumna($colsPagoCita, ['folio_cita', 'folio', 'id_cita']);
$colPagoMonto   = buscarColumna($colsPagoCita, ['monto', 'monto_pagado', 'total', 'importe']);
$colPagoEstatus = buscarColumna($colsPagoCita, ['estatus_pago', 'estatus', 'estado']);

$colCancId     = buscarColumna($colsCitaCanc, ['id_cancelacion', 'id']);
$colCancFolio  = buscarColumna($colsCitaCanc, ['folio_cita', 'folio', 'id_cita']);
$colCancMontoB = buscarColumna($colsCitaCanc, ['monto_base', 'base', 'costo_base']);
$colCancPorc   = buscarColumna($colsCitaCanc, ['porcentaje_devolucion', 'porcentaje_reembolso', 'porcentaje']);
$colCancMontoD = buscarColumna($colsCitaCanc, ['monto_devuelto', 'monto_reembolso', 'devolucion', 'reembolso']);
$colCancFecha  = buscarColumna($colsCitaCanc, ['fecha_cancelacion', 'fecha', 'registro']);
$colCancMotivo = buscarColumna($colsCitaCanc, ['motivo_cancelacion', 'motivo', 'observaciones']);

// Sincronizar citas vencidas (+30 min de tolerancia -> 'No acudió') y pendientes > 8h ('Cancelada falta de pago')
if ($colEstatusCita) {
    $exprFhList = function_exists('construirExpresionFechaHoraCita')
        ? construirExpresionFechaHoraCita('c', $colFechaCita, $colHoraCita)
        : "DATEADD(SECOND, DATEDIFF(SECOND, 0, CAST(c.[$colHoraCita] AS TIME)), CAST(CAST(c.[$colFechaCita] AS DATE) AS DATETIME))";

    $conn->exec("
        UPDATE c
        SET c.[$colEstatusCita] = 'No acudió'
        FROM CITA c
        WHERE LOWER(LTRIM(RTRIM(CAST(c.[$colEstatusCita] AS VARCHAR(50))))) NOT LIKE 'cancelad%'
          AND LOWER(LTRIM(RTRIM(CAST(c.[$colEstatusCita] AS VARCHAR(50))))) NOT IN ('atendida', 'no acudió', 'no acudio')
          AND DATEADD(MINUTE, 30, $exprFhList) < GETDATE()
    ");

    if ($colFechaRegC) {
        $stmtFP = $conn->query("
            SELECT c.[$colFolioCita] AS folio_cita
            FROM CITA c
            WHERE LOWER(LTRIM(RTRIM(CAST(c.[$colEstatusCita] AS VARCHAR(50))))) IN ('agendada pendiente de pago', 'pendiente de pago', 'pendiente')
              AND c.[$colFechaRegC] IS NOT NULL
              AND DATEADD(HOUR, 8, CAST(c.[$colFechaRegC] AS DATETIME)) <= GETDATE()
        ");
        $foliosFP = $stmtFP ? $stmtFP->fetchAll(PDO::FETCH_COLUMN) : [];
        foreach ($foliosFP as $folFP) {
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
                    $stmtYa = $conn->prepare("SELECT COUNT(*) FROM CITA_CANCELADA WHERE [$colCancFolio] = :folio");
                    $stmtYa->execute([':folio' => $folInt]);
                    if ((int)$stmtYa->fetchColumn() === 0) {
                        $colsCalc = function_exists('obtenerColumnasCalculadas')
                            ? array_flip(obtenerColumnasCalculadas($conn, 'CITA_CANCELADA'))
                            : [];
                        $ccCols = []; $ccVals = []; $ccParams = []; $k = 0;
                        foreach ($esqCitaCancelada as $meta) {
                            $cName = $meta['COLUMN_NAME'];
                            $cLow  = strtolower($cName);
                            $dType = strtolower($meta['DATA_TYPE']);
                            $isNull = ($meta['IS_NULLABLE'] === 'YES');
                            $hasDef = ($meta['COLUMN_DEFAULT'] !== null);
                            $isIdent = ((int)$meta['IS_IDENTITY'] === 1);
                            if ($isIdent || isset($colsCalc[$cLow])) continue;

                            $val = null; $incluir = false;
                            if ($colCancId && $cName === $colCancId) {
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
                                if (in_array($dType, ['int', 'bigint', 'smallint', 'tinyint', 'decimal', 'numeric', 'float', 'real'], true)) {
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
                                $pKey = ':cc_fp_' . ($k++);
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

$tieneFnPorcentaje = function_exists('existeFuncionEscalar')
    ? existeFuncionEscalar($conn, 'dbo.fn_CalcularPorcentajeReembolso')
    : false;
$tieneFnMonto = function_exists('existeFuncionEscalar')
    ? existeFuncionEscalar($conn, 'dbo.fn_CalcularMontoDevolucion')
    : false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cancelar_cita_recep'])) {
    $folioCanc  = trim($_POST['folio_cita'] ?? '');
    $origenCanc = strtolower(trim($_POST['origen_cancelacion'] ?? 'paciente'));
    $motivoForm = trim($_POST['motivo_cancelacion'] ?? '');

    if ($folioCanc === '' || !ctype_digit($folioCanc)) {
        $erroresCanc[] = 'Folio de cita no válido.';
    }
    if (!in_array($origenCanc, ['paciente', 'doctor'], true)) {
        $origenCanc = 'paciente';
    }

    if (empty($erroresCanc)) {
        try {
            $selEstatus   = $colEstatusCita ? "c.[$colEstatusCita] AS estatus_cita" : "'Agendada pendiente de pago' AS estatus_cita";
            $selCostoEsp  = $colCostoEsp ? "CAST(ISNULL(esp.[$colCostoEsp], 0) AS DECIMAL(12,2)) AS costo_esp" : "CAST(0 AS DECIMAL(12,2)) AS costo_esp";
            $exprFhCita   = function_exists('construirExpresionFechaHoraCita')
                ? construirExpresionFechaHoraCita('c', $colFechaCita, $colHoraCita)
                : "DATEADD(SECOND, DATEDIFF(SECOND, 0, CAST(c.[$colHoraCita] AS TIME)), CAST(CAST(c.[$colFechaCita] AS DATE) AS DATETIME))";
            $selPctSql    = $tieneFnPorcentaje
                ? "CAST(dbo.fn_CalcularPorcentajeReembolso($exprFhCita, GETDATE()) AS DECIMAL(5,2)) AS pct_sql"
                : "NULL AS pct_sql";

            $stmtC = $conn->prepare("
                SELECT TOP 1
                       c.[$colFolioCita] AS folio_cita,
                       CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha_cita,
                       CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora_cita,
                       $selEstatus,
                       $selCostoEsp,
                       $selPctSql
                FROM CITA c
                INNER JOIN DOCTOR d ON c.[$colDocCita] = d.[$colDocCedula]
                INNER JOIN ESPECIALIDAD esp ON d.[$colDocEspFk] = esp.[$colEspId]
                WHERE c.[$colFolioCita] = :folio
            ");
            $stmtC->execute([':folio' => (int)$folioCanc]);
            $citaRow = $stmtC->fetch();

            if (!$citaRow) {
                $erroresCanc[] = "No se encontró la cita con folio #$folioCanc.";
            } else {
                $estLower = strtolower(trim((string)$citaRow['estatus_cita']));
                if (strpos($estLower, 'cancelad') === 0) {
                    $erroresCanc[] = "La cita #$folioCanc ya se encuentra cancelada.";
                } elseif ($estLower === 'atendida' || $estLower === 'no acudió' || $estLower === 'no acudio') {
                    $erroresCanc[] = "No se puede cancelar una cita con estatus '" . $citaRow['estatus_cita'] . "'.";
                }
            }

            if (empty($erroresCanc) && $citaRow) {
                $montoBase  = 0.00;
                $estaPagada = false;

                if (!empty($colsPagoCita) && $colPagoFolio) {
                    $selPagoMonto = $colPagoMonto
                        ? "CAST(ISNULL([$colPagoMonto], 0) AS DECIMAL(12,2)) AS monto_pagado"
                        : "CAST(0 AS DECIMAL(12,2)) AS monto_pagado";
                    $wherePagoOk  = $colPagoEstatus
                        ? "AND UPPER(LTRIM(RTRIM(CAST([$colPagoEstatus] AS VARCHAR(30))))) IN ('1', 'PAGADO', 'PAGADA', 'COMPLETADO', 'APROBADO')"
                        : "";
                    $orderPago    = $colPagoId ? "[$colPagoId] DESC" : "[$colPagoFolio]";

                    $stmtP = $conn->prepare("
                        SELECT TOP 1 $selPagoMonto
                        FROM PAGO_CITA
                        WHERE [$colPagoFolio] = :folio
                        $wherePagoOk
                        ORDER BY $orderPago
                    ");
                    $stmtP->execute([':folio' => (int)$folioCanc]);
                    $pagoRow = $stmtP->fetch();
                    if ($pagoRow) {
                        $montoBase  = (float)$pagoRow['monto_pagado'];
                        $estaPagada = ($montoBase > 0);
                    }
                }

                if (!$estaPagada && strpos($estLower, 'pagad') === 0 && isset($citaRow['costo_esp'])) {
                    $montoBase  = (float)$citaRow['costo_esp'];
                    $estaPagada = ($montoBase > 0);
                }

                $horaCorta = substr(trim((string)$citaRow['hora_cita']), 0, 5);
                if (strlen($horaCorta) === 4) {
                    $horaCorta = '0' . $horaCorta;
                }
                $dtCita = DateTime::createFromFormat('Y-m-d H:i', trim((string)$citaRow['fecha_cita']) . ' ' . $horaCorta);
                $ahora  = new DateTime();
                $calc   = calcularReembolsoPorAnticipacion($montoBase, $dtCita ?: null, $ahora);

                if ($origenCanc === 'doctor') {
                    $nuevoEstatus = 'Cancelada doctor';
                    $porcDev      = ($estaPagada && $montoBase > 0) ? 100.00 : 0.00;
                    $motivoFinal  = ($motivoForm !== '')
                        ? "Aprobada por recepción (solicitud doctor): $motivoForm"
                        : (($porcDev > 0)
                            ? "Cancelación de doctor aprobada por recepción (100% reembolso)."
                            : "Cancelación de doctor aprobada por recepción (cita pendiente de pago, $0.00 reembolso).");
                } else {
                    $nuevoEstatus = 'Cancelada paciente';
                    if (!$estaPagada || $montoBase <= 0) {
                        $porcDev = 0.00;
                    } elseif ($tieneFnPorcentaje && $citaRow['pct_sql'] !== null) {
                        $porcDev = (float)$citaRow['pct_sql'];
                    } else {
                        $porcDev = (float)$calc['porcentaje'];
                    }
                    $motivoFinal = ($motivoForm !== '')
                        ? $motivoForm
                        : "Cancelada por paciente en recepción (" . describirTramoReembolsoHoras($calc['horas']) . ").";
                }

                if (!$estaPagada || $montoBase <= 0 || $porcDev <= 0) {
                    $montoDevuelto = 0.00;
                } elseif ($tieneFnMonto) {
                    $exprMontoSql = ($origenCanc === 'doctor')
                        ? "CAST(dbo.fn_CalcularMontoDevolucion(:base_m, DATEADD(HOUR, 72, GETDATE()), GETDATE()) AS DECIMAL(12,2))"
                        : "CAST(dbo.fn_CalcularMontoDevolucion(:base_m, :fh_cita, GETDATE()) AS DECIMAL(12,2))";
                    $paramsMonto = [':base_m' => $montoBase];
                    if ($origenCanc !== 'doctor') {
                        $paramsMonto[':fh_cita'] = ($dtCita ? $dtCita->format('Y-m-d H:i:s') : date('Y-m-d H:i:s'));
                    }
                    $stmtM = $conn->prepare("SELECT $exprMontoSql");
                    $stmtM->execute($paramsMonto);
                    $montoDevuelto = (float)$stmtM->fetchColumn();
                } else {
                    $montoDevuelto = round($montoBase * ($porcDev / 100.0), 2);
                }

                $conn->beginTransaction();

                if ($colEstatusCita) {
                    $conn->prepare("
                        UPDATE CITA
                        SET [$colEstatusCita] = :est
                        WHERE [$colFolioCita] = :folio
                    ")->execute([
                        ':est'   => $nuevoEstatus,
                        ':folio' => (int)$folioCanc
                    ]);
                }

                if (!empty($esqCitaCancelada) && $colCancFolio) {
                    $ccCols   = [];
                    $ccVals   = [];
                    $ccParams = [];
                    $k        = 0;
                    $colsCalc = function_exists('obtenerColumnasCalculadas')
                        ? array_flip(obtenerColumnasCalculadas($conn, 'CITA_CANCELADA'))
                        : [];

                    foreach ($esqCitaCancelada as $meta) {
                        $cName   = $meta['COLUMN_NAME'];
                        $dType   = strtolower($meta['DATA_TYPE']);
                        $isNull  = ($meta['IS_NULLABLE'] === 'YES');
                        $hasDef  = ($meta['COLUMN_DEFAULT'] !== null);
                        $isIdent = ((int)$meta['IS_IDENTITY'] === 1);

                        if ($isIdent || isset($colsCalc[strtolower($cName)])) {
                            continue;
                        }

                        $val     = null;
                        $incluir = false;

                        if ($colCancId && $cName === $colCancId) {
                            $val     = obtenerSiguienteId($conn, 'CITA_CANCELADA', $colCancId);
                            $incluir = true;
                        } elseif ($cName === $colCancFolio) {
                            $val     = (int)$folioCanc;
                            $incluir = true;
                        } elseif ($colCancMontoB && $cName === $colCancMontoB) {
                            $val     = $montoBase;
                            $incluir = true;
                        } elseif ($colCancPorc && $cName === $colCancPorc) {
                            $val     = $porcDev;
                            $incluir = true;
                        } elseif ($colCancMontoD && $cName === $colCancMontoD && !$hasDef) {
                            $val     = $montoDevuelto;
                            $incluir = true;
                        } elseif ($colCancFecha && $cName === $colCancFecha) {
                            $val     = date('Y-m-d H:i:s');
                            $incluir = true;
                        } elseif ($colCancMotivo && $cName === $colCancMotivo) {
                            $val     = $motivoFinal;
                            $incluir = true;
                        } elseif (!$isNull && !$hasDef) {
                            if (in_array($dType, ['int', 'bigint', 'smallint', 'tinyint', 'decimal', 'numeric', 'float', 'real'], true)) {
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
                            $pKey           = ':cc_p' . ($k++);
                            $ccCols[]       = "[$cName]";
                            $ccVals[]       = $pKey;
                            $ccParams[$pKey] = $val;
                        }
                    }

                    if (!empty($ccCols)) {
                        $sqlCanc = "INSERT INTO CITA_CANCELADA (" . implode(', ', $ccCols) . ") VALUES (" . implode(', ', $ccVals) . ")";
                        $conn->prepare($sqlCanc)->execute($ccParams);
                    }
                }

                $conn->commit();
                $exitoCanc = sprintf(
                    "Cita #%s actualizada a '%s'. Reembolso: %.0f%% ($%.2f sobre base de $%.2f).",
                    $folioCanc,
                    $nuevoEstatus,
                    $porcDev,
                    $montoDevuelto,
                    $montoBase
                );
            }
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $erroresCanc[] = 'Error al cancelar cita en SQL Server: ' . $e->getMessage();
        }
    }
}

$exprNombrePac = construirExpresionNombre($colsPaciente, 'p', $colPacId);
$exprNombreDoc = construirExpresionNombre($colsEmpleado, 'e', $colEmpNum);
$selEstList    = $colEstatusCita ? "c.[$colEstatusCita] AS estatus_cita" : "'Agendada pendiente de pago' AS estatus_cita";

$citasListado = $conn->query("
    SELECT TOP 50
           c.[$colFolioCita] AS folio_cita,
           CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha_cita,
           CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora_cita,
           $selEstList,
           $exprNombrePac AS nombre_paciente,
           $exprNombreDoc AS nombre_doctor,
           esp.[$colEspNombre] AS nombre_especialidad
    FROM CITA c
    INNER JOIN PACIENTE p ON c.[$colPacCita] = p.[$colPacId]
    INNER JOIN DOCTOR d ON c.[$colDocCita] = d.[$colDocCedula]
    INNER JOIN EMPLEADO e ON d.[$colDocEmpFk] = e.[$colEmpNum]
    INNER JOIN ESPECIALIDAD esp ON d.[$colDocEspFk] = esp.[$colEspId]
    ORDER BY c.[$colFolioCita] DESC
")->fetchAll();

$nombreSesionRecep = aUtf8((string)($identidadRecepcion['nombre'] ?? ($_SESSION['empleado_usuario'] ?? 'Recepcionista')));
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cancelar Cita — Recepción LHOPITAL</title>
    <link rel="stylesheet" href="estilos.css">
    <style>
        .barra-superior-modulo {
            max-width: 1120px;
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
        .tabla-scroll-recep {
            overflow-x: auto;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            padding: 0.65rem 0.75rem;
            border-bottom: 1px solid #e2e8f0;
            text-align: left;
            vertical-align: middle;
        }
        th.col-fh, td.col-fh {
            min-width: 185px;
            white-space: nowrap;
        }
        .badge-cancelada {
            display: inline-block;
            background: #fee2e2;
            color: #991b1b;
            font-weight: 600;
            padding: 0.25rem 0.55rem;
            border-radius: 999px;
            font-size: 0.85rem;
        }
        .form-canc-fila {
            display: flex;
            flex-wrap: wrap;
            gap: 0.45rem;
            align-items: center;
        }
        .form-canc-fila select,
        .form-canc-fila input[type="text"] {
            padding: 0.4rem 0.55rem;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            font-size: 0.88rem;
        }
        .btn-canc-cita {
            background: #dc2626;
            color: #fff;
            border: none;
            padding: 0.45rem 0.8rem;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
        }
    </style>
</head>
<body>

<header>
    <h1>Hospital LHOPITAL — Cancelar Cita</h1>
    <p>Recepción: <strong><?= cancelarRecepH($nombreSesionRecep) ?></strong> · <a href="logout.php">Cerrar sesión</a></p>
</header>

<div class="barra-superior-modulo">
    <a href="portal_recepcionista.php" class="btn-volver-recep">← Volver a Recepción</a>
</div>

<div class="container" style="grid-template-columns: 1fr; max-width: 1120px; margin-top: 1rem;">
    <div class="card" style="align-self: start;">
        <h2>Citas Registradas y Cancelación</h2>

        <?php if (!empty($exitoCanc)): ?>
            <div class="alert alert-success">
                <?= cancelarRecepH(aUtf8($exitoCanc)) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($erroresCanc)): ?>
            <div class="alert alert-error">
                <strong>No se pudo cancelar la cita:</strong>
                <ul>
                    <?php foreach ($erroresCanc as $err): ?>
                        <li><?= cancelarRecepH(aUtf8($err)) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="tabla-scroll-recep">
            <table>
                <thead>
                    <tr>
                        <th>Folio</th>
                        <th class="col-fh">Fecha y Hora de Cita</th>
                        <th>Paciente</th>
                        <th>Doctor / Especialidad</th>
                        <th>Estatus</th>
                        <th>Acción</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($citasListado)): ?>
                        <tr>
                            <td colspan="6">No hay citas registradas.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($citasListado as $c): ?>
                            <?php
                            $estActualTxt = (string)$c['estatus_cita'];
                            $estLowerFila = strtolower(trim($estActualTxt));
                            $yaCancelada  = (strpos($estLowerFila, 'cancelad') === 0);
                            $noCancelable = $yaCancelada || in_array($estLowerFila, ['atendida', 'no acudió', 'no acudio'], true);
                            ?>
                            <tr>
                                <td>#<?= cancelarRecepH((string)$c['folio_cita']) ?></td>
                                <td class="col-fh">
                                    <?= cancelarRecepH((string)$c['fecha_cita']) ?> — <?= cancelarRecepH((string)$c['hora_cita']) ?>
                                </td>
                                <td><?= cancelarRecepH(aUtf8((string)$c['nombre_paciente'])) ?></td>
                                <td>
                                    Dr(a). <?= cancelarRecepH(aUtf8((string)$c['nombre_doctor'])) ?>
                                    <br><small><?= cancelarRecepH(aUtf8((string)$c['nombre_especialidad'])) ?></small>
                                </td>
                                <td>
                                    <?php if ($yaCancelada): ?>
                                        <span class="badge-cancelada"><?= cancelarRecepH(aUtf8($estActualTxt)) ?></span>
                                    <?php else: ?>
                                        <?= cancelarRecepH(aUtf8($estActualTxt)) ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($noCancelable): ?>
                                        <small style="color:#64748b;">Sin acción disponible</small>
                                    <?php else: ?>
                                        <form method="POST" action="recepcion_cancelar_cita.php" class="form-canc-fila"
                                              onsubmit="return confirm('¿Confirmar cancelación de la cita #<?= cancelarRecepH((string)$c['folio_cita']) ?>?');">
                                            <input type="hidden" name="csrf_recepcion" value="<?= cancelarRecepH($csrfRecep) ?>">
                                            <input type="hidden" name="folio_cita" value="<?= cancelarRecepH((string)$c['folio_cita']) ?>">
                                            <select name="origen_cancelacion" aria-label="Tipo de cancelación">
                                                <option value="paciente">Paciente (según anticipación)</option>
                                                <option value="doctor">Aprobar Doctor (100% si pagada)</option>
                                            </select>
                                            <input type="text" name="motivo_cancelacion" placeholder="Motivo (opcional)">
                                            <button type="submit" name="cancelar_cita_recep" class="btn-canc-cita">Cancelar</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

</body>
</html>