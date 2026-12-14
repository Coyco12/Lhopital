<?php
// Puntos 7 y 8. Consultas de solo lectura, restringidas al médico autenticado.
require_once __DIR__.'/conexion.php';
ini_set('display_errors','0');
require_once __DIR__.'/medico_auth.php';
$cedula=(int)$identidad['cedula_profesional'];
$nombreDoc="CONCAT_WS(' ',NULLIF(TRIM(e.primer_nombre),''),NULLIF(TRIM(e.segundo_nombre),''),NULLIF(TRIM(e.apellido_paterno),''),NULLIF(TRIM(e.apellido_materno),''))";
$nombrePac="CONCAT_WS(' ',NULLIF(TRIM(p.nombre_paciente),''),NULLIF(TRIM(p.apellido_paterno_paciente),''),NULLIF(TRIM(p.apellido_materno_paciente),''))";
$vista=($_GET['vista']??'')==='historial'?'historial':'recetas';
$criterio=isset($_GET['buscar'])&&is_string($_GET['buscar'])?trim($_GET['buscar']):($vista==='recetas'?$identidad['nombre']:'');
$filas=[];$error='';$aviso='';$buscado=$vista==='recetas'||isset($_GET['buscar']);
function mcColumnas(PDO $db,string $tabla):array {
    return array_column(medicoConsulta($db,'SELECT name FROM sys.columns WHERE object_id=OBJECT_ID(?)',['dbo.'.$tabla]),'name');
}
function mcTiene(array $existentes,array $necesarias):bool {return !array_diff($necesarias,$existentes);}
function mcMonto($v):string{return $v===null?'No registrado':'$'.number_format((float)$v,2);}
try {
    $pcampos=mcColumnas($conn,'PACIENTE');
    $materno=null;
    foreach(['apellido_materno_paciente','apellid_materno_paciente','apellido_materno'] as $campo) { if(in_array($campo,$pcampos,true)) { $materno=$campo; break; } }
    if(!$materno) throw new RuntimeException('No se encontró la columna de apellido materno de PACIENTE.');
    $nombrePac="CONCAT_WS(' ',NULLIF(TRIM(p.nombre_paciente),''),NULLIF(TRIM(p.apellido_paterno_paciente),''),NULLIF(TRIM(p.[".$materno."]),''))";
    if(strlen($criterio)>300) throw new RuntimeException('El criterio de búsqueda es demasiado largo.');
    $relaciones="FROM dbo.CITA c JOIN dbo.DOCTOR d ON d.cedula_profesional=c.cedula_profesional JOIN dbo.EMPLEADO e ON e.num_empleado=d.num_empleado JOIN dbo.PACIENTE p ON p.id_paciente=c.id_paciente";
    $diag="OUTER APPLY (SELECT STRING_AGG(CONVERT(nvarchar(max),CONCAT(x.nombre_diagnostico,' (',x.codigo_cie,')')),NCHAR(10)) AS diagnostico FROM dbo.DIAGNOSTICO x WHERE x.folio_receta=r.folio_receta) dx";
    if($vista==='recetas') {
        // El filtro por nombre o cédula nunca sustituye la autorización por sesión.
        $filas=medicoConsulta($conn,"SELECT r.folio_receta, r.folio_cita, CONVERT(varchar(19),r.fecha_emision,120) AS fecha_emision,$nombrePac AS paciente,$nombreDoc AS doctor,dx.diagnostico,r.observaciones,md.medicamentos
        $relaciones JOIN dbo.RECETA r ON r.folio_cita=c.folio_cita
        $diag
        OUTER APPLY (SELECT STRING_AGG(CONVERT(nvarchar(max),CONCAT(COALESCE(m.medicamento,N'No registrado'),N' | Tratamiento: ',m.tratamiento,N' | Duración: ',COALESCE(m.duracion,N'No registrada'))),NCHAR(10)) WITHIN GROUP (ORDER BY m.id_detalle_receta) AS medicamentos FROM dbo.DETALLE_RECETA m WHERE m.folio_receta=r.folio_receta) md
        WHERE c.cedula_profesional=? AND e.status=1 AND ($nombreDoc=? OR CONVERT(varchar(20),d.cedula_profesional)=?) ORDER BY r.fecha_emision DESC,r.folio_receta DESC",[$cedula,$criterio,$criterio]);
    } elseif($buscado) {
        if($criterio==='') throw new RuntimeException('Introduzca el ID o nombre completo del paciente.');
        // El historial solo expone las citas asignadas al médico de la sesión.
        // Si no hay eventos de auditoría, no se inventan ID ni fechas de movimiento.
        $bc=mcColumnas($conn,'BITACORA_CITA');
        $hayBitacora=mcTiene($bc,['id_bitacora','folio_cita','fecha_evento','estatus_anterior','estatus_nuevo','fecha_agendada_anterior','fecha_agendada_nueva','cedula_profesional_anterior','cedula_profesional_nueva']);
        $joinBit=$hayBitacora?"LEFT JOIN dbo.BITACORA_CITA b ON b.folio_cita=c.folio_cita AND COALESCE(b.cedula_profesional_nueva,b.cedula_profesional_anterior)=c.cedula_profesional":"";
        $datosBit=$hayBitacora?"b.id_bitacora,CONVERT(varchar(19),b.fecha_evento,120) AS fecha_movimiento,CONVERT(varchar(10),COALESCE(b.fecha_agendada_nueva,b.fecha_agendada_anterior,c.fecha_cita_agendada),23) AS fecha_cita,COALESCE(b.estatus_nuevo,b.estatus_anterior,c.estatus_cita) AS estatus":"CAST(NULL AS int) AS id_bitacora,CAST(NULL AS varchar(19)) AS fecha_movimiento,CONVERT(varchar(10),c.fecha_cita_agendada,23) AS fecha_cita,c.estatus_cita AS estatus";
        $orden=$hayBitacora?'b.fecha_evento DESC,b.id_bitacora DESC, c.folio_cita DESC':'c.fecha_cita_agendada DESC,c.folio_cita DESC';
        $pc=mcColumnas($conn,'PAGO_CITA');
        // No usar el monto de otro paciente ni suponer que el precio actual era el histórico.
        $hayPago=mcTiene($pc,['folio_cita','monto']);
        $joinPago=$hayPago?"OUTER APPLY (SELECT CASE WHEN COUNT(DISTINCT pc.monto)=1 THEN MAX(pc.monto) END AS monto FROM dbo.PAGO_CITA pc WHERE pc.folio_cita=c.folio_cita) pg":"";
        $importe=$hayPago?'pg.monto AS monto':'CAST(NULL AS decimal(10,2)) AS monto';
        $filas=medicoConsulta($conn,"SELECT $datosBit,c.folio_cita,$nombreDoc AS doctor,s.nombre_especialidad,$importe,s.costo_especialidad AS costo_catalogo,$nombrePac AS paciente,dx.diagnostico
        $relaciones LEFT JOIN dbo.ESPECIALIDAD s ON s.id_especialidad=d.id_especialidad
        LEFT JOIN dbo.RECETA r ON r.folio_cita=c.folio_cita $diag $joinBit $joinPago
        WHERE c.cedula_profesional=? AND e.status=1 AND (CONVERT(varchar(20),c.id_paciente)=? OR $nombrePac=?) ORDER BY $orden",[$cedula,$criterio,$criterio]);
        $aviso=$hayBitacora?'Se muestran los movimientos disponibles de las citas propias. Las citas sin eventos aparecen sin ID ni fecha de movimiento. Diagnóstico, nombre y especialidad se consultan del registro actual.':'No se encontró una BITACORA_CITA compatible. Se muestran solo las citas actuales como consulta de respaldo, no como auditoría histórica. Coordine el esquema de bitácora con el equipo.';
    }
} catch(Throwable $e){error_log($e->getMessage());$error=$e instanceof PDOException?'No se pudo consultar SQL Server. Revise el esquema y el registro de errores de PHP.':$e->getMessage();}
?>
<!doctype html><html lang="es"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Consultas del médico | LHOPITAL</title><link rel="stylesheet" href="estilos.css"><link rel="stylesheet" href="medico.css"></head><body>
<header><h1>Módulo médico</h1><p>Recetas e historial de citas</p></header>
<main class="medico-main"><div class="medico-sesion"><div><strong><?=medicoH($identidad['nombre'])?></strong><p>Cédula: <?=medicoH($cedula)?></p></div><form action="medico.php" method="post"><input type="hidden" name="csrf" value="<?=medicoH($_SESSION['medico_csrf'])?>"><button name="salir_medico" value="1">Cerrar sesión</button></form></div>
<nav class="medico-nav"><a href="medico.php">Agenda y nueva receta</a><a href="medico_consultas.php?vista=recetas" <?= $vista==='recetas'?'aria-current="page"':'' ?>>Recetas emitidas</a><a href="medico_consultas.php?vista=historial" <?= $vista==='historial'?'aria-current="page"':'' ?>>Historial de citas</a></nav>
<section class="card"><h2><?= $vista==='recetas'?'Recetas emitidas por el médico':'Historial de citas de mis pacientes' ?></h2>
<form method="get" action="medico_consultas.php"><input type="hidden" name="vista" value="<?=medicoH($vista)?>"><label for="buscar"><?= $vista==='recetas'?'Nombre completo o cédula del médico':'ID o nombre completo del paciente' ?></label><div class="medico-busqueda"><input name="buscar" id="buscar" required maxlength="300" value="<?=medicoH($criterio)?>"><button>Buscar</button></div></form>
<?php if($error):?><p class="alert alert-error"><?=medicoH($error)?></p><?php elseif($buscado):?>
<?php if($aviso):?><p class="medico-nota"><?=medicoH($aviso)?></p><?php endif;?>
<?php if(!$filas):?><p>No se encontraron registros autorizados para la búsqueda.</p><?php elseif($vista==='recetas'):?>
<div class="medico-tabla"><table><thead><tr><th>Receta / cita</th><th>Fecha de emisión</th><th>Paciente</th><th>Médico</th><th>Diagnóstico</th><th>Medicamentos y tratamiento</th><th>Observaciones</th></tr></thead><tbody>
<?php foreach($filas as $f):?><tr><td><?=medicoH($f['folio_receta'])?> / <?=medicoH($f['folio_cita'])?></td><td><?=medicoH($f['fecha_emision']??'No registrada')?></td><td><?=medicoH($f['paciente'])?></td><td><?=medicoH($f['doctor'])?></td><td><?=nl2br(medicoH($f['diagnostico']??'No registrado'))?></td><td><?=nl2br(medicoH($f['medicamentos']??'Sin detalle registrado'))?></td><td><?=medicoH($f['observaciones'])?></td></tr><?php endforeach;?></tbody></table></div>
<?php else:?><div class="medico-tabla"><table><thead><tr><th>ID bitácora</th><th>Fecha movimiento</th><th>Folio cita</th><th>Fecha cita</th><th>Estado</th><th>Doctor</th><th>Especialidad</th><th>Costo registrado</th><th>Precio vigente</th><th>Paciente</th><th>Diagnóstico actual</th></tr></thead><tbody><?php foreach($filas as $f):?><tr><td><?=medicoH($f['id_bitacora']??'—')?></td><td><?=medicoH($f['fecha_movimiento']??'No registrada')?></td><td><?=medicoH($f['folio_cita'])?></td><td><?=medicoH($f['fecha_cita'])?></td><td><?=medicoH($f['estatus'])?></td><td><?=medicoH($f['doctor'])?></td><td><?=medicoH($f['nombre_especialidad']??'No registrada')?></td><td><?=medicoH(mcMonto($f['monto']))?></td><td><?=medicoH(mcMonto($f['costo_catalogo']))?></td><td><?=medicoH($f['paciente'])?></td><td><?=nl2br(medicoH($f['diagnostico']??'No registrado'))?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
<?php else:?><p>Busca un paciente con citas asignadas a tu cuenta.</p><?php endif;?></section></main></body></html>
