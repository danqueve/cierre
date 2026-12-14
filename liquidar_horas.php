<?php
require __DIR__ . '/includes/db.php';
requiere_permiso('jornales.ver');

$id = $_GET['id'] ?? 0;
$autoExport = isset($_GET['export']) && $_GET['export'] === '1';
$flash = flash_get();   // por ejemplo "¡Liquidación guardada correctamente!" al venir de cargar_horas.php

// Obtener datos de la cabecera
$stmt = $pdo->prepare("SELECT * FROM cierres_semanales WHERE id = ?");
$stmt->execute([$id]);
$cierre = $stmt->fetch();

if (!$cierre || (isset($cierre['vigente']) && (int)$cierre['vigente'] !== 1)) die("Liquidación no encontrada");
$semanaCerrada = semana_esta_cerrada($pdo, semana_lunes((string)$cierre['fecha_inicio']));

// Una cobranza no es un recibo de jornales: se muestra su liquidación de cobrador
if (tipo_de_cierre($cierre) !== 'jornal') {
    header('Location: ver_cierre.php?id=' . (int)$cierre['id']);
    exit;
}

// Obtener detalles ordenados por día
$stmtDet = $pdo->prepare("SELECT * FROM detalles_diarios WHERE cierre_id = ? ORDER BY FIELD(dia_semana, 'LUNES','MARTES','MIERCOLES','JUEVES','VIERNES','SABADO')");
$stmtDet->execute([$id]);
$detalles = $stmtDet->fetchAll();

// --- CÁLCULOS (includes/calculos.php: una sola fórmula para todas las pantallas) ---
$liq = liquidar_jornal(turnos_desde_detalles($detalles), $cierre['valor_hora'], $cierre['saldo_favor'], $cierre['descuento_creditos']);

$totalMinutos      = $liq['minutos'];
$horasReales       = intdiv($totalMinutos, 60);
$minutosReales     = $totalMinutos % 60;
$totalHorasDecimal = $liq['horas_decimal'];
$subtotalHoras     = $liq['subtotal'];
$saldoFavor        = $liq['extras'];       // "Ingresos extra" (columna saldo_favor)
$descuento         = $liq['descuento'];    // "Descuentos / adelantos" (columna descuento_creditos)
$totalPagar        = $liq['total'];

$dias_nom = DIAS_LBL;
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="assets/img/logo.png">
    <title>Liquidación Horas - <?= e($cierre['zona']) ?></title>
    <link rel="stylesheet" href="<?= asset('assets/css/skyline.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/imperio.css') ?>">
    <script src="<?= asset('assets/vendor/lucide-1.84.0.min.js') ?>"></script>
    <script src="<?= asset('assets/vendor/html2pdf-0.10.1.bundle.min.js') ?>"></script>
    <script src="<?= asset('assets/js/liquidar_horas.js') ?>" defer></script>
    <script src="<?= asset('assets/js/main.js') ?>" defer></script>
</head>
<body data-auto-export="<?= $autoExport ? '1' : '0' ?>">
    <?php include __DIR__ . '/includes/header.php'; ?>

    <main class="imp-main">
        <?= toast_container($flash['m'] ?? null, $flash['t'] ?? 'success') ?>
        <div class="sheet-page">
            <div class="sheet-toolbar no-print">
                <div class="imp-page-head">
                    <span class="imp-kicker sage">Vista de impresión · A4</span>
                    <h2>Liquidación de <?= e($cierre['zona']) ?></h2>
                </div>
                <?php if (($cierre['origen'] ?? 'manual') !== 'fichaje'): ?>
                    <a href="cargar_horas.php?id=<?= (int)$cierre['id'] ?>" class="btn btn-secondary">
                        <i data-lucide="arrow-left" style="width:16px; height:16px;"></i> Editar horarios
                    </a>
                <?php else: ?>
                    <?php if (puede('asistencia.ver')): ?>
                        <a href="fichajes.php?lunes=<?= e($cierre['fecha_inicio']) ?>" class="btn btn-secondary">
                            <i data-lucide="arrow-left" style="width:16px; height:16px;"></i> Volver a Fichajes
                        </a>
                    <?php endif; ?>
                    <?php if (puede('asistencia.gestionar')): ?>
                        <a href="cargar_horas.php?id=<?= (int)$cierre['id'] ?>" class="btn btn-secondary">Editar importes</a>
                    <?php endif; ?>
                <?php endif; ?>
                <button type="button" data-print class="btn btn-primary">
                    <i data-lucide="printer" style="width:16px; height:16px;"></i> Imprimir / Guardar PDF
                </button>
            </div>

            <div class="sheet-wrap">
                <div class="sheet" data-export-nombre="<?= e($cierre['zona']) ?>" data-export-fecha="<?= e(date('d-m-Y', strtotime($cierre['fecha_inicio']))) ?>">

                    <div class="sheet-head">
                        <img class="sheet-logo" src="assets/img/logo.png" alt="Imperio">
                        <div class="sheet-brand"><b>Imperio</b><small>Sistema de gestión</small></div>
                        <span class="tag tag-accent-2" style="font-size:12px; padding:6px 12px;">Semana del <?= date('d/m/Y', strtotime($cierre['fecha_inicio'])) ?></span>
                    </div>

                    <div class="sheet-title">
                        <h1>Liquidación de jornales</h1>
                        <span class="sheet-sub">Control de horarios semanal</span>
                    </div>
                    <?php if ($semanaCerrada): ?>
                        <p class="tag tag-accent-2">Semana cerrada</p>
                    <?php endif; ?>

                    <div class="sheet-info">
                        <div><small>Empleado</small><strong><?= e($cierre['zona']) ?></strong></div>
                        <div><small>Semana del</small><strong><?= date('d/m/Y', strtotime($cierre['fecha_inicio'])) ?></strong></div>
                        <div><small>Fecha emisión</small><strong><?= date('d/m/Y') ?></strong></div>
                    </div>

                    <div class="sheet-table-wrap">
                        <table class="sheet-table sage">
                            <thead>
                                <tr>
                                    <th>Día</th>
                                    <th class="c">Entrada</th>
                                    <th class="c">Salida</th>
                                    <th class="r">Total horas</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach($detalles as $d):
                                    $turno = turnos_desde_detalles([$d])[0];
                                    $minutosDia = minutos_turno($turno['entrada'], $turno['salida'], $turno['cruza']);

                                    $horasStr = "-";
                                    if ($minutosDia === null) {
                                        $horasStr = "Incompleto";   // falta la entrada o la salida: no suma horas
                                    } elseif ($minutosDia > 0) {
                                        $horasStr = intdiv($minutosDia, 60) . "h " . ($minutosDia % 60) . "m";
                                    }
                                    $fechaDia = date('d/m', strtotime(fecha_de_dia($cierre['fecha_inicio'], $d['dia_semana'])));
                                ?>
                                <tr>
                                    <td><strong><?= $dias_nom[$d['dia_semana']] ?? e($d['dia_semana']) ?></strong> <span class="muted"><?= $fechaDia ?></span></td>
                                    <td class="c"><?= $d['hora_entrada'] ? date('H:i', strtotime($d['hora_entrada'])) : '-' ?></td>
                                    <td class="c"><?= $d['hora_salida'] ? date('H:i', strtotime($d['hora_salida'])) : '-' ?></td>
                                    <td class="r total-col"><?= $horasStr ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="sheet-totals">
                        <div class="sheet-line"><span>Horas trabajadas</span><strong><?= $horasReales ?>h <?= $minutosReales ?>m</strong></div>
                        <div class="sheet-line"><span>Valor hora</span><span><?= formatCurrency($cierre['valor_hora']) ?></span></div>
                        <div class="sheet-line"><span>Subtotal horas</span><span><?= formatCurrency($subtotalHoras) ?></span></div>

                        <?php if($saldoFavor > 0): ?>
                        <div class="sheet-line"><span>(+) Ingresos extra</span><span><?= formatCurrency($saldoFavor) ?></span></div>
                        <?php if($cierre['saldo_concepto']): ?>
                            <div class="sheet-line-note">(<?= e($cierre['saldo_concepto']) ?>)</div>
                        <?php endif; ?>
                        <?php endif; ?>

                        <?php if($descuento > 0): ?>
                        <div class="sheet-line"><span>(−) Descuentos / adelantos</span><span>− <?= formatCurrency($descuento) ?></span></div>
                        <?php if($cierre['descuento_creditos_concepto']): ?>
                            <div class="sheet-line-note">(<?= e($cierre['descuento_creditos_concepto']) ?>)</div>
                        <?php endif; ?>
                        <?php endif; ?>

                        <div class="sheet-grand"><strong>TOTAL A PAGAR</strong><span><?= formatCurrency($totalPagar) ?></span></div>
                    </div>

                    <div class="sheet-signs">
                        <div class="sheet-sign"><strong>Firma empleado</strong><small><?= e($cierre['zona']) ?></small></div>
                        <div class="sheet-sign"><strong>Firma responsable</strong></div>
                    </div>

                    <div class="sheet-foot">Documento generado por el Sistema de Gestión.</div>
                </div>
            </div>
        </div>
    </main>
</body>
</html>
