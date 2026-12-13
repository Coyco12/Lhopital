<?php
// helpers.php
// Funciones auxiliares compartidas entre módulos y vistas

function aUtf8($dato) {
    if (is_array($dato)) {
        return array_map('aUtf8', $dato);
    }
    if (is_string($dato)) {
        return mb_check_encoding($dato, 'UTF-8')
            ? $dato
            : mb_convert_encoding($dato, 'UTF-8', 'ISO-8859-1');
    }
    return $dato;
}

function obtenerEsquemaTabla(PDO $conn, string $tabla): array {
    $stmt = $conn->prepare("
        SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_DEFAULT,
               COLUMNPROPERTY(OBJECT_ID(TABLE_SCHEMA + '.' + TABLE_NAME), COLUMN_NAME, 'IsIdentity') AS IS_IDENTITY
        FROM INFORMATION_SCHEMA.COLUMNS
        WHERE TABLE_NAME = :tabla
        ORDER BY ORDINAL_POSITION
    ");
    $stmt->execute([':tabla' => $tabla]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function existeFuncionEscalar(PDO $conn, string $nombreFuncion): bool {
    $stmt = $conn->prepare("
        SELECT COUNT(*)
        FROM sys.objects
        WHERE object_id = OBJECT_ID(:fn_name)
          AND type IN ('FN', 'FS', 'TF', 'IF')
    ");
    $stmt->execute([':fn_name' => $nombreFuncion]);
    return (int)$stmt->fetchColumn() > 0;
}

function buscarColumna(array $columnas, array $patrones, ?string $excluir = null): ?string {
    foreach ($patrones as $patron) {
        foreach ($columnas as $col) {
            if ($excluir && stripos($col, $excluir) !== false) continue;
            if (stripos($col, $patron) !== false) {
                return $col;
            }
        }
    }
    return null;
}

function construirExpresionNombre(array $columnas, string $aliasTabla, string $fallbackCol): string {
    $partes = [];
    foreach ($columnas as $col) {
        if (stripos($col, 'nombre') !== false || stripos($col, 'apellido') !== false) {
            $partes[] = "ISNULL(CAST($aliasTabla.[$col] AS VARCHAR(100)), '')";
        }
    }
    return !empty($partes)
        ? "LTRIM(RTRIM(" . implode(" + ' ' + ", $partes) . "))"
        : "CAST($aliasTabla.[$fallbackCol] AS VARCHAR(50))";
}

function obtenerSiguienteId(PDO $conn, string $tabla, string $colPk): int {
    return (int)$conn->query("SELECT ISNULL(MAX(TRY_CAST([$colPk] AS BIGINT)), 0) + 1 FROM [$tabla]")->fetchColumn();
}

function obtenerUltimoIdTabla(PDO $conn, string $tabla, string $colPk): string {
    $id = $conn->query("SELECT SCOPE_IDENTITY()")->fetchColumn();
    if (!$id) {
        $id = $conn->query("SELECT IDENT_CURRENT('$tabla')")->fetchColumn();
    }
    if (!$id) {
        $id = $conn->query("SELECT MAX([$colPk]) FROM [$tabla]")->fetchColumn();
    }
    return (string)$id;
}

function normalizarDiaISO($valorDia): int {
    if (is_numeric($valorDia)) {
        $n = (int)$valorDia;
        if ($n === 0) return 7;
        if ($n >= 1 && $n <= 7) return $n;
    }
    $txt = mb_strtolower(trim(aUtf8((string)$valorDia)), 'UTF-8');
    $txt = str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $txt);
    if (strpos($txt, 'lun') === 0) return 1;
    if (strpos($txt, 'mar') === 0) return 2;
    if (strpos($txt, 'mie') === 0) return 3;
    if (strpos($txt, 'jue') === 0) return 4;
    if (strpos($txt, 'vie') === 0) return 5;
    if (strpos($txt, 'sab') === 0) return 6;
    if (strpos($txt, 'dom') === 0) return 7;
    return 0;
}

function construirExpresionFechaHoraCita(string $aliasCita, string $colFecha, string $colHora): string {
    return "CAST(CONVERT(VARCHAR(10), $aliasCita.[$colFecha], 23) + ' ' + CONVERT(VARCHAR(8), $aliasCita.[$colHora], 108) AS DATETIME)";
}

function obtenerColumnasCalculadas(PDO $conn, string $tabla): array {
    $stmt = $conn->prepare("
        SELECT c.name
        FROM sys.computed_columns cc
        INNER JOIN sys.columns c
            ON cc.object_id = c.object_id AND cc.column_id = c.column_id
        WHERE cc.object_id = OBJECT_ID(:tabla_ref)
    ");
    $stmt->execute([':tabla_ref' => 'dbo.' . $tabla]);
    return array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function describirTramoReembolsoHoras(float $horasAnticipacion): string {
    if ($horasAnticipacion >= 48.0) return '48 horas o más de anticipación (100%)';
    if ($horasAnticipacion >= 24.0) return 'Entre 24 y menos de 48 horas de anticipación (50%)';
    return 'Menos de 24 horas de anticipación (0%)';
}

function calcularReembolsoPorAnticipacion(float $montoBase, ?DateTime $fechaHoraCita, DateTime $ahora): array {
    if (!$fechaHoraCita) {
        return ['porcentaje' => 0.0, 'monto_devuelto' => 0.0, 'horas' => 0.0];
    }
    $horas = ($fechaHoraCita->getTimestamp() - $ahora->getTimestamp()) / 3600.0;
    $pct = 0.0;
    if ($horas >= 48.0) {
        $pct = 100.0;
    } elseif ($horas >= 24.0) {
        $pct = 50.0;
    }

    return [
        'porcentaje'     => $pct,
        'monto_devuelto' => round($montoBase * ($pct / 100.0), 2),
        'horas'          => $horas
    ];
}