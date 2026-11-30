<?php
require __DIR__ . '/includes/db.php';
requiere_login();

require __DIR__ . '/includes/reporte_datos.php';

$anios = range((int)date('Y') + 1, 2024);
if (!in_array($anio_actual, $anios)) $anios[] = $anio_actual;
rsort($anios);
$mostrar_comision = ($zona_filtro !== 'todas');   // columna opcional en el detalle por zona

// Enlaces que conservan el resto de los filtros (mes, año, zona y criterio)
$filtros = ['mes' => $mes_actual, 'anio' => $anio_actual, 'zona' => $zona_filtro, 'criterio' => $criterio];
$url_con = static function (array $cambios = []) use ($filtros) {
    return '?' . http_build_query(array_merge($filtros, $cambios));
};
$url_exportar = 'exportar.php?' . http_build_query(['tipo' => 'cobranzas'] + $filtros);
$url_jornales = 'reportes_jornales.php?' . http_build_query(['mes' => $mes_actual, 'anio' => $anio_actual]);

$nombre_mes = mb_strtolower($meses[$mes_actual]);
$mes_clave  = sprintf('%04d-%02d', $anio_actual, (int)$mes_actual);
$diferencia = $comparacion['diferencia_bruto'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reporte Mensual - <?= e($meses[$mes_actual]) ?> <?= $anio_actual ?></title>
    <link rel="stylesheet" href="assets/css/skyline.css">
    <link rel="stylesheet" href="assets/css/imperio.css">
    <script src="assets/vendor/lucide-1.84.0.min.js"></script>
    <script>window.addEventListener('load', function() { if (typeof lucide !== 'undefined') lucide.createIcons(); });</script>
</head>
<body>
    <?php include __DIR__ . '/includes/header.php'; ?>

    <main class="imp-main">
        <div class="sheet-page">

            <!-- Filtros (fuera de la hoja) -->
            <form method="GET" class="rep-filters no-print" id="repForm">
                <input type="hidden" name="criterio" value="<?= e($criterio) ?>">
                <div class="sheet-toolbar">
                    <div class="imp-page-head">
                        <span class="imp-kicker">Reportes · Exportar PDF o CSV</span>
                        <h2>Reporte mensual de cobranzas</h2>
                    </div>
                    <div class="seg imp-tabs" role="group" aria-label="Tipo de reporte">
                        <a href="reportes_mensuales.php?<?= e(http_build_query(['mes' => $mes_actual, 'anio' => $anio_actual])) ?>" class="seg-opt on">Cobranzas</a>
                        <a href="<?= e($url_jornales) ?>" class="seg-opt">Jornales</a>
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

                <div class="imp-chips">
                    <label class="imp-chip">
                        <input type="radio" name="zona" value="todas" <?= $zona_filtro === 'todas' ? 'checked' : '' ?> onchange="this.form.submit()">
                        <span>Todas las zonas</span>
                    </label>
                    <?php foreach ($zonas_lista as $z): ?>
                        <label class="imp-chip">
                            <input type="radio" name="zona" value="<?= e($z) ?>" <?= $z === $zona_filtro ? 'checked' : '' ?> onchange="this.form.submit()">
                            <span><?= e($z) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </form>

            <!-- Los dos criterios del mes, lado a lado -->
            <section class="imp-section rep-compara no-print" aria-label="Comparación de los dos criterios del mes">
                <div class="rep-compara-head">
                    <div>
                        <h3>¿Por qué puede haber dos totales?</h3>
                        <p>Una semana que empieza en un mes y termina en otro se cuenta de dos maneras. El reporte de abajo usa el criterio marcado.</p>
                    </div>
                    <div class="seg imp-tabs" role="group" aria-label="Criterio del mes">
                        <a href="<?= e($url_con(['criterio' => 'semana'])) ?>" class="seg-opt <?= $criterio === 'semana' ? 'on' : '' ?>">Por semana</a>
                        <a href="<?= e($url_con(['criterio' => 'fecha'])) ?>" class="seg-opt <?= $criterio === 'fecha' ? 'on' : '' ?>">Por fecha de cobro</a>
                    </div>
                </div>

                <div class="imp-hist-kpis">
                    <div class="imp-hist-kpi <?= $criterio === 'semana' ? 'activo' : '' ?>" title="Cada semana entera cuenta en el mes de su lunes. Es lo que suman las fichas del historial.">
                        <span>Por semana</span>
                        <strong class="imp-num"><?= e(formatCurrency($comparacion['semana']['bruto'])) ?></strong>
                        <small>Semanas que empiezan (lunes) en <?= e($nombre_mes) ?></small>
                    </div>
                    <div class="imp-hist-kpi <?= $criterio === 'fecha' ? 'activo' : '' ?>" title="Cada día cuenta en el mes de su fecha. Es lo que suman las celdas del calendario del historial.">
                        <span>Por fecha de cobro</span>
                        <strong class="imp-num"><?= e(formatCurrency($comparacion['fecha']['bruto'])) ?></strong>
                        <small>Días cobrados en <?= e($nombre_mes) ?></small>
                    </div>
                    <div class="imp-hist-kpi <?= $diferencia < 0 ? 'negativo' : '' ?>">
                        <span>Diferencia</span>
                        <strong class="imp-num"><?= $diferencia == 0 ? '—' : e(($diferencia > 0 ? '+ ' : '− ') . formatCurrency(abs($diferencia))) ?></strong>
                        <small><?= $diferencia == 0 ? 'Ninguna semana compartida cambia el total.' : 'Por fecha de cobro respecto de por semana.' ?></small>
                    </div>
                </div>

                <?php if ($comparacion['compartidas']): ?>
                    <ul class="rep-compartidas">
                        <?php foreach ($comparacion['compartidas'] as $s):
                            $lunes_txt = date('d/m', strtotime($s['lunes']));
                            $m_lunes   = mb_strtolower(nombre_mes_de_clave($s['mes_lunes']));
                            $m_sabado  = mb_strtolower(nombre_mes_de_clave($s['mes_sabado']));
                            $empieza_aca = ($s['mes_lunes'] === $mes_clave);
                            $resto = redondear($s['bruto_semana'] - $s['en_este_mes_por_fecha']);
                        ?>
                            <li>
                                <b>Semana del <?= e($lunes_txt) ?></b> (<?= e($m_lunes) ?> y <?= e($m_sabado) ?>):
                                <?php if ($empieza_aca): ?>
                                    por semana se cuenta entera en <?= e($m_lunes) ?> (<?= e(formatCurrency($s['bruto_semana'])) ?>);
                                    por fecha de cobro quedan <?= e(formatCurrency($s['en_este_mes_por_fecha'])) ?> en <?= e($m_lunes) ?>
                                    y <?= e(formatCurrency($resto)) ?> pasan a <?= e($m_sabado) ?>.
                                <?php else: ?>
                                    por semana se cuenta en <?= e($m_lunes) ?>;
                                    por fecha de cobro, <?= e(formatCurrency($s['en_este_mes_por_fecha'])) ?> entran en <?= e($m_sabado) ?>.
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <?php require __DIR__ . '/includes/reporte_hoja.php'; ?>
        </div>
    </main>
</body>
</html>
