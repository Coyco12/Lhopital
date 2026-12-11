<?php
// index.php
require_once 'conexion.php';
date_default_timezone_set('America/Mexico_City');

$erroresCita = [];
$exitoCita   = "";

$erroresPac  = [];
$exitoPac    = "";

$erroresCanc = [];
$exitoCanc   = "";

// Conservar valores del formulario de cita si hubo error
$id_paciente_sel = $_POST['id_paciente'] ?? '';
$cedula_sel      = $_POST['cedula_profesional'] ?? '';
$fecha_sel       = $_POST['fecha_realizacion_cita'] ?? '';
$hora_sel        = $_POST['hora_cita'] ?? '';

// Conservar valores del formulario de paciente si hubo error
$pac_usuario_val   = $_POST['nombre_usuario'] ?? '';
$pac_curp_val      = $_POST['curp'] ?? '';
$pac_correo_val    = $_POST['correo'] ?? '';
$pac_telefono_val  = $_POST['telefono'] ?? '';
$pac_fnac_val      = $_POST['fecha_nacimiento'] ?? '';
$pac_edad_val      = $_POST['edad'] ?? '';
$pac_nombre_val    = $_POST['nombre_paciente'] ?? '';
$pac_ap_pat_val    = $_POST['apellido_paterno'] ?? '';
$pac_ap_mat_val    = $_POST['apellido_materno'] ?? '';

