<?php

declare(strict_types=1);

/**
 * Lectura de los datos de los reportes (necesita la base). Los cálculos viven en reportes.php.
 * Lo comparten las pantallas de reportes y la exportación a CSV, así los números nunca difieren entre una y otra.
 */

/**
 * Rango de fechas de inicio de los cierres que pueden tocar un mes: desde 7 días antes del día 1 (una semana que
 * empezó el mes anterior) hasta 6 días después del último día (por si algún cierre viejo quedó con otra fecha de inicio).
 *
 * @return array{0: string, 1: string}
 */
function rango_cierres_del_mes(int $anio, int $mes): array
{
    $primero = sprintf('%04d-%02d-01', $anio, $mes);
    $ultimo = fecha_objeto($primero)->modify('last day of this month')->format('Y-m-d');
    return [sumar_dias($primero, -7), sumar_dias($ultimo, 6)];
}

/**
 * Cobranzas vigentes que pueden tocar el mes, con sus días, listas para reportes.php.
 *
 * @return array<int, array<string, mixed>>
 */
function cargar_cobranzas_para_reporte(PDO $pdo, int $anio, int $mes, ?string $zona = null): array
{
    [$desde, $hasta] = rango_cierres_del_mes($anio, $mes);
    $sql = 'SELECT c.id, c.zona, c.fecha_inicio, c.porcentaje_comision, c.saldo_favor, c.descuento_creditos,
                   d.dia_semana, d.efectivo, d.transferencia, d.gasto_monto
              FROM cierres_semanales c
              LEFT JOIN detalles_diarios d ON d.cierre_id = c.id
             WHERE ' . sql_tipo($pdo, 'cobranza') . ' AND c.fecha_inicio BETWEEN ? AND ?'
        . ($zona !== null ? ' AND c.zona = ?' : '')
        . ' ORDER BY c.fecha_inicio, c.zona, c.id';
    $st = $pdo->prepare($sql);
    $st->execute($zona !== null ? [$desde, $hasta, $zona] : [$desde, $hasta]);

    $cierres = [];
    foreach ($st->fetchAll() as $fila) {
        $id = (int)$fila['id'];
        if (!isset($cierres[$id])) {
            $cierres[$id] = [
                'id' => $id, 'zona' => $fila['zona'], 'fecha_inicio' => $fila['fecha_inicio'],
                'porcentaje_comision' => $fila['porcentaje_comision'], 'saldo_favor' => $fila['saldo_favor'],
                'descuento_creditos' => $fila['descuento_creditos'], 'dias' => [],
            ];
        }
        if (!empty($fila['dia_semana'])) {
            $cierres[$id]['dias'][$fila['dia_semana']] = [
                'efectivo' => $fila['efectivo'], 'transferencia' => $fila['transferencia'], 'gasto_monto' => $fila['gasto_monto'],
            ];
        }
    }
    return array_values($cierres);
}

/**
 * Jornales vigentes que pueden tocar el mes, con los horarios de cada día, listos para reportes.php.
 *
 * @return array<int, array<string, mixed>>
 */
function cargar_jornales_para_reporte(PDO $pdo, int $anio, int $mes): array
{
    [$desde, $hasta] = rango_cierres_del_mes($anio, $mes);
    $cruza = esquema_version($pdo) >= 4 ? ', d.cruza_medianoche' : '';
    $st = $pdo->prepare(
        'SELECT c.id, c.zona, c.fecha_inicio, c.valor_hora, c.saldo_favor, c.descuento_creditos,
                d.dia_semana, d.hora_entrada, d.hora_salida' . $cruza . '
           FROM cierres_semanales c
           LEFT JOIN detalles_diarios d ON d.cierre_id = c.id
          WHERE ' . sql_tipo($pdo, 'jornal') . ' AND c.fecha_inicio BETWEEN ? AND ?
          ORDER BY c.fecha_inicio, c.zona, c.id'
    );
    $st->execute([$desde, $hasta]);

    $cierres = [];
    foreach ($st->fetchAll() as $fila) {
        $id = (int)$fila['id'];
        if (!isset($cierres[$id])) {
            $cierres[$id] = [
                'id' => $id, 'zona' => $fila['zona'], 'fecha_inicio' => $fila['fecha_inicio'], 'valor_hora' => $fila['valor_hora'],
                'saldo_favor' => $fila['saldo_favor'], 'descuento_creditos' => $fila['descuento_creditos'], 'detalles' => [],
            ];
        }
        if (!empty($fila['dia_semana'])) {
            $detalle = ['dia_semana' => $fila['dia_semana'], 'hora_entrada' => $fila['hora_entrada'], 'hora_salida' => $fila['hora_salida']];
            if ($cruza !== '') {
                $detalle['cruza_medianoche'] = $fila['cruza_medianoche'];
            }
            $cierres[$id]['detalles'][] = $detalle;
        }
    }
    return array_values($cierres);
}

/**
 * Recaudación (efectivo + transferencia) de las últimas semanas, terminando en la semana de $lunesFin.
 * Cada semana cuenta por su lunes, igual que el total del dashboard y de las fichas del historial.
 *
 * @return array<int, array{lunes: string, total: float, variacion: ?float, mejor: bool, sin_datos: bool}>
 */
function cargar_serie_semanal(PDO $pdo, string $lunesFin, int $semanas = 12): array
{
    $lunesFin = semana_lunes($lunesFin);
    $desde = sumar_dias($lunesFin, -7 * (max(1, $semanas) - 1));
    $st = $pdo->prepare(
        'SELECT DATE_SUB(c.fecha_inicio, INTERVAL WEEKDAY(c.fecha_inicio) DAY) AS lunes, SUM(d.efectivo + d.transferencia) AS total
           FROM cierres_semanales c
           JOIN detalles_diarios d ON d.cierre_id = c.id
          WHERE ' . sql_tipo($pdo, 'cobranza') . ' AND c.fecha_inicio BETWEEN ? AND ?
          GROUP BY lunes'
    );
    $st->execute([$desde, sumar_dias($lunesFin, 6)]);
    $porLunes = [];
    foreach ($st->fetchAll() as $fila) {
        $porLunes[(string)$fila['lunes']] = (float)$fila['total'];
    }
    return armar_serie_semanal($porLunes, $lunesFin, $semanas);
}

/**
 * Resumen de control de una semana de cobranzas para el dashboard: comisiones, neto a rendir, estado de las
 * rendiciones y zonas activas que todavía no tienen cierre. Usa la misma liquidación que el resto de las pantallas.
 *
 * @return array<string, mixed>
 */
function resumen_semana(PDO $pdo, string $lunes): array
{
    $lunes = semana_lunes($lunes);
    $zonaId = esquema_version($pdo) >= 4 ? 'c.zona_id,' : '';
    $st = $pdo->prepare(
        'SELECT c.id, c.zona, ' . $zonaId . ' c.porcentaje_comision, c.saldo_favor, c.descuento_creditos, c.version,
                d.dia_semana, d.efectivo, d.transferencia, d.gasto_monto
           FROM cierres_semanales c
           LEFT JOIN detalles_diarios d ON d.cierre_id = c.id
          WHERE ' . sql_tipo($pdo, 'cobranza') . ' AND c.fecha_inicio BETWEEN ? AND ?
          ORDER BY c.zona, c.id'
    );
    $st->execute([$lunes, sumar_dias($lunes, 6)]);

    $cierres = [];
    foreach ($st->fetchAll() as $fila) {
        $id = (int)$fila['id'];
        if (!isset($cierres[$id])) {
            $cierres[$id] = [
                'id' => $id, 'zona' => (string)$fila['zona'], 'zona_id' => isset($fila['zona_id']) ? (int)$fila['zona_id'] : null,
                'pct' => $fila['porcentaje_comision'], 'saldo' => $fila['saldo_favor'], 'desc' => $fila['descuento_creditos'],
                'version' => (int)$fila['version'], 'dias' => [],
            ];
        }
        if (!empty($fila['dia_semana'])) {
            $cierres[$id]['dias'][] = ['efectivo' => $fila['efectivo'], 'transferencia' => $fila['transferencia'], 'gasto_monto' => $fila['gasto_monto']];
        }
    }

    $rendiciones = [];
    $hayRendiciones = $cierres && migracion_aplicada($pdo, ESQUEMA_RENDICIONES);
    if ($hayRendiciones) {
        $marcas = implode(',', array_fill(0, count($cierres), '?'));
        $stR = $pdo->prepare('SELECT * FROM rendiciones WHERE cierre_id IN (' . $marcas . ')');
        $stR->execute(array_keys($cierres));
        foreach ($stR->fetchAll() as $r) {
            $rendiciones[(int)$r['cierre_id']] = $r;
        }
    }

    $resumen = ['cierres' => count($cierres), 'bruto' => 0.0, 'comision' => 0.0, 'neto_rendir' => 0.0, 'gastos' => 0.0,
                'rendiciones' => ['disponible' => migracion_aplicada($pdo, ESQUEMA_RENDICIONES), 'pendientes' => 0, 'faltante' => 0.0, 'conciliadas' => 0]];
    $conCierre = [];
    foreach ($cierres as $id => $c) {
        $liq = liquidar_cobranza($c['dias'], $c['saldo'], $c['desc'], $c['pct']);
        $resumen['bruto'] = redondear($resumen['bruto'] + $liq['bruto']);
        $resumen['comision'] = redondear($resumen['comision'] + $liq['comision']);
        $resumen['neto_rendir'] = redondear($resumen['neto_rendir'] + $liq['neto_rendir']);
        $resumen['gastos'] = redondear($resumen['gastos'] + $liq['gastos']);
        $conCierre[] = $c;

        if (!$resumen['rendiciones']['disponible']) {
            continue;
        }
        $r = $rendiciones[$id] ?? null;
        if ($r !== null && rendicion_conciliada_vigente($r['estado'], $r['version_cierre'], $c['version'])) {
            $resumen['rendiciones']['conciliadas']++;
            continue;
        }
        $resumen['rendiciones']['pendientes']++;
        if ($r !== null) {
            $dif = conciliar_rendicion($r['efectivo_rendido'], $r['transferencias_verificadas'], $liq['efectivo_a_rendir'], $liq['transferencia'])['diferencia'];
            if ($dif < 0) {
                $resumen['rendiciones']['faltante'] = redondear($resumen['rendiciones']['faltante'] - $dif);
            }
        }
    }

    $sinCierre = [];
    foreach (zonas_activas($pdo) as $zona) {
        $tiene = false;
        foreach ($conCierre as $c) {
            if (($zona['id'] !== null && $c['zona_id'] === $zona['id']) || strcasecmp($c['zona'], $zona['nombre']) === 0) {
                $tiene = true;
                break;
            }
        }
        if (!$tiene) {
            $sinCierre[] = $zona['nombre'];
        }
    }
    $resumen['zonas_sin_cierre'] = $sinCierre;
    return $resumen;
}

/** Mes (1 a 12) y año (2000 a 2100) pedidos; si no son válidos, el actual. @param mixed $mes @param mixed $anio @return array{0: int, 1: int} */
function periodo_de_reporte($mes, $anio): array
{
    $m = filter_var($mes, FILTER_VALIDATE_INT);
    $a = filter_var($anio, FILTER_VALIDATE_INT);
    $m = ($m === false || $m < 1 || $m > 12) ? (int)date('n') : $m;
    $a = ($a === false || $a < 2000 || $a > 2100) ? (int)date('Y') : $a;
    return [$m, $a];
}

/**
 * Reporte mensual de cobranzas listo para mostrar o exportar. Los parámetros se validan contra valores permitidos:
 * la zona tiene que ser una de la lista (o 'todas') y el criterio 'semana' o 'fecha'.
 *
 * @param array<string, mixed> $get parámetros de la URL (mes, anio, zona, criterio)
 * @return array<string, mixed>
 */
function armar_reporte_cobranzas(PDO $pdo, array $get): array
{
    [$mes, $anio] = periodo_de_reporte($get['mes'] ?? null, $get['anio'] ?? null);
    $zonasLista = zonas_para_reporte($pdo);
    $zonaPedida = is_string($get['zona'] ?? null) ? $get['zona'] : 'todas';
    $zona = in_array($zonaPedida, $zonasLista, true) ? $zonaPedida : 'todas';
    $criterio = criterio_mes($get['criterio'] ?? 'semana');

    $cierres = cargar_cobranzas_para_reporte($pdo, $anio, $mes, $zona === 'todas' ? null : $zona);
    $esDetalle = $zona !== 'todas';
    return [
        'mes' => $mes,
        'anio' => $anio,
        'zona' => $zona,
        'criterio' => $criterio,
        'zonas_lista' => $zonasLista,
        'es_detalle' => $esDetalle,
        'titulo' => $esDetalle ? 'Reporte Detallado - ' . $zona : 'Consolidado General - Todas las Zonas',
        'desglose' => desglose_cobranzas_mes($cierres, $anio, $mes, $criterio, $esDetalle ? 'semana' : 'zona'),
        'comparacion' => comparar_criterios_mes($cierres, $anio, $mes),
    ];
}

/**
 * Reporte mensual de jornales por empleado, listo para mostrar o exportar.
 *
 * @param array<string, mixed> $get parámetros de la URL (mes, anio)
 * @return array<string, mixed>
 */
function armar_reporte_jornales(PDO $pdo, array $get): array
{
    [$mes, $anio] = periodo_de_reporte($get['mes'] ?? null, $get['anio'] ?? null);
    return [
        'mes' => $mes,
        'anio' => $anio,
        'desglose' => desglose_jornales_mes(cargar_jornales_para_reporte($pdo, $anio, $mes), $anio, $mes),
    ];
}
