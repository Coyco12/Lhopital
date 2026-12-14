<?php
// portal_paciente.php - Panel del paciente: cerrar sesión y ver citas

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/conexion.php';
require_once __DIR__ . '/helpers.php';

$rol = strtolower(trim((string)($_SESSION['rol'] ?? '')));
$idPaciente = $_SESSION['id_paciente'] ?? null;

// Si no está autenticado como paciente, redirigir al login o inicio
if (empty($idPaciente) && $rol !== 'paciente') {
    if (file_exists(__DIR__ . '/login_paciente.php')) {
        header('Location: login_paciente.php');
        exit;
    }
    header('Location: index.php');
    exit;
}

// Intentar obtener ID de paciente si solo viene en sesión o relacionarlo
$idPacienteInt = is_numeric($idPaciente) ? (int)$idPaciente : 0;
$nombrePaciente = $_SESSION['nombre_paciente'] ?? ($_SESSION['usuario'] ?? 'Paciente');

$citas = [];
$errorCarga = '';

try {
    // Detectar columnas de la tabla CITA de forma flexible
    $colsCita = function_exists('obtenerColumnasTabla')
        ? (obtenerColumnasTabla($conn, 'CITA') ?? [])
        : [];

    $esqCita = function_exists('obtenerEsquemaTabla')
        ? (obtenerEsquemaTabla($conn, 'CITA') ?? [])
        : [];

    if (empty($colsCita) && !empty($esqCita)) {
        $colsCita = array_column($esqCita, 'COLUMN_NAME');
    }

    if (empty($colsCita)) {
        $stmtCols = $conn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.TABLES t JOIN INFORMATION_SCHEMA.COLUMNS c ON t.TABLE_NAME = c.TABLE_NAME WHERE t.TABLE_NAME = 'CITA'");
        $colsCita = $stmtCols ? $stmtCols->fetchAll(PDO::FETCH_COLUMN) : [];
    }

    if (empty($colsCita)) {
        $errorCarga = "No se encontraron columnas en la tabla CITA o no se pudo consultar el esquema.";
    } else {
        // Buscar columnas comunes por coincidencia de nombre
        $findCol = function (array $candidates) use ($colsCita): ?string {
            foreach ($candidates as $cand) {
                foreach ($colsCita as $col) {
                    if (strcasecmp($col, $cand) === 0) {
                        return $col;
                    }
                }
            }
            foreach ($candidates as $cand) {
                foreach ($colsCita as $col) {
                    if (stripos($col, $cand) !== false) {
                        return $col;
                    }
                }
            }
            return null;
        };

        $colIdCita    = $findCol(['id_cita', 'id', 'folio', 'cita_id']);
        $colIdPac     = $findCol(['id_paciente', 'paciente_id', 'idpac']);
        $colFecha     = $findCol(['fecha_cita', 'fecha', 'dia']);
        $colHora      = $findCol(['hora_cita', 'hora', 'horario']);
        $colMotivo    = $findCol(['motivo', 'asunto', 'observaciones', 'notas', 'descripcion']);
        $colEstado    = $findCol(['estado', 'estatus', 'situacion']);
        $colDoctor    = $findCol(['id_medico', 'id_doctor', 'doctor', 'medico', 'especialidad']);

        if (!$colIdPac) {
            $errorCarga = "No se encontró una columna que relacione CITA con el paciente (ej. id_paciente).";
        } elseif ($idPacienteInt <= 0) {
            $errorCarga = "No se encontró un ID de paciente válido en la sesión actual.";
        } else {
            $orderBy = $colFecha
                ? "ORDER BY [$colFecha] DESC" . ($colHora ? ", [$colHora] DESC" : "")
                : ($colIdCita ? "ORDER BY [$colIdCita] DESC" : "");

            $sql = "SELECT * FROM CITA WHERE [$colIdPac] = :id_pac $orderBy";
            $stmt = $conn->prepare($sql);
            $stmt->execute([':id_pac' => $idPacienteInt]);
            $citas = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (Throwable $e) {
    $errorCarga = "Error al consultar las citas: " . $e->getMessage();
}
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
            max-width: 980px;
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
            max-width: 980px;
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
        .alerta-vacio {
            background: #f4f6f9;
            color: #333;
            padding: 1rem;
            border-radius: 6px;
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
            <p>Bienvenido/a, <?= htmlspecialchars((string)$nombrePaciente, ENT_QUOTES, 'UTF-8') ?> (ID: <?= (int)$idPacienteInt ?>)</p>
        </div>
        <div>
            <a href="index.php" class="btn-logout" style="margin-right: 0.5rem;">Inicio</a>
            <a href="logout.php" class="btn-logout">Cerrar sesión</a>
        </div>
    </header>

    <main class="portal-contenedor">
        <h2>Mis citas</h2>

        <?php if ($errorCarga !== ''): ?>
            <div class="alerta-error">
                <?= htmlspecialchars($errorCarga, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php elseif (empty($citas)): ?>
            <div class="alerta-vacio">
                No tienes citas registradas por el momento.
            </div>
        <?php else: ?>
            <div style="overflow-x: auto;">
                <table class="tabla-citas">
                    <thead>
                        <tr>
                            <?php if ($colIdCita): ?><th># Cita</th><?php endif; ?>
                            <?php if ($colFecha): ?><th>Fecha</th><?php endif; ?>
                            <?php if ($colHora): ?><th>Hora</th><?php endif; ?>
                            <?php if ($colMotivo): ?><th>Motivo / Detalle</th><?php endif; ?>
                            <?php if ($colDoctor): ?><th>Médico / Especialidad</th><?php endif; ?>
                            <?php if ($colEstado): ?><th>Estado</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($citas as $cita): ?>
                            <tr>
                                <?php if ($colIdCita): ?><td><?= htmlspecialchars((string)($cita[$colIdCita] ?? ''), ENT_QUOTES, 'UTF-8') ?></td><?php endif; ?>
                                <?php if ($colFecha): ?><td><?= htmlspecialchars((string)($cita[$colFecha] ?? ''), ENT_QUOTES, 'UTF-8') ?></td><?php endif; ?>
                                <?php if ($colHora): ?><td><?= htmlspecialchars((string)($cita[$colHora] ?? ''), ENT_QUOTES, 'UTF-8') ?></td><?php endif; ?>
                                <?php if ($colMotivo): ?><td><?= htmlspecialchars((string)($cita[$colMotivo] ?? ''), ENT_QUOTES, 'UTF-8') ?></td><?php endif; ?>
                                <?php if ($colDoctor): ?><td><?= htmlspecialchars((string)($cita[$colDoctor] ?? ''), ENT_QUOTES, 'UTF-8') ?></td><?php endif; ?>
                                <?php if ($colEstado): ?><td><?= htmlspecialchars((string)($cita[$colEstado] ?? ''), ENT_QUOTES, 'UTF-8') ?></td><?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </main>
</body>
</html>