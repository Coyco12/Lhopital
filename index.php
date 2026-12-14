<?php
// index.php - Página principal de selección (Paciente o Empleado)
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Si ya existe una sesión activa, redirigir a la vista correspondiente
$rol = strtolower(trim((string)($_SESSION['rol'] ?? '')));

if (!empty($_SESSION['id_paciente']) || $rol === 'paciente') {
    header('Location: portal_paciente.php');
    exit;
}

if (!empty($_SESSION['id_empleado']) || $rol === 'doctor') {
    header('Location: portal_doctor.php');
    exit;
}

if ($rol === 'recepcionista') {
    header('Location: portal_recepcionista.php');
    exit;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Hospital LHOPITAL — Portal de Acceso</title>
    <link rel="stylesheet" href="estilos.css">
    <style>
        .portal-header {
            max-width: 820px;
            margin: 2.5rem auto 1rem;
            padding: 0 1.25rem;
            text-align: center;
        }
        .portal-header h1 {
            margin-bottom: 0.4rem;
        }
        .portal-grid {
            max-width: 820px;
            margin: 1.5rem auto 3rem;
            padding: 0 1.25rem;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 1.5rem;
        }
        .portal-card {
            background: #ffffff;
            border: 1px solid var(--border, #d0d7de);
            border-radius: 10px;
            padding: 1.75rem;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 1.25rem;
        }
        .portal-card h2 {
            margin-bottom: 0.5rem;
        }
        .portal-card p {
            color: var(--muted, #57606a);
            line-height: 1.5;
        }
        .portal-actions {
            display: flex;
            flex-direction: column;
            gap: 0.65rem;
        }
        .btn-portal {
            display: block;
            text-align: center;
            padding: 0.75rem 1rem;
            border-radius: 6px;
            text-decoration: none;
            font-weight: 600;
        }
        .btn-paciente {
            background: #0f62fe;
            color: #ffffff;
        }
        .btn-registro {
            background: #eef4ff;
            color: #0f62fe;
            border: 1px solid #0f62fe;
        }
        .btn-empleado {
            background: #161616;
            color: #ffffff;
        }
    </style>
</head>
<body>

<header class="portal-header">
    <h1>Hospital LHOPITAL</h1>
    <p>Elige tu tipo de acceso para continuar al sistema</p>
</header>

<main class="portal-grid">
    <section class="portal-card">
        <div>
            <h2>Acceso Paciente</h2>
            <p>Inicia sesión para agendar citas, consultar tu historial o cancelar citas, o crea una cuenta nueva.</p>
        </div>
        <div class="portal-actions">
            <a href="login_paciente.php" class="btn-portal btn-paciente">Entrar como Paciente</a>
            <a href="formulario_registro_pacientes.php" class="btn-portal btn-registro">Registrar nuevo paciente</a>
        </div>
    </section>

    <section class="portal-card">
        <div>
            <h2>Acceso Empleado</h2>
            <p>Ingreso para personal del hospital (Doctor o Recepcionista) con su cuenta asignada.</p>
        </div>
        <div class="portal-actions">
            <a href="medico_auth.php" class="btn-portal btn-empleado">Entrar como Empleado</a>
        </div>
    </section>
</main>

</body>
</html>