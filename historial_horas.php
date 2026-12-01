<?php
require __DIR__ . '/includes/db.php';
requiere_permiso('jornales.ver');

// Liquidaciones de jornales: cierres con valor de hora configurado.
// Un registro por día; el calendario suma las horas trabajadas de cada cierre.
// La marca "cruza medianoche" (migración 004) hace que el historial cuente las horas igual que el recibo.
$cruza = esquema_version($pdo) >= 4 ? ', d.cruza_medianoche' : '';
$sql = "
    SELECT
        c.id, c.zona, c.fecha_inicio, c.saldo_favor, c.descuento_creditos, c.valor_hora, c.porcentaje_comision, c.version,
        d.dia_semana, d.efectivo, d.transferencia, d.gasto_monto, d.hora_entrada, d.hora_salida{$cruza}
    FROM cierres_semanales c
    LEFT JOIN detalles_diarios d ON c.id = d.cierre_id
    WHERE " . sql_tipo($pdo, 'jornal') . "
    ORDER BY c.fecha_inicio DESC, c.id
";
$rows = $pdo->query($sql)->fetchAll();

$tipo = 'hor';
require __DIR__ . '/includes/historial_cal.php';
