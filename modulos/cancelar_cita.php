<?php
// No es una página de acceso directo. Se usa desde los portales.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); exit; }
// modulos/cancelar_cita.php
// Procesa la cancelación de citas y registra el reembolso en CITA_CANCELADA

$erroresCanc = $erroresCanc ?? [];
$exitoCanc   = $exitoCanc ?? "";

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["cancelar_cita"])) {
    $folioCancelar = trim($_POST["folio_cita"] ?? '');
    $motivoCanc    = trim($_POST["motivo_cancelacion"] ?? '');

    if ($folioCancelar === '') {
        $erroresCanc[] = "Debe indicar el folio de la cita a cancelar.";
    }

    $citaActual = null;
    if (empty($erroresCanc)) {
        $selectEstatusActual = $colEstatusCita ? "c.[$colEstatusCita] AS estatus_cita" : "'Agendada pendiente de pago' AS estatus_cita";
        $exprBaseCancel    = $colCostoEsp ? "CAST(ISNULL(esp.[$colCostoEsp], 0) AS DECIMAL(12,2))" : "CAST(0 AS DECIMAL(12,2))";
        $exprFechaHoraCita = construirExpresionFechaHoraCita('c', $colFechaCita, $colHoraCita);

        $exprPorcentajeSql = $tieneFnPorcentaje
            ? "CAST(dbo.fn_CalcularPorcentajeReembolso($exprFechaHoraCita, GETDATE()) AS DECIMAL(5,2))"
            : "CAST(0 AS DECIMAL(5,2))";

        $exprMontoDevSql = $tieneFnMonto
            ? (($parametrosMonto ?? 3) === 2
                ? "CAST(dbo.fn_CalcularMontoDevolucion($exprBaseCancel, dbo.fn_CalcularPorcentajeReembolso($exprFechaHoraCita, GETDATE())) AS DECIMAL(12,2))"
                : "CAST(dbo.fn_CalcularMontoDevolucion($exprBaseCancel, $exprFechaHoraCita, GETDATE()) AS DECIMAL(12,2))")
            : "CAST(0 AS DECIMAL(12,2))";

        $stmtBuscaCita = $conn->prepare("
            SELECT TOP 1
                   c.[$colFolioCita] AS folio_cita,
                   CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha_cita,
                   CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora_cita,
                   $selectEstatusActual,
                   $exprBaseCancel AS monto_base,
                   $exprPorcentajeSql AS porcentaje_reembolso,
                   $exprMontoDevSql AS monto_devuelto
            FROM CITA c
            INNER JOIN DOCTOR d ON c.[$colDocCita] = d.cedula_profesional
            INNER JOIN ESPECIALIDAD esp ON d.id_especialidad = esp.id_especialidad
            WHERE CAST(c.[$colFolioCita] AS VARCHAR(50)) = :folio
        ");
        $stmtBuscaCita->execute([':folio' => $folioCancelar]);
        $citaActual = $stmtBuscaCita->fetch();

        if (!$citaActual) {
            $erroresCanc[] = "No se encontró la cita con folio #$folioCancelar.";
        } else {
            $estatusActual = strtolower(trim((string)$citaActual['estatus_cita']));
            if (strpos($estatusActual, 'cancelad') === 0) {
                $erroresCanc[] = "La cita #$folioCancelar ya se encuentra cancelada.";
            } elseif ($estatusActual === 'atendida') {
                $erroresCanc[] = "No se puede cancelar una cita que ya fue atendida.";
            }
        }
    }

    if (empty($erroresCanc) && $citaActual) {
        $montoBase = (float)($citaActual['monto_base'] ?? 0.0);
        $dtCita = DateTime::createFromFormat('Y-m-d H:i', $citaActual['fecha_cita'] . ' ' . substr((string)$citaActual['hora_cita'], 0, 5));
        $ahora  = new DateTime();
        $fb     = calcularReembolsoPorAnticipacion($montoBase, $dtCita ?: null, $ahora);

        if ($tieneFnPorcentaje && $tieneFnMonto) {
            $porcentajeReembolso = (float)($citaActual['porcentaje_reembolso'] ?? 0.0);
            $montoReembolso      = (float)($citaActual['monto_devuelto'] ?? 0.0);
        } else {
            $porcentajeReembolso = $fb['porcentaje'];
            $montoReembolso      = $fb['monto_devuelto'];
        }

        $reglaTexto = describirTramoReembolsoHoras($fb['horas']);

        try {
            $conn->beginTransaction();

            if ($colEstatusCita) {
                $stmtUpd = $conn->prepare("
                    UPDATE CITA
                    SET [$colEstatusCita] = 'Cancelada paciente'
                    WHERE CAST([$colFolioCita] AS VARCHAR(50)) = :folio
                ");
                $stmtUpd->execute([':folio' => $folioCancelar]);
            }

            if (!empty($esqCitaCancelada) && $colCancFolio) {
                $ccCols   = [];
                $ccVals   = [];
                $ccParams = [];
                $k = 0;
                $colsCalculadasCanc = array_flip(obtenerColumnasCalculadas($conn, 'CITA_CANCELADA'));

                foreach ($esqCitaCancelada as $meta) {
                    $cName   = $meta['COLUMN_NAME'];
                    $dType   = strtolower($meta['DATA_TYPE']);
                    $isNull  = ($meta['IS_NULLABLE'] === 'YES');
                    $hasDef  = ($meta['COLUMN_DEFAULT'] !== null);
                    $isIdent = ((int)$meta['IS_IDENTITY'] === 1);

                    if ($isIdent || isset($colsCalculadasCanc[strtolower($cName)])) {
                        continue;
                    }

                    $val = null;
                    $incluir = false;

                    if ($colCancId && $cName === $colCancId) {
                        $val = obtenerSiguienteId($conn, 'CITA_CANCELADA', $colCancId);
                        $incluir = true;
                    } elseif ($cName === $colCancFolio) {
                        $val = $citaActual['folio_cita'];
                        $incluir = true;
                    } elseif ($colCancMontoB && $cName === $colCancMontoB) {
                        $val = $montoBase;
                        $incluir = true;
                    } elseif ($colCancPorc && $cName === $colCancPorc) {
                        $val = $porcentajeReembolso;
                        $incluir = true;
                    } elseif ($colCancMontoD && $cName === $colCancMontoD && !$hasDef) {
                        $val = $montoReembolso;
                        $incluir = true;
                    } elseif ($colCancFecha && $cName === $colCancFecha) {
                        $val = date('Y-m-d H:i:s');
                        $incluir = true;
                    } elseif ($colCancMotivo && $cName === $colCancMotivo) {
                        $val = ($motivoCanc !== '') ? $motivoCanc : $reglaTexto;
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
                    $sqlCanc = "INSERT INTO CITA_CANCELADA (" . implode(', ', $ccCols) . ") VALUES (" . implode(', ', $ccVals) . ")";
                    $stmtCanc = $conn->prepare($sqlCanc);
                    $stmtCanc->execute($ccParams);
                }
            }

            $conn->commit();

            $exitoCanc = sprintf(
                "Cita #%s cancelada (%s). Reembolso: %.0f%% ($%.2f sobre base de $%.2f). El horario quedó disponible.",
                $folioCancelar,
                $reglaTexto,
                $porcentajeReembolso,
                $montoReembolso,
                $montoBase
            );
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $erroresCanc[] = "Error al cancelar la cita en SQL Server: " . $e->getMessage();
        }
    }
}
