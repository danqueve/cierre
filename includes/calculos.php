<?php
/**
 * Cálculos de negocio: funciones PURAS (sin base de datos, sin sesión, sin salida por pantalla).
 *
 * Es la única fuente de las fórmulas: ver_cierre.php, liquidar_horas.php, el historial y los reportes
 * calculan con estas funciones. Compatible con PHP 7.4 o superior.
 *
 * Criterios (docs/CRITERIOS_FINANCIEROS.md):
 *  - Los importes se redondean a centavos, mitad hacia arriba, con redondear().
 *    No se usa round() de PHP: PHP 8.4 cambió su criterio y el mismo monto podría dar un centavo
 *    distinto según la versión del servidor.
 *  - Se redondea cada concepto de cada cierre y los totales suman valores ya redondeados.
 *  - Siempre se cumple: a_cobrar + neto_rendir = bruto − gastos.
 */

/** Días de cobro y de trabajo, en orden de semana (de lunes a sábado). */
const DIAS = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO'];
const DIAS_LBL = ['LUNES' => 'Lunes', 'MARTES' => 'Martes', 'MIERCOLES' => 'Miércoles', 'JUEVES' => 'Jueves', 'VIERNES' => 'Viernes', 'SABADO' => 'Sábado'];
const DIAS_CORTO = ['LUNES' => 'Lu', 'MARTES' => 'Ma', 'MIERCOLES' => 'Mi', 'JUEVES' => 'Ju', 'VIERNES' => 'Vi', 'SABADO' => 'Sá'];

/** Porcentaje de comisión cuando el cierre no trae uno propio. */
const COMISION_DEFAULT = 6.0;
const MAX_MINUTOS_TURNO = 840;

// ═══════════════════════════════════════════════════════
//  DINERO
// ═══════════════════════════════════════════════════════

/**
 * Redondea a centavos, mitad hacia arriba (lejos del cero), igual en todas las versiones de PHP.
 * El 1e-7 de centavo absorbe el error binario de los flotantes (74.055 se guarda como 74.0549999…).
 * Acepta números, textos numéricos ("1234.50", como los devuelve la base) y null (= 0).
 */
function redondear($valor): float
{
    $v = (float)($valor ?? 0);
    $centavos = floor(abs($v) * 100 + 0.5 + 1e-7);
    $r = $centavos / 100;
    return ($v < 0 && $centavos > 0) ? -$r : $r;
}

// ═══════════════════════════════════════════════════════
//  FECHAS (semanas de lunes a domingo)
// ═══════════════════════════════════════════════════════

/** true si es una fecha real en formato AAAA-MM-DD. */
function fecha_valida(string $fecha): bool
{
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $fecha, new DateTimeZone('UTC'));
    return $d !== false && $d->format('Y-m-d') === $fecha;
}

/** Fecha como objeto (en UTC, para que ningún horario de verano mueva los días). Lanza excepción si no es válida. */
function fecha_objeto(string $fecha): DateTimeImmutable
{
    if (!fecha_valida($fecha)) {
        throw new InvalidArgumentException('Fecha inválida: ' . $fecha);
    }
    return new DateTimeImmutable($fecha, new DateTimeZone('UTC'));
}

/** Suma (o resta, con negativos) días a una fecha AAAA-MM-DD. */
function sumar_dias(string $fecha, int $dias): string
{
    return fecha_objeto($fecha)->modify(sprintf('%+d days', $dias))->format('Y-m-d');
}

/** Lunes de la semana de una fecha. El domingo pertenece a la semana que termina ese día. */
function semana_lunes(string $fecha): string
{
    $d = fecha_objeto($fecha);
    return $d->modify('-' . ((int)$d->format('N') - 1) . ' days')->format('Y-m-d');
}

/** Fecha de un día ('LUNES'…'SABADO') de la semana de $lunes (acepta cualquier fecha de esa semana). */
function fecha_de_dia(string $lunes, string $dia): string
{
    $pos = array_search($dia, DIAS, true);
    if ($pos === false) {
        throw new InvalidArgumentException('Día inválido: ' . $dia);
    }
    return sumar_dias(semana_lunes($lunes), (int)$pos);
}

/** Día de la semana de una fecha ('LUNES'…'SABADO'), o null si es domingo (no se cobra ni se trabaja). */
function dia_de_fecha(string $fecha): ?string
{
    $n = (int)fecha_objeto($fecha)->format('N');   // 1 = lunes … 7 = domingo
    return $n === 7 ? null : DIAS[$n - 1];
}

// ═══════════════════════════════════════════════════════
//  TIPO DE CIERRE
// ═══════════════════════════════════════════════════════

