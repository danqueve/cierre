<?php
require __DIR__ . '/includes/db.php';
requiere_login();

// Reporte mensual de jornales por empleado. Los jornales se pagan por semana: cada recibo cuenta en el mes de su lunes.
$reporte = armar_reporte_jornales($pdo, $_GET);
$mes_actual  = sprintf('%02d', $reporte['mes']);
$anio_actual = $reporte['anio'];
$filas   = $reporte['desglose']['filas'];
$totales = $reporte['desglose']['totales'];

$meses = [];
foreach (MESES_ES as $numero => $nombre) {
    $meses[sprintf('%02d', $numero)] = $nombre;
}
$periodo = $meses[$mes_actual] . ' ' . $anio_actual;

$anios = range((int)date('Y') + 1, 2024);
if (!in_array($anio_actual, $anios)) $anios[] = $anio_actual;
rsort($anios);

$url_exportar  = 'exportar.php?' . http_build_query(['tipo' => 'jornales', 'mes' => $mes_actual, 'anio' => $anio_actual]);
$url_cobranzas = 'reportes_mensuales.php?' . http_build_query(['mes' => $mes_actual, 'anio' => $anio_actual]);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reporte de Jornales - <?= e($periodo) ?></title>
    <link rel="stylesheet" href="assets/css/skyline.css">
    <link rel="stylesheet" href="assets/css/imperio.css">
    <script src="assets/vendor/lucide-1.84.0.min.js"></script>
    <script>window.addEventListener('load', function() { if (typeof lucide !== 'undefined') lucide.createIcons(); });</script>
</head>
<body>
    <?php include __DIR__ . '/includes/header.php'; ?>

    <main class="imp-main">
        <div class="sheet-page">

            <form method="GET" class="rep-filters no-print" id="repForm">
                <div class="sheet-toolbar">
                    <div class="imp-page-head">
                        <span class="imp-kicker sage">Reportes · Exportar PDF o CSV</span>
                        <h2>Reporte mensual de jornales</h2>
                    </div>
                    <div class="seg imp-tabs" role="group" aria-label="Tipo de reporte">
                        <a href="<?= e($url_cobranzas) ?>" class="seg-opt">Cobranzas</a>
                        <a href="reportes_jornales.php?<?= e(http_build_query(['mes' => $mes_actual, 'anio' => $anio_actual])) ?>" class="seg-opt on">Jornales</a>
                    </div>
                    <div class="field" style="width:170px;">
                        <label for="mes">Mes</label>
                        <select name="mes" id="mes" class="input" onchange="this.form.submit()">
                            <?php foreach ($meses as $num => $nom): ?>
                                <option value="<?= $num ?>" <?= $num == $mes_actual ? 'selected' : '' ?>><?= $nom ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field" style="width:120px;">
                        <label for="anio">Año</label>
                        <select name="anio" id="anio" class="input" onchange="this.form.submit()">
                            <?php foreach ($anios as $a): ?>
                                <option value="<?= $a ?>" <?= $a == $anio_actual ? 'selected' : '' ?>><?= $a ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <a href="<?= e($url_exportar) ?>" class="btn btn-secondary">
                        <i data-lucide="download" style="width:16px; height:16px;"></i> Exportar CSV
                    </a>
                    <button type="button" class="btn btn-primary" onclick="window.print()">
                        <i data-lucide="printer" style="width:16px; height:16px;"></i> Imprimir / Guardar PDF
                    </button>
                </div>
            </form>

            <div class="sheet-wrap">
                <div class="sheet compact">
                    <div class="sheet-head">
                        <img class="sheet-logo" src="assets/img/logo.png" alt="Imperio">
                        <div class="sheet-brand"><b>Imperio</b><small>Sistema de gestión</small></div>
                        <span class="tag tag-accent-2" style="font-size:12px; padding:6px 12px;"><?= e($periodo) ?></span>
                    </div>

                    <div class="sheet-title">
                        <h1>Reporte mensual de jornales</h1>
                        <span class="sheet-sub">Periodo: <?= e($periodo) ?> · Por empleado</span>
                    </div>

                    <div class="sheet-info">
                        <div><small>Total a pagar</small><strong class="imp-num sheet-kpi"><?= formatCurrency($totales['total']) ?></strong></div>
                        <div><small>Horas trabajadas</small><strong class="imp-num sheet-kpi"><?= e(formatHoras((int)$totales['minutos'])) ?></strong></div>
                        <div class="sage"><small>Recibos del mes</small><strong class="imp-num sheet-kpi"><?= (int)$totales['semanas'] ?></strong></div>
                    </div>

                    <div class="sheet-table-wrap">
                        <table class="sheet-table sage">
                            <thead>
                                <tr>
                                    <th>Empleado</th>
                                    <th class="r">Semanas</th>
                                    <th class="r">Horas</th>
                                    <th class="r">Subtotal horas</th>
                                    <th class="r">Ingresos extra</th>
                                    <th class="r">Descuentos</th>
                                    <th class="r">Total a pagar</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($filas): ?>
                                    <?php foreach ($filas as $f): ?>
                                        <tr>
                                            <td>
                                                <strong><?= e($f['clave']) ?></strong>
                                                <?php if ($f['turnos_invalidos'] > 0): ?>
                                                    <span class="tag tag-neutral" title="Turnos con una sola hora o con la salida antes de la entrada: no suman horas">
                                                        <?= (int)$f['turnos_invalidos'] ?> turno<?= $f['turnos_invalidos'] === 1 ? '' : 's' ?> incompleto<?= $f['turnos_invalidos'] === 1 ? '' : 's' ?>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="r"><?= (int)$f['semanas'] ?></td>
                                            <td class="r"><?= e(formatHoras((int)$f['minutos'])) ?></td>
                                            <td class="r"><?= formatCurrency($f['subtotal']) ?></td>
                                            <td class="r"><?= formatCurrency($f['extras']) ?></td>
                                            <td class="r gasto-col"><?= $f['descuento'] > 0 ? '− ' : '' ?><?= formatCurrency($f['descuento']) ?></td>
                                            <td class="r total-col"><?= formatCurrency($f['total']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr><td colspan="7" class="c" style="padding:24px;">Sin liquidaciones de jornales para este periodo.</td></tr>
                                <?php endif; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td>TOTALES</td>
                                    <td class="r"><?= (int)$totales['semanas'] ?></td>
                                    <td class="r"><?= e(formatHoras((int)$totales['minutos'])) ?></td>
                                    <td class="r"><?= formatCurrency($totales['subtotal']) ?></td>
                                    <td class="r"><?= formatCurrency($totales['extras']) ?></td>
                                    <td class="r"><?= $totales['descuento'] > 0 ? '− ' : '' ?><?= formatCurrency($totales['descuento']) ?></td>
                                    <td class="r"><?= formatCurrency($totales['total']) ?></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    <div class="sheet-foot sheet-foot-row">
                        <span>Generado el <?= date('d/m/Y H:i') ?> por <?= e($_SESSION['username'] ?? 'Sistema') ?></span>
                        <span>Total = horas × valor hora + ingresos extra − descuentos</span>
                    </div>
                    <div class="sheet-foot">Los jornales se pagan por semana: cada recibo cuenta en el mes de su lunes. Una semana que termina en otro mes se cuenta entera en el mes en que empieza.</div>
                </div>
            </div>
        </div>
    </main>
</body>
</html>