function aUtf8($dato) {
    if (is_array($dato)) {
        return array_map('aUtf8', $dato);
    }
    if (is_string($dato)) {
        return mb_check_encoding($dato, 'UTF-8') ? $dato : mb_convert_encoding($dato, 'UTF-8', 'ISO-8859-1');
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

function describirTramoReembolso(float $porcentaje): string {
    if ($porcentaje >= 100.0) return '24h o más de anticipación';
    if ($porcentaje >= 50.0)  return 'Entre 6h y 24h de anticipación';
    return 'Menos de 6h de anticipación (o cita pasada)';
}

function calcularReembolsoFallback(float $montoBase, ?DateTime $fechaHoraCita, DateTime $ahora): array {
    if (!$fechaHoraCita) {
        return ['porcentaje' => 0.0, 'monto_devuelto' => 0.0];
    }
    $minutos = ($fechaHoraCita->getTimestamp() - $ahora->getTimestamp()) / 60;
    $pct = 0.0;
    if ($minutos >= 1440) $pct = 100.0;
    elseif ($minutos >= 360) $pct = 50.0;

    return [
        'porcentaje'     => $pct,
        'monto_devuelto' => round($montoBase * ($pct / 100.0), 2)
    ];
}

// Inspección automática de esquemas y funciones en SQL Server
$esqUsuario       = obtenerEsquemaTabla($conn, 'USUARIO');
$esqPaciente      = obtenerEsquemaTabla($conn, 'PACIENTE');
$esqEmpleado      = obtenerEsquemaTabla($conn, 'EMPLEADO');
$esqEspecialidad  = obtenerEsquemaTabla($conn, 'ESPECIALIDAD');
$esqCita          = obtenerEsquemaTabla($conn, 'CITA');
$esqHorario       = obtenerEsquemaTabla($conn, 'HORARIO');
$esqCitaCancelada = obtenerEsquemaTabla($conn, 'CITA_CANCELADA');

$colsUsuario       = array_column($esqUsuario, 'COLUMN_NAME');
$colsPaciente      = array_column($esqPaciente, 'COLUMN_NAME');
$colsEmpleado      = array_column($esqEmpleado, 'COLUMN_NAME');
$colsEspecialidad  = array_column($esqEspecialidad, 'COLUMN_NAME');
$colsCita          = array_column($esqCita, 'COLUMN_NAME');
$colsHorario       = array_column($esqHorario, 'COLUMN_NAME');
$colsCitaCancelada = array_column($esqCitaCancelada, 'COLUMN_NAME');

$tieneFnPorcentaje = existeFuncionEscalar($conn, 'dbo.fn_CalcularPorcentajeReembolso');
$tieneFnMonto      = existeFuncionEscalar($conn, 'dbo.fn_CalcularMontoDevolucion');

// Columnas de USUARIO
$colUsrId     = buscarColumna($colsUsuario, ['id_usuario', 'id']) ?? 'id_usuario';
$colUsrNick   = buscarColumna($colsUsuario, ['nombre_usuario', 'usuario', 'username']);
$colUsrPass   = buscarColumna($colsUsuario, ['hash', 'contrasena', 'password', 'clave']);
$colUsrCurp   = buscarColumna($colsUsuario, ['curp']);
$colUsrCorreo = buscarColumna($colsUsuario, ['correo', 'email']);
$colUsrTel    = buscarColumna($colsUsuario, ['telefono', 'tel', 'celular']);
$colUsrFnac   = buscarColumna($colsUsuario, ['nacimiento', 'fecha']);
$colUsrEdad   = buscarColumna($colsUsuario, ['edad']);

// Columnas de PACIENTE
$colPacId     = buscarColumna($colsPaciente, ['id_paciente', 'id']) ?? 'id_paciente';
$colPacUsrFk  = buscarColumna($colsPaciente, ['id_usuario', 'usuario']);
$colPacNombre = buscarColumna($colsPaciente, ['nombre'], 'apellido') ?? 'nombre_paciente';
$colPacApPat  = buscarColumna($colsPaciente, ['paterno', 'apellido']) ?? 'apellido_paterno_paciente';
$colPacApMat  = buscarColumna($colsPaciente, ['materno']);
$colPacCurp   = buscarColumna($colsPaciente, ['curp']);
$colPacTel    = buscarColumna($colsPaciente, ['telefono', 'tel']);
$colPacGenero = buscarColumna($colsPaciente, ['genero', 'sexo']);
$colPacCorreo = buscarColumna($colsPaciente, ['correo', 'correo_electronico', 'email']);
$colPacFnac   = buscarColumna($colsPaciente, ['nacimiento', 'fecha']);
$colPacEdad   = buscarColumna($colsPaciente, ['edad']);

// Columnas de EMPLEADO y ESPECIALIDAD
$colEstatusEmp = buscarColumna($colsEmpleado, ['estatus', 'estado', 'activo']);
$colCostoEsp   = buscarColumna($colsEspecialidad, ['costo', 'precio', 'tarifa', 'monto']);

// Columnas reales de CITA
$colFolioCita   = buscarColumna($colsCita, ['folio', 'id_cita']) ?? ($colsCita[0] ?? 'folio_cita');
$colPacCita     = buscarColumna($colsCita, ['id_paciente', 'paciente']) ?? 'id_paciente';
$colDocCita     = buscarColumna($colsCita, ['cedula', 'doctor', 'medico']) ?? 'cedula_profesional';
$colFechaAgend  = buscarColumna($colsCita, ['agendada', 'registro', 'creacion']);
$colFechaCita   = buscarColumna($colsCita, ['realizacion', 'fecha_cita', 'fecha'], 'agendada') ?? 'fecha_cita';
$colHoraCita    = buscarColumna($colsCita, ['hora']) ?? 'hora_cita';
$colEstatusCita = buscarColumna($colsCita, ['estatus', 'estado']);

// Columnas reales de HORARIO
$colEmpHorario = buscarColumna($colsHorario, ['num_empleado', 'empleado', 'cedula', 'doctor']) ?? 'num_empleado';
$colDiaHorario = buscarColumna($colsHorario, ['dia']) ?? 'dia_semana';
$colEntradaHor = buscarColumna($colsHorario, ['entrada', 'inicio', 'abre']) ?? 'hora_entrada';
$colSalidaHor  = buscarColumna($colsHorario, ['salida', 'fin', 'cierra']) ?? 'hora_salida';

// Columnas reales de CITA_CANCELADA (si existe)
$colCancId     = buscarColumna($colsCitaCancelada, ['id_cancelacion', 'id']);
$colCancFolio  = buscarColumna($colsCitaCancelada, ['folio', 'id_cita', 'cita']);
$colCancMontoB = buscarColumna($colsCitaCancelada, ['monto_base', 'base', 'pagado', 'total']);
$colCancPorc   = buscarColumna($colsCitaCancelada, ['porcentaje', 'pct']);
$colCancMontoD = buscarColumna($colsCitaCancelada, ['monto_devuelto', 'devolucion', 'reembolso']);
$colCancFecha  = buscarColumna($colsCitaCancelada, ['fecha', 'cancelacion']);
$colCancMotivo = buscarColumna($colsCitaCancelada, ['motivo', 'observacion']);


// =========================================================================
// ACCIÓN A: REGISTRAR NUEVO PACIENTE (INSERT en USUARIO + PACIENTE)
// =========================================================================
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["registrar_paciente"])) {
    $nombre_usuario   = trim($_POST['nombre_usuario'] ?? '');
    $contrasena       = $_POST['contrasena'] ?? '';
    $curp             = strtoupper(trim($_POST['curp'] ?? ''));
    $correo           = trim($_POST['correo'] ?? '');
    $telefono         = trim($_POST['telefono'] ?? '');
    $genero = strtoupper(trim($_POST['genero'] ?? ''));
    $fecha_nacimiento = trim($_POST['fecha_nacimiento'] ?? '');
    $edad_input       = trim($_POST['edad'] ?? '');
    $nombre_paciente  = trim($_POST['nombre_paciente'] ?? '');
    $apellido_paterno = trim($_POST['apellido_paterno'] ?? '');
    $apellido_materno = trim($_POST['apellido_materno'] ?? '');

    $edadCalculada = null;
    if ($fecha_nacimiento !== '') {
        if ($fecha_nacimiento > date('Y-m-d')) {
            $erroresPac[] = "La fecha de nacimiento no puede ser futura.";
        } else {
            $fnacObj = new DateTime($fecha_nacimiento);
            $hoyObj  = new DateTime();
            $edadCalculada = (int)$hoyObj->diff($fnacObj)->y;
        }
    } elseif ($edad_input !== '' && ctype_digit($edad_input)) {
        $edadCalculada = (int)$edad_input;
    }

    if ($edadCalculada === null) {
        $erroresPac[] = "Ingrese la fecha de nacimiento o la edad del paciente.";
    } elseif ($edadCalculada < 0 || $edadCalculada > 120) {
        $erroresPac[] = "La edad debe estar entre 0 y 120 años.";
    }

    if ($nombre_paciente === '' || $apellido_paterno === '') {
        $erroresPac[] = "El nombre y el apellido paterno del paciente son obligatorios.";
    }
    if ($genero === '') {
        $erroresPac[] = "Seleccione el género del paciente.";
    }
    if ($nombre_usuario === '' || strlen($nombre_usuario) < 4) {
        $erroresPac[] = "El nombre de usuario debe tener al menos 4 caracteres.";
    }
    if ($contrasena === '' || strlen($contrasena) < 6) {
        $erroresPac[] = "La contraseña debe tener al menos 6 caracteres.";
    }
    if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        $erroresPac[] = "Ingrese un correo electrónico válido.";
    }
    if ($curp !== '' && strlen($curp) !== 18) {
        $erroresPac[] = "La CURP debe tener exactamente 18 caracteres.";
    }

    if (empty($erroresPac) && !empty($colsUsuario)) {
        if ($colUsrNick) {
            $stmtDup = $conn->prepare("SELECT COUNT(*) FROM USUARIO WHERE [$colUsrNick] = :usr");
            $stmtDup->execute([':usr' => $nombre_usuario]);
            if ((int)$stmtDup->fetchColumn() > 0) {
                $erroresPac[] = "El nombre de usuario '$nombre_usuario' ya está registrado.";
            }
        }
        if ($colUsrCorreo) {
            $stmtDup = $conn->prepare("SELECT COUNT(*) FROM USUARIO WHERE [$colUsrCorreo] = :correo");
            $stmtDup->execute([':correo' => $correo]);
            if ((int)$stmtDup->fetchColumn() > 0) {
                $erroresPac[] = "El correo '$correo' ya está asociado a otra cuenta.";
            }
        }
        if ($colUsrCurp && $curp !== '') {
            $stmtDup = $conn->prepare("SELECT COUNT(*) FROM USUARIO WHERE [$colUsrCurp] = :curp");
            $stmtDup->execute([':curp' => $curp]);
            if ((int)$stmtDup->fetchColumn() > 0) {
                $erroresPac[] = "La CURP '$curp' ya existe en el sistema.";
            }
        }
    }

    if (empty($erroresPac)) {
        try {
            $conn->beginTransaction();
            $idUsuarioNuevo = null;

            if (!empty($esqUsuario) && $colPacUsrFk) {
                $uCols   = [];
                $uVals   = [];
                $uParams = [];
                $i = 0;
                $usrEsIdentity = false;

                foreach ($esqUsuario as $meta) {
                    $cName = $meta['COLUMN_NAME'];
                    $dType = strtolower($meta['DATA_TYPE']);
                    $isNull = ($meta['IS_NULLABLE'] === 'YES');
                    $hasDef = ($meta['COLUMN_DEFAULT'] !== null);
                    $isIdent = ((int)$meta['IS_IDENTITY'] === 1);

                    if ($isIdent) {
                        if ($cName === $colUsrId) $usrEsIdentity = true;
                        continue;
                    }

                    $valorAsignar = null;
                    $incluir = false;

                    if ($cName === $colUsrId) {
                        $idUsuarioNuevo = obtenerSiguienteId($conn, 'USUARIO', $colUsrId);
                        $valorAsignar = $idUsuarioNuevo;
                        $incluir = true;
                    } elseif ($cName === $colUsrNick) {
                        $valorAsignar = $nombre_usuario;
                        $incluir = true;
                    } elseif ($cName === $colUsrPass) {
                        $valorAsignar = password_hash($contrasena, PASSWORD_BCRYPT);
                        $incluir = true;
                    } elseif ($cName === $colUsrCurp) {
                        if ($curp !== '' || (!$isNull && !$hasDef)) {
                            $valorAsignar = ($curp !== '') ? $curp : strtoupper(substr(md5($nombre_usuario . time()), 0, 18));
                            $incluir = true;
                        }
                    } elseif ($cName === $colUsrCorreo) {
                        $valorAsignar = $correo;
                        $incluir = true;
                    } elseif ($cName === $colUsrTel) {
                        if ($telefono !== '' || (!$isNull && !$hasDef)) {
                            $valorAsignar = ($telefono !== '') ? $telefono : '0000000000';
                            $incluir = true;
                        }
                    } elseif ($cName === $colUsrFnac) {
                        if ($fecha_nacimiento !== '' || (!$isNull && !$hasDef)) {
                            $valorAsignar = ($fecha_nacimiento !== '') ? $fecha_nacimiento : date('Y-m-d', strtotime("-{$edadCalculada} years"));
                            $incluir = true;
                        }
                    } elseif ($cName === $colUsrEdad) {
                        $valorAsignar = $edadCalculada;
                        $incluir = true;
                    } elseif (!$isNull && !$hasDef) {
                        if (in_array($dType, ['int', 'bigint', 'smallint', 'tinyint', 'decimal', 'numeric', 'float', 'real'])) {
                            $valorAsignar = 1;
                        } elseif ($dType === 'bit') {
                            $valorAsignar = 1;
                        } elseif (strpos($dType, 'date') !== false || strpos($dType, 'time') !== false) {
                            $valorAsignar = date('Y-m-d');
                        } else {
                            $valorAsignar = 'N/A';
                        }
                        $incluir = true;
                    }

                    if ($incluir) {
                        $paramKey = ":u_p" . ($i++);
                        $uCols[] = "[$cName]";
                        $uVals[] = $paramKey;
                        $uParams[$paramKey] = $valorAsignar;
                    }
                }

                $sqlUsr = "INSERT INTO USUARIO (" . implode(', ', $uCols) . ") VALUES (" . implode(', ', $uVals) . ")";
                $stmtUsr = $conn->prepare($sqlUsr);
                $stmtUsr->execute($uParams);

                if ($usrEsIdentity || !$idUsuarioNuevo) {
                    $idUsuarioNuevo = obtenerUltimoIdTabla($conn, 'USUARIO', $colUsrId);
                }
            }

            // Insertar en PACIENTE
            $pCols   = [];
            $pVals   = [];
            $pParams = [];
            $j = 0;
            $pacEsIdentity = false;
            $idPacienteNuevo = null;

            foreach ($esqPaciente as $meta) {
                $cName = $meta['COLUMN_NAME'];
                $dType = strtolower($meta['DATA_TYPE']);
                $isNull = ($meta['IS_NULLABLE'] === 'YES');
                $hasDef = ($meta['COLUMN_DEFAULT'] !== null);
                $isIdent = ((int)$meta['IS_IDENTITY'] === 1);

                if ($isIdent) {
                    if ($cName === $colPacId) $pacEsIdentity = true;
                    continue;
                }

                $valorAsignar = null;
                $incluir = false;

                if ($cName === $colPacId) {
                    $idPacienteNuevo = obtenerSiguienteId($conn, 'PACIENTE', $colPacId);
                    $valorAsignar = $idPacienteNuevo;
                    $incluir = true;
                } elseif ($cName === $colPacUsrFk && $idUsuarioNuevo) {
                    $valorAsignar = $idUsuarioNuevo;
                    $incluir = true;
                } elseif ($cName === $colPacNombre) {
                    $valorAsignar = $nombre_paciente;
                    $incluir = true;
                } elseif ($cName === $colPacApPat) {
                    $valorAsignar = $apellido_paterno;
                    $incluir = true;
                } elseif ($cName === $colPacApMat) {
                    if ($apellido_materno !== '' || (!$isNull && !$hasDef)) {
                        $valorAsignar = ($apellido_materno !== '') ? $apellido_materno : 'N/A';
                        $incluir = true;
                    }
                } elseif ($cName === $colPacCurp) {
                    if ($curp !== '' || (!$isNull && !$hasDef)) {
                        $valorAsignar = ($curp !== '') ? $curp : strtoupper(substr(md5($nombre_usuario . time()), 0, 18));
                        $incluir = true;
                    }
                } elseif ($cName === $colPacTel) {
                    if ($telefono !== '' || (!$isNull && !$hasDef)) {
                        $valorAsignar = ($telefono !== '') ? $telefono : '0000000000';
                        $incluir = true;
                    }
                } elseif ($colPacGenero && $cName === $colPacGenero) {
                    $valorAsignar = $genero;
                    $incluir = true;
                    
                } elseif ($colPacCorreo && $cName === $colPacCorreo) {
                    if ($correo !== '' || (!$isNull && !$hasDef)) {
                        $valorAsignar = ($correo !== '') ? $correo : null;
                        $incluir = true;
                    }
                
                } elseif ($cName === $colPacFnac) {
                    if ($fecha_nacimiento !== '' || (!$isNull && !$hasDef)) {
                        $valorAsignar = ($fecha_nacimiento !== '') ? $fecha_nacimiento : date('Y-m-d', strtotime("-{$edadCalculada} years"));
                        $incluir = true;
                    }
                } elseif ($cName === $colPacEdad) {
                    $valorAsignar = $edadCalculada;
                    $incluir = true;
                } elseif (!$isNull && !$hasDef) {
                    if (in_array($dType, ['int', 'bigint', 'smallint', 'tinyint', 'decimal', 'numeric', 'float', 'real'])) {
                        $valorAsignar = 1;
                    } elseif ($dType === 'bit') {
                        $valorAsignar = 1;
                    } elseif (strpos($dType, 'date') !== false || strpos($dType, 'time') !== false) {
                        $valorAsignar = date('Y-m-d');
                    } else {
                        $valorAsignar = 'N/A';
                    }
                    $incluir = true;
                }

                if ($incluir) {
                    $paramKey = ":p_p" . ($j++);
                    $pCols[] = "[$cName]";
                    $pVals[] = $paramKey;
                    $pParams[$paramKey] = $valorAsignar;
                }
            }

            $sqlPac = "INSERT INTO PACIENTE (" . implode(', ', $pCols) . ") VALUES (" . implode(', ', $pVals) . ")";
            $stmtPac = $conn->prepare($sqlPac);
            $stmtPac->execute($pParams);

            if ($pacEsIdentity || !$idPacienteNuevo) {
                $idPacienteNuevo = obtenerUltimoIdTabla($conn, 'PACIENTE', $colPacId);
            }

            $conn->commit();

            $exitoPac = "Paciente '$nombre_paciente $apellido_paterno' (Edad: $edadCalculada años) registrado correctamente (ID Paciente: #$idPacienteNuevo).";
            $id_paciente_sel = $idPacienteNuevo;

            $pac_usuario_val = $pac_curp_val = $pac_correo_val = $pac_telefono_val = '';
            $pac_fnac_val = $pac_edad_val = $pac_nombre_val = $pac_ap_pat_val = $pac_ap_mat_val = '';
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $erroresPac[] = "Error al registrar el paciente en SQL Server: " . $e->getMessage();
        }
    }
}


// =========================================================================
// ACCIÓN B: AGENDAR NUEVA CITA CON VALIDACIONES (INSERT en CITA)
// =========================================================================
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

    
    if (empty($erroresCita)) {
        $fechaHoraCita   = DateTime::createFromFormat('Y-m-d H:i', $fecha_realizacion . ' ' . substr($hora_cita, 0, 5));
        $fechaHoraActual = new DateTime();

        if (!$fechaHoraCita) {
            $erroresCita[] = "La combinación de fecha y hora no es válida.";
        } elseif ($fechaHoraCita <= $fechaHoraActual) {
            $erroresCita[] = "No es posible agendar una cita en una fecha u hora pasada.";
        }
    }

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

    if (empty($erroresCita) && !empty($colsHorario)) {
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
        $filtroEstatus = $colEstatusCita ? "AND [$colEstatusCita] = 'Agendada'" : "";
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
        $filtroEstatus = $colEstatusCita ? "AND [$colEstatusCita] = 'Agendada'" : "";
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
                $valoresInsert[] = "'Agendada'";
            }

            $sqlInsert = "INSERT INTO CITA (" . implode(', ', $camposInsert) . ") VALUES (" . implode(', ', $valoresInsert) . ")";
            $stmtInsert = $conn->prepare($sqlInsert);
            $stmtInsert->execute($paramsInsert);

            if ($citaEsIdentity || !$folioGenerado) {
                $folioGenerado = obtenerUltimoIdTabla($conn, 'CITA', $colFolioCita);
            }
            $conn->commit();

            $exitoCita = "Cita agendada con éxito" . ($folioGenerado ? ". Folio asignado: #" . $folioGenerado : ".");
            $id_paciente_sel = $cedula_sel = $fecha_sel = $hora_sel = '';
        } catch (PDOException $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $erroresCita[] = "Error al guardar en SQL Server: " . $e->getMessage();
        }
    }
}