/**
 * 'cobranza' o 'jornal' de una fila de cierres_semanales. Usa la columna tipo (migración 004);
 * si la fila todavía no la trae, se deduce de valor_hora (> 0 = jornal), como se hizo siempre.
 */
function tipo_de_cierre(array $cierre): string
{
    if (isset($cierre['tipo']) && $cierre['tipo'] !== '') {
        return $cierre['tipo'] === 'jornal' ? 'jornal' : 'cobranza';
    }
    return ((float)($cierre['valor_hora'] ?? 0)) > 0 ? 'jornal' : 'cobranza';
}

// ═══════════════════════════════════════════════════════
//  COBRANZAS
// ═══════════════════════════════════════════════════════

/** A cobrar por el cobrador: comisión + saldo a favor − (gastos + descuento de créditos). */
function a_cobrar($comision, $saldoFavor, $gastos, $descuentoCreditos): float
{
    return redondear(($comision + $saldoFavor) - ($gastos + $descuentoCreditos));
}

/** Neto a rendir a la empresa: bruto − (comisión + saldo a favor) + retención de créditos. */
function neto_rendir($bruto, $comision, $saldoFavor, $descuentoCreditos): float
{
    return redondear($bruto - ($comision + $saldoFavor) + $descuentoCreditos);
}

/**
 * Liquidación de una semana de cobranza.
 *
 * @param array $dias  filas de detalles_diarios (o parecidas) con 'efectivo', 'transferencia' y 'gasto_monto'
 * @param mixed $pct   porcentaje de comisión (null = COMISION_DEFAULT)
 * @return array efectivo, transferencia, bruto, gastos, pct, comision, saldo_favor, descuento,
 *               a_cobrar, neto_rendir y efectivo_a_rendir (efectivo que tiene que entregar el cobrador:
 *               negativo = la empresa le debe al cobrador, porque las transferencias ya cubren lo suyo)
 */
function liquidar_cobranza(array $dias, $saldoFavor = 0, $descuentoCreditos = 0, $pct = COMISION_DEFAULT): array
{
    $ef = $tr = $gm = 0.0;
    foreach ($dias as $d) {
        $ef += (float)($d['efectivo'] ?? 0);
        $tr += (float)($d['transferencia'] ?? 0);
        $gm += (float)($d['gasto_monto'] ?? 0);
    }
    $ef = redondear($ef);
    $tr = redondear($tr);
    $gm = redondear($gm);
    $saldo = redondear($saldoFavor);
    $desc  = redondear($descuentoCreditos);
    $pct   = (float)($pct ?? COMISION_DEFAULT);

    $bruto    = redondear($ef + $tr);
    $comision = redondear($bruto * $pct / 100);

    return [
        'efectivo'          => $ef,
        'transferencia'     => $tr,
        'bruto'             => $bruto,
        'gastos'            => $gm,
        'pct'               => $pct,
        'comision'          => $comision,
        'saldo_favor'       => $saldo,
        'descuento'         => $desc,
        'a_cobrar'          => a_cobrar($comision, $saldo, $gm, $desc),
        'neto_rendir'       => neto_rendir($bruto, $comision, $saldo, $desc),
        'efectivo_a_rendir' => redondear($ef - $comision - $saldo + $desc),
    ];
}

// ═══════════════════════════════════════════════════════
//  JORNALES
// ═══════════════════════════════════════════════════════

/** 'HH:MM' o 'HH:MM:SS' -> minutos desde las 00:00, o null si no es una hora válida. */
function hora_a_minutos($hora): ?int
{
    if (!is_string($hora) || !preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', trim($hora), $m)) {
        return null;
    }
    return (int)$m[1] * 60 + (int)$m[2];
}

/**
 * Minutos trabajados en un turno.
 *  - Sin entrada ni salida: 0.
 *  - Solo una de las dos, o una hora inválida: null (turno incompleto).
 *  - Salida posterior a la entrada: la diferencia.
 *  - Salida anterior a la entrada: solo es válida si el turno cruza la medianoche (se suman 24 h);
 *    si no, null (casi seguro es un error de carga).
 *  - Salida igual a la entrada: 0.
 */
function minutos_turno($entrada, $salida, bool $cruzaMedianoche = false): ?int
{
    $sinEntrada = ($entrada === null || trim((string)$entrada) === '');
    $sinSalida  = ($salida === null || trim((string)$salida) === '');
    if ($sinEntrada && $sinSalida) {
        return 0;
    }
    if ($sinEntrada || $sinSalida) {
        return null;
    }
    $e = hora_a_minutos($entrada);
    $s = hora_a_minutos($salida);
    if ($e === null || $s === null) {
        return null;
    }
    if ($s >= $e) {
        return $s - $e;
    }
    return $cruzaMedianoche ? $s + 1440 - $e : null;
}

/**
 * Convierte filas de detalles_diarios en turnos para liquidar_jornal().
 * Mientras la base no tenga la columna cruza_medianoche (migración 004), una salida anterior a la
 * entrada se toma como turno nocturno: es lo que siempre hicieron las liquidaciones.
 */
function turnos_desde_detalles(array $detalles): array
{
    $turnos = [];
    foreach ($detalles as $d) {
        $turnos[] = [
            'entrada' => $d['hora_entrada'] ?? null,
            'salida'  => $d['hora_salida'] ?? null,
            'cruza'   => array_key_exists('cruza_medianoche', $d) ? !empty($d['cruza_medianoche']) : true,
        ];
    }
    return $turnos;
}

/**
 * Liquidación de una semana de jornales.
 *
 * @param array $turnos  lista de ['entrada' => 'HH:MM', 'salida' => 'HH:MM', 'cruza' => bool]
 * @return array minutos, horas_decimal, valor_hora, subtotal (horas × valor), extras, descuento,
 *               total (a pagar) y turnos_invalidos (cantidad de turnos incompletos o inválidos, que no suman horas)
 */
function liquidar_jornal(array $turnos, $valorHora, $extras = 0, $descuento = 0): array
{
    $minutos = 0;
    $invalidos = 0;
    foreach ($turnos as $t) {
        $m = minutos_turno($t['entrada'] ?? null, $t['salida'] ?? null, !empty($t['cruza']));
        if ($m === null) {
            $invalidos++;
            continue;
        }
        $minutos += $m;
    }
    $vh       = redondear($valorHora);
    $extras   = redondear($extras);
    $desc     = redondear($descuento);
    $subtotal = redondear(($minutos / 60) * $vh);

    return [
        'minutos'          => $minutos,
        'horas_decimal'    => (float)($minutos / 60),
        'valor_hora'       => $vh,
        'subtotal'         => $subtotal,
        'extras'           => $extras,
        'descuento'        => $desc,
        'total'            => redondear($subtotal + $extras - $desc),
        'turnos_invalidos' => $invalidos,
    ];
}

/**
 * Reparte la comisión de una cobranza entre sus días sin perder ni agregar centavos.
 * Recibe filas con bruto/efectivo/transferencia o abrevia con [dia => importe].
 */
function repartir_comision_por_dia(array $dias, $pct = COMISION_DEFAULT): array
{
    $importes = [];
    $brutoTotal = 0.0;
    foreach ($dias as $clave => $fila) {
        $dia = is_string($clave) && in_array($clave, DIAS, true) ? $clave : (string)($fila['dia_semana'] ?? '');
        if (!in_array($dia, DIAS, true)) {
            continue;
        }
        $importe = is_array($fila)
            ? (isset($fila['bruto']) ? (float)$fila['bruto'] : (float)($fila['efectivo'] ?? 0) + (float)($fila['transferencia'] ?? 0))
            : (float)$fila;
        $importe = redondear($importe);
        $importes[$dia] = $importe;
        $brutoTotal = redondear($brutoTotal + $importe);
    }
    $comisionTotal = redondear($brutoTotal * (float)($pct ?? COMISION_DEFAULT) / 100);
    $resultado = array_fill_keys(DIAS, 0.0);
    $repartido = 0.0;
    $ultimo = null;
    foreach ($importes as $dia => $importe) {
        $ultimo = $dia;
        $comision = $brutoTotal > 0
            ? redondear($comisionTotal * $importe / $brutoTotal)
            : 0.0;
        $resultado[$dia] = $comision;
        $repartido = redondear($repartido + $comision);
    }
    if ($ultimo !== null) {
        $resultado[$ultimo] = redondear($resultado[$ultimo] + $comisionTotal - $repartido);
    }
    return $resultado;
}

/** Combina una fila diaria existente con una nueva: reemplazar o sumar. */
function combinar_dia(?array $existente, array $nuevo, string $modo = 'reemplazar'): array
{
    if (!in_array($modo, ['reemplazar', 'sumar'], true)) {
        throw new InvalidArgumentException('Modo de combinación inválido: ' . $modo);
    }
    $campo = static function (array $fila, string $nombre): float {
        return redondear($fila[$nombre] ?? 0);
    };
    $existente = $existente ?: [];
    if ($modo !== 'sumar') {
        return [
            'efectivo' => $campo($nuevo, 'efectivo'),
            'transferencia' => $campo($nuevo, 'transferencia'),
            'gasto_monto' => $campo($nuevo, 'gasto_monto'),
            'gasto_concepto' => $nuevo['gasto_concepto'] ?? null,
        ];
    }
    $conceptos = array_values(array_unique(array_filter([
        trim((string)($existente['gasto_concepto'] ?? '')),
        trim((string)($nuevo['gasto_concepto'] ?? '')),
    ], 'strlen')));
    return [
        'efectivo' => redondear($campo($existente, 'efectivo') + $campo($nuevo, 'efectivo')),
        'transferencia' => redondear($campo($existente, 'transferencia') + $campo($nuevo, 'transferencia')),
        'gasto_monto' => redondear($campo($existente, 'gasto_monto') + $campo($nuevo, 'gasto_monto')),
        'gasto_concepto' => $conceptos ? mb_substr(implode(' / ', $conceptos), 0, 255) : null,
    ];
}

/**
 * Totales mensuales con los dos criterios financieros acordados.
 * Por semana usa el lunes; por fecha de cobro usa cada día y lleva saldo/descuento al sábado.
 */
function totales_mes(array $cierres, int $mes, int $anio): array
{
    $porSemana = 0.0;
    $porFecha = 0.0;
    $prefijo = sprintf('%04d-%02d', $anio, $mes);
    foreach ($cierres as $cierre) {
        $lunes = semana_lunes((string)($cierre['fecha_inicio'] ?? $cierre['lunes'] ?? ''));
        $importeSemana = redondear($cierre['total'] ?? $cierre['bruto'] ?? 0);
        if (substr($lunes, 0, 7) === $prefijo) {
            $porSemana = redondear($porSemana + $importeSemana);
        }
        $dias = $cierre['dias'] ?? [];
        foreach ($dias as $dia => $fila) {
            $nombreDia = is_string($dia) ? $dia : ($fila['dia_semana'] ?? '');
            if (!in_array($nombreDia, DIAS, true)) {
                continue;
            }
            $fecha = fecha_de_dia($lunes, $nombreDia);
            $importeDia = redondear(is_array($fila)
                ? (float)($fila['efectivo'] ?? 0) + (float)($fila['transferencia'] ?? 0)
                : (float)$fila);
            if (substr($fecha, 0, 7) === $prefijo) {
                $porFecha = redondear($porFecha + $importeDia);
            }
        }
        $saldo = redondear($cierre['saldo_favor'] ?? $cierre['saldo'] ?? 0);
        $descuento = redondear($cierre['descuento_creditos'] ?? $cierre['descuento'] ?? 0);
        $fechaSabado = fecha_de_dia($lunes, 'SABADO');
        if (substr($fechaSabado, 0, 7) === $prefijo) {
            $porFecha = redondear($porFecha + $saldo - $descuento);
        }
    }
    return ['por_semana' => $porSemana, 'por_fecha_cobro' => $porFecha];
}

/** KPIs por semana: suma todas las zonas, mejor semana y promedio entre semanas con datos. */
function kpis_periodo(array $totalesPorSemana): array
{
    $totales = [];
    foreach ($totalesPorSemana as $total) {
        $totales[] = redondear(is_array($total) ? ($total['total'] ?? 0) : $total);
    }
    $totales = array_values(array_filter($totales, static fn($v) => $v != 0.0));
    $suma = redondear(array_sum($totales));
    return [
        'total' => $suma,
        'semanas' => count($totales),
        'mejor' => $totales ? redondear(max($totales)) : 0.0,
        'promedio' => $totales ? redondear($suma / count($totales)) : 0.0,
    ];
}

/** Resultado de conciliación de efectivo y transferencias. */
function conciliar_rendicion($efectivoRendido, $transferenciasVerificadas, $esperadoEfectivo, $esperadoTransferencias): array
{
    $efectivo = redondear($efectivoRendido);
    $transferencias = redondear($transferenciasVerificadas);
    $esperadoEf = redondear($esperadoEfectivo);
    $esperadoTr = redondear($esperadoTransferencias);
    $efectivoAEntregar = max(0.0, $esperadoEf);
    $empresaDebe = max(0.0, -$esperadoEf);
    $diferencia = redondear(($efectivo - $efectivoAEntregar) + ($transferencias - $esperadoTr));
    return [
        'efectivo_rendido' => $efectivo,
        'transferencias_verificadas' => $transferencias,
        'esperado_efectivo' => $esperadoEf,
        'efectivo_a_entregar' => $efectivoAEntregar,
        'empresa_debe' => $empresaDebe,
        'esperado_transferencias' => $esperadoTr,
        'diferencia' => $diferencia,
        'estado' => $diferencia < 0
            ? 'faltante'
            : ($diferencia > 0 ? 'sobrante' : ($empresaDebe > 0 ? 'empresa_debe' : 'conciliada')),
    ];
}
