<?php
/**
 * Hash de los datos de entrada de un cierre (cabecera + días). Lo usan el generador del snapshot y la prueba
 * de caracterización: si los datos cambiaron desde la fotografía, ese cierre ya no es comparable y se saltea.
 */
function hash_entrada(array $cierre, array $detalles): string
{
    $entrada = [
        $cierre['saldo_favor'], $cierre['descuento_creditos'], $cierre['valor_hora'], $cierre['porcentaje_comision'] ?? null,
        array_map(
            fn($d) => [$d['dia_semana'], $d['efectivo'], $d['transferencia'], $d['gasto_monto'], $d['hora_entrada'], $d['hora_salida']],
            $detalles
        ),
    ];
    return sha1(json_encode($entrada));
}
