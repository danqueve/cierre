<?php

declare(strict_types=1);

/**
 * Reportes mensuales. Funciones puras (sin base de datos ni sesión), como calculos.php.
 *
 * Hay dos criterios para decidir en qué mes cuenta cada importe de una cobranza:
 *   'semana'  el cierre entero cuenta en el mes de su lunes (así se lee el historial por semanas);
 *   'fecha'   cada día cuenta en el mes de su fecha real de cobro, y el saldo a favor y el descuento de créditos,
 *             que son de la semana, cuentan en el mes de su sábado (el último día de la semana).
 * Cuando la semana empieza y termina en el mismo mes los dos criterios dan exactamente lo mismo: solo difieren en
 * las semanas compartidas entre dos meses. Los jornales se pagan por semana, así que solo usan el criterio 'semana'.
 */

const MESES_ES = [
    1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril', 5 => 'Mayo', 6 => 'Junio',
    7 => 'Julio', 8 => 'Agosto', 9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
];

/** Criterio válido ('semana' o 'fecha'); cualquier otro valor cae en 'semana'. @param mixed $valor */
function criterio_mes($valor): string
{
    return $valor === 'fecha' ? 'fecha' : 'semana';
}

/** 'AAAA-MM' de una fecha AAAA-MM-DD. */
function clave_mes(string $fecha): string
{
    return substr($fecha, 0, 7);
}

/** Nombre del mes de una clave 'AAAA-MM' ('2026-11' → 'Noviembre'). */
function nombre_mes_de_clave(string $clave): string
{
    return MESES_ES[(int)substr($clave, 5, 2)] ?? $clave;
}

/** Importes de una cobranza, todos en cero. @return array<string, float> */
function importes_en_cero(): array
{
    return [
        'efectivo' => 0.0, 'transferencia' => 0.0, 'bruto' => 0.0, 'comision' => 0.0,
        'gastos' => 0.0, 'saldo' => 0.0, 'descuento' => 0.0, 'neto' => 0.0,
    ];
}

/**
 * Días de un cierre normalizados a [DIA => [efectivo, transferencia, gasto_monto]], redondeados a centavos.
 * Acepta 'dias' con el nombre del día como clave o como lista de filas con 'dia_semana'.
 */
function dias_de_cobranza(array $cierre): array
{
    $dias = [];
    foreach (($cierre['dias'] ?? []) as $clave => $fila) {
        $dia = is_string($clave) && in_array($clave, DIAS, true) ? $clave : (string)($fila['dia_semana'] ?? '');
        if (!in_array($dia, DIAS, true) || !is_array($fila)) {
            continue;
        }
        $dias[$dia] = [
            'efectivo' => redondear($fila['efectivo'] ?? 0),
            'transferencia' => redondear($fila['transferencia'] ?? 0),
            'gasto_monto' => redondear($fila['gasto_monto'] ?? 0),
        ];
    }
    return $dias;
}

/**
 * Reparte una cobranza entre los meses que toca según el criterio. La comisión de cada día es su parte de la comisión
 * de la semana (repartida sin perder centavos), así que la suma de los meses da siempre el mismo neto que la liquidación.
 *
 * @param array $cierre 'fecha_inicio', 'porcentaje_comision', 'saldo_favor', 'descuento_creditos' y 'dias'
 * @return array<string, array<string, float>> 'AAAA-MM' => efectivo, transferencia, bruto, comision, gastos, saldo, descuento y neto
 */
function repartir_cobranza_por_mes(array $cierre, string $criterio = 'semana'): array
{
    $lunes = semana_lunes((string)($cierre['fecha_inicio'] ?? ''));
    $dias = dias_de_cobranza($cierre);
    $saldo = redondear($cierre['saldo_favor'] ?? 0);
    $descuento = redondear($cierre['descuento_creditos'] ?? 0);
    $pct = $cierre['porcentaje_comision'] ?? COMISION_DEFAULT;

    if (criterio_mes($criterio) === 'semana') {
        $liq = liquidar_cobranza($dias, $saldo, $descuento, $pct);
        return [clave_mes($lunes) => [
            'efectivo' => $liq['efectivo'], 'transferencia' => $liq['transferencia'], 'bruto' => $liq['bruto'],
            'comision' => $liq['comision'], 'gastos' => $liq['gastos'], 'saldo' => $liq['saldo_favor'],
            'descuento' => $liq['descuento'], 'neto' => $liq['neto_rendir'],
        ]];
    }

    $comisiones = repartir_comision_por_dia($dias, $pct);
    $partes = [];
    foreach ($dias as $dia => $fila) {
        $mes = clave_mes(fecha_de_dia($lunes, $dia));
        $p = $partes[$mes] ?? importes_en_cero();
        $p['efectivo'] = redondear($p['efectivo'] + $fila['efectivo']);
        $p['transferencia'] = redondear($p['transferencia'] + $fila['transferencia']);
        $p['gastos'] = redondear($p['gastos'] + $fila['gasto_monto']);
        $p['comision'] = redondear($p['comision'] + ($comisiones[$dia] ?? 0.0));
        $partes[$mes] = $p;
    }
    if ($saldo != 0.0 || $descuento != 0.0) {
        $mesAjustes = clave_mes(fecha_de_dia($lunes, 'SABADO'));
        $p = $partes[$mesAjustes] ?? importes_en_cero();
        $p['saldo'] = redondear($p['saldo'] + $saldo);
        $p['descuento'] = redondear($p['descuento'] + $descuento);
        $partes[$mesAjustes] = $p;
    }
    foreach ($partes as $mes => $p) {
        $p['bruto'] = redondear($p['efectivo'] + $p['transferencia']);
        $p['neto'] = neto_rendir($p['bruto'], $p['comision'], $p['saldo'], $p['descuento']);
        $partes[$mes] = $p;
    }
    ksort($partes);
    return $partes;
}

/**
 * Desglose de un mes: una fila por zona (o por semana, para el detalle de una zona) y los totales.
 *
 * @param array  $cierres cobranzas con 'zona' y lo que pide repartir_cobranza_por_mes()
 * @param string $agrupar 'zona' o 'semana'
 * @return array{criterio: string, mes: string, filas: array<int, array<string, mixed>>, totales: array<string, mixed>}
 */
function desglose_cobranzas_mes(array $cierres, int $anio, int $mes, string $criterio = 'semana', string $agrupar = 'zona'): array
{
    $criterio = criterio_mes($criterio);
    $mesClave = sprintf('%04d-%02d', $anio, $mes);
    $filas = [];
    foreach ($cierres as $cierre) {
        $partes = repartir_cobranza_por_mes($cierre, $criterio);
        if (!isset($partes[$mesClave])) {
            continue;
        }
        $lunes = semana_lunes((string)$cierre['fecha_inicio']);
        $clave = $agrupar === 'semana' ? $lunes : (string)($cierre['zona'] ?? '');
        if (!isset($filas[$clave])) {
            $filas[$clave] = ['clave' => $clave, 'cierres' => 0, 'compartida_con' => null] + importes_en_cero();
        }
        $filas[$clave]['cierres']++;
        foreach (array_keys(importes_en_cero()) as $campo) {
            $filas[$clave][$campo] = redondear($filas[$clave][$campo] + $partes[$mesClave][$campo]);
        }
        if ($agrupar === 'semana') {
            $mesLunes = clave_mes($lunes);
            $mesSabado = clave_mes(fecha_de_dia($lunes, 'SABADO'));
            if ($mesLunes !== $mesSabado) {
                $filas[$clave]['compartida_con'] = $mesClave === $mesLunes ? $mesSabado : $mesLunes;
            }
        }
    }
    if ($agrupar === 'semana') {
        ksort($filas);
    } else {
        uasort($filas, static function (array $a, array $b): int {
            return strcasecmp((string)$a['clave'], (string)$b['clave']);
        });
    }

    $totales = ['cierres' => 0] + importes_en_cero();
    foreach ($filas as $fila) {
        $totales['cierres'] += $fila['cierres'];
        foreach (array_keys(importes_en_cero()) as $campo) {
            $totales[$campo] = redondear($totales[$campo] + $fila[$campo]);
        }
    }
    return ['criterio' => $criterio, 'mes' => $mesClave, 'filas' => array_values($filas), 'totales' => $totales];
}

/**
 * Semanas compartidas entre dos meses cuyo importe en este mes cambia según el criterio. Son las que explican por qué
 * los dos totales no coinciden.
 *
 * @return array<int, array<string, mixed>> lunes, mes_lunes, mes_sabado, bruto_semana, en_este_mes_por_semana, en_este_mes_por_fecha
 */
function semanas_compartidas(array $cierres, int $anio, int $mes): array
{
    $mesClave = sprintf('%04d-%02d', $anio, $mes);
    $semanas = [];
    foreach ($cierres as $cierre) {
        $lunes = semana_lunes((string)$cierre['fecha_inicio']);
        $mesLunes = clave_mes($lunes);
        $mesSabado = clave_mes(fecha_de_dia($lunes, 'SABADO'));
        if ($mesLunes === $mesSabado || ($mesClave !== $mesLunes && $mesClave !== $mesSabado)) {
            continue;
        }
        $porSemana = repartir_cobranza_por_mes($cierre, 'semana');
        $porFecha = repartir_cobranza_por_mes($cierre, 'fecha');
        $s = $porSemana[$mesClave] ?? importes_en_cero();
        $f = $porFecha[$mesClave] ?? importes_en_cero();
        if ($s['bruto'] === $f['bruto'] && $s['neto'] === $f['neto']) {
            continue;
        }
        $semana = $semanas[$lunes] ?? [
            'lunes' => $lunes, 'mes_lunes' => $mesLunes, 'mes_sabado' => $mesSabado,
            'bruto_semana' => 0.0, 'en_este_mes_por_semana' => 0.0, 'en_este_mes_por_fecha' => 0.0,
        ];
        $semana['bruto_semana'] = redondear($semana['bruto_semana'] + $porSemana[$mesLunes]['bruto']);
        $semana['en_este_mes_por_semana'] = redondear($semana['en_este_mes_por_semana'] + $s['bruto']);
        $semana['en_este_mes_por_fecha'] = redondear($semana['en_este_mes_por_fecha'] + $f['bruto']);
        $semanas[$lunes] = $semana;
    }
    ksort($semanas);
    return array_values($semanas);
}

/**
 * Total bruto (efectivo + transferencia) de un mes con cada criterio. Los dos miden lo mismo y solo difieren en las
 * semanas compartidas entre dos meses. Para el desglose completo: desglose_cobranzas_mes() o comparar_criterios_mes().
 *
 * @return array{por_semana: float, por_fecha_cobro: float}
 */
function totales_mes(array $cierres, int $mes, int $anio): array
{
    return [
        'por_semana' => desglose_cobranzas_mes($cierres, $anio, $mes, 'semana')['totales']['bruto'],
        'por_fecha_cobro' => desglose_cobranzas_mes($cierres, $anio, $mes, 'fecha')['totales']['bruto'],
    ];
}

/**
 * Los dos criterios lado a lado para un mismo mes, con la diferencia y las semanas que la explican.
 *
 * @return array{semana: array<string, mixed>, fecha: array<string, mixed>, diferencia_bruto: float, diferencia_neto: float, compartidas: array<int, array<string, mixed>>}
 */
function comparar_criterios_mes(array $cierres, int $anio, int $mes): array
{
    $semana = desglose_cobranzas_mes($cierres, $anio, $mes, 'semana')['totales'];
    $fecha = desglose_cobranzas_mes($cierres, $anio, $mes, 'fecha')['totales'];
    return [
        'semana' => $semana,
        'fecha' => $fecha,
        'diferencia_bruto' => redondear($fecha['bruto'] - $semana['bruto']),
        'diferencia_neto' => redondear($fecha['neto'] - $semana['neto']),
        'compartidas' => semanas_compartidas($cierres, $anio, $mes),
    ];
}

/**
 * Serie de los últimos totales semanales, terminando en la semana de $lunesFin: un punto por semana (0 si no hubo
 * cobros), con la variación contra la semana anterior y la marca de la mejor semana.
 *
 * @param array<string, mixed> $porLunes 'AAAA-MM-DD' (lunes) => total de esa semana
 * @return array<int, array{lunes: string, total: float, variacion: ?float, mejor: bool, sin_datos: bool}> de la más vieja a la más nueva
 */
function armar_serie_semanal(array $porLunes, string $lunesFin, int $semanas = 12): array
{
    $lunesFin = semana_lunes($lunesFin);
    $serie = [];
    $mayor = 0.0;
    for ($i = max(1, $semanas) - 1; $i >= 0; $i--) {
        $lunes = sumar_dias($lunesFin, -7 * $i);
        $total = redondear($porLunes[$lunes] ?? 0);
        $serie[] = ['lunes' => $lunes, 'total' => $total, 'variacion' => null, 'mejor' => false, 'sin_datos' => $total == 0.0];
        $mayor = max($mayor, $total);
    }
    foreach ($serie as $i => $punto) {
        if ($i > 0 && $serie[$i - 1]['total'] > 0.0) {
            $serie[$i]['variacion'] = round(($punto['total'] - $serie[$i - 1]['total']) / $serie[$i - 1]['total'] * 100, 1);
        }
        $serie[$i]['mejor'] = $mayor > 0.0 && $punto['total'] === $mayor;
    }
    return $serie;
}

/**
 * Jornales de un mes por empleado. Cada recibo semanal cuenta en el mes de su lunes (se pagan por semana).
 *
 * @param array $cierres jornales con 'zona' (nombre del empleado), 'fecha_inicio', 'valor_hora', 'saldo_favor',
 *                       'descuento_creditos' y 'detalles' (filas con hora_entrada, hora_salida y cruza_medianoche)
 * @return array{mes: string, filas: array<int, array<string, mixed>>, totales: array<string, mixed>}
 */
function desglose_jornales_mes(array $cierres, int $anio, int $mes): array
{
    $mesClave = sprintf('%04d-%02d', $anio, $mes);
    $campos = ['subtotal' => 0.0, 'extras' => 0.0, 'descuento' => 0.0, 'total' => 0.0];
    $filas = [];
    foreach ($cierres as $cierre) {
        $lunes = semana_lunes((string)$cierre['fecha_inicio']);
        if (clave_mes($lunes) !== $mesClave) {
            continue;
        }
        $liq = liquidar_jornal(
            turnos_desde_detalles($cierre['detalles'] ?? []),
            $cierre['valor_hora'] ?? 0,
            $cierre['saldo_favor'] ?? 0,
            $cierre['descuento_creditos'] ?? 0
        );
        $nombre = (string)($cierre['zona'] ?? '');
        if (!isset($filas[$nombre])) {
            $filas[$nombre] = ['clave' => $nombre, 'semanas' => 0, 'minutos' => 0, 'turnos_invalidos' => 0] + $campos;
        }
        $filas[$nombre]['semanas']++;
        $filas[$nombre]['minutos'] += $liq['minutos'];
        $filas[$nombre]['turnos_invalidos'] += $liq['turnos_invalidos'];
        foreach (array_keys($campos) as $campo) {
            $filas[$nombre][$campo] = redondear($filas[$nombre][$campo] + $liq[$campo]);
        }
    }
    uasort($filas, static function (array $a, array $b): int {
        return strcasecmp((string)$a['clave'], (string)$b['clave']);
    });

    $totales = ['semanas' => 0, 'minutos' => 0, 'turnos_invalidos' => 0] + $campos;
    foreach ($filas as $fila) {
        $totales['semanas'] += $fila['semanas'];
        $totales['minutos'] += $fila['minutos'];
        $totales['turnos_invalidos'] += $fila['turnos_invalidos'];
        foreach (array_keys($campos) as $campo) {
            $totales[$campo] = redondear($totales[$campo] + $fila[$campo]);
        }
    }
    return ['mes' => $mesClave, 'filas' => array_values($filas), 'totales' => $totales];
}
