<?php
require __DIR__ . '/includes/db.php';
requiere_permiso('liquidaciones.ver');

// Un registro por día de cada cierre (el calendario agrupa y totaliza en PHP).
// Solo cobranzas vigentes: los jornales tienen su propio historial (el criterio vive en sql_tipo()).
$sql = "
    SELECT
        c.id, c.zona, c.fecha_inicio, c.saldo_favor, c.descuento_creditos, c.valor_hora, c.porcentaje_comision, c.version,
        d.dia_semana, d.efectivo, d.transferencia, d.gasto_monto, d.hora_entrada, d.hora_salida
    FROM cierres_semanales c
    LEFT JOIN detalles_diarios d ON c.id = d.cierre_id
    WHERE " . sql_tipo($pdo, 'cobranza') . "
    ORDER BY c.fecha_inicio DESC, c.id
";
$rows = $pdo->query($sql)->fetchAll();

$tipo = 'cob';
require __DIR__ . '/includes/historial_cal.php';
