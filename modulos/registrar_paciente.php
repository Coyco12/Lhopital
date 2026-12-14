<?php
// modulos/registrar_paciente.php
// Procesa el alta de un nuevo paciente y su cuenta en USUARIO
$erroresPac = $erroresPac ?? [];
$exitoPac   = $exitoPac ?? "";

// Valores conservados para rellenar el formulario si hubo error
$pac_usuario_val   = $_POST['nombre_usuario'] ?? '';
$pac_curp_val      = $_POST['curp'] ?? '';
$pac_correo_val    = $_POST['correo'] ?? '';
$pac_telefono_val  = $_POST['telefono'] ?? '';
$pac_fnac_val      = $_POST['fecha_nacimiento'] ?? '';
$pac_edad_val      = $_POST['edad'] ?? '';
$pac_nombre_val    = $_POST['nombre_paciente'] ?? '';
$pac_ap_pat_val    = $_POST['apellido_paterno'] ?? '';
$pac_ap_mat_val    = $_POST['apellido_materno'] ?? '';

function capitalizarNombre(string $texto): string {
    $texto = trim(preg_replace('/\s+/', ' ', $texto));
    if ($texto === '') {
        return '';
    }
    return mb_convert_case(mb_strtolower($texto, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["registrar_paciente"])) {
    $nombre_usuario   = trim($_POST['nombre_usuario'] ?? '');
    $password      = $_POST['password'] ?? '';
    $curp             = strtoupper(trim($_POST['curp'] ?? ''));
    $correo           = trim($_POST['correo'] ?? '');
    $telefono         = trim($_POST['telefono'] ?? '');
    $genero           = strtoupper(trim($_POST['genero'] ?? ''));
    $fecha_nacimiento = trim($_POST['fecha_nacimiento'] ?? '');
    $edad_input       = trim($_POST['edad'] ?? '');
    $nombre_paciente  = capitalizarNombre($_POST['nombre_paciente'] ?? '');
    $apellido_paterno = capitalizarNombre($_POST['apellido_paterno'] ?? '');
    $apellido_materno = capitalizarNombre($_POST['apellido_materno'] ?? '');

    // 1. Calcular y validar edad
    $fecha_nacimiento = trim($_POST['fecha_nacimiento'] ?? '');
    $edad_input       = trim($_POST['edad'] ?? '');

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
        $erroresPac[] = "Ingrese la fecha de nacimiento del paciente.";
    } elseif ($edadCalculada < 0 || $edadCalculada > 120) {
        $erroresPac[] = "La edad debe estar entre 0 y 120 años.";
    }

    // 2. Validar campos obligatorios y formato
    if ($nombre_paciente === '' || $apellido_paterno === '') {
        $erroresPac[] = "El nombre y el apellido paterno del paciente son obligatorios.";
    }
    if ($genero === '') {
        $erroresPac[] = "Seleccione el género del paciente.";
    }
    if ($nombre_usuario === '' || strlen($nombre_usuario) < 4) {
        $erroresPac[] = "El nombre de usuario debe tener al menos 4 caracteres.";
    }
    if ($password === '' || strlen($password) < 6) {
        $erroresPac[] = "La contraseña debe tener al menos 6 caracteres.";
    }
    if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        $erroresPac[] = "Ingrese un correo electrónico válido.";
    }
    if ($curp !== '' && strlen($curp) !== 18) {
        $erroresPac[] = "La CURP debe tener exactamente 18 caracteres.";
    }

    // 3. Verificar duplicados en USUARIO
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

    // 4. Insertar en USUARIO y PACIENTE dentro de una transacción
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
                        $valorAsignar = password_hash($password, PASSWORD_BCRYPT);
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

            $exitoPac = "Paciente '$nombre_paciente $apellido_paterno' registrado correctamente (Usuario: #$nombre_usuario).";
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
<?php
// No es una página de acceso directo. Se usa desde los portales.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) { http_response_code(403); exit; }
// modulos/registrar_paciente.php
// Procesa el alta de un nuevo paciente y su cuenta en USUARIO
$erroresPac = $erroresPac ?? [];
$exitoPac   = $exitoPac ?? "";

// Valores conservados para rellenar el formulario si hubo error
$pac_usuario_val   = $_POST['nombre_usuario'] ?? '';
$pac_curp_val      = $_POST['curp'] ?? '';
$pac_correo_val    = $_POST['correo'] ?? '';
$pac_telefono_val  = $_POST['telefono'] ?? '';
$pac_fnac_val      = $_POST['fecha_nacimiento'] ?? '';
$pac_edad_val      = $_POST['edad'] ?? '';
$pac_nombre_val    = $_POST['nombre_paciente'] ?? '';
$pac_ap_pat_val    = $_POST['apellido_paterno'] ?? '';
$pac_ap_mat_val    = $_POST['apellido_materno'] ?? '';

function capitalizarNombre(string $texto): string {
    $texto = trim(preg_replace('/\s+/', ' ', $texto));
    if ($texto === '') {
        return '';
    }
    return mb_convert_case(mb_strtolower($texto, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["registrar_paciente"])) {
    $nombre_usuario   = trim($_POST['nombre_usuario'] ?? '');
    $password      = $_POST['password'] ?? '';
    $curp             = strtoupper(trim($_POST['curp'] ?? ''));
    $correo           = trim($_POST['correo'] ?? '');
    $telefono         = trim($_POST['telefono'] ?? '');
    $genero           = strtoupper(trim($_POST['genero'] ?? ''));
    $fecha_nacimiento = trim($_POST['fecha_nacimiento'] ?? '');
    $edad_input       = trim($_POST['edad'] ?? '');
    $nombre_paciente  = capitalizarNombre($_POST['nombre_paciente'] ?? '');
    $apellido_paterno = capitalizarNombre($_POST['apellido_paterno'] ?? '');
    $apellido_materno = capitalizarNombre($_POST['apellido_materno'] ?? '');

    // 1. Calcular y validar edad
    $fecha_nacimiento = trim($_POST['fecha_nacimiento'] ?? '');
    $edad_input       = trim($_POST['edad'] ?? '');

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
        $erroresPac[] = "Ingrese la fecha de nacimiento del paciente.";
    } elseif ($edadCalculada < 0 || $edadCalculada > 120) {
        $erroresPac[] = "La edad debe estar entre 0 y 120 años.";
    }

    // 2. Validar campos obligatorios y formato
    if ($nombre_paciente === '' || $apellido_paterno === '') {
        $erroresPac[] = "El nombre y el apellido paterno del paciente son obligatorios.";
    }
    if ($genero === '') {
        $erroresPac[] = "Seleccione el género del paciente.";
    }
    if ($nombre_usuario === '' || strlen($nombre_usuario) < 4) {
        $erroresPac[] = "El nombre de usuario debe tener al menos 4 caracteres.";
    }
    if ($password === '' || strlen($password) < 6) {
        $erroresPac[] = "La contraseña debe tener al menos 6 caracteres.";
    }
    if (!filter_var($correo, FILTER_VALIDATE_EMAIL)) {
        $erroresPac[] = "Ingrese un correo electrónico válido.";
    }
    if ($curp !== '' && strlen($curp) !== 18) {
        $erroresPac[] = "La CURP debe tener exactamente 18 caracteres.";
    }

    // 3. Verificar duplicados en USUARIO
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

    // 4. Insertar en USUARIO y PACIENTE dentro de una transacción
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
                        $valorAsignar = password_hash($password, PASSWORD_BCRYPT);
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

            $exitoPac = "Paciente '$nombre_paciente $apellido_paterno' registrado correctamente (Usuario: #$nombre_usuario).";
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