<?php
// recepcion_inventario_medicamentos.php - Agregar stock, restock con SP y registrar medicamentos nuevos

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/helpers.php';

date_default_timezone_set('America/Mexico_City');

require_once __DIR__ . '/empleado_auth.php';
empleadoSesion();
$identidadRecepcion = empleadoExigir($conn, 'recepcionista');

if (!function_exists('medInvH')) {
    function medInvH($val): string {
        $txt = function_exists('aUtf8') ? aUtf8((string)$val) : (string)$val;
        return htmlspecialchars($txt, ENT_QUOTES, 'UTF-8');
    }
}

$erroresInv   = [];
$exitoInv     = '';
$errorCarga   = '';
$medicamentos = [];

try {
    $esqMed  = function_exists('obtenerEsquemaTabla') ? (obtenerEsquemaTabla($conn, 'MEDICAMENTO') ?? []) : [];
    $colsMed = array_column($esqMed, 'COLUMN_NAME');

    $colIdMed     = buscarColumna($colsMed, ['id_medicamento', 'id']) ?? 'id_medicamento';
    $colNombreMed = buscarColumna($colsMed, ['nombre_medicamento', 'nombre']) ?? 'nombre_medicamento';
    $colPrecioMed = buscarColumna($colsMed, ['precio_unitario', 'precio', 'costo']) ?? 'precio_unitario';
    $colStockMed  = buscarColumna($colsMed, ['stcok_actual', 'stock_actual', 'stock', 'existencia']) ?? 'stcok_actual';
    $colMinimoMed = buscarColumna($colsMed, ['stock_minimo', 'minimo']);
    $colRecetaMed = buscarColumna($colsMed, ['requiere_receta', 'receta']);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // ---------------------------------------------------------------------
        // A1. SUMAR STOCK MANUAL A UN MEDICAMENTO EXISTENTE
        // ---------------------------------------------------------------------
        if (isset($_POST['agregar_stock_medicamento'])) {
            $idMedSumar  = isset($_POST['id_medicamento_stock']) ? (int)$_POST['id_medicamento_stock'] : 0;
            $cantAgregar = isset($_POST['cantidad_agregar']) ? (int)$_POST['cantidad_agregar'] : 0;

            if ($idMedSumar <= 0) {
                $erroresInv[] = 'Selecciona el medicamento al que deseas agregar stock.';
            }
            if ($cantAgregar <= 0) {
                $erroresInv[] = 'La cantidad a agregar debe ser mayor a 0.';
            }

            if (empty($erroresInv)) {
                $stmtChk = $conn->prepare("
                    SELECT [$colIdMed] AS id_med,
                           [$colNombreMed] AS nombre_med,
                           CAST(ISNULL([$colStockMed], 0) AS INT) AS stock_act
                    FROM dbo.MEDICAMENTO
                    WHERE [$colIdMed] = :id_m
                ");
                $stmtChk->execute([':id_m' => $idMedSumar]);
                $medActual = $stmtChk->fetch(PDO::FETCH_ASSOC);

                if (!$medActual) {
                    $erroresInv[] = 'El medicamento seleccionado no existe.';
                } else {
                    $stmtUpd = $conn->prepare("
                        UPDATE dbo.MEDICAMENTO
                        SET [$colStockMed] = ISNULL([$colStockMed], 0) + :cant
                        WHERE [$colIdMed] = :id_m
                    ");
                    $stmtUpd->execute([
                        ':cant' => $cantAgregar,
                        ':id_m' => $idMedSumar,
                    ]);

                    $nuevoStock = (int)$medActual['stock_act'] + $cantAgregar;
                    $exitoInv = sprintf(
                        'Se agregaron %d unidad(es) a "%s". Stock anterior: %d -> Stock nuevo: %d.',
                        $cantAgregar,
                        $medActual['nombre_med'],
                        (int)$medActual['stock_act'],
                        $nuevoStock
                    );
                }
            }
        }

        // ---------------------------------------------------------------------
        // A2. RESTOCK AUTOMÁTICO CON SP dbo.sp_ReabastecerStockMedicamento
        // ---------------------------------------------------------------------
        if (isset($_POST['reabastecer_stock_sp'])) {
            if (!$colMinimoMed) {
                $erroresInv[] = 'La tabla MEDICAMENTO no tiene columna stock_minimo.';
            } else {
                $idMedReab = !empty($_POST['id_medicamento_stock']) ? (int)$_POST['id_medicamento_stock'] : null;

                if ($idMedReab !== null && $idMedReab > 0) {
                    $stmtChkSp = $conn->prepare("
                        SELECT [$colIdMed] AS id_med,
                               [$colNombreMed] AS nombre_med,
                               CAST(ISNULL([$colStockMed], 0) AS INT) AS stock_act,
                               CAST(ISNULL([$colMinimoMed], 0) AS INT) AS stock_min
                        FROM dbo.MEDICAMENTO
                        WHERE [$colIdMed] = :id_m
                    ");
                    $stmtChkSp->execute([':id_m' => $idMedReab]);
                    $rowAntes = $stmtChkSp->fetch(PDO::FETCH_ASSOC);

                    if (!$rowAntes) {
                        $erroresInv[] = 'El medicamento seleccionado no existe.';
                    } else {
                        $stmtSp = $conn->prepare("EXEC dbo.sp_ReabastecerStockMedicamento @id_medicamento = :id_m");
                        $stmtSp->bindValue(':id_m', $idMedReab, PDO::PARAM_INT);
                        $stmtSp->execute();
                        // Consumir todos los resultsets que devuelva el SP
                        while ($stmtSp->nextRowset()) {}

                        $stmtChkSp->execute([':id_m' => $idMedReab]);
                        $rowDespues = $stmtChkSp->fetch(PDO::FETCH_ASSOC);
                        $stockFinal = (int)($rowDespues['stock_act'] ?? $rowAntes['stock_act']);

                        if ($stockFinal !== (int)$rowAntes['stock_act']) {
                            $exitoInv = sprintf(
                                'Restock aplicado a "%s": %d -> %d unidades (mínimo: %d, 2x mínimo: %d).',
                                $rowAntes['nombre_med'],
                                (int)$rowAntes['stock_act'],
                                $stockFinal,
                                (int)$rowAntes['stock_min'],
                                (int)$rowAntes['stock_min'] * 2
                            );
                        } else {
                            $exitoInv = sprintf(
                                '"%s" ya está por encima del stock mínimo (Stock: %d · Mínimo: %d). Sin cambios.',
                                $rowAntes['nombre_med'],
                                $stockFinal,
                                (int)$rowAntes['stock_min']
                            );
                        }
                    }
                } else {
                    $antesTodos = $conn->query("
                        SELECT [$colIdMed] AS id_med,
                               CAST(ISNULL([$colStockMed], 0) AS INT) AS stock_act
                        FROM dbo.MEDICAMENTO
                    ")->fetchAll(PDO::FETCH_KEY_PAIR);

                    $stmtSpAll = $conn->prepare("EXEC dbo.sp_ReabastecerStockMedicamento");
                    $stmtSpAll->execute();
                    while ($stmtSpAll->nextRowset()) {}

                    $despuesTodos = $conn->query("
                        SELECT [$colIdMed] AS id_med,
                               [$colNombreMed] AS nombre_med,
                               CAST(ISNULL([$colStockMed], 0) AS INT) AS stock_act
                        FROM dbo.MEDICAMENTO
                    ")->fetchAll(PDO::FETCH_ASSOC);

                    $actualizados = [];
                    foreach ($despuesTodos as $dRow) {
                        $idM = (int)$dRow['id_med'];
                        $stAnt = (int)($antesTodos[$idM] ?? 0);
                        $stNvo = (int)$dRow['stock_act'];
                        if ($stNvo !== $stAnt) {
                            $actualizados[] = sprintf('%s (%d -> %d)', $dRow['nombre_med'], $stAnt, $stNvo);
                        }
                    }

                    if (!empty($actualizados)) {
                        $exitoInv = 'Restock completado en: ' . implode(', ', $actualizados) . '.';
                    } else {
                        $exitoInv = 'SP ejecutado: todos los medicamentos ya estaban por encima de su stock mínimo.';
                    }
                }
            }
        }

        // ---------------------------------------------------------------------
        // B. REGISTRAR MEDICAMENTO NUEVO
        // ---------------------------------------------------------------------
        if (isset($_POST['registrar_medicamento_nuevo'])) {
            $nombreNuevo = trim($_POST['nombre_medicamento'] ?? '');
            $precioNuevo = trim($_POST['precio_unitario'] ?? '');
            $stockNuevo  = trim($_POST['stock_inicial'] ?? '0');
            $minimoNuevo = trim($_POST['stock_minimo'] ?? '0');
            $recetaNuevo = isset($_POST['requiere_receta']) ? 1 : 0;

            if ($nombreNuevo === '') {
                $erroresInv[] = 'Ingresa el nombre del nuevo medicamento.';
            }
            if ($precioNuevo === '' || !is_numeric($precioNuevo) || (float)$precioNuevo < 0) {
                $erroresInv[] = 'Ingresa un precio unitario válido (0 o mayor).';
            }
            if ($stockNuevo === '' || !ctype_digit($stockNuevo)) {
                $erroresInv[] = 'Ingresa un stock inicial entero válido (0 o mayor).';
            }
            if ($colMinimoMed && ($minimoNuevo === '' || !ctype_digit($minimoNuevo))) {
                $erroresInv[] = 'Ingresa un stock mínimo entero válido (0 o mayor).';
            }

            if (empty($erroresInv)) {
                $stmtDup = $conn->prepare("
                    SELECT COUNT(*)
                    FROM dbo.MEDICAMENTO
                    WHERE LOWER(LTRIM(RTRIM([$colNombreMed]))) = LOWER(LTRIM(RTRIM(:nom)))
                ");
                $stmtDup->execute([':nom' => $nombreNuevo]);
                if ((int)$stmtDup->fetchColumn() > 0) {
                    $erroresInv[] = "Ya existe un medicamento llamado '{$nombreNuevo}'. Usa el formulario de agregar stock.";
                }
            }

            if (empty($erroresInv)) {
                $colsCalcM = function_exists('obtenerColumnasCalculadas')
                    ? array_flip(obtenerColumnasCalculadas($conn, 'MEDICAMENTO'))
                    : [];

                $esIdIdentity = false;
                foreach ($esqMed as $meta) {
                    if ($meta['COLUMN_NAME'] === $colIdMed && (int)$meta['IS_IDENTITY'] === 1) {
                        $esIdIdentity = true;
                        break;
                    }
                }

                $insertCols = [];
                $insertVals = [];
                $params     = [];
                $pIdx       = 0;

                if (!$esIdIdentity && function_exists('obtenerSiguienteId')) {
                    $idGenerado = (int)obtenerSiguienteId($conn, 'MEDICAMENTO', $colIdMed);
                    $insertCols[] = "[$colIdMed]";
                    $insertVals[] = ":p" . $pIdx;
                    $params[":p" . $pIdx] = $idGenerado;
                    $pIdx++;
                }

                $insertCols[] = "[$colNombreMed]";
                $insertVals[] = ":p" . $pIdx;
                $params[":p" . $pIdx] = $nombreNuevo;
                $pIdx++;

                $insertCols[] = "[$colPrecioMed]";
                $insertVals[] = ":p" . $pIdx;
                $params[":p" . $pIdx] = round((float)$precioNuevo, 2);
                $pIdx++;

                $insertCols[] = "[$colStockMed]";
                $insertVals[] = ":p" . $pIdx;
                $params[":p" . $pIdx] = (int)$stockNuevo;
                $pIdx++;

                if ($colMinimoMed && !isset($colsCalcM[strtolower($colMinimoMed)])) {
                    $insertCols[] = "[$colMinimoMed]";
                    $insertVals[] = ":p" . $pIdx;
                    $params[":p" . $pIdx] = (int)$minimoNuevo;
                    $pIdx++;
                }

                if ($colRecetaMed && !isset($colsCalcM[strtolower($colRecetaMed)])) {
                    $insertCols[] = "[$colRecetaMed]";
                    $insertVals[] = ":p" . $pIdx;
                    $params[":p" . $pIdx] = $recetaNuevo;
                    $pIdx++;
                }

                $usadasLower = array_map(fn($c) => strtolower(trim($c, '[]')), $insertCols);
                foreach ($esqMed as $meta) {
                    $cName   = $meta['COLUMN_NAME'];
                    $cLow    = strtolower($cName);
                    $dType   = strtolower($meta['DATA_TYPE']);
                    $isNull  = ($meta['IS_NULLABLE'] === 'YES');
                    $hasDef  = ($meta['COLUMN_DEFAULT'] !== null);
                    $isIdent = ((int)$meta['IS_IDENTITY'] === 1);

                    if ($isIdent || isset($colsCalcM[$cLow]) || in_array($cLow, $usadasLower, true)) {
                        continue;
                    }
                    if (!$isNull && !$hasDef) {
                        $valDef = 'N/A';
                        if (in_array($dType, ['int', 'bigint', 'smallint', 'tinyint', 'decimal', 'numeric', 'float', 'real'], true)) {
                            $valDef = 0;
                        } elseif ($dType === 'bit') {
                            $valDef = 0;
                        } elseif (strpos($dType, 'date') !== false || strpos($dType, 'time') !== false) {
                            $valDef = date('Y-m-d H:i:s');
                        }
                        $insertCols[] = "[$cName]";
                        $insertVals[] = ":p" . $pIdx;
                        $params[":p" . $pIdx] = $valDef;
                        $pIdx++;
                    }
                }

                $sqlIns = "INSERT INTO dbo.MEDICAMENTO (" . implode(', ', $insertCols) . ") VALUES (" . implode(', ', $insertVals) . ")";
                $conn->prepare($sqlIns)->execute($params);

                $exitoInv = sprintf(
                    'Nuevo medicamento "%s" guardado con stock inicial de %d unidad(es) a $%.2f.',
                    $nombreNuevo,
                    (int)$stockNuevo,
                    (float)$precioNuevo
                );
            }
        }
    }

    $selMinimo = $colMinimoMed ? "CAST(ISNULL([$colMinimoMed], 0) AS INT) AS stock_minimo" : "0 AS stock_minimo";
    $selReceta = $colRecetaMed ? "CAST(ISNULL([$colRecetaMed], 0) AS INT) AS requiere_receta" : "0 AS requiere_receta";

    $medicamentos = $conn->query("
        SELECT [$colIdMed] AS id_medicamento,
               [$colNombreMed] AS nombre_medicamento,
               CAST(ISNULL([$colPrecioMed], 0) AS FLOAT) AS precio_unitario,
               CAST(ISNULL([$colStockMed], 0) AS INT) AS stock_actual,
               $selMinimo,
               $selReceta
        FROM dbo.MEDICAMENTO
        ORDER BY [$colNombreMed]
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $errorCarga = 'Error en base de datos: ' . $e->getMessage();
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventario de Medicamentos — Hospital LHOPITAL</title>
    <link rel="stylesheet" href="estilos.css">
    <style>
        .inv-wrap {
            max-width: 1120px;
            margin: 1.5rem auto 2.5rem;
            padding: 0 1rem;
        }
        .grid-2 {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(320px, 1fr));
            gap: 1.25rem;
            margin-bottom: 1.5rem;
        }
        .card-inv {
            background: #fff;
            border-radius: 10px;
            padding: 1.5rem;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.06);
        }
        .campo {
            display: flex;
            flex-direction: column;
            gap: 0.35rem;
            margin-bottom: 0.9rem;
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
        .btn-sumar {
            background: #0f766e;
            color: #fff;
            border: none;
            padding: 0.65rem 1.2rem;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-restock {
            background: #d97706;
            color: #fff;
            border: none;
            padding: 0.65rem 1.2rem;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-nuevo {
            background: #0b5ed7;
            color: #fff;
            border: none;
            padding: 0.65rem 1.2rem;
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
    <h1>Hospital LHOPITAL — Inventario de Medicamentos</h1>
    <p>Agregar stock, restock por mínimo y registrar medicamentos nuevos · <a href="portal_recepcionista.php">Volver a Recepción</a></p>
</header>

<main class="inv-wrap">
    <?php if ($errorCarga !== ''): ?>
        <div class="alert alert-error"><?= medInvH($errorCarga) ?></div>
    <?php endif; ?>

    <?php if ($exitoInv !== ''): ?>
        <div class="alert alert-success"><?= medInvH($exitoInv) ?></div>
    <?php endif; ?>

    <?php if (!empty($erroresInv)): ?>
        <div class="alert alert-error">
            <strong>Revisa lo siguiente:</strong>
            <ul>
                <?php foreach ($erroresInv as $err): ?>
                    <li><?= medInvH($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="grid-2">
        <!-- 1. Agregar stock manual o ejecutar SP de restock -->
        <section class="card-inv">
            <h2>Agregar Stock a Medicamento</h2>
            <form method="POST" action="">
                <div class="campo">
                    <label for="id_medicamento_stock">Medicamento existente</label>
                    <select name="id_medicamento_stock" id="id_medicamento_stock">
                        <option value="">-- Todos los medicamentos (para restock SP) --</option>
                        <?php foreach ($medicamentos as $m): ?>
                            <option value="<?= medInvH((string)$m['id_medicamento']) ?>">
                                <?= medInvH($m['nombre_medicamento']) ?> (Stock: <?= medInvH((string)$m['stock_actual']) ?> · Mín: <?= medInvH((string)$m['stock_minimo']) ?> · $<?= number_format((float)$m['precio_unitario'], 2) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="campo">
                    <label for="cantidad_agregar">Cantidad manual a sumar al stock</label>
                    <input type="number" name="cantidad_agregar" id="cantidad_agregar" min="1" value="1">
                </div>

                <div style="display:flex; flex-wrap:wrap; gap:0.65rem;">
                    <button type="submit" name="agregar_stock_medicamento" class="btn-sumar">Agregar stock</button>
                    <button type="submit" name="reabastecer_stock_sp" class="btn-restock">Restock 2x mínimo (SP)</button>
                </div>
            </form>
        </section>

        <!-- 2. Registrar medicamento nuevo -->
        <section class="card-inv">
            <h2>Registrar Medicamento Nuevo</h2>
            <form method="POST" action="">
                <div class="campo">
                    <label for="nombre_medicamento">Nombre del medicamento *</label>
                    <input type="text" name="nombre_medicamento" id="nombre_medicamento" required
                           value="<?= medInvH($_POST['nombre_medicamento'] ?? '') ?>" placeholder="Ej. Paracetamol 500 mg">
                </div>

                <div style="display:grid; grid-template-columns:1fr 1fr; gap:0.75rem;">
                    <div class="campo">
                        <label for="precio_unitario">Precio unitario *</label>
                        <input type="number" step="0.01" min="0" name="precio_unitario" id="precio_unitario" required
                               value="<?= medInvH($_POST['precio_unitario'] ?? '0.00') ?>">
                    </div>
                    <div class="campo">
                        <label for="stock_inicial">Stock inicial *</label>
                        <input type="number" min="0" name="stock_inicial" id="stock_inicial" required
                               value="<?= medInvH($_POST['stock_inicial'] ?? '0') ?>">
                    </div>
                </div>

                <?php if ($colMinimoMed): ?>
                    <div class="campo">
                        <label for="stock_minimo">Stock mínimo *</label>
                        <input type="number" min="0" name="stock_minimo" id="stock_minimo" required
                               value="<?= medInvH($_POST['stock_minimo'] ?? '0') ?>">
                    </div>
                <?php endif; ?>

                <?php if ($colRecetaMed): ?>
                    <div class="campo" style="flex-direction:row; align-items:center; gap:0.5rem;">
                        <input type="checkbox" name="requiere_receta" id="requiere_receta" value="1"
                               <?= !empty($_POST['requiere_receta']) ? 'checked' : '' ?>>
                        <label for="requiere_receta" style="margin:0;">Requiere receta médica</label>
                    </div>
                <?php endif; ?>

                <button type="submit" name="registrar_medicamento_nuevo" class="btn-nuevo">Guardar medicamento nuevo</button>
            </form>
        </section>
    </div>

    <section class="card-inv">
        <h2>Catálogo y Existencias Actuales</h2>
        <?php if (empty($medicamentos)): ?>
            <p>No hay medicamentos registrados.</p>
        <?php else: ?>
            <div style="overflow-x:auto;">
                <table>
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Medicamento</th>
                            <th>Precio unit.</th>
                            <th>Stock actual</th>
                            <?php if ($colMinimoMed): ?>
                                <th>Stock mínimo</th>
                            <?php endif; ?>
                            <?php if ($colRecetaMed): ?>
                                <th>Receta</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($medicamentos as $m): ?>
                            <tr>
                                <td>#<?= medInvH((string)$m['id_medicamento']) ?></td>
                                <td><strong><?= medInvH($m['nombre_medicamento']) ?></strong></td>
                                <td>$<?= number_format((float)$m['precio_unitario'], 2) ?></td>
                                <td><strong><?= medInvH((string)$m['stock_actual']) ?></strong></td>
                                <?php if ($colMinimoMed): ?>
                                    <td><?= medInvH((string)$m['stock_minimo']) ?></td>
                                <?php endif; ?>
                                <?php if ($colRecetaMed): ?>
                                    <td><?= ((int)$m['requiere_receta'] === 1) ? 'Sí' : 'No' ?></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</main>
</body>
</html>