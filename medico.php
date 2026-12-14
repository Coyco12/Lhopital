<?php
// Módulo médico: agenda y recetas con autenticación y autorización por sesión.
require_once __DIR__ . '/conexion.php';
date_default_timezone_set('America/Mexico_City');
ini_set('display_errors', '0');
require_once __DIR__ . '/medico_auth.php';
function h($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function meta(PDO $db, string $t): array {
    $s=$db->prepare("SELECT name, is_identity, is_computed, max_length FROM sys.columns WHERE object_id=OBJECT_ID(?)");
    $s->execute(['dbo.'.$t]); $rows=$s->fetchAll(PDO::FETCH_ASSOC); $s->closeCursor(); return array_column($rows, null, 'name');
}
function col(array $m, array $names): string {
    foreach($names as $n) if(isset($m[$n])) return $n;
    throw new RuntimeException('Falta columna: '.implode(' / ', $names));
}
function q(string $n): string { return '['.str_replace(']', ']]', $n).']'; }
// La clave se obtiene dentro de la misma transacción y nunca con IDENT_CURRENT.
function insertar(PDO $db,string $tabla,string $pk,array $datos): int {
    $m=meta($db,$tabla);
    if(!isset($m[$pk])) throw new RuntimeException('No existe la clave '.$pk);
    if(!$m[$pk]['is_identity']) {
        $datos[$pk]=(int)$db->query('SELECT ISNULL(MAX('.q($pk).'),0)+1 FROM dbo.'.q($tabla).' WITH (TABLOCKX,HOLDLOCK)')->fetchColumn();
    }
    $sql='SET NOCOUNT ON; DECLARE @ids TABLE (id INT); INSERT INTO dbo.'.q($tabla).' ('.implode(',',array_map('q',array_keys($datos))).') OUTPUT INSERTED.'.q($pk).' INTO @ids VALUES ('.implode(',',array_fill(0,count($datos),'?')).'); SELECT id FROM @ids;';
    $s=$db->prepare($sql); $s->execute(array_values($datos));
    do { if($s->columnCount()>0){$id=$s->fetchColumn(); if($id!==false){$s->closeCursor();return (int)$id;}} } while($s->nextRowset());
    throw new RuntimeException('No se obtuvo el identificador insertado.');
}
function consultar(PDO $db,string $sql,array $args=[]): array { $s=$db->prepare($sql);$s->execute($args);$rows=$s->fetchAll();$s->closeCursor();return $rows; }
function edadEnFecha(string $nacimiento,string $fecha): int { return (new DateTimeImmutable($nacimiento))->diff(new DateTimeImmutable($fecha))->y; }
function texto($v,int $max,string $campo): string { if(!is_string($v)||trim($v)===''||strlen($v)>$max) throw new RuntimeException('Revise '.$campo.' (obligatorio, máximo '.$max.' bytes).'); return trim($v); }
$nombre=trim(is_string($_GET['nombre']??null)?$_GET['nombre']:$identidad['nombre']);
$cedula=(string)$identidad['cedula_profesional'];
$busquedaValida=false;
$folioRaw=$_SERVER['REQUEST_METHOD']==='POST'?($_POST['folio']??''):($_GET['folio']??'');
$folio=is_string($folioRaw)?trim($folioRaw):'';
$hoy=date('Y-m-d'); $error='';$medicos=[];$citas=[];$cita=null;$receta=null;$detalles=[];$diagnosticos=[];
// Los estados deben coincidir con el módulo de actualización de citas del equipo.
$pendientes="('pendiente por atender','pagada pendiente por atender','pagada pendiente de atender','pendiente de atender')";
try {
    $cm=meta($conn,'CITA'); $pm=meta($conn,'PACIENTE'); $em=meta($conn,'EMPLEADO');
    $fecha=col($cm,['fecha_cita_agendada','fecha_realizacion_cita','fecha_realizacion','fecha_cita']);
    $materno=col($pm,['apellido_materno_paciente','apellid_materno_paciente','apellido_materno']);
    $estatusEmp=col($em,['status','estatus','estado','activo']);
    $nombreDoc="LTRIM(RTRIM(CONCAT(e.primer_nombre,' ',NULLIF(LTRIM(RTRIM(e.segundo_nombre)),'')+' ',e.apellido_paterno,' '+NULLIF(LTRIM(RTRIM(e.apellido_materno)),''))))";
    $nombrePac="LTRIM(RTRIM(CONCAT(p.nombre_paciente,' ',p.apellido_paterno_paciente,' '+NULLIF(p.".q($materno).",''))))";
    $activo="UPPER(LTRIM(RTRIM(CAST(e.".q($estatusEmp)." AS VARCHAR(20))))) IN ('1','ACTIVO','A','TRUE')";
    $estado="LOWER(LTRIM(RTRIM(c.estatus_cita)))";
    $base="SELECT c.folio_cita,c.cedula_profesional,c.id_paciente,CONVERT(varchar(10),c.".q($fecha).",23) AS fecha,CONVERT(varchar(5),c.hora_cita,108) AS hora,c.estatus_cita,$nombreDoc AS doctor,$nombrePac AS paciente,CONVERT(varchar(10),p.fecha_nacimiento,23) AS nacimiento,CASE WHEN $activo THEN 1 ELSE 0 END AS activo,CASE WHEN $estado IN $pendientes THEN 1 ELSE 0 END AS pendiente FROM dbo.CITA c INNER JOIN dbo.DOCTOR d ON d.cedula_profesional=c.cedula_profesional INNER JOIN dbo.EMPLEADO e ON e.num_empleado=d.num_empleado INNER JOIN dbo.PACIENTE p ON p.id_paciente=c.id_paciente";
    // El nombre completo es un criterio de búsqueda, nunca una autorización.
    $medicos=consultar($conn,"SELECT d.cedula_profesional,$nombreDoc AS nombre FROM dbo.DOCTOR d JOIN dbo.EMPLEADO e ON e.num_empleado=d.num_empleado WHERE d.cedula_profesional=? AND $activo AND $nombreDoc = ?",[$cedula,preg_replace('/\s+/u',' ',$nombre)]);
    $busquedaValida=count($medicos)===1;
    if($busquedaValida) {
        $citas=consultar($conn,"$base WHERE c.cedula_profesional=? AND ($estado IN $pendientes OR $estado='atendida') ORDER BY c.".q($fecha).",c.hora_cita",[$cedula]);
    }
    if($folio!=='') {
        if(!$busquedaValida||!ctype_digit($folio)||!ctype_digit($cedula)) throw new RuntimeException('Seleccione un médico y un folio válidos.');
        $cita=consultar($conn,"$base WHERE c.folio_cita=? AND c.cedula_profesional=?",[$folio,$cedula])[0]??null;
        if(!$cita || (!$cita['pendiente'] && strtolower(trim($cita['estatus_cita']))!=='atendida')) { $cita=null; throw new RuntimeException('El folio no corresponde a una cita atendida o pendiente por atender del médico seleccionado.'); }
    }
    if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['guardar_receta'])) {
        if(!hash_equals($_SESSION['medico_csrf'],(string)($_POST['csrf']??''))) throw new RuntimeException('Solicitud inválida.');
        if(!$busquedaValida || !$cita) throw new RuntimeException('Seleccione una cita válida de su propia agenda.');
        $diag=texto($_POST['diagnostico']??'',100,'diagnóstico');$cie=texto($_POST['cie']??'',10,'código CIE');
        $obs=trim((string)($_POST['observaciones']??'')); if(strlen($obs)>1000) throw new RuntimeException('Observaciones demasiado largas.');
        $med=$_POST['medicamento']??[];$trat=$_POST['tratamiento']??[];$dur=$_POST['duracion']??[];
        if(!is_array($med)||!is_array($trat)||!is_array($dur)||count($med)<1||count($med)>50||array_keys($med)!==array_keys($trat)||array_keys($med)!==array_keys($dur)) throw new RuntimeException('Detalle de medicamentos inválido.');
        $filas=[];foreach($med as $i=>$v) $filas[]=['medicamento'=>texto($v,100,'medicamento'),'tratamiento'=>texto($trat[$i],1000,'tratamiento'),'duracion'=>texto($dur[$i],100,'duración')];
        if(!isset(meta($conn,'RECETA')['fecha_emision'],meta($conn,'DETALLE_RECETA')['duracion'])) throw new RuntimeException('Falta ejecutar la migración SQL de recetas.');
        $conn->beginTransaction();
        // Bloqueo de la cita y nueva validación dentro de la transacción.
        $lock=consultar($conn,'SELECT folio_cita FROM dbo.CITA WITH (UPDLOCK,HOLDLOCK) WHERE folio_cita=?',[$folio]);
        // Bloquear también el empleado asociado para evitar una baja concurrente.
        $empleado=consultar($conn,'SELECT e.status FROM dbo.EMPLEADO e WITH (UPDLOCK,HOLDLOCK) JOIN dbo.DOCTOR d ON d.num_empleado=e.num_empleado WHERE d.cedula_profesional=? AND e.id_usuario=?',[$cedula,$identidad['id_usuario']]);
        if(count($empleado)!==1 || (int)$empleado[0]['status']!==1) throw new RuntimeException('El médico ya no está autorizado.');
        $actual=consultar($conn,"$base WHERE c.folio_cita=? AND c.cedula_profesional=?",[$folio,$cedula])[0]??null;
        if(!$lock||!$actual||!$actual['activo']||!$actual['pendiente']||$actual['fecha']!==$hoy) throw new RuntimeException('Solo se permite emitir receta de una cita propia, pendiente por atender, del día de hoy y con médico activo.');
        if(consultar($conn,'SELECT folio_receta FROM dbo.RECETA WHERE folio_cita=?',[$folio])) throw new RuntimeException('La cita ya tiene una receta.');
        $id=insertar($conn,'RECETA','folio_receta',['folio_cita'=>$folio,'observaciones'=>$obs,'fecha_emision'=>date('Y-m-d H:i:s')]);
        $sd=$conn->prepare('INSERT INTO dbo.DIAGNOSTICO (folio_receta,num_diagnostico,nombre_diagnostico,codigo_cie) VALUES (?,1,?,?)');
        $sd->execute([$id,$diag,$cie]); $sd->closeCursor();
        foreach($filas as $fila) insertar($conn,'DETALLE_RECETA','id_detalle_receta',['folio_receta'=>$id]+$fila);
        // UPDATE no tiene alias c: usar expresión equivalente.
        $s=$conn->prepare("UPDATE c SET estatus_cita='Atendida' FROM dbo.CITA c WHERE c.folio_cita=? AND c.cedula_profesional=? AND $estado IN $pendientes");
        $s->execute([$folio,$cedula]); $s->closeCursor();
        $verificar=consultar($conn,'SELECT estatus_cita FROM dbo.CITA WHERE folio_cita=?',[$folio]);
        if(strtolower(trim((string)($verificar[0]['estatus_cita']??'')))!=='atendida') throw new RuntimeException('No se pudo actualizar el estado de la cita.');
        $conn->commit();
        $_SESSION['medico_receta_guardada']=$folio;
        header('Location: medico.php?'.http_build_query(['nombre'=>$identidad['nombre'],'folio'=>$folio]));exit;
    }
    if($cita) {
        $rm=meta($conn,'RECETA');$dm=meta($conn,'DETALLE_RECETA');
        if(isset($rm['fecha_emision'],$dm['duracion'])) {
            $receta=consultar($conn,'SELECT folio_receta,folio_cita,CONVERT(varchar(10),fecha_emision,23) AS fecha_emision,observaciones FROM dbo.RECETA WHERE folio_cita=?',[$folio])[0]??null;
            if($receta){$detalles=consultar($conn,'SELECT medicamento,tratamiento,duracion FROM dbo.DETALLE_RECETA WHERE folio_receta=? ORDER BY id_detalle_receta',[$receta['folio_receta']]);$diagnosticos=consultar($conn,'SELECT nombre_diagnostico,codigo_cie FROM dbo.DIAGNOSTICO WHERE folio_receta=?',[$receta['folio_receta']]);}
        } else $error='Ejecute primero la migración SQL del módulo para habilitar las recetas.';
    }
} catch(Throwable $e){if($conn->inTransaction())$conn->rollBack();error_log($e->getMessage());$error=$e instanceof PDOException?'Error de SQL Server. Revise el esquema y el registro de errores de PHP.':$e->getMessage();}
?>
<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Módulo médico</title><link rel="stylesheet" href="estilos.css"><link rel="stylesheet" href="medico.css"></head><body>
<header><h1>Módulo médico</h1><p>Agenda, recetas e historial de citas</p></header>
<main class="medico-main"><div class="medico-sesion"><div><strong><?=h($identidad['nombre'])?></strong><p>Cédula profesional: <?=h($cedula)?></p></div><form method="post" action="medico.php"><input type="hidden" name="csrf" value="<?=h($_SESSION['medico_csrf'])?>"><button name="salir_medico" value="1">Cerrar sesión</button></form></div>
<nav class="medico-nav"><a href="medico.php" aria-current="page">Agenda y nueva receta</a><a href="medico_consultas.php?vista=recetas">Recetas emitidas</a><a href="medico_consultas.php?vista=historial">Historial de citas</a></nav>
<?php if($error):?><div class="alert alert-error"><?=h($error)?></div><?php endif;?>
<section class="card"><h2>Mis citas médicas</h2><form method="get"><label for="nombre">Nombre completo del médico</label><div class="medico-busqueda"><input id="nombre" name="nombre" value="<?=h($nombre)?>" required><button>Buscar médico</button></div></form>
<?php if(!$busquedaValida):?><p>El nombre no corresponde a su cuenta médica. <a href="medico.php">Volver a mi agenda</a>.</p><?php endif;?>
<?php if($busquedaValida):?><p>Mostrando exclusivamente las citas de su cuenta.</p><div class="medico-tabla"><table><thead><tr><th>Folio</th><th>Paciente</th><th>Médico</th><th>Fecha / hora</th><th>Estatus</th><th>Receta</th></tr></thead><tbody><?php foreach($citas as $c):?><tr><td><?=h($c['folio_cita'])?></td><td><?=h($c['paciente'])?></td><td><?=h($c['doctor'])?></td><td><?=h($c['fecha'].' '.$c['hora'])?></td><td><?=h($c['estatus_cita'])?></td><td><?php if($c['activo']&&$c['pendiente']&&$c['fecha']===$hoy):?><a href="?<?=h(http_build_query(['nombre'=>$identidad['nombre'],'folio'=>$c['folio_cita']]))?>#receta">Generar receta</a><?php elseif(strtolower(trim($c['estatus_cita']))==='atendida'):?><a href="?<?=h(http_build_query(['nombre'=>$identidad['nombre'],'folio'=>$c['folio_cita']]))?>#receta">Consultar receta</a><?php else:?>No habilitada<?php endif;?></td></tr><?php endforeach;?></tbody></table></div><?php if(!$citas):?><p>No hay citas atendidas ni pendientes por atender.</p><?php endif;?>
<form method="get"><input type="hidden" name="nombre" value="<?=h($nombre)?>"><label for="folio">Consultar por folio de cita</label><div class="medico-busqueda"><input id="folio" name="folio" type="number" min="1" required><button>Consultar folio</button></div></form><?php endif;?></section>
<?php if($cita):?><section class="card" id="receta"><h2><?= $receta?'Receta médica':'Generar receta médica' ?></h2>
<?php if($receta && (string)($_SESSION['medico_receta_guardada']??'')===$folio): unset($_SESSION['medico_receta_guardada']); ?><div class="alert alert-success">Receta registrada y cita actualizada a Atendida.</div><?php endif;?>
<dl class="medico-datos"><div><dt>Número de receta</dt><dd><?=h($receta['folio_receta']??'Se asigna al guardar')?></dd></div><div><dt>Fecha</dt><dd><?=h($receta ? ($receta['fecha_emision']??'No registrada') : $hoy)?></dd></div><div><dt>Paciente</dt><dd><?=h($cita['paciente'])?></dd></div><div><dt>Edad</dt><dd><?=h($cita['nacimiento']&&(!$receta||$receta['fecha_emision'])?edadEnFecha($cita['nacimiento'],$receta['fecha_emision']??$hoy):'No disponible')?> años</dd></div><div><dt>Médico</dt><dd><?=h($cita['doctor'])?></dd></div><div><dt>Cédula</dt><dd><?=h($cita['cedula_profesional'])?></dd></div><div><dt>Folio de cita</dt><dd><?=h($folio)?></dd></div></dl>
<?php if($receta):?><h3>Diagnóstico</h3><?php foreach($diagnosticos as $d):?><p><?=h($d['nombre_diagnostico'].' — CIE '.$d['codigo_cie'])?></p><?php endforeach;?><table><thead><tr><th>Medicamento</th><th>Tratamiento</th><th>Duración</th></tr></thead><tbody><?php foreach($detalles as $d):?><tr><td><?=h($d['medicamento'])?></td><td><?=h($d['tratamiento'])?></td><td><?=h($d['duracion'])?></td></tr><?php endforeach;?></tbody></table><h3>Observaciones</h3><p><?=nl2br(h($receta['observaciones']))?></p><button class="medico-no-print" onclick="window.print()">Imprimir receta</button>
<?php elseif(!$error && $cita['activo'] && $cita['pendiente'] && $cita['fecha']===$hoy):?><form method="post"><input type="hidden" name="csrf" value="<?=h($_SESSION['medico_csrf'])?>"><input type="hidden" name="nombre" value="<?=h($nombre)?>"><input type="hidden" name="folio" value="<?=h($folio)?>"><div class="form-group"><label>Diagnóstico</label><input name="diagnostico" maxlength="100" required></div><div class="form-group"><label>Código CIE</label><input name="cie" maxlength="10" required></div><h3>Medicamentos y tratamiento</h3><div id="medicamentos"></div><button type="button" id="agregar" class="medico-secundario">+ Agregar medicamento</button><div class="form-group"><label>Observaciones</label><textarea name="observaciones" maxlength="1000" rows="3"></textarea></div><button name="guardar_receta" value="1">Guardar receta y marcar cita atendida</button></form>
<?php else:?><p>La receta solo puede generarse el día de la cita, con médico activo y cita pendiente por atender. Una cita atendida no admite una nueva receta.</p><?php endif;?></section><?php endif;?></main>
<template id="fila-medicamento"><div class="medico-fila"><label>Medicamento<input name="medicamento[]" maxlength="100" required></label><label>Tratamiento / indicaciones<input name="tratamiento[]" maxlength="1000" required></label><label>Duración<input name="duracion[]" maxlength="100" required></label><button type="button" class="medico-quitar">Quitar</button></div></template><script>const cont=document.getElementById('medicamentos');if(cont){function agregar(){if(cont.children.length>=50)return;const fila=document.getElementById('fila-medicamento').content.cloneNode(true);fila.querySelector('button').onclick=function(){if(cont.children.length>1)this.closest('.medico-fila').remove();};cont.appendChild(fila);}document.getElementById('agregar').onclick=agregar;agregar();}</script></body></html>
