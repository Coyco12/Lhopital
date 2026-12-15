<?php
// farmacia_ticket.php - Emisión de tickets (Paciente / Externo, CURP por receta, múltiples ítems y total con dbo.sp_EmitirTicket)

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/helpers.php';

date_default_timezone_set('America/Mexico_City');

require_once __DIR__ . '/empleado_auth.php';
empleadoSesion();
$identidadRecepcion = empleadoExigir($conn, 'recepcionista');

$idRecepActual = (int)(
    $_SESSION['id_recepcionista']
    ?? ($_SESSION['num_empleado']
    ?? ($identidadRecepcion['num_empleado'] ?? 1))
);

if (!function_exists('farmaciaH')) {
    function farmaciaH($val): string {
        $txt = function_exists('aUtf8') ? aUtf8((string)$val) : (string)$val;
        return htmlspecialchars($txt, ENT_QUOTES, 'UTF-8');
    }
}

$erroresTicket = [];
$exitoTicket   = '';
$ticketEmitido = null;
$errorCarga    = '';

$pacientes        = [];
$mapPacientes     = [];
$mapCurpPacientes = [];
$medicamentos     = [];
$servicios        = [];
$ticketsLista     = [];

try {
    // 1. Detectar columnas de PACIENTE y USUARIO para obtener ID, Nombre completo y CURP
    $esqPac  = function_exists('obtenerEsquemaTabla') ? (obtenerEsquemaTabla($conn, 'PACIENTE') ?? []) : [];
    $esqUsr  = function_exists('obtenerEsquemaTabla') ? (obtenerEsquemaTabla($conn, 'USUARIO') ?? []) : [];
    $colsPac = array_column($esqPac, 'COLUMN_NAME');
    $colsUsr = array_column($esqUsr, 'COLUMN_NAME');

    $colPacId    = !empty($colsPac) ? (buscarColumna($colsPac, ['id_paciente', 'id']) ?? 'id_paciente') : 'id_paciente';
    $colPacCurp  = buscarColumna($colsPac, ['curp']);
    $colPacUsrFk = buscarColumna($colsPac, ['id_usuario', 'usuario']);
    $colUsrCurp  = buscarColumna($colsUsr, ['curp']);
    $colUsrId    = !empty($colsUsr) ? (buscarColumna($colsUsr, ['id_usuario', 'id']) ?? 'id_usuario') : 'id_usuario';

    if (!empty($colsPac) && function_exists('construirExpresionNombre')) {
        $exprNomPac = construirExpresionNombre($colsPac, 'p', $colPacId);

        $exprCurpPac = "'' AS curp";
        $joinUsr     = "";

        if ($colPacCurp && $colUsrCurp && $colPacUsrFk && !empty($colsUsr)) {
            $exprCurpPac = "COALESCE(NULLIF(LTRIM(RTRIM(CAST(p.[$colPacCurp] AS VARCHAR(20)))), ''), NULLIF(LTRIM(RTRIM(CAST(u.[$colUsrCurp] AS VARCHAR(20)))), ''), '') AS curp";
            $joinUsr     = "LEFT JOIN dbo.USUARIO u ON p.[$colPacUsrFk] = u.[$colUsrId]";
        } elseif ($colPacCurp) {
            $exprCurpPac = "ISNULL(CAST(p.[$colPacCurp] AS VARCHAR(20)), '') AS curp";
        } elseif ($colUsrCurp && $colPacUsrFk && !empty($colsUsr)) {
            $exprCurpPac = "ISNULL(CAST(u.[$colUsrCurp] AS VARCHAR(20)), '') AS curp";
            $joinUsr     = "LEFT JOIN dbo.USUARIO u ON p.[$colPacUsrFk] = u.[$colUsrId]";
        }

        $pacientes = $conn->query("
            SELECT p.[$colPacId] AS id_paciente,
                   $exprNomPac AS nombre_completo,
                   $exprCurpPac
            FROM dbo.PACIENTE p
            $joinUsr
            ORDER BY p.[$colPacId] DESC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    foreach ($pacientes as $p) {
        $idP = (int)$p['id_paciente'];
        $mapPacientes[$idP]     = (string)$p['nombre_completo'];
        $mapCurpPacientes[$idP] = strtoupper(trim((string)($p['curp'] ?? '')));
    }

    // 2. Catálogo de medicamentos (incluyendo requiere_receta y columna de stock)
    $esqMed       = function_exists('obtenerEsquemaTabla') ? (obtenerEsquemaTabla($conn, 'MEDICAMENTO') ?? []) : [];
    $colsMed      = array_column($esqMed, 'COLUMN_NAME');
    $colStockMed  = buscarColumna($colsMed, ['stcok_actual', 'stock_actual', 'stock']) ?? 'stcok_actual';
    $colRecetaMed = buscarColumna($colsMed, ['requiere_receta', 'receta']);
    $selReceta    = $colRecetaMed ? "CAST(ISNULL([$colRecetaMed], 0) AS INT) AS requiere_receta" : "0 AS requiere_receta";

    $medicamentos = $conn->query("
        SELECT id_medicamento,
               nombre_medicamento,
               CAST(ISNULL(precio_unitario, 0) AS FLOAT) AS precio_unitario,
               CAST(ISNULL([$colStockMed], 0) AS INT) AS stcok_actual,
               $selReceta
        FROM dbo.MEDICAMENTO
        ORDER BY nombre_medicamento
    ")->fetchAll(PDO::FETCH_ASSOC);

    // 3. Catálogo de servicios
    $servicios = $conn->query("
        SELECT id_servicio,
               nombre_servicio,
               CAST(ISNULL(costo_servicio, 0) AS FLOAT) AS costo_servicio
        FROM dbo.SERVICIO
        ORDER BY nombre_servicio
    ")->fetchAll(PDO::FETCH_ASSOC);

    $mapMedicamentos = [];
    foreach ($medicamentos as $m) {
        $mapMedicamentos[(int)$m['id_medicamento']] = $m;
    }

    $mapServicios = [];
    foreach ($servicios as $s) {
        $mapServicios[(int)$s['id_servicio']] = $s;
    }

    // =========================================================================
    // 4. EMITIR TICKET CON MÚLTIPLES RENGLONES USANDO [dbo].[sp_EmitirTicket]
    // =========================================================================
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['emitir_ticket'])) {
        $tipoComprador = trim($_POST['tipo_comprador'] ?? 'paciente'); // 'paciente' | 'externo'
        $idPaciente    = !empty($_POST['id_paciente']) ? (int)$_POST['id_paciente'] : null;
        $nombreExterno = trim($_POST['nombre_comprador'] ?? '');
        $curpIngresada = strtoupper(trim($_POST['curp_receta'] ?? ''));

        $nombreComprador = '';
        if ($tipoComprador === 'paciente') {
            if (!$idPaciente || $idPaciente <= 0) {
                $erroresTicket[] = 'Selecciona el ID del paciente.';
            } elseif (!isset($mapPacientes[$idPaciente])) {
                $erroresTicket[] = "No se encontró ningún paciente con el ID #{$idPaciente}.";
            } else {
                $nombreComprador = $mapPacientes[$idPaciente];
                $curpIngresada   = $mapCurpPacientes[$idPaciente] ?? '';
            }
        } else {
            $tipoComprador   = 'externo';
            $nombreComprador = $nombreExterno;
            if ($nombreComprador === '') {
                $erroresTicket[] = 'Ingresa el nombre del comprador externo.';
            }
        }

        // Leer renglones dinámicos enviados desde la tabla
        $itemTipos = $_POST['item_tipo'] ?? [];
        $itemIds   = $_POST['item_id'] ?? [];
        $itemCants = $_POST['item_cantidad'] ?? [];

        $renglonesValidados   = [];
        $subtotalCalculado    = 0.0;
        $requiereRecetaTicket = false;

        if (!is_array($itemTipos) || count($itemTipos) === 0) {
            $erroresTicket[] = 'Agrega al menos un medicamento o servicio al ticket.';
        } else {
            $cantSolicitadaMed = [];

            foreach ($itemTipos as $idx => $tRaw) {
                $tItem = ($tRaw === 'servicio') ? 'servicio' : 'medicamento';
                $idRef = isset($itemIds[$idx]) && $itemIds[$idx] !== '' ? (int)$itemIds[$idx] : 0;
                $cant  = isset($itemCants[$idx]) ? (int)$itemCants[$idx] : 0;

                if ($idRef <= 0 || $cant <= 0) {
                    $erroresTicket[] = 'Revisa el renglón #' . ($idx + 1) . ': selecciona un concepto y cantidad mayor a 0.';
                    continue;
                }

                if ($tItem === 'medicamento') {
                    if (!isset($mapMedicamentos[$idRef])) {
                        $erroresTicket[] = "El medicamento ID #{$idRef} no existe.";
                        continue;
                    }
                    $medInfo   = $mapMedicamentos[$idRef];
                    $esReceta  = ((int)($medInfo['requiere_receta'] ?? 0) === 1);
                    if ($esReceta) {
                        $requiereRecetaTicket = true;
                    }

                    $cantSolicitadaMed[$idRef] = ($cantSolicitadaMed[$idRef] ?? 0) + $cant;
                    $subRenglon = round((float)$medInfo['precio_unitario'] * $cant, 2);
                    $subtotalCalculado += $subRenglon;

                    $renglonesValidados[] = [
                        'tipo'            => 'medicamento',
                        'id'              => $idRef,
                        'nombre'          => $medInfo['nombre_medicamento'],
                        'requiere_receta' => $esReceta ? 1 : 0,
                        'cantidad'        => $cant,
                        'precio'          => (float)$medInfo['precio_unitario'],
                        'subtotal'        => $subRenglon,
                    ];
                } else {
                    if (!isset($mapServicios[$idRef])) {
                        $erroresTicket[] = "El servicio ID #{$idRef} no existe.";
                        continue;
                    }
                    $srvInfo    = $mapServicios[$idRef];
                    $subRenglon = round((float)$srvInfo['costo_servicio'] * $cant, 2);
                    $subtotalCalculado += $subRenglon;

                    $renglonesValidados[] = [
                        'tipo'            => 'servicio',
                        'id'              => $idRef,
                        'nombre'          => $srvInfo['nombre_servicio'],
                        'requiere_receta' => 0,
                        'cantidad'        => $cant,
                        'precio'          => (float)$srvInfo['costo_servicio'],
                        'subtotal'        => $subRenglon,
                    ];
                }
            }

            foreach ($cantSolicitadaMed as $idM => $cantTotalM) {
                $stockDisp = (int)($mapMedicamentos[$idM]['stcok_actual'] ?? 0);
                if ($cantTotalM > $stockDisp) {
                    $nomM = $mapMedicamentos[$idM]['nombre_medicamento'];
                    $erroresTicket[] = "Stock insuficiente para {$nomM} (solicitado: {$cantTotalM}, disponible: {$stockDisp}).";
                }
            }
        }

        // Validación obligatoria de CURP si hay medicamento con receta
        if ($requiereRecetaTicket) {
            if ($tipoComprador === 'paciente') {
                if ($curpIngresada === '' || strlen($curpIngresada) !== 18) {
                    $erroresTicket[] = "El ticket incluye un medicamento con receta y el paciente #{$idPaciente} no tiene una CURP válida de 18 caracteres registrada.";
                }
            } else {
                if ($curpIngresada === '' || strlen($curpIngresada) !== 18) {
                    $erroresTicket[] = 'Uno o más medicamentos requieren receta médica: debes ingresar la CURP (18 caracteres) del comprador externo para emitir el ticket.';
                }
            }
        }

        if (empty($erroresTicket) && !empty($renglonesValidados)) {
            $foliosGenerados  = [];
            $totalAcumuladoSp = 0.0;

            $etiquetaComprador = ($tipoComprador === 'paciente')
                ? "Paciente #{$idPaciente} — {$nombreComprador}"
                : "Externo — {$nombreComprador}";

            $stmt = $conn->prepare("
                EXEC [dbo].[sp_EmitirTicket]
                    @id_recepcionista = :id_recep,
                    @nombre_comprador = :nombre_comp,
                    @clave_elector = :clave_elec,
                    @id_servicio = :id_serv,
                    @cantidad_servicio = :cant_serv,
                    @id_medicamento = :id_med,
                    @cantidad_medicamento = :cant_med
            ");

            foreach ($renglonesValidados as $ren) {
                $esServ = ($ren['tipo'] === 'servicio');
                $idServ = $esServ ? (int)$ren['id'] : null;
                $cServ  = $esServ ? (int)$ren['cantidad'] : null;
                $idMed  = !$esServ ? (int)$ren['id'] : null;
                $cMed   = !$esServ ? (int)$ren['cantidad'] : null;

                $stmt->bindValue(':id_recep', $idRecepActual, PDO::PARAM_INT);
                $stmt->bindValue(':nombre_comp', $etiquetaComprador, PDO::PARAM_STR);
                $stmt->bindValue(
                    ':clave_elec',
                    $curpIngresada !== '' ? $curpIngresada : null,
                    $curpIngresada !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL
                );
                $stmt->bindValue(':id_serv', $idServ, $idServ !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $stmt->bindValue(':cant_serv', $cServ, $cServ !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $stmt->bindValue(':id_med', $idMed, $idMed !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
                $stmt->bindValue(':cant_med', $cMed, $cMed !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);

                $stmt->execute();
                $filaSp = $stmt->fetch(PDO::FETCH_ASSOC);

                $folioItem = (int)($filaSp['folio_ticket'] ?? 0);
                $totalItem = (float)($filaSp['total_ticket'] ?? $ren['subtotal']);

                if ($folioItem > 0) {
                    $foliosGenerados[] = $folioItem;
                }
                $totalAcumuladoSp += $totalItem;
            }

            $foliosTexto = !empty($foliosGenerados) ? implode(', #', $foliosGenerados) : '0';

            $ticketEmitido = [
                'folio'     => $foliosTexto,
                'comprador' => $etiquetaComprador,
                'curp'      => $curpIngresada,
                'items'     => $renglonesValidados,
                'subtotal'  => $subtotalCalculado,
                'total'     => $totalAcumuladoSp,
                'fecha'     => date('Y-m-d H:i:s'),
            ];

            $exitoTicket = sprintf(
                'Ticket emitido (Folio(s): #%s). Subtotal: $%.2f · Total SP: $%.2f.',
                $foliosTexto,
                $subtotalCalculado,
                $totalAcumuladoSp
            );

            // Refrescar catálogo de medicamentos con stock actualizado
            $medicamentos = $conn->query("
                SELECT id_medicamento,
                       nombre_medicamento,
                       CAST(ISNULL(precio_unitario, 0) AS FLOAT) AS precio_unitario,
                       CAST(ISNULL([$colStockMed], 0) AS INT) AS stcok_actual,
                       $selReceta
                FROM dbo.MEDICAMENTO
                ORDER BY nombre_medicamento
            ")->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    // =========================================================================
    // 5. LISTADO DE ÚLTIMOS TICKETS
    // =========================================================================
    $ticketsLista = $conn->query("
        SELECT TOP 20
               t.folio_ticket,
               t.nombre_comprador,
               t.clave_elector,
               CONVERT(VARCHAR(19), t.fecha_venta, 120) AS fecha_venta,
               CAST(ISNULL(SUM(dt.subtotal), 0) AS DECIMAL(22,2)) AS total_ticket
        FROM dbo.TICKET t
        LEFT JOIN dbo.DETALLE_TICKET dt ON dt.folio_ticket = t.folio_ticket
        GROUP BY t.folio_ticket, t.nombre_comprador, t.clave_elector, t.fecha_venta
        ORDER BY t.folio_ticket DESC
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $errorCarga = 'Error en base de datos: ' . $e->getMessage();
}

$tipoCompSel = $_POST['tipo_comprador'] ?? 'paciente';
$idPacSel    = $_POST['id_paciente'] ?? '';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Farmacia y Servicios — Hospital LHOPITAL</title>
    <link rel="stylesheet" href="estilos.css">
    <style>
        .farmacia-wrap {
            max-width: 1120px;
            margin: 1.5rem auto 2.5rem;
            padding: 0 1rem;
        }
        .card-farmacia {
            background: #fff;
            border-radius: 10px;
            padding: 1.5rem;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.06);
            margin-bottom: 1.5rem;
        }
        .grid-2 {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
            gap: 0.9rem;
            margin-bottom: 1rem;
        }
        .campo {
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
        }
        .campo label {
            font-weight: 600;
            font-size: 0.9rem;
        }
        .campo input,
        .campo select {
            padding: 0.55rem 0.65rem;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
        }
        .paciente-badge {
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            color: #166534;
            padding: 0.55rem 0.75rem;
            border-radius: 6px;
            font-weight: 600;
            min-height: 38px;
            display: flex;
            align-items: center;
        }
        .alerta-receta {
            background: #fef3c7;
            border: 1px solid #fcd34d;
            color: #92400e;
            padding: 0.65rem 0.9rem;
            border-radius: 6px;
            font-size: 0.9rem;
            margin-bottom: 1rem;
            display: none;
        }
        .total-box {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e3a8a;
            padding: 1rem 1.25rem;
            border-radius: 8px;
            margin: 1rem 0;
        }
        .total-monto {
            font-size: 1.45rem;
            font-weight: 700;
        }
        .btn-agregar {
            background: #0f766e;
            color: #fff;
            border: none;
            padding: 0.55rem 1rem;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-quitar {
            background: #dc2626;
            color: #fff;
            border: none;
            padding: 0.3rem 0.6rem;
            border-radius: 5px;
            cursor: pointer;
            font-size: 0.85rem;
        }
        .btn-emitir {
            background: #0b5ed7;
            color: #fff;
            border: none;
            padding: 0.65rem 1.25rem;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 0.75rem;
        }
        th, td {
            padding: 0.65rem 0.75rem;
            border-bottom: 1px solid #e2e8f0;
            text-align: left;
        }
        th {
            background: #f8fafc;
        }
    </style>
</head>
<body>
<header>
    <h1>Hospital LHOPITAL — Farmacia y Servicios</h1>
    <p>Emisión de ticket con <code>sp_EmitirTicket</code> · <a href="portal_recepcionista.php">Volver a Recepción</a></p>
</header>

<main class="farmacia-wrap">
    <?php if ($errorCarga !== ''): ?>
        <div class="alert alert-error"><?= farmaciaH($errorCarga) ?></div>
    <?php endif; ?>

    <section class="card-farmacia">
        <h2>Emitir Ticket</h2>

        <?php if ($exitoTicket !== ''): ?>
            <div class="alert alert-success"><?= farmaciaH($exitoTicket) ?></div>
        <?php endif; ?>

        <?php if (!empty($erroresTicket)): ?>
            <div class="alert alert-error">
                <strong>No se pudo emitir el ticket:</strong>
                <ul>
                    <?php foreach ($erroresTicket as $err): ?>
                        <li><?= farmaciaH($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (is_array($ticketEmitido)): ?>
            <div class="total-box">
                <div><strong>Ticket Folio(s) #<?= farmaciaH((string)$ticketEmitido['folio']) ?></strong> — <?= farmaciaH($ticketEmitido['comprador']) ?></div>
                <?php if (!empty($ticketEmitido['curp'])): ?>
                    <div>CURP registrada: <strong><?= farmaciaH($ticketEmitido['curp']) ?></strong></div>
                <?php endif; ?>
                <div>Fecha: <?= farmaciaH($ticketEmitido['fecha']) ?></div>
                <ul style="margin: 0.5rem 0;">
                    <?php foreach ($ticketEmitido['items'] as $it): ?>
                        <li>
                            [<?= farmaciaH(ucfirst($it['tipo'])) ?>] <?= farmaciaH($it['nombre']) ?>
                            <?= ((int)($it['requiere_receta'] ?? 0) === 1) ? '(Con receta)' : '' ?>
                            × <?= farmaciaH((string)$it['cantidad']) ?> —
                            <strong>Subtotal: $<?= number_format((float)$it['subtotal'], 2) ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <div>Subtotal acumulado: <strong>$<?= number_format((float)$ticketEmitido['subtotal'], 2) ?></strong></div>
                <div class="total-monto" style="margin-top: 0.25rem;">
                    Total del ticket (SP): $<?= number_format((float)$ticketEmitido['total'], 2) ?>
                </div>
            </div>
        <?php endif; ?>

        <form method="POST" action="" id="formTicket">
            <!-- 1. Paciente o Externo -->
            <div class="grid-2">
                <div class="campo">
                    <label for="tipo_comprador">Tipo de comprador *</label>
                    <select name="tipo_comprador" id="tipo_comprador" onchange="cambiarTipoComprador()">
                        <option value="paciente" <?= ($tipoCompSel === 'paciente') ? 'selected' : '' ?>>Paciente</option>
                        <option value="externo" <?= ($tipoCompSel === 'externo') ? 'selected' : '' ?>>Externo</option>
                    </select>
                </div>

                <!-- CURP: automática y readonly si es paciente; editable y obligatoria si es externo y hay receta -->
                <div class="campo" id="bloqueCurpReceta">
                    <label for="curp_receta" id="labelCurpReceta">CURP</label>
                    <input type="text" name="curp_receta" id="curp_receta" maxlength="18"
                           style="text-transform:uppercase;"
                           value="<?= farmaciaH($_POST['curp_receta'] ?? '') ?>"
                           placeholder="CURP a 18 caracteres">
                </div>
            </div>

            <!-- Si es paciente: pide ID y muestra nombre -->
            <div id="bloquePaciente" class="grid-2">
                <div class="campo">
                    <label for="id_paciente">ID del Paciente *</label>
                    <select name="id_paciente" id="id_paciente" onchange="mostrarDatosPaciente()">
                        <option value="" data-nombre="" data-curp="">-- Seleccione ID de paciente --</option>
                        <?php foreach ($pacientes as $pac): ?>
                            <option value="<?= farmaciaH((string)$pac['id_paciente']) ?>"
                                    data-nombre="<?= farmaciaH((string)$pac['nombre_completo']) ?>"
                                    data-curp="<?= farmaciaH((string)($pac['curp'] ?? '')) ?>"
                                    <?= ((string)$idPacSel === (string)$pac['id_paciente']) ? 'selected' : '' ?>>
                                ID #<?= farmaciaH((string)$pac['id_paciente']) ?> — <?= farmaciaH((string)$pac['nombre_completo']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="campo">
                    <label>Nombre del Paciente</label>
                    <div class="paciente-badge" id="nombrePacienteDisplay">Sin paciente seleccionado</div>
                </div>
            </div>

            <!-- Si es externo: solo anota nombre y lo demás -->
            <div id="bloqueExterno" class="grid-2" style="display:none;">
                <div class="campo">
                    <label for="nombre_comprador">Nombre del comprador externo *</label>
                    <input type="text" name="nombre_comprador" id="nombre_comprador"
                           value="<?= farmaciaH($_POST['nombre_comprador'] ?? '') ?>" placeholder="Escriba nombre completo">
                </div>
            </div>

            <div id="avisoReceta" class="alerta-receta">
                Este ticket contiene al menos un <strong>medicamento que requiere receta médica</strong>. Es obligatorio contar con una <strong>CURP</strong> válida de 18 caracteres para poder emitirlo.
            </div>

            <hr style="margin: 1.25rem 0; border: none; border-top: 1px solid #e2e8f0;">

            <!-- 2. Agregar múltiples medicamentos o servicios -->
            <h3>Conceptos del Ticket (Medicamentos y/o Servicios)</h3>
            <div class="grid-2">
                <div class="campo">
                    <label for="nuevo_tipo">Tipo de concepto</label>
                    <select id="nuevo_tipo" onchange="poblarCatalogoRenglon()">
                        <option value="medicamento">Medicamento</option>
                        <option value="servicio">Servicio</option>
                    </select>
                </div>
                <div class="campo">
                    <label for="nuevo_item">Medicamento o Servicio</label>
                    <select id="nuevo_item" onchange="actualizarEstadoCurp()"></select>
                </div>
                <div class="campo">
                    <label for="nueva_cantidad">Cantidad</label>
                    <input type="number" id="nueva_cantidad" min="1" value="1">
                </div>
                <div class="campo" style="justify-content: flex-end;">
                    <button type="button" class="btn-agregar" onclick="agregarRenglon()">+ Agregar al ticket</button>
                </div>
            </div>

            <div style="overflow-x: auto;">
                <table id="tablaRenglones">
                    <thead>
                        <tr>
                            <th>Tipo</th>
                            <th>Concepto</th>
                            <th>Precio unit.</th>
                            <th>Cantidad</th>
                            <th>Subtotal</th>
                            <th>Quitar</th>
                        </tr>
                    </thead>
                    <tbody id="cuerpoRenglones"></tbody>
                </table>
            </div>

            <div class="total-box">
                <div>Subtotal de renglones: <strong id="subtotalGeneral">$0.00</strong></div>
                <div style="margin-top: 0.25rem;">
                    <span>Total del ticket (confirmado por <code>sp_EmitirTicket</code>): </span>
                    <span class="total-monto" id="totalEstimado">$0.00</span>
                </div>
            </div>

            <button type="submit" name="emitir_ticket" class="btn-emitir">Emitir ticket</button>
        </form>
    </section>

    <section class="card-farmacia">
        <h2>Últimos Tickets Emitidos</h2>
        <?php if (empty($ticketsLista)): ?>
            <p>No hay tickets registrados aún.</p>
        <?php else: ?>
            <div style="overflow-x: auto;">
                <table>
                    <thead>
                        <tr>
                            <th># Folio</th>
                            <th>Comprador</th>
                            <th>CURP / Clave</th>
                            <th>Fecha</th>
                            <th>Total del ticket</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($ticketsLista as $t): ?>
                            <tr>
                                <td><strong>#<?= farmaciaH((string)$t['folio_ticket']) ?></strong></td>
                                <td><?= farmaciaH($t['nombre_comprador'] ?: 'Mostrador') ?></td>
                                <td><?= farmaciaH($t['clave_elector'] ?: '—') ?></td>
                                <td><?= farmaciaH($t['fecha_venta']) ?></td>
                                <td><strong>$<?= number_format((float)$t['total_ticket'], 2) ?></strong></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</main>

<script>
const catalogoMed       = <?= json_encode(aUtf8($medicamentos), JSON_UNESCAPED_UNICODE) ?: '[]' ?>;
const catalogoSrv       = <?= json_encode(aUtf8($servicios), JSON_UNESCAPED_UNICODE) ?: '[]' ?>;
const mapaCurpPacientes = <?= json_encode(aUtf8($mapCurpPacientes), JSON_UNESCAPED_UNICODE) ?: '{}' ?>;
let renglonesTicket     = [];

function cambiarTipoComprador() {
    const tipo = document.getElementById('tipo_comprador')?.value || 'externo';
    const bPac = document.getElementById('bloquePaciente');
    const bExt = document.getElementById('bloqueExterno');
    if (bPac) bPac.style.display = (tipo === 'paciente') ? 'grid' : 'none';
    if (bExt) bExt.style.display = (tipo === 'externo') ? 'grid' : 'none';
    mostrarDatosPaciente();
    actualizarEstadoCurp();
}

function mostrarDatosPaciente() {
    const sel = document.getElementById('id_paciente');
    const box = document.getElementById('nombrePacienteDisplay');
    if (!sel || !box) return;
    const opt    = sel.selectedOptions?.[0];
    const nombre = opt ? (opt.getAttribute('data-nombre') || '') : '';
    box.textContent = (sel.value && nombre) ? nombre : 'Sin paciente seleccionado';
    actualizarEstadoCurp();
}

function hayMedicamentoConReceta() {
    const tipoNuevo   = document.getElementById('nuevo_tipo')?.value || 'medicamento';
    const selNuevo    = document.getElementById('nuevo_item');
    const recetaNuevo = (tipoNuevo === 'medicamento' && selNuevo?.selectedOptions?.[0]?.getAttribute('data-receta') === '1');
    const recetaLista = renglonesTicket.some(r => r.tipo === 'medicamento' && Number(r.requiere_receta) === 1);
    return recetaNuevo || recetaLista;
}

function actualizarEstadoCurp() {
    const tipoComp  = document.getElementById('tipo_comprador')?.value || 'externo';
    const idPac     = document.getElementById('id_paciente')?.value || '';
    const bloqueCurp = document.getElementById('bloqueCurpReceta');
    const inputCurp  = document.getElementById('curp_receta');
    const labelCurp  = document.getElementById('labelCurpReceta');
    const avisoRec   = document.getElementById('avisoReceta');
    if (!inputCurp) return;

    const necesitaReceta = hayMedicamentoConReceta();
    if (avisoRec) {
        avisoRec.style.display = necesitaReceta ? 'block' : 'none';
    }

    if (tipoComp === 'paciente') {
        if (bloqueCurp) bloqueCurp.style.display = 'flex';
        const curpAuto = idPac ? String(mapaCurpPacientes[idPac] || '').toUpperCase() : '';
        inputCurp.value = curpAuto;
        inputCurp.readOnly = true;
        inputCurp.style.backgroundColor = '#f1f5f9';
        inputCurp.required = necesitaReceta;
        if (labelCurp) {
            labelCurp.textContent = necesitaReceta
                ? 'CURP del paciente (automática por receta *)'
                : 'CURP del paciente (automática)';
        }
    } else {
        if (bloqueCurp) bloqueCurp.style.display = necesitaReceta ? 'flex' : 'none';
        inputCurp.readOnly = false;
        inputCurp.style.backgroundColor = '#ffffff';
        inputCurp.required = necesitaReceta;
        if (!necesitaReceta) {
            inputCurp.value = '';
        }
        if (labelCurp) {
            labelCurp.textContent = 'CURP del comprador externo (obligatoria por receta *)';
        }
    }
}

function poblarCatalogoRenglon() {
    const tipo = document.getElementById('nuevo_tipo')?.value || 'medicamento';
    const sel  = document.getElementById('nuevo_item');
    if (!sel) return;

    sel.innerHTML = '<option value="" data-receta="0">-- Seleccione --</option>';
    if (tipo === 'medicamento') {
        catalogoMed.forEach(m => {
            const opt    = document.createElement('option');
            const receta = Number(m.requiere_receta || 0) === 1 ? '1' : '0';
            opt.value = String(m.id_medicamento);
            opt.setAttribute('data-nombre', m.nombre_medicamento);
            opt.setAttribute('data-precio', String(m.precio_unitario));
            opt.setAttribute('data-stock', String(m.stcok_actual));
            opt.setAttribute('data-receta', receta);
            opt.textContent = `${m.nombre_medicamento} ($${Number(m.precio_unitario).toFixed(2)} · Stock: ${m.stcok_actual}${receta === '1' ? ' · Requiere receta' : ''})`;
            sel.appendChild(opt);
        });
    } else {
        catalogoSrv.forEach(s => {
            const opt = document.createElement('option');
            opt.value = String(s.id_servicio);
            opt.setAttribute('data-nombre', s.nombre_servicio);
            opt.setAttribute('data-precio', String(s.costo_servicio));
            opt.setAttribute('data-receta', '0');
            opt.textContent = `${s.nombre_servicio} ($${Number(s.costo_servicio).toFixed(2)})`;
            sel.appendChild(opt);
        });
    }
    actualizarEstadoCurp();
}

function agregarRenglon() {
    const tipo = document.getElementById('nuevo_tipo')?.value || 'medicamento';
    const sel  = document.getElementById('nuevo_item');
    const cant = parseInt(document.getElementById('nueva_cantidad')?.value || '0', 10) || 0;

    if (!sel || !sel.value || cant <= 0) {
        alert('Selecciona un medicamento o servicio y una cantidad mayor a 0.');
        return;
    }

    const opt    = sel.selectedOptions[0];
    const id     = parseInt(sel.value, 10);
    const nombre = opt.getAttribute('data-nombre') || '';
    const precio = parseFloat(opt.getAttribute('data-precio') || '0') || 0;
    const stock  = opt.getAttribute('data-stock');
    const receta = parseInt(opt.getAttribute('data-receta') || '0', 10) || 0;

    if (tipo === 'medicamento' && stock !== null) {
        const yaAgregado = renglonesTicket
            .filter(r => r.tipo === 'medicamento' && r.id === id)
            .reduce((acc, r) => acc + r.cantidad, 0);
        if (yaAgregado + cant > parseInt(stock, 10)) {
            alert(`Stock insuficiente para ${nombre}. Disponible: ${stock}.`);
            return;
        }
    }

    renglonesTicket.push({
        tipo,
        id,
        nombre,
        precio,
        cantidad: cant,
        requiere_receta: receta,
        subtotal: precio * cant
    });

    document.getElementById('nueva_cantidad').value = '1';
    renderizarRenglones();
}

function quitarRenglon(idx) {
    renglonesTicket.splice(idx, 1);
    renderizarRenglones();
}

function renderizarRenglones() {
    const tbody = document.getElementById('cuerpoRenglones');
    if (!tbody) return;

    tbody.innerHTML = '';
    let suma = 0;

    if (renglonesTicket.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#64748b;">Aún no has agregado medicamentos o servicios.</td></tr>';
    } else {
        renglonesTicket.forEach((r, idx) => {
            suma += r.subtotal;
            const badgeReceta = (r.tipo === 'medicamento' && Number(r.requiere_receta) === 1)
                ? ' <span style="background:#fef3c7; color:#92400e; padding:0.15rem 0.45rem; border-radius:4px; font-size:0.78rem; font-weight:600;">Con receta</span>'
                : '';
            const tr = document.createElement('tr');
            tr.innerHTML = `
                <td>${r.tipo === 'servicio' ? 'Servicio' : 'Medicamento'}
                    <input type="hidden" name="item_tipo[]" value="${r.tipo}">
                    <input type="hidden" name="item_id[]" value="${r.id}">
                </td>
                <td>${r.nombre}${badgeReceta}</td>
                <td>$${r.precio.toFixed(2)}</td>
                <td>${r.cantidad}
                    <input type="hidden" name="item_cantidad[]" value="${r.cantidad}">
                </td>
                <td><strong>$${r.subtotal.toFixed(2)}</strong></td>
                <td><button type="button" class="btn-quitar" onclick="quitarRenglon(${idx})">Quitar</button></td>
            `;
            tbody.appendChild(tr);
        });
    }

    const subEl = document.getElementById('subtotalGeneral');
    const totEl = document.getElementById('totalEstimado');
    if (subEl) subEl.textContent = '$' + suma.toFixed(2);
    if (totEl) totEl.textContent = '$' + suma.toFixed(2);

    actualizarEstadoCurp();
}

document.addEventListener('DOMContentLoaded', () => {
    cambiarTipoComprador();
    poblarCatalogoRenglon();
    renderizarRenglones();
});
</script>
</body>
</html>