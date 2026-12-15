<?php
// modulos/ticket_venta.php
// Emisión de ticket por servicio o medicamento llamando a dbo.sp_EmitirTicket

if (!isset($conn) || !($conn instanceof PDO)) {
    http_response_code(500);
    exit('Conexión PDO no disponible.');
}

if (!function_exists('aUtf8')) {
    require_once __DIR__ . '/../helpers.php';
}
if (!function_exists('ticketH')) {
    function ticketH($val): string {
        return htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
    }
}

$erroresTicket = $erroresTicket ?? [];
$exitoTicket   = $exitoTicket ?? '';
$ticketEmitido = $ticketEmitido ?? null;

$idRecepActual = (int)(
    $_SESSION['id_recepcionista']
    ?? ($identidadRecepcion['id_recepcionista'] ?? 1)
);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['emitir_ticket'])) {
    $tipoItem        = trim($_POST['tipo_item_ticket'] ?? 'servicio');
    $nombreComprador = trim($_POST['nombre_comprador'] ?? '');
    $claveElector    = strtoupper(trim($_POST['clave_elector'] ?? ''));

    $idServicio      = ($tipoItem === 'servicio' && !empty($_POST['id_servicio'])) ? (int)$_POST['id_servicio'] : null;
    $cantServicio    = ($tipoItem === 'servicio' && !empty($_POST['cantidad_servicio'])) ? (int)$_POST['cantidad_servicio'] : null;

    $idMedicamento   = ($tipoItem === 'medicamento' && !empty($_POST['id_medicamento'])) ? (int)$_POST['id_medicamento'] : null;
    $cantMedicamento = ($tipoItem === 'medicamento' && !empty($_POST['cantidad_medicamento'])) ? (int)$_POST['cantidad_medicamento'] : null;

    if ($nombreComprador === '') {
        $erroresTicket[] = 'Ingrese el nombre del comprador.';
    }
    if ($tipoItem === 'servicio' && (!$idServicio || !$cantServicio || $cantServicio <= 0)) {
        $erroresTicket[] = 'Seleccione un servicio y una cantidad mayor a 0.';
    }
    if ($tipoItem === 'medicamento' && (!$idMedicamento || !$cantMedicamento || $cantMedicamento <= 0)) {
        $erroresTicket[] = 'Seleccione un medicamento y una cantidad mayor a 0.';
    }

    if (empty($erroresTicket)) {
        try {
            $stmt = $conn->prepare("
                EXEC dbo.sp_EmitirTicket
                    @id_recepcionista = :id_recep,
                    @nombre_comprador = :nombre_comp,
                    @clave_elector = :clave_elec,
                    @id_servicio = :id_serv,
                    @cantidad_servicio = :cant_serv,
                    @id_medicamento = :id_med,
                    @cantidad_medicamento = :cant_med
            ");

            $stmt->bindValue(':id_recep', $idRecepActual, PDO::PARAM_INT);
            $stmt->bindValue(':nombre_comp', $nombreComprador, PDO::PARAM_STR);
            $stmt->bindValue(':clave_elec', $claveElector !== '' ? $claveElector : null, $claveElector !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);

            $stmt->bindValue(':id_serv', $idServicio, $idServicio !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $stmt->bindValue(':cant_serv', $cantServicio, $cantServicio !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);

            $stmt->bindValue(':id_med', $idMedicamento, $idMedicamento !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $stmt->bindValue(':cant_med', $cantMedicamento, $cantMedicamento !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);

            $stmt->execute();
            $resTicket = $stmt->fetch(PDO::FETCH_ASSOC);

            $folioGenerado = (int)($resTicket['folio_ticket'] ?? 0);
            $totalGenerado = (float)($resTicket['total_ticket'] ?? 0.0);

            $ticketEmitido = [
                'folio'      => $folioGenerado,
                'comprador'  => $nombreComprador,
                'fecha'      => date('Y-m-d H:i:s'),
                'tipo'       => $tipoItem,
                'cantidad'   => $tipoItem === 'servicio' ? $cantServicio : $cantMedicamento,
                'total'      => $totalGenerado
            ];

            $exitoTicket = sprintf(
                'Ticket #%d emitido correctamente para %s por un total de $%.2f.',
                $folioGenerado,
                $nombreComprador,
                $totalGenerado
            );
        } catch (Throwable $e) {
            $erroresTicket[] = 'No se pudo emitir el ticket: ' . $e->getMessage();
        }
    }
}

$serviciosTicket = [];
try {
    $serviciosTicket = $conn->query("
        SELECT id_servicio, nombre_servicio, costo_servicio
        FROM dbo.SERVICIOS
        ORDER BY nombre_servicio
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $serviciosTicket = [];
}

$medicamentosTicket = [];
try {
    $medicamentosTicket = $conn->query("
        SELECT id_medicamento, nombre_medicamento, precio_unitario, stcok_actual
        FROM dbo.MEDICAMENTO
        ORDER BY nombre_medicamento
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $medicamentosTicket = [];
}
?>

<div class="card" style="margin-top: 1.5rem;">
    <h2>Emitir Ticket de Servicio o Medicamento</h2>

    <?php if (!empty($exitoTicket)): ?>
        <div class="alert alert-success">
            <?= ticketH(aUtf8($exitoTicket)) ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($erroresTicket)): ?>
        <div class="alert alert-error">
            <strong>Revisa lo siguiente:</strong>
            <ul>
                <?php foreach ($erroresTicket as $err): ?>
                    <li><?= ticketH(aUtf8($err)) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if (is_array($ticketEmitido)): ?>
        <div class="horario-box" style="margin-bottom: 1rem;">
            <strong>Comprobante de Ticket #<?= ticketH((string)$ticketEmitido['folio']) ?></strong><br>
            Comprador: <?= ticketH(aUtf8($ticketEmitido['comprador'])) ?><br>
            Concepto: <?= ticketH(ucfirst($ticketEmitido['tipo'])) ?> (Cantidad: <?= ticketH((string)$ticketEmitido['cantidad']) ?>)<br>
            Total pagado: <strong>$<?= number_format((float)$ticketEmitido['total'], 2) ?></strong><br>
            Fecha: <?= ticketH($ticketEmitido['fecha']) ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="">
        <div class="form-group">
            <label for="nombre_comprador">Nombre del Comprador *</label>
            <input type="text" name="nombre_comprador" id="nombre_comprador" required placeholder="Ej. Juan Pérez">
        </div>

        <div class="form-group">
            <label for="clave_elector">Clave de Elector (opcional)</label>
            <input type="text" name="clave_elector" id="clave_elector" maxlength="20" style="text-transform:uppercase;" placeholder="Opcional">
        </div>

        <div class="form-group">
            <label for="tipo_item_ticket">Tipo de Concepto *</label>
            <select name="tipo_item_ticket" id="tipo_item_ticket" onchange="toggleTipoTicket()">
                <option value="servicio">Servicio</option>
                <option value="medicamento">Medicamento</option>
            </select>
        </div>

        <div id="bloqueTicketServicio" style="display:grid; grid-template-columns:2fr 1fr; gap:0.75rem;">
            <div class="form-group">
                <label for="id_servicio">Servicio *</label>
                <select name="id_servicio" id="id_servicio">
                    <option value="">-- Seleccione servicio --</option>
                    <?php foreach ($serviciosTicket as $srv): ?>
                        <option value="<?= ticketH((string)$srv['id_servicio']) ?>">
                            <?= ticketH(aUtf8($srv['nombre_servicio'])) ?> ($<?= number_format((float)$srv['costo_servicio'], 2) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="cantidad_servicio">Cantidad *</label>
                <input type="number" name="cantidad_servicio" id="cantidad_servicio" min="1" value="1">
            </div>
        </div>

        <div id="bloqueTicketMedicamento" style="display:none; grid-template-columns:2fr 1fr; gap:0.75rem;">
            <div class="form-group">
                <label for="id_medicamento">Medicamento *</label>
                <select name="id_medicamento" id="id_medicamento">
                    <option value="">-- Seleccione medicamento --</option>
                    <?php foreach ($medicamentosTicket as $med): ?>
                        <option value="<?= ticketH((string)$med['id_medicamento']) ?>">
                            <?= ticketH(aUtf8($med['nombre_medicamento'])) ?> ($<?= number_format((float)$med['precio_unitario'], 2) ?> · Stock: <?= ticketH((string)$med['stcok_actual']) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group">
                <label for="cantidad_medicamento">Cantidad *</label>
                <input type="number" name="cantidad_medicamento" id="cantidad_medicamento" min="1" value="1">
            </div>
        </div>

        <button type="submit" name="emitir_ticket" style="background-color:#10b981;">Emitir Ticket</button>
    </form>
</div>

<script>
function toggleTipoTicket() {
    const tipo = document.getElementById('tipo_item_ticket')?.value || 'servicio';
    const divServ = document.getElementById('bloqueTicketServicio');
    const divMed  = document.getElementById('bloqueTicketMedicamento');
    if (divServ) divServ.style.display = (tipo === 'servicio') ? 'grid' : 'none';
    if (divMed)  divMed.style.display  = (tipo === 'medicamento') ? 'grid' : 'none';
}
document.addEventListener('DOMContentLoaded', toggleTipoTicket);
</script>