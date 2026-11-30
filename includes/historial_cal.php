<?php
/**
 * Historial en formato calendario (compartido por historial.php y historial_horas.php).
 *
 * Variables esperadas (las define la página que incluye este archivo):
 *   $tipo  'cob' | 'hor'
 *   $rows  filas de cierres_semanales LEFT JOIN detalles_diarios (una por día), con:
 *          id, zona, fecha_inicio, saldo_favor, descuento_creditos, valor_hora,
 *          dia_semana, efectivo, transferencia, gasto_monto, hora_entrada, hora_salida
 */
$es_cob = ($tipo === 'cob');
$es_admin_h = ($_SESSION['role'] ?? '') === 'admin';
$mostrar_anulados = $es_admin_h && ($_GET['anulados'] ?? '') === '1';
$cierres_anulados = [];
if ($mostrar_anulados) {
    $mesAnulados = filter_var($_GET['mes'] ?? date('n'), FILTER_VALIDATE_INT);
    $anioAnulados = filter_var($_GET['anio'] ?? date('Y'), FILTER_VALIDATE_INT);
    if ($mesAnulados === false || $mesAnulados < 1 || $mesAnulados > 12) {
        $mesAnulados = (int)date('n');
    }
    if ($anioAnulados === false || $anioAnulados < 2000 || $anioAnulados > 2100) {
        $anioAnulados = (int)date('Y');
    }
    $inicioMes = sprintf('%04d-%02d-01', $anioAnulados, $mesAnulados);
    $finMes = date('Y-m-d', strtotime('+1 month', strtotime($inicioMes)));
    $stAnulados = $pdo->prepare(
        'SELECT id, zona, fecha_inicio, anulado_en, motivo_anulacion, version
           FROM cierres_semanales
          WHERE tipo = ? AND vigente IS NULL AND fecha_inicio >= ? AND fecha_inicio < ?
          ORDER BY anulado_en DESC, id DESC'
    );
    $stAnulados->execute([$es_cob ? 'cobranza' : 'jornal', $inicioMes, $finMes]);
    $cierres_anulados = $stAnulados->fetchAll();
}

$meses_es = [1=>'Enero','Febrero','Marzo','Abril','Mayo','Junio','Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];

// ── 1. Agrupar filas por cierre y calcular con includes/calculos.php ─────
// 'semana' es el lunes real de la semana: un cierre cargado con otra fecha (por ejemplo, el viernes)
// igual se ubica en su semana, con sus días en las fechas correctas.
$items = [];
foreach ($rows as $r) {
    if (!fecha_valida((string)$r['fecha_inicio'])) {
        continue;   // fecha corrupta (p. ej. 0000-00-00): no se puede ubicar en el calendario
    }
    $id = $r['id'];
    if (!isset($items[$id])) {
        $items[$id] = [
            'id' => (int)$id, 'nombre' => $r['zona'], 'inicio' => $r['fecha_inicio'], 'semana' => semana_lunes($r['fecha_inicio']),
            'saldo' => $r['saldo_favor'], 'desc' => $r['descuento_creditos'], 'valor_hora' => $r['valor_hora'],
            'pct' => $r['porcentaje_comision'] ?? COMISION_DEFAULT,
            'version' => (int)($r['version'] ?? 0),
            'filas' => [],   // filas crudas de detalles_diarios, por día
        ];
    }
    if (!empty($r['dia_semana'])) {
        $items[$id]['filas'][$r['dia_semana']] = $r;
    }
}
foreach ($items as &$it) {
    $filas = array_values($it['filas']);

    // Importes por día (celdas del calendario y detalle del panel)
    $it['dias'] = [];
    foreach (DIAS as $dia) {
        $f = $it['filas'][$dia] ?? null;
        $turno = $f ? turnos_desde_detalles([$f])[0] : null;
        $it['dias'][$dia] = [
            'ef'  => $f ? redondear($f['efectivo']) : 0.0,
            'tr'  => $f ? redondear($f['transferencia']) : 0.0,
            'gm'  => $f ? redondear($f['gasto_monto']) : 0.0,
            'min' => $turno ? (minutos_turno($turno['entrada'], $turno['salida'], $turno['cruza']) ?? 0) : 0,
        ];
    }

    if ($es_cob) {
        $it['liq']    = liquidar_cobranza($filas, $it['saldo'], $it['desc'], $it['pct']);
        $it['total']  = $it['liq']['bruto'];
        $it['min']    = 0;
        $it['medida'] = $it['liq']['bruto'];     // valor usado para la intensidad de la vista Semanas
    } else {
        $it['liq']    = liquidar_jornal(turnos_desde_detalles($filas), $it['valor_hora'], $it['saldo'], $it['desc']);
        $it['total']  = $it['liq']['total'];     // total a pagar: horas x valor + extras - descuentos (igual que el recibo)
        $it['min']    = $it['liq']['minutos'];
        $it['medida'] = $it['liq']['minutos'];
    }
}
unset($it);

// ── 2. Mes seleccionado y vista ──────────────────────────────────────────
$mes  = isset($_GET['mes'])  ? (int)$_GET['mes']  : (int)date('n');
$anio = isset($_GET['anio']) ? (int)$_GET['anio'] : (int)date('Y');
if ($mes < 1 || $mes > 12) $mes = (int)date('n');
if ($anio < 2000 || $anio > 2100) $anio = (int)date('Y');
$vista = (($_GET['vista'] ?? 'mes') === 'semanas') ? 'semanas' : 'mes';

$primer_dia = mktime(0, 0, 0, $mes, 1, $anio);
$ultimo_dia = mktime(0, 0, 0, $mes, (int)date('t', $primer_dia), $anio);
$grid_ini   = strtotime('monday this week', $primer_dia);
$grid_fin   = strtotime('sunday this week', $ultimo_dia);
$hoy_str    = date('Y-m-d');
$mes_key    = sprintf('%04d-%02d', $anio, $mes);

// ── 3. Totales por fecha y cierres por semana ────────────────────────────
$por_fecha = [];     // 'Y-m-d' => medida del día (sumada)
$por_semana = [];    // lunes 'Y-m-d' => [id, ...]
foreach ($items as $id => $it) {
    $por_semana[$it['semana']][] = $id;
    foreach ($it['dias'] as $dia => $dd) {
        $f = fecha_de_dia($it['semana'], $dia);
        $v = $es_cob ? $dd['ef'] + $dd['tr'] : $dd['min'];
        $por_fecha[$f] = ($por_fecha[$f] ?? 0) + $v;
    }
}

// Máximo diario dentro del mes: escala de las torres del calendario
$max_fecha = 0;
foreach ($por_fecha as $f => $v) if (substr($f, 0, 7) === $mes_key && $v > $max_fecha) $max_fecha = $v;
$fmt_celda = fn($v) => $es_cob ? montoCorto($v) : formatHoras((int)$v);
$fmt_total = fn($v) => formatCurrency($v);

// ── 4. KPIs del mes ──────────────────────────────────────────────────────
// Dos criterios para el total: "por semana" suma los cierres cuyo lunes cae en el mes (las fichas) y "por fecha de cobro"
// suma los días cobrados en el mes (las celdas del calendario). Solo difieren en las semanas compartidas entre dos meses.
$del_mes = array_filter($items, fn($it) => substr($it['semana'], 0, 7) === $mes_key);
$n_mes   = count($del_mes);
$nombre_mes_txt = mb_strtolower($meses_es[$mes]);
if ($es_cob) {
    $semanas_mes = [];
    foreach ($del_mes as $it) {
        $semanas_mes[$it['semana']] = redondear(
            ($semanas_mes[$it['semana']] ?? 0) + $it['total']
        );
    }
    $kpis_semana = kpis_periodo(array_values($semanas_mes));
    $suma = $kpis_semana['total'];
    $suma_fecha = 0.0;
    foreach ($por_fecha as $f => $v) {
        if (substr($f, 0, 7) === $mes_key) {
            $suma_fecha = redondear($suma_fecha + $v);
        }
    }
    $mejor_lunes = null;
    $mejor_valor = 0.0;
    foreach ($semanas_mes as $lunes_k => $v) {
        if ($v > $mejor_valor) {
            $mejor_valor = $v;
            $mejor_lunes = $lunes_k;
        }
    }
    $kpis = [
        ['Cierres del mes',    (string)$n_mes, 'Cierres cuya semana empieza en ' . $nombre_mes_txt],
        ['Recaudado por semana', formatCurrency($suma), 'Semanas que empiezan (lunes) en ' . $nombre_mes_txt . ': la suma de las fichas'],
        ['Recaudado por fecha de cobro', formatCurrency($suma_fecha), 'Días cobrados en ' . $nombre_mes_txt . ': la suma de las celdas del calendario'],
        ['Mejor semana',       formatCurrency($kpis_semana['mejor']), $mejor_lunes ? 'Semana del ' . date('d/m', strtotime($mejor_lunes)) . ', todas las zonas juntas' : ''],
        ['Promedio semanal',   formatCurrency($kpis_semana['promedio']), $kpis_semana['semanas'] . ($kpis_semana['semanas'] === 1 ? ' semana con cobros' : ' semanas con cobros')],
    ];
} else {
    $suma  = array_sum(array_column($del_mes, 'total'));
    $kpis = [
        ['Liquidaciones',   (string)$n_mes],
        ['Horas totales',   formatHoras((int)array_sum(array_column($del_mes, 'min')))],
        ['Total liquidado', formatCurrency($suma)],
        ['Promedio',        formatCurrency($n_mes ? $suma / $n_mes : 0)],
    ];
}

// ── 5. URLs ──────────────────────────────────────────────────────────────
$qs = function (array $o = []) use ($mes, $anio, $vista, $mostrar_anulados) {
    $p = array_merge(['mes' => sprintf('%02d', $mes), 'anio' => $anio, 'vista' => $vista], $o);
    if (!array_key_exists('anulados', $o) && $mostrar_anulados) {
        $p['anulados'] = '1';
    }
    return '?' . http_build_query($p);
};
$prev_ts = strtotime('-1 month', $primer_dia);
$next_ts = strtotime('+1 month', $primer_dia);
$url_prev = $qs(['mes' => date('m', $prev_ts), 'anio' => date('Y', $prev_ts)]);
$url_next = $qs(['mes' => date('m', $next_ts), 'anio' => date('Y', $next_ts)]);
$url_hoy  = $qs(['mes' => date('m'), 'anio' => date('Y')]);

// ── 6. Datos de detalle para el panel lateral (JSON) ─────────────────────
$js_items = [];
foreach ($items as $id => $it) {
    $dias_l = [];
    foreach ($it['dias'] as $dia => $dd) {
        $f = date('d/m', strtotime(fecha_de_dia($it['semana'], $dia)));
        $v = $es_cob ? formatCurrency($dd['ef'] + $dd['tr']) : ($dd['min'] > 0 ? formatHoras($dd['min']) : '–');
        $dias_l[] = [DIAS_LBL[$dia] . ' ' . $f, $v];
    }
    $liq = $it['liq'];
    if ($es_cob) {
        $lineas = [
            ['Efectivo', formatCurrency($liq['efectivo'])],
            ['Transferencia', formatCurrency($liq['transferencia'])],
            ['Gastos', formatCurrency($liq['gastos'])],
            ['Comisión ' . rtrim(rtrim(number_format($liq['pct'], 2, ',', ''), '0'), ',') . '%', formatCurrency($liq['comision'])],
        ];
        // Una semana compartida entre dos meses se reparte por fecha de cobro: se muestra cuánto cuenta en cada mes
        $partes_mes = repartir_cobranza_por_mes([
            'fecha_inicio' => $it['inicio'], 'porcentaje_comision' => $it['pct'],
            'saldo_favor' => $it['saldo'], 'descuento_creditos' => $it['desc'], 'dias' => $it['filas'],
        ], 'fecha');
        if (count($partes_mes) > 1) {
            $reparto = [];
            foreach ($partes_mes as $clave_mes => $p) {
                $reparto[] = mb_strtolower(mb_substr(nombre_mes_de_clave($clave_mes), 0, 3)) . ' ' . montoCorto($p['bruto']);
            }
            $lineas[] = ['Por fecha de cobro', implode(' · ', $reparto)];
        }
        $url_ver = 'ver_cierre.php?id=' . $id;
        $url_edit = null;
    } else {
        $lineas = [
            ['Horas totales', formatHoras($liq['minutos'])],
            ['Valor hora', formatCurrency($liq['valor_hora'])],
        ];
        // Los ajustes se muestran como en el recibo (solo si hay)
        if ($liq['extras'] > 0)    $lineas[] = ['Ingresos extra', formatCurrency($liq['extras'])];
        if ($liq['descuento'] > 0) $lineas[] = ['Descuentos / adelantos', '− ' . formatCurrency($liq['descuento'])];
        $url_ver = 'liquidar_horas.php?id=' . $id . '&export=1';
        $url_edit = 'cargar_horas.php?id=' . $id;
    }
    $js_items[$id] = [
        'id' => $id,
        'kicker' => $es_cob ? 'Cobranza' : 'Jornales',
        'nombre' => $it['nombre'],
        'semana' => date('d/m/Y', strtotime($it['semana'])),
        'total' => formatCurrency($it['total']),
        'dias' => $dias_l,
        'lineas' => $lineas,
        'ver' => $url_ver,
        'verLbl' => $es_cob ? 'Ver liquidación' : 'Ver recibo',
        'editar' => $url_edit,
        'puedeEliminar' => $es_admin_h,
        'version' => $it['version'],
    ];
}

// ── 7. Semanas del mes para ambas vistas ─────────────────────────────────
$semanas = [];
for ($ts = $grid_ini; $ts <= $grid_fin; $ts = strtotime('+7 days', $ts)) {
    $semanas[] = date('Y-m-d', $ts);
}
// Vista Semanas: una celda por semana y nombre. Si una semana tiene más de un cierre del mismo nombre
// (por ejemplo, uno cargado "día por día" aparte) la celda los suma y se abre el primero.
$celdas = [];        // lunes => nombre => ['id', 'ids', 'total', 'min', 'medida']
$nombres_mes = [];
$max_medida = 0;
foreach ($semanas as $lunes) {
    foreach ($por_semana[$lunes] ?? [] as $id) {
        $it = $items[$id];
        $n = $it['nombre'];
        $nombres_mes[$n] = true;
        if (!isset($celdas[$lunes][$n])) {
            $celdas[$lunes][$n] = ['id' => $id, 'ids' => [], 'total' => 0.0, 'min' => 0, 'medida' => 0.0];
        }
        $c = &$celdas[$lunes][$n];
        $c['ids'][]   = $id;
        $c['total']  += $it['total'];
        $c['min']    += $it['min'];
        $c['medida'] += $it['medida'];
        unset($c);
    }
    foreach ($celdas[$lunes] ?? [] as $c) $max_medida = max($max_medida, $c['medida']);
}
$nombres_mes = array_keys($nombres_mes);
sort($nombres_mes);

$titulo_h1 = $es_cob ? 'Historial de cobranzas' : 'Historial de jornales';
$nueva_url = $es_cob ? 'cargar.php' : 'cargar_horas.php';
$item_lbl  = $es_cob ? 'cierre' : 'liquidación';
$flash     = flash_get();   // aviso de la acción anterior (por ejemplo, "Liquidación eliminada")
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $es_cob ? 'Historial de Cierres' : 'Historial de Horas' ?></title>
    <link rel="stylesheet" href="assets/css/skyline.css">
    <link rel="stylesheet" href="assets/css/imperio.css">
    <script src="assets/vendor/lucide-1.84.0.min.js"></script>
    <script src="assets/js/main.js" defer></script>
</head>
<body>
    <?php include __DIR__ . '/header.php'; ?>

    <!-- Modal de confirmación de eliminación -->
    <div class="dialog-backdrop no-print" id="deleteModal" hidden>
        <div class="dialog">
            <span class="imp-dialog-icon">
                <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.75" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
            </span>
            <div class="dialog-title">¿Anular liquidación?</div>
            <div class="dialog-body">Los datos se conservarán para auditoría y podrán restaurarse desde el historial. Indicá el motivo de la anulación.</div>
            <form method="POST" action="anular_cierre.php" class="dialog-actions" data-no-loading>
                <?= csrf_field() ?>
                <?= form_token() ?>
                <input type="hidden" name="id" id="deleteId" value="">
                <input type="hidden" name="version" id="deleteVersion" value="">
                <input type="hidden" name="from" value="<?= $es_cob ? 'cobranzas' : 'horas' ?>">
                <label class="field" style="flex:1 1 100%;">
                    <span class="imp-label">Motivo (10–255 caracteres)</span>
                    <textarea name="motivo" minlength="10" maxlength="255" required class="input on-light"></textarea>
                </label>
                <button type="button" class="btn btn-secondary" style="min-height:44px;" id="deleteCancel">Cancelar</button>
                <button type="submit" class="btn btn-danger" style="min-height:44px;">Sí, anular</button>
            </form>
        </div>
    </div>

    <main class="imp-main">
        <?= toast_container($flash['m'] ?? null, $flash['t'] ?? 'success') ?>

        <div class="imp-page">
            <!-- Encabezado -->
            <div class="imp-dash-head">
                <div class="imp-page-head">
                    <span class="imp-kicker <?= $es_cob ? '' : 'sage' ?>">Historial</span>
                    <h1><?= $titulo_h1 ?></h1>
                    <p><?= $es_cob ? 'Cobranzas registradas en el sistema.' : 'Registro de liquidaciones de jornales.' ?></p>
                </div>
                <div class="imp-weeknav">
                    <?php if (!es_consulta()): ?>
                    <div class="seg imp-tabs">
                        <a href="historial.php" class="seg-opt <?= $es_cob ? 'on' : '' ?>">Cobranzas</a>
                        <a href="historial_horas.php" class="seg-opt <?= $es_cob ? '' : 'on' ?>">Jornales</a>
                    </div>
                    <?php endif; ?>
                    <div class="seg imp-tabs">
                        <a href="<?= $qs(['vista' => 'mes']) ?>" class="seg-opt <?= $vista === 'mes' ? 'on' : '' ?>">Mes</a>
                        <a href="<?= $qs(['vista' => 'semanas']) ?>" class="seg-opt <?= $vista === 'semanas' ? 'on' : '' ?>">Semanas</a>
                    </div>
                    <?php if (!es_consulta()): ?>
                    <a href="<?= $nueva_url ?>" class="btn btn-primary imp-btn-today">Nueva carga</a>
                    <?php endif; ?>
                    <?php if ($es_admin_h): ?>
                    <a href="registro_cambios.php" class="btn btn-secondary">Registro de cambios</a>
                    <?php endif; ?>
                </div>
            </div>

            <!-- KPIs -->
            <div class="imp-hist-kpis">
                <?php foreach ($kpis as $kpi): $lbl = $kpi[0]; $val = $kpi[1]; $pista = $kpi[2] ?? ''; ?>
                    <div class="imp-hist-kpi"<?= $pista !== '' ? ' title="' . e($pista) . '"' : '' ?>>
                        <span><?= e($lbl) ?></span>
                        <strong class="imp-num"><?= e($val) ?></strong>
                        <?php if ($pista !== ''): ?><small><?= e($pista) ?></small><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="imp-layout">
                <section class="imp-cal">
                    <!-- Navegación de mes -->
                    <div class="imp-cal-nav">
                        <a href="<?= $url_prev ?>" class="imp-circle-btn" aria-label="Mes anterior">‹</a>
                        <h2><?= $meses_es[$mes] ?> <?= $anio ?></h2>
                        <a href="<?= $url_next ?>" class="imp-circle-btn" aria-label="Mes siguiente">›</a>
                        <a href="<?= $url_hoy ?>" class="btn btn-secondary imp-btn-today" style="margin-left:auto;">Hoy</a>
                    </div>

                    <div class="imp-search">
                        <i data-lucide="search" style="width:16px; height:16px;"></i>
                        <input type="search" id="searchInput" class="input on-bg" placeholder="Buscar por <?= $es_cob ? 'zona' : 'empleado' ?> o fecha (dd/mm)…" oninput="filterItems()">
                        <span id="search-count"></span>
                    </div>

                    <?php if ($vista === 'mes'): ?>
                        <div class="imp-cal-weeks">
                            <div class="imp-cal-dow"><span>Lun</span><span>Mar</span><span>Mié</span><span>Jue</span><span>Vie</span><span>Sáb</span><span>Dom</span></div>
                            <?php foreach ($semanas as $lunes): ?>
                                <div class="imp-cal-week" data-week="<?= $lunes ?>">
                                    <div class="imp-cal-days">
                                        <?php for ($d = 0; $d < 7; $d++):
                                            $ts = strtotime("+$d days", strtotime($lunes));
                                            $f  = date('Y-m-d', $ts);
                                            $fuera = date('Y-m', $ts) !== $mes_key;
                                            $val = $por_fecha[$f] ?? 0;
                                        ?>
                                            <div class="imp-cal-day <?= $fuera ? 'out' : '' ?>">
                                                <span class="imp-cal-num <?= $f === $hoy_str ? 'today' : '' ?>"><?= date('j', $ts) ?></span>
                                                <?php if ($val > 0): ?>
                                                    <span class="imp-cal-amt"><?= e($fmt_celda($val)) ?></span>
                                                    <span class="imp-cal-tower" style="--h:<?= $max_fecha > 0 ? round($val / $max_fecha * 100) : 0 ?>" aria-hidden="true"></span>
                                                <?php endif; ?>
                                            </div>
                                        <?php endfor; ?>
                                    </div>
                                    <?php if (!empty($por_semana[$lunes])):
                                        // Semana compartida con otro mes: se aclara en qué mes cuenta "por semana"
                                        $mes_lunes_k   = date('Y-m', strtotime($lunes));
                                        $mes_sabado_ts = strtotime($lunes . ' +5 days');
                                        $nota_semana   = '';
                                        if ($mes_lunes_k !== $mes_key) {
                                            $mes_ini = mb_strtolower($meses_es[(int)date('n', strtotime($lunes))]);
                                            $nota_semana = date('Y-m', $mes_sabado_ts) === $mes_key
                                                ? 'Semana compartida: empezó en ' . $mes_ini . ' y por semana se cuenta en ' . $mes_ini
                                                : 'Semana de ' . $mes_ini . ': no se cuenta en ' . $nombre_mes_txt;
                                        } elseif (date('Y-m', $mes_sabado_ts) !== $mes_key) {
                                            $nota_semana = 'Semana compartida: termina en ' . mb_strtolower($meses_es[(int)date('n', $mes_sabado_ts)]) . ', pero por semana se cuenta entera en ' . $nombre_mes_txt;
                                        }
                                    ?>
                                        <div class="imp-cal-chips">
                                            <?php if ($nota_semana !== ''): ?><span class="imp-cal-shared"><?= e($nota_semana) ?></span><?php endif; ?>
                                            <?php foreach ($por_semana[$lunes] as $id): $it = $items[$id]; ?>
                                                <button type="button" class="imp-cal-chip <?= $es_cob ? '' : 'sage' ?>" data-id="<?= $id ?>" title="<?= e($es_cob ? formatCurrency($it['total']) : formatHoras($it['min']) . ' · ' . formatCurrency($it['total'])) ?>" data-search="<?= e(mb_strtolower($it['nombre'] . ' ' . date('d/m/Y', strtotime($it['semana'])))) ?>">
                                                    <span class="dot"><?= e(mb_substr($it['nombre'], 0, 1)) ?></span>
                                                    <span class="nm"><?= e($it['nombre']) ?></span>
                                                    <span class="amt"><?= e($es_cob ? montoCorto($it['total']) : formatHoras($it['min'])) ?></span>
                                                </button>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div style="overflow-x:auto;">
                            <table class="imp-sem-table">
                                <thead>
                                    <tr>
                                        <th>Semana</th>
                                        <?php foreach ($nombres_mes as $n): ?><th><?= e($n) ?></th><?php endforeach; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($semanas as $lunes): ?>
                                        <tr data-week="<?= $lunes ?>">
                                            <td class="lbl"><?= date('d/m', strtotime($lunes)) ?></td>
                                            <?php foreach ($nombres_mes as $n):
                                                $celda = $celdas[$lunes][$n] ?? null;
                                                $nivel = ($celda && $max_medida > 0) ? max(1, min(4, (int)ceil($celda['medida'] / $max_medida * 4))) : 0;
                                            ?>
                                                <td>
                                                    <?php if ($celda): ?>
                                                        <button type="button" class="imp-sem-cell lv<?= $nivel ?>" data-id="<?= $celda['id'] ?>"
                                                                <?= count($celda['ids']) > 1 ? 'title="' . count($celda['ids']) . ' cierres sumados; se abre el primero"' : '' ?>
                                                                data-search="<?= e(mb_strtolower($n . ' ' . date('d/m/Y', strtotime($lunes)))) ?>">
                                                            <b><?= e($es_cob ? montoCorto($celda['total']) : formatHoras($celda['min'])) ?></b>
                                                            <small><?= e($es_cob ? 'cobrado' : montoCorto($celda['total'])) ?></small>
                                                        </button>
                                                    <?php else: ?>
                                                        <span class="imp-sem-empty">–</span>
                                                    <?php endif; ?>
                                                </td>
                                            <?php endforeach; ?>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>

                    <?php if ($es_admin_h): ?>
                        <div style="margin-top:16px;">
                            <a class="btn btn-secondary" href="<?= e($qs(['anulados' => $mostrar_anulados ? null : '1'])) ?>">
                                <?= $mostrar_anulados ? 'Ocultar anulados' : 'Ver anulados' ?>
                            </a>
                        </div>
                        <?php if ($mostrar_anulados): ?>
                            <section class="imp-section" style="margin-top:16px;">
                                <h2>Cierres anulados de <?= e($meses_es[$mes] . ' ' . $anio) ?></h2>
                                <?php if (!$cierres_anulados): ?>
                                    <p class="imp-empty">No hay cierres anulados en este mes.</p>
                                <?php else: ?>
                                    <div style="overflow-x:auto;">
                                        <table class="imp-sem-table">
                                            <thead><tr><th>Entidad</th><th>Semana</th><th>Anulado</th><th>Motivo</th><th>Restaurar</th></tr></thead>
                                            <tbody>
                                                <?php foreach ($cierres_anulados as $anulado): ?>
                                                    <tr>
                                                        <td><?= e($anulado['zona']) ?></td>
                                                        <td><?= e(date('d/m/Y', strtotime($anulado['fecha_inicio']))) ?></td>
                                                        <td><?= e($anulado['anulado_en'] ?? '') ?></td>
                                                        <td><?= e($anulado['motivo_anulacion'] ?? '') ?></td>
                                                        <td>
                                                            <form method="POST" action="restaurar_cierre.php" data-no-loading>
                                                                <?= csrf_field() ?>
                                                                <input type="hidden" name="id" value="<?= (int)$anulado['id'] ?>">
                                                                <input type="hidden" name="version" value="<?= (int)$anulado['version'] ?>">
                                                                <input type="hidden" name="from" value="<?= $es_cob ? 'cobranzas' : 'horas' ?>">
                                                                <input type="hidden" name="mes" value="<?= $mes ?>">
                                                                <input type="hidden" name="anio" value="<?= $anio ?>">
                                                                <input class="input on-light" type="text" name="motivo" minlength="10" maxlength="255" required placeholder="Motivo (10–255 caracteres)">
                                                                <button type="submit" class="btn btn-primary" style="margin-top:6px;">Restaurar</button>
                                                            </form>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                <?php endif; ?>
                            </section>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if ($n_mes === 0): ?>
                        <p class="imp-empty" style="text-align:left;">No hay liquidaciones registradas en este mes.</p>
                    <?php endif; ?>
                </section>

                <!-- Panel lateral -->
                <aside class="imp-summary" id="selPanel">
                    <div id="selNone" class="imp-sel-none">
                        <span class="imp-sel-icon">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.75" stroke-linecap="round" stroke-linejoin="round"><rect width="18" height="18" x="3" y="4" rx="2"></rect><path d="M16 2v4M8 2v4M3 10h18"></path></svg>
                        </span>
                        <h3>Elegí un cierre</h3>
                        <p>Tocá cualquier <?= $item_lbl ?> del calendario para ver el detalle, abrir el PDF o anularlo.</p>
                    </div>
                    <div id="selHas" class="imp-sel-has" hidden>
                        <span class="imp-kicker" id="selKicker"></span>
                        <div>
                            <h3 id="selNombre"></h3>
                            <span class="imp-sel-sub" id="selSemana"></span>
                        </div>
                        <span class="imp-money-big imp-money-md" id="selTotal"></span>
                        <div class="imp-sel-days" id="selDias"></div>
                        <hr>
                        <div class="imp-sel-lines" id="selLineas"></div>
                        <div class="imp-sel-actions">
                            <a id="selVer" href="#" target="_blank" class="btn btn-primary"></a>
                            <a id="selEditar" href="#" class="btn imp-btn-ghost-dark" hidden>Editar</a>
                            <button type="button" id="selEliminar" class="btn imp-btn-danger-dark" hidden>Anular</button>
                        </div>
                    </div>
                </aside>
            </div>
        </div>
    </main>

    <script>
        var ITEMS = <?= json_encode($js_items, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
        var seleccionado = null;

        function fila(clase, k, v) {
            var d = document.createElement('div');
            if (clase) d.className = clase;
            var a = document.createElement('span'); a.textContent = k;
            var b = document.createElement('strong'); b.textContent = v;
            d.appendChild(a); d.appendChild(b);
            return d;
        }

        function seleccionar(id) {
            var it = ITEMS[id];
            if (!it) return;
            seleccionado = id;
            document.querySelectorAll('[data-id]').forEach(function(el) { el.classList.toggle('active', el.getAttribute('data-id') == id); });
            document.querySelectorAll('[data-week]').forEach(function(el) {
                el.classList.toggle('sel', !!el.querySelector('[data-id="' + id + '"]'));
            });
            document.getElementById('selNone').hidden = true;
            document.getElementById('selHas').hidden = false;
            document.getElementById('selKicker').textContent = it.kicker;
            document.getElementById('selNombre').textContent = it.nombre;
            document.getElementById('selSemana').textContent = 'Semana del ' + it.semana;
            document.getElementById('selTotal').textContent = it.total;
            var dias = document.getElementById('selDias'); dias.textContent = '';
            it.dias.forEach(function(d) { dias.appendChild(fila('', d[0], d[1])); });
            var lin = document.getElementById('selLineas'); lin.textContent = '';
            it.lineas.forEach(function(l) { lin.appendChild(fila('', l[0], l[1])); });
            var ver = document.getElementById('selVer'); ver.href = it.ver; ver.textContent = it.verLbl;
            var ed = document.getElementById('selEditar'); ed.hidden = !it.editar; if (it.editar) ed.href = it.editar;
            var del = document.getElementById('selEliminar'); del.hidden = !it.puedeEliminar;
        }

        document.addEventListener('click', function(e) {
            var b = e.target.closest('[data-id]');
            if (b) seleccionar(b.getAttribute('data-id'));
        });

        document.getElementById('selEliminar').addEventListener('click', function() {
            if (seleccionado && ITEMS[seleccionado].puedeEliminar) openModal(seleccionado);
        });

        // --- Búsqueda en vivo (atenúa los cierres que no coinciden) ---
        function filterItems() {
            var q = document.getElementById('searchInput').value.toLowerCase().trim();
            var n = 0;
            document.querySelectorAll('[data-search]').forEach(function(el) {
                var ok = !q || el.getAttribute('data-search').indexOf(q) !== -1;
                el.classList.toggle('dim', !ok);
                if (ok) n++;
            });
            document.getElementById('search-count').textContent = q ? n + (n === 1 ? ' resultado' : ' resultados') : '';
        }

        // --- Modal de confirmación ---
        function openModal(id) {
            document.getElementById('deleteId').value = id;
            document.getElementById('deleteVersion').value = ITEMS[id].version;
            document.getElementById('deleteModal').hidden = false;
            document.body.style.overflow = 'hidden';
        }
        function closeModal() {
            document.getElementById('deleteModal').hidden = true;
            document.body.style.overflow = '';
        }
        document.getElementById('deleteCancel').addEventListener('click', closeModal);
        document.getElementById('deleteModal').addEventListener('click', function(e) { if (e.target === this) closeModal(); });
        document.addEventListener('keydown', function(e) { if (e.key === 'Escape') closeModal(); });

        window.addEventListener('load', function() { if (typeof lucide !== 'undefined') lucide.createIcons(); });
    </script>
</body>
</html>
