<?php
require __DIR__ . '/includes/db.php';
requiere_login();

$id = (int)($_GET['id'] ?? 0);
$esquemaActual = esquema_version($pdo);

// Si no se pasa un ID, buscamos la última cobranza cargada
if ($id == 0) {
    $stmtLast = $pdo->query("SELECT c.id FROM cierres_semanales c WHERE " . sql_tipo($pdo, 'cobranza') . " ORDER BY c.id DESC LIMIT 1");
    $lastEntry = $stmtLast->fetch();
    if ($lastEntry) {
        $id = $lastEntry['id'];
    }
}

// Obtener cabecera
if ($esquemaActual >= 4) {
    $stmt = $pdo->prepare(
        'SELECT c.*, creador.username AS creado_por_nombre, editor.username AS actualizado_por_nombre
           FROM cierres_semanales c
           LEFT JOIN usuarios creador ON creador.id = c.creado_por
           LEFT JOIN usuarios editor ON editor.id = c.actualizado_por
          WHERE c.id = ?'
    );
} else {
    $stmt = $pdo->prepare('SELECT * FROM cierres_semanales WHERE id = ?');
}
$stmt->execute([$id]);
$cierre = $stmt->fetch();

if (!$cierre || (isset($cierre['vigente']) && (int)$cierre['vigente'] !== 1)) {   // inexistente o anulado
    die("
        <div style='font-family: sans-serif; text-align: center; padding-top: 50px; color: #333;'>
            <h2>⚠️ Cierre no encontrado</h2>
            <p>No hay datos cargados en el sistema para mostrar.</p>
            <a href='cargar.php' style='background: #2c3e50; color: white; padding: 10px 20px; text-decoration: none; border-radius: 5px;'>Ir a Cargar Datos</a>
        </div>
    ");
}
$semanaCerrada = semana_esta_cerrada($pdo, semana_lunes((string)$cierre['fecha_inicio']));

// Un jornal no es una liquidación de cobrador: el usuario de consulta no lo ve y el resto va a su recibo
if (tipo_de_cierre($cierre) === 'jornal') {
    header('Location: ' . (es_consulta() ? 'historial.php' : 'liquidar_horas.php?id=' . (int)$cierre['id']));
    exit;
}

// Obtener detalles ordenados por día
$stmtDet = $pdo->prepare("
    SELECT * FROM detalles_diarios 
    WHERE cierre_id = ? 
    ORDER BY FIELD(dia_semana, 'LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO')
");
$stmtDet->execute([$id]);
$detalles = $stmtDet->fetchAll();

// --- CÁLCULOS (includes/calculos.php: una sola fórmula para todas las pantallas) ---
$liq = liquidar_cobranza($detalles, $cierre['saldo_favor'], $cierre['descuento_creditos'], $cierre['porcentaje_comision']);

$totalEf           = $liq['efectivo'];
$totalTr           = $liq['transferencia'];
$totalGasto        = $liq['gastos'];
$totalCobrado      = $liq['bruto'];
$pctComision       = $liq['pct'];
$pctTxt            = rtrim(rtrim(number_format($pctComision, 2, ',', ''), '0'), ',');
$comision          = $liq['comision'];
$saldoFavor        = $liq['saldo_favor'];
$descuentoCreditos = $liq['descuento'];
$sueldoCobrador    = $liq['a_cobrar'];
$netoRendir        = $liq['neto_rendir'];
$rendicion = null;
if ($esquemaActual >= ESQUEMA_RENDICIONES) {
    $stmtRendicion = $pdo->prepare('SELECT * FROM rendiciones WHERE cierre_id = ?');
    $stmtRendicion->execute([(int)$cierre['id']]);
    $rendicion = $stmtRendicion->fetch() ?: null;
}

$dias_nom = DIAS_LBL;
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="assets/img/logo.png">
    <title>Liquidación - <?= htmlspecialchars($cierre['zona']) ?></title>
    <link rel="stylesheet" href="assets/css/skyline.css">
    <link rel="stylesheet" href="assets/css/imperio.css">
    <script src="assets/vendor/lucide-1.84.0.min.js"></script>
    <script>window.addEventListener('load', function() { if (typeof lucide !== 'undefined') lucide.createIcons(); });</script>
</head>
<body>
    <?php include __DIR__ . '/includes/header.php'; ?>

    <main class="imp-main">
        <div class="sheet-page">
            <div class="sheet-toolbar no-print">
                <div class="imp-page-head">
                    <span class="imp-kicker">Vista de impresión · A4</span>
                    <h2>Cierre de <?= htmlspecialchars($cierre['zona']) ?></h2>
                </div>
                <a href="historial.php" class="btn btn-secondary">
                    <i data-lucide="arrow-left" style="width:16px; height:16px;"></i> Volver al historial
                </a>
                <button type="button" onclick="window.print()" class="btn btn-primary">
                    <i data-lucide="printer" style="width:16px; height:16px;"></i> Imprimir / Guardar PDF
                </button>
            </div>

            <div class="sheet-wrap">
                <div class="sheet compact">

                    <div class="sheet-head">
                        <img class="sheet-logo" src="assets/img/logo.png" alt="Imperio">
                        <div class="sheet-brand"><b>Imperio</b><small>Sistema de gestión</small></div>
                        <span class="tag tag-accent" style="font-size:12px; padding:6px 12px;"><?= htmlspecialchars($cierre['zona']) ?></span>
                    </div>

                    <div class="sheet-title">
                        <h1>Liquidación semanal de cobranza</h1>
                        <span class="sheet-sub">Gestión de zona: <strong><?= htmlspecialchars($cierre['zona']) ?></strong></span>
                    </div>
                    <?php if ($semanaCerrada): ?>
                        <p class="tag tag-accent-2">Semana cerrada</p>
                    <?php endif; ?>

                    <div class="sheet-info">
                        <div><small>Semana del</small><strong><?= date('d/m/Y', strtotime($cierre['fecha_inicio'])) ?></strong></div>
                        <div><small>Fecha emisión</small><strong><?= date('d/m/Y') ?></strong></div>
                        <div><small>Usuario</small><strong><?= htmlspecialchars($_SESSION['username'] ?? 'Admin') ?></strong></div>
                        <?php if ($esquemaActual >= 4): ?>
                            <div><small>Cargó</small><strong><?= e($cierre['creado_por_nombre'] ?? 'No registrado') ?></strong></div>
                            <?php if (!empty($cierre['actualizado_en'])): ?>
                                <div><small>Última modificación</small><strong><?= e($cierre['actualizado_por_nombre'] ?? 'Usuario sin registro') ?> · <?= e($cierre['actualizado_en']) ?></strong></div>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <div class="sheet-table-wrap">
                        <table class="sheet-table">
                            <thead>
                                <tr>
                                    <th>Día</th>
                                    <th class="r">Efectivo</th>
                                    <th class="r">Transf.</th>
                                    <th class="r">Total</th>
                                    <th class="r">Gastos</th>
                                    <th>Detalle gasto</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($detalles as $d):
                                    $sub = $d['efectivo'] + $d['transferencia'];
                                ?>
                                <tr>
                                    <td><strong><?= $dias_nom[$d['dia_semana']] ?? htmlspecialchars($d['dia_semana']) ?></strong></td>
                                    <td class="r"><?= formatCurrency($d['efectivo']) ?></td>
                                    <td class="r"><?= formatCurrency($d['transferencia']) ?></td>
                                    <td class="r"><strong><?= formatCurrency($sub) ?></strong></td>
                                    <td class="r gasto-col"><?= ($d['gasto_monto'] > 0) ? formatCurrency($d['gasto_monto']) : '-' ?></td>
                                    <td class="note"><?= htmlspecialchars($d['gasto_concepto'] ?? '') ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td>TOTALES</td>
                                    <td class="r"><?= formatCurrency($totalEf) ?></td>
                                    <td class="r"><?= formatCurrency($totalTr) ?></td>
                                    <td class="r"><?= formatCurrency($totalCobrado) ?></td>
                                    <td class="r"><?= formatCurrency($totalGasto) ?></td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    <div class="sheet-two">
                        <!-- 1. Liquidación del cobrador -->
                        <div class="sheet-box">
                            <h4>Liquidación cobrador</h4>
                            <div class="sheet-line"><span>(+) Comisión (<?= $pctTxt ?>%)</span><span><?= formatCurrency($comision) ?></span></div>
                            <div class="sheet-line"><span>(+) Saldo a favor</span><span><?= formatCurrency($saldoFavor) ?></span></div>
                            <?php if($cierre['saldo_concepto']): ?>
                                <div class="sheet-line-note">(<?= htmlspecialchars($cierre['saldo_concepto']) ?>)</div>
                            <?php endif; ?>
                            <div class="sheet-line"><span>(−) Desc. gastos</span><span>− <?= formatCurrency($totalGasto) ?></span></div>
                            <div class="sheet-line"><span>(−) Desc. créditos</span><span>− <?= formatCurrency($descuentoCreditos) ?></span></div>
                            <?php if($cierre['descuento_creditos_concepto']): ?>
                                <div class="sheet-line-note">(<?= htmlspecialchars($cierre['descuento_creditos_concepto']) ?>)</div>
                            <?php endif; ?>
                            <div class="sheet-grand"><strong>A COBRAR</strong><span><?= formatCurrency($sueldoCobrador) ?></span></div>
                        </div>

                        <!-- 2. Neto a rendir empresa -->
                        <div class="sheet-box sage">
                            <h4>Neto a rendir (empresa)</h4>
                            <div class="sheet-line"><span>Total cobranza bruta</span><strong><?= formatCurrency($totalCobrado) ?></strong></div>
                            <div class="sheet-line"><span>(−) Comisión (<?= $pctTxt ?>%)</span><span>− <?= formatCurrency($comision) ?></span></div>
                            <div class="sheet-line"><span>(−) Saldo a favor</span><span>− <?= formatCurrency($saldoFavor) ?></span></div>
                            <div class="sheet-line"><span>(+) Retención créditos</span><span>+ <?= formatCurrency($descuentoCreditos) ?></span></div>
                            <div class="sheet-grand"><strong>TOTAL FINAL</strong><span><?= formatCurrency($netoRendir) ?></span></div>
                        </div>
                    </div>

                    <?php if ($esquemaActual >= ESQUEMA_RENDICIONES): ?>
                        <?php
                        $diferenciaRendicion = $rendicion
                            ? conciliar_rendicion(
                                $rendicion['efectivo_rendido'],
                                $rendicion['transferencias_verificadas'],
                                $liq['efectivo_a_rendir'],
                                $liq['transferencia']
                            )
                            : null;
                        $rendicionDesactualizada = $rendicion
                            && (int)$rendicion['version_cierre'] !== (int)$cierre['version'];
                        ?>
                        <div class="sheet-box" style="margin-top:12px;">
                            <h4>Rendición de la empresa</h4>
                            <?php if (!$rendicion): ?>
                                <p>Pendiente de registrar.</p>
                            <?php else: ?>
                                <div class="sheet-line">
                                    <span>Estado</span>
                                    <strong><?= $rendicionDesactualizada || $rendicion['estado'] !== 'conciliada'
                                        ? 'Pendiente de revisión'
                                        : ($liq['efectivo_a_rendir'] < 0 ? 'Empresa debe al cobrador' : 'Conciliada') ?></strong>
                                </div>
                                <div class="sheet-line"><span>Efectivo rendido</span><span><?= formatCurrency($rendicion['efectivo_rendido']) ?></span></div>
                                <div class="sheet-line"><span>Transferencias verificadas</span><span><?= formatCurrency($rendicion['transferencias_verificadas']) ?></span></div>
                                <div class="sheet-line"><span>Diferencia actual</span><strong><?= formatCurrency($diferenciaRendicion['diferencia']) ?></strong></div>
                                <?php if ($rendicionDesactualizada): ?>
                                    <p>La liquidación cambió después de esta rendición.</p>
                                <?php endif; ?>
                                <?php if (!empty($rendicion['motivo_conciliacion'])): ?>
                                    <p class="sheet-line-note">Motivo de conciliación: <?= e($rendicion['motivo_conciliacion']) ?></p>
                                <?php endif; ?>
                                <?php if (
                                    !$rendicionDesactualizada
                                    && $rendicion['estado'] === 'conciliada'
                                    && !empty($cierre['creado_por'])
                                    && (int)$rendicion['conciliada_por'] === (int)$cierre['creado_por']
                                ): ?>
                                    <p class="sheet-line-note">Aviso: quien cargó la liquidación también registró su conciliación.</p>
                                <?php endif; ?>
                            <?php endif; ?>
                            <?php if (in_array($_SESSION['role'] ?? '', ['admin', 'supervisor'], true)): ?>
                                <a class="btn btn-secondary no-print" href="rendiciones.php?lunes=<?= rawurlencode(semana_lunes($cierre['fecha_inicio'])) ?>">Ir a rendiciones</a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <span class="sheet-note">* Los gastos fueron descontados del sueldo del cobrador.</span>

                    <div class="sheet-signs">
                        <div class="sheet-sign"><strong>Firma administración</strong></div>
                    </div>

                    <div class="sheet-foot">Documento generado por el Sistema de Gestión.</div>
                </div>
            </div>
        </div>
    </main>
</body>
</html>