// =========================================================================
// ACCIÓN C: CANCELAR CITA CALCULANDO REEMBOLSO EN SQL SERVER
// =========================================================================
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["cancelar_cita"])) {
    $folioCancelar = trim($_POST["folio_cita"] ?? '');
    $motivoCanc    = trim($_POST["motivo_cancelacion"] ?? '');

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

    if ($folioCancelar === '') {
        $erroresCanc[] = "Debe indicar el folio de la cita a cancelar.";
    }

    if (empty($erroresCanc)) {
        $selectEstatusActual = $colEstatusCita ? "c.[$colEstatusCita] AS estatus_cita" : "'Agendada' AS estatus_cita";
        $exprBaseCancel    = $colCostoEsp ? "CAST(ISNULL(esp.[$colCostoEsp], 0) AS DECIMAL(12,2))" : "CAST(0 AS DECIMAL(12,2))";
        $exprFechaHoraCita = construirExpresionFechaHoraCita('c', $colFechaCita, $colHoraCita);

        $exprPorcentajeSql = $tieneFnPorcentaje
            ? "CAST(dbo.fn_CalcularPorcentajeReembolso($exprFechaHoraCita, GETDATE()) AS DECIMAL(5,2))"
            : "CAST(0 AS DECIMAL(5,2))";

        $exprMontoDevSql = $tieneFnMonto
            ? "CAST(dbo.fn_CalcularMontoDevolucion($exprBaseCancel, $exprFechaHoraCita, GETDATE()) AS DECIMAL(12,2))"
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
            if ($estatusActual === 'cancelada') {
                $erroresCanc[] = "La cita #$folioCancelar ya se encuentra cancelada.";
            } elseif ($estatusActual === 'atendida') {
                $erroresCanc[] = "No se puede cancelar una cita que ya fue atendida.";
            }
        }
    }

    if (empty($erroresCanc)) {
        $montoBase = (float)($citaActual['monto_base'] ?? 0.0);

        if ($tieneFnPorcentaje && $tieneFnMonto) {
            $porcentajeReembolso = (float)($citaActual['porcentaje_reembolso'] ?? 0.0);
            $montoReembolso      = (float)($citaActual['monto_devuelto'] ?? 0.0);
        } else {
            $dtCita = DateTime::createFromFormat('Y-m-d H:i', $citaActual['fecha_cita'] . ' ' . substr((string)$citaActual['hora_cita'], 0, 5));
            $fb = calcularReembolsoFallback($montoBase, $dtCita ?: null, new DateTime());
            $porcentajeReembolso = $fb['porcentaje'];
            $montoReembolso      = $fb['monto_devuelto'];
        }

        $reglaTexto = describirTramoReembolso($porcentajeReembolso);

        try {
            $conn->beginTransaction();

            if ($colEstatusCita) {
                $stmtUpd = $conn->prepare("
                    UPDATE CITA
                    SET [$colEstatusCita] = 'Cancelada'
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
                    

                    if ($isIdent || stripos((string)$meta['COLUMN_DEFAULT'], 'computed') !== false) {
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
                "Cita #%s cancelada (%s). Reembolso calculado en SQL Server: %.0f%% ($%.2f sobre base de $%.2f). El horario quedó disponible.",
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


// =========================================================================
// CONSULTAS PARA POBLAR SELECTORES, DISPONIBILIDAD Y TABLAS
// =========================================================================
$exprNombrePac = construirExpresionNombre($colsPaciente, 'p', $colPacId);
$pacientes = $conn->query("
    SELECT p.[$colPacId] AS id_paciente,
           $exprNombrePac AS nombre_completo
    FROM PACIENTE p
    ORDER BY p.[$colPacId] DESC
")->fetchAll();

$exprNombreDoc = construirExpresionNombre($colsEmpleado, 'e', 'num_empleado');
$selectCosto   = $colCostoEsp ? "CAST(esp.[$colCostoEsp] AS FLOAT) AS costo_esp" : "0.0 AS costo_esp";

$whereActivo = $colEstatusEmp
    ? "WHERE UPPER(LTRIM(RTRIM(CAST(e.[$colEstatusEmp] AS VARCHAR(20))))) IN ('1', 'ACTIVO', 'A', 'TRUE')"
    : "";

$doctores = $conn->query("
    SELECT d.cedula_profesional,
           d.num_empleado,
           $exprNombreDoc AS nombre_doctor,
           esp.nombre_especialidad,
           $selectCosto,
           d.num_consultorio
    FROM DOCTOR d
    INNER JOIN EMPLEADO e ON d.num_empleado = e.num_empleado
    INNER JOIN ESPECIALIDAD esp ON d.id_especialidad = esp.id_especialidad
    $whereActivo
    ORDER BY esp.nombre_especialidad, d.cedula_profesional
")->fetchAll();

if (count($doctores) === 0) {
    $doctores = $conn->query("
        SELECT d.cedula_profesional,
               d.num_empleado,
               $exprNombreDoc AS nombre_doctor,
               esp.nombre_especialidad,
               $selectCosto,
               d.num_consultorio
        FROM DOCTOR d
        INNER JOIN EMPLEADO e ON d.num_empleado = e.num_empleado
        INNER JOIN ESPECIALIDAD esp ON d.id_especialidad = esp.id_especialidad
        ORDER BY esp.nombre_especialidad, d.cedula_profesional
    ")->fetchAll();
}

$horariosStruct = [];
$horariosTexto  = [];

if (!empty($colsHorario)) {
    $joinHorario = (stripos($colEmpHorario, 'cedula') !== false)
        ? "ON CAST(h.[$colEmpHorario] AS VARCHAR(50)) = CAST(d.cedula_profesional AS VARCHAR(50))"
        : "ON CAST(h.[$colEmpHorario] AS VARCHAR(50)) = CAST(d.num_empleado AS VARCHAR(50))";

    $horariosRaw = $conn->query("
        SELECT d.cedula_profesional,
               h.[$colDiaHorario] AS dia_semana,
               CONVERT(VARCHAR(5), h.[$colEntradaHor], 108) AS entrada,
               CONVERT(VARCHAR(5), h.[$colSalidaHor], 108) AS salida
        FROM HORARIO h
        INNER JOIN DOCTOR d $joinHorario
        ORDER BY h.[$colDiaHorario], h.[$colEntradaHor]
    ")->fetchAll();

    $diasNombre = [
        1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles',
        4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'
    ];

    foreach ($horariosRaw as $h) {
        $ced = trim((string)$h['cedula_profesional']);
        $diaISO = normalizarDiaISO($h['dia_semana']);
        $diaNom = $diaISO > 0 ? $diasNombre[$diaISO] : aUtf8((string)$h['dia_semana']);

        $horariosStruct[$ced][] = [
            'dia_iso' => $diaISO,
            'entrada' => $h['entrada'],
            'salida'  => $h['salida']
        ];
        $horariosTexto[$ced][] = "$diaNom ({$h['entrada']} - {$h['salida']})";
    }
}

$filtroActivas = $colEstatusCita ? "AND c.[$colEstatusCita] = 'Agendada'" : "";
$citasOcupadasRaw = $conn->query("
    SELECT c.[$colDocCita] AS cedula,
           CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha,
           CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora
    FROM CITA c
    WHERE CAST(c.[$colFechaCita] AS DATE) >= CAST(GETDATE() AS DATE)
      $filtroActivas
")->fetchAll();

$citasOcupadas = [];
foreach ($citasOcupadasRaw as $co) {
    $citasOcupadas[] = [
        'cedula' => trim((string)$co['cedula']),
        'fecha'  => $co['fecha'],
        'hora'   => $co['hora']
    ];
}

$selectEstatusCita = $colEstatusCita ? "c.[$colEstatusCita] AS estatus_cita" : "'Agendada' AS estatus_cita";
$exprBaseTabla     = $colCostoEsp ? "CAST(ISNULL(esp.[$colCostoEsp], 0) AS DECIMAL(12,2))" : "CAST(0 AS DECIMAL(12,2))";
$exprFechaHoraTbl  = construirExpresionFechaHoraCita('c', $colFechaCita, $colHoraCita);

$selectPctTabla   = $tieneFnPorcentaje
    ? "CAST(dbo.fn_CalcularPorcentajeReembolso($exprFechaHoraTbl, GETDATE()) AS FLOAT) AS pct_reembolso"
    : "CAST(0 AS FLOAT) AS pct_reembolso";

$selectMontoTabla = $tieneFnMonto
    ? "CAST(dbo.fn_CalcularMontoDevolucion($exprBaseTabla, $exprFechaHoraTbl, GETDATE()) AS FLOAT) AS monto_reembolso"
    : "CAST(0 AS FLOAT) AS monto_reembolso";

$citas = $conn->query("
    SELECT TOP 15
           c.[$colFolioCita] AS folio_cita,
           $exprNombrePac AS paciente,
           $exprNombreDoc AS doctor,
           esp.nombre_especialidad,
           $selectCosto,
           d.num_consultorio,
           CONVERT(VARCHAR(10), c.[$colFechaCita], 23) AS fecha_cita,
           CONVERT(VARCHAR(5), c.[$colHoraCita], 108) AS hora,
           $selectEstatusCita,
           $selectPctTabla,
           $selectMontoTabla
    FROM CITA c
    INNER JOIN PACIENTE p ON c.[$colPacCita] = p.[$colPacId]
    INNER JOIN DOCTOR d ON c.[$colDocCita] = d.cedula_profesional
    INNER JOIN EMPLEADO e ON d.num_empleado = e.num_empleado
    INNER JOIN ESPECIALIDAD esp ON d.id_especialidad = esp.id_especialidad
    ORDER BY c.[$colFolioCita] DESC
")->fetchAll();

if (!$tieneFnPorcentaje || !$tieneFnMonto) {
    $ahoraRef = new DateTime();
    foreach ($citas as &$citaItem) {
        $dtCita = DateTime::createFromFormat('Y-m-d H:i', $citaItem['fecha_cita'] . ' ' . substr((string)$citaItem['hora'], 0, 5));
        $fb = calcularReembolsoFallback((float)($citaItem['costo_esp'] ?? 0.0), $dtCita ?: null, $ahoraRef);
        $citaItem['pct_reembolso']   = $fb['porcentaje'];
        $citaItem['monto_reembolso'] = $fb['monto_devuelto'];
    }
    unset($citaItem);
}

// Asegurar UTF-8 limpio para json_encode
$doctoresUtf8       = aUtf8($doctores);
$horariosStructUtf8 = aUtf8($horariosStruct);
$horariosTextoUtf8  = aUtf8($horariosTexto);
$citasOcupadasUtf8  = aUtf8($citasOcupadas);
$cedulaPreviaUtf8   = aUtf8($cedula_sel);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sistema de Gestión Clínica - Pacientes y Citas</title>
    <link rel="stylesheet" href="estilos.css">
</head>
<body>

<header>
    <h1>Sistema de Gestión Clínica</h1>
    <p>Registro de Pacientes, Agendado y Cancelación de Citas</p>
</header>

<div class="container">
    <!-- Columna izquierda: Registro de Paciente + Agendar Cita -->
    <div>
        <!-- Tarjeta 1: Registrar Paciente -->
        <div class="card">
            <h2>1. Registrar Nuevo Paciente</h2>

            <?php if (!empty($exitoPac)): ?>
                <div class="alert alert-success">
                    <?= htmlspecialchars(aUtf8($exitoPac)) ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($erroresPac)): ?>
                <div class="alert alert-error">
                    <strong>No se pudo registrar el paciente:</strong>
                    <ul>
                        <?php foreach ($erroresPac as $err): ?>
                            <li><?= htmlspecialchars(aUtf8($err)) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="POST" action="index.php">
                <div class="form-group">
                    <label for="nombre_paciente">Nombre(s) *</label>
                    <input type="text" name="nombre_paciente" id="nombre_paciente"
                           value="<?= htmlspecialchars($pac_nombre_val) ?>" placeholder="Ej. Alexander" required>
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                    <div class="form-group">
                        <label for="apellido_paterno">Apellido Paterno *</label>
                        <input type="text" name="apellido_paterno" id="apellido_paterno"
                               value="<?= htmlspecialchars($pac_ap_pat_val) ?>" placeholder="Ej. Moreno" required>
                    </div>
                    <div class="form-group">
                        <label for="apellido_materno">Apellido Materno</label>
                        <input type="text" name="apellido_materno" id="apellido_materno"
                               value="<?= htmlspecialchars($pac_ap_mat_val) ?>" placeholder="Ej. Miranda">
                    </div>
                </div>

                <div style="display:grid; grid-template-columns: 1.3fr 0.7fr; gap: 0.75rem;">
                    <div class="form-group">
                        <label for="fecha_nacimiento">Fecha de Nacimiento *</label>
                        <input type="date" name="fecha_nacimiento" id="fecha_nacimiento"
                               max="<?= date('Y-m-d') ?>"
                               value="<?= htmlspecialchars($pac_fnac_val) ?>"
                               onchange="calcularEdadCliente()" required>
                    </div>
                    <div class="form-group">
                        <label for="edad">Edad *</label>
                        <input type="number" name="edad" id="edad" min="0" max="120"
                               value="<?= htmlspecialchars($pac_edad_val) ?>" placeholder="Años" required>
                    </div>
                </div>

                <div class="form-group">
                    <label for="genero">Género *</label>
                    <select name="genero" id="genero" required>
                        <option value="">-- Seleccione --</option>
                        <option value="F" <?= (($_POST['genero'] ?? '') === 'F') ? 'selected' : '' ?>>Femenino (F)</option>
                         <option value="M" <?= (($_POST['genero'] ?? '') === 'M') ? 'selected' : '' ?>>Masculino (M)</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="curp">CURP (18 caracteres)</label>
                    <input type="text" name="curp" id="curp" maxlength="18" style="text-transform:uppercase;"
                           value="<?= htmlspecialchars($pac_curp_val) ?>" placeholder="XXXX000000XXXXXX00">
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                    <div class="form-group">
                        <label for="correo">Correo Electrónico *</label>
                        <input type="email" name="correo" id="correo"
                               value="<?= htmlspecialchars($pac_correo_val) ?>" placeholder="paciente@correo.com" required>
                    </div>
                    <div class="form-group">
                        <label for="telefono">Teléfono</label>
                        <input type="text" name="telefono" id="telefono" maxlength="15"
                               value="<?= htmlspecialchars($pac_telefono_val) ?>" placeholder="5512345678">
                    </div>
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                    <div class="form-group">
                        <label for="nombre_usuario">Usuario de Acceso *</label>
                        <input type="text" name="nombre_usuario" id="nombre_usuario"
                               value="<?= htmlspecialchars($pac_usuario_val) ?>" placeholder="Ej. alex_m" required>
                    </div>
                    <div class="form-group">
                        <label for="contrasena">Contraseña *</label>
                        <input type="password" name="contrasena" id="contrasena"
                               placeholder="Mínimo 6 caracteres" required>
                    </div>
                </div>

                <button type="submit" name="registrar_paciente" style="background-color: #10b981;">Registrar Paciente</button>
            </form>
        </div>

        <!-- Tarjeta 2: Agendar Nueva Cita -->
        <div class="card">
            <h2>2. Agendar Nueva Cita</h2>

            <?php if (!empty($exitoCita)): ?>
                <div class="alert alert-success">
                    <?= htmlspecialchars(aUtf8($exitoCita)) ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($erroresCita)): ?>
                <div class="alert alert-error">
                    <strong>No se pudo agendar la cita por las siguientes validaciones:</strong>
                    <ul>
                        <?php foreach ($erroresCita as $err): ?>
                            <li><?= htmlspecialchars(aUtf8($err)) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <form method="POST" action="index.php" id="formCita" onsubmit="return validarFormularioCliente()">
                <div class="form-group">
                    <label for="id_paciente">Paciente *</label>
                    <select name="id_paciente" id="id_paciente" required>
                        <option value="">-- Seleccione un paciente --</option>
                        <?php foreach ($pacientes as $pac): ?>
                            <option value="<?= $pac['id_paciente'] ?>" <?= ($id_paciente_sel == $pac['id_paciente']) ? 'selected' : '' ?>>
                                #<?= $pac['id_paciente'] ?> — <?= htmlspecialchars(aUtf8($pac['nombre_completo'])) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 0.75rem;">
                    <div class="form-group">
                        <label for="fecha_realizacion_cita">1. Fecha de la Cita *</label>
                        <input type="date" name="fecha_realizacion_cita" id="fecha_realizacion_cita"
                               min="<?= date('Y-m-d') ?>"
                               value="<?= htmlspecialchars($fecha_sel) ?>"
                               oninput="actualizarDoctoresDisponibles()"
                               onchange="actualizarDoctoresDisponibles()"
                               onblur="actualizarDoctoresDisponibles()" required>
                    </div>

                    <div class="form-group">
                        <label for="hora_cita">2. Hora de la Cita *</label>
                        <input type="time" name="hora_cita" id="hora_cita"
                               value="<?= htmlspecialchars($hora_sel) ?>"
                               oninput="actualizarDoctoresDisponibles()"
                               onchange="actualizarDoctoresDisponibles()"
                               onblur="actualizarDoctoresDisponibles()" required>
                    </div>
                </div>

                <div id="resumenDisponibilidad" class="horario-box" style="margin-bottom: 1rem;">
                    <span id="textoDisponibilidad">Seleccione primero la <strong>fecha</strong> y la <strong>hora</strong> para mostrar los médicos disponibles.</span>
                </div>

               <div class="form-group">
    <label for="filtro_especialidad">3. Especialidad *</label>
    <select id="filtro_especialidad" onchange="actualizarDoctoresDisponibles()">
        <option value="">-- Todas las especialidades --</option>
    </select>
</div>

<div class="form-group">
    <label for="cedula_profesional">4. Médico Disponible *</label>
    <select name="cedula_profesional" id="cedula_profesional" required onchange="mostrarHorarioDoctor()">
        <option value="">-- Primero elija fecha y hora --</option>
    </select>
</div>

                <div id="infoHorario" class="horario-box" style="display:none;">
                    <strong>Turnos del médico seleccionado:</strong>
                    <div id="textoHorario" style="margin-top: 4px;"></div>
                </div>

                <button type="submit" name="agendar_cita" id="btnAgendar">Validar y Agendar Cita</button>
            </form>
        </div>
    </div>

    <!-- Columna derecha: Listado y Cancelación de Citas -->
    <div>
        <div class="card">
            <h2>3. Citas Médicas y Cancelación con Reembolso</h2>

            <?php if (!empty($exitoCanc)): ?>
                <div class="alert alert-success">
                    <?= htmlspecialchars(aUtf8($exitoCanc)) ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($erroresCanc)): ?>
                <div class="alert alert-error">
                    <strong>No se pudo cancelar la cita:</strong>
                    <ul>
                        <?php foreach ($erroresCanc as $err): ?>
                            <li><?= htmlspecialchars(aUtf8($err)) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <div style="overflow-x: auto;">
                <table>
                    <thead>
                        <tr>
                            <th>Folio</th>
                            <th>Paciente</th>
                            <th>Doctor / Esp.</th>
                            <th>Fecha y Hora</th>
                            <th>Reembolso</th>
                            <th>Estatus</th>
                            <th>Acción</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (count($citas) > 0): ?>
                            <?php foreach ($citas as $cita): ?>
                                <?php
                                    $estLower = strtolower(trim((string)$cita['estatus_cita']));
                                    $claseBadge = 'badge-agendada';
                                    if ($estLower === 'atendida') $claseBadge = 'badge-atendida';
                                    if ($estLower === 'cancelada') $claseBadge = 'badge-cancelada';
                                ?>
                                <tr>
                                    <td><strong>#<?= htmlspecialchars($cita['folio_cita']) ?></strong></td>
                                    <td><?= htmlspecialchars(aUtf8($cita['paciente'])) ?></td>
                                    <td>
                                        <?= htmlspecialchars(aUtf8($cita['doctor'])) ?><br>
                                        <small><?= htmlspecialchars(aUtf8($cita['nombre_especialidad'])) ?> (Cons. <?= htmlspecialchars($cita['num_consultorio']) ?>)</small>
                                    </td>
                                    <td><?= htmlspecialchars($cita['fecha_cita']) ?> — <?= htmlspecialchars($cita['hora']) ?></td>
                                    <td>
                                        <?php if ($estLower === 'agendada'): ?>
                                            <strong><?= number_format((float)$cita['pct_reembolso'], 0) ?>%</strong>
                                            ($<?= number_format((float)$cita['monto_reembolso'], 2) ?>)
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge <?= $claseBadge ?>"><?= htmlspecialchars(aUtf8($cita['estatus_cita'])) ?></span></td>
                                    <td>
                                        <?php if ($estLower === 'agendada'): ?>
                                            <form method="POST" action="index.php"
                                                  onsubmit="return confirm('¿Cancelar cita #<?= htmlspecialchars($cita['folio_cita']) ?>? Reembolso: <?= number_format((float)$cita['pct_reembolso'], 0) ?>% ($<?= number_format((float)$cita['monto_reembolso'], 2) ?>).');">
                                                <input type="hidden" name="folio_cita" value="<?= htmlspecialchars($cita['folio_cita']) ?>">
                                                <button type="submit" name="cancelar_cita"
                                                        style="background-color: #ef4444; padding: 0.35rem 0.65rem; font-size: 0.85rem;">
                                                    Cancelar
                                                </button>
                                            </form>
                                        <?php else: ?>
                                            <span style="color: var(--muted); font-size: 0.85rem;">Sin acción</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="7" style="text-align:center; color: var(--muted);">No hay citas registradas aún.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
    const todosDoctores  = <?= json_encode($doctoresUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
    const horariosStruct = <?= json_encode($horariosStructUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?>;
    const horariosTexto  = <?= json_encode($horariosTextoUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}' ?>;
    const citasOcupadas  = <?= json_encode($citasOcupadasUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]' ?>;
    const cedulaPrevia   = <?= json_encode($cedulaPreviaUtf8, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '""' ?>;

    function calcularEdadCliente() {
        const fnac = document.getElementById('fecha_nacimiento').value;
        const inputEdad = document.getElementById('edad');
        if (!fnac) return;

        const hoy = new Date();
        const nac = new Date(fnac + 'T00:00:00');
        let edad = hoy.getFullYear() - nac.getFullYear();
        const mes = hoy.getMonth() - nac.getMonth();
        if (mes < 0 || (mes === 0 && hoy.getDate() < nac.getDate())) {
            edad--;
        }
        if (edad >= 0) {
            inputEdad.value = edad;
        }
    }

    function doctorDisponibleEn(cedula, fechaStr, horaStr) {
        const ced = String(cedula).trim();
        const fechaObj = new Date(fechaStr + 'T00:00:00');
        const jsDay = fechaObj.getDay();
        const diaISO = (jsDay === 0) ? 7 : jsDay;
        const horaHHMM = horaStr.substring(0, 5);

        const ocupado = citasOcupadas.some(c =>
            String(c.cedula).trim() === ced && c.fecha === fechaStr && c.hora === horaHHMM
        );
        if (ocupado) return false;

        const turnos = horariosStruct[ced] || [];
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

    function llenarEspecialidades() {
        const selectEsp = document.getElementById('filtro_especialidad');
        const especialidades = [...new Set(
            todosDoctores
                .map(d => (d.nombre_especialidad || '').trim())
                .filter(e => e !== '')
        )].sort();

        selectEsp.innerHTML = '<option value="">-- Todas las especialidades --</option>';
        especialidades.forEach(esp => {
            const opt = document.createElement('option');
            opt.value = esp;
            opt.textContent = esp;
            selectEsp.appendChild(opt);
        });
    }

    function seleccionarDoctor(cedula) {
        const inputCedula = document.getElementById('cedula_profesional');
        inputCedula.value = cedula;

        document.querySelectorAll('.doctor-item').forEach(el => {
            el.classList.toggle('seleccionado', el.dataset.cedula === String(cedula).trim());
        });

        mostrarHorarioDoctor();
    }

    function llenarEspecialidades() {
        const selectEsp = document.getElementById('filtro_especialidad');
        const especialidades = [...new Set(
            todosDoctores
                .map(d => (d.nombre_especialidad || '').trim())
                .filter(e => e !== '')
        )].sort();

        selectEsp.innerHTML = '<option value="">-- Todas las especialidades --</option>';
        especialidades.forEach(esp => {
            const opt = document.createElement('option');
            opt.value = esp;
            opt.textContent = esp;
            selectEsp.appendChild(opt);
        });
    }

    function actualizarDoctoresDisponibles() {
        const fecha      = document.getElementById('fecha_realizacion_cita').value;
        const hora       = document.getElementById('hora_cita').value;
        const espSel     = document.getElementById('filtro_especialidad').value;
        const selectDoc  = document.getElementById('cedula_profesional');
        const txtDisp    = document.getElementById('textoDisponibilidad');
        const boxHorario = document.getElementById('infoHorario');

        boxHorario.style.display = 'none';
        selectDoc.innerHTML = '';

        if (!Array.isArray(todosDoctores) || todosDoctores.length === 0) {
            selectDoc.innerHTML = '<option value="">-- No hay médicos registrados en DOCTOR --</option>';
            txtDisp.innerHTML = '<span style="color:#b91c1c;">No se encontraron registros en la tabla <strong>DOCTOR</strong>.</span>';
            return;
        }

        if (!fecha || !hora) {
            selectDoc.innerHTML = '<option value="">-- Primero elija fecha y hora --</option>';
            txtDisp.innerHTML = 'Seleccione primero la <strong>fecha</strong> y la <strong>hora</strong> para mostrar los médicos disponibles.';
            return;
        }

        const seleccionada = new Date(fecha + 'T' + hora);
        if (seleccionada <= new Date()) {
            selectDoc.innerHTML = '<option value="">-- Fecha u hora pasada --</option>';
            txtDisp.innerHTML = '<span style="color:#b91c1c;"><strong>Atención:</strong> La fecha y hora seleccionadas ya pasaron.</span>';
            return;
        }

        const disponibles = todosDoctores.filter(doc => {
            if (!doctorDisponibleEn(doc.cedula_profesional, fecha, hora)) return false;
            if (espSel && (doc.nombre_especialidad || '').trim() !== espSel) return false;
            return true;
        });

        if (disponibles.length === 0) {
            selectDoc.innerHTML = '<option value="">-- Ningún médico disponible --</option>';
            txtDisp.innerHTML = '<span style="color:#b91c1c;">Ningún médico disponible para <strong>' + fecha + '</strong> a las <strong>' + hora + '</strong>' + (espSel ? ' en <strong>' + espSel + '</strong>' : '') + '.</span>';
            return;
        }

        txtDisp.innerHTML = '<span style="color:#065f46;"><strong>' + disponibles.length + ' médico(s) disponible(s)</strong> para el ' + fecha + ' a las ' + hora + ':</span>';

        const optDefault = document.createElement('option');
        optDefault.value = '';
        optDefault.textContent = '-- Seleccione un médico (' + disponibles.length + ') --';
        selectDoc.appendChild(optDefault);

        disponibles.forEach(doc => {
            const opt = document.createElement('option');
            opt.value = String(doc.cedula_profesional).trim();
            const costo = parseFloat(doc.costo_esp || 0).toFixed(2);
            opt.textContent = `Dr(a). ${doc.nombre_doctor} ($${costo} · Cons. ${doc.num_consultorio})`;
            if (cedulaPrevia && String(cedulaPrevia).trim() === opt.value) {
                opt.selected = true;
            }
            selectDoc.appendChild(opt);
        });

        if (selectDoc.value) {
            mostrarHorarioDoctor();
        }
    }

    function mostrarHorarioDoctor() {
        const selectDoc = document.getElementById('cedula_profesional');
        const box = document.getElementById('infoHorario');
        const texto = document.getElementById('textoHorario');
        const cedula = String(selectDoc.value).trim();

        if (cedula && horariosTexto[cedula]) {
            texto.innerHTML = horariosTexto[cedula].join('<br>');
            box.style.display = 'block';
        } else if (cedula) {
            texto.innerHTML = '<em>Disponible (sin restricción de turno en tabla HORARIO).</em>';
            box.style.display = 'block';
        } else {
            box.style.display = 'none';
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        llenarEspecialidades();
        const inputFecha = document.getElementById('fecha_realizacion_cita');
        const inputHora  = document.getElementById('hora_cita');
        ['input', 'change', 'keyup', 'blur'].forEach(evt => {
            inputFecha.addEventListener(evt, actualizarDoctoresDisponibles);
            inputHora.addEventListener(evt, actualizarDoctoresDisponibles);
        });
        actualizarDoctoresDisponibles();
    });
</script>

</body>
</html>