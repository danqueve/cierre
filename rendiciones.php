<?php
require __DIR__ . '/includes/db.php';
requiere_permiso('rendiciones.registrar');
exigir_esquema($pdo, ESQUEMA_RENDICIONES);

$lunesPredeterminado = semana_lunes(sumar_dias(date('Y-m-d'), -7));
$lunes = $lunesPredeterminado;
$errorConsulta = null;
$fechaConsulta = $_GET['lunes'] ?? null;
if ($fechaConsulta !== null) {
    try {
        if (!is_string($fechaConsulta)) {
            throw new InvalidArgumentException('La fecha de semana no es válida.');
        }
        $lunes = validar_lunes_semana($fechaConsulta);
    } catch (InvalidArgumentException $e) {
        $errorConsulta = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        $cierreId = filter_var($_POST['cierre_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $versionCierre = filter_var($_POST['version_cierre'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $versionRendicion = filter_var($_POST['version_rendicion'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($cierreId === false || $versionCierre === false || $versionRendicion === false) {
            throw new InvalidArgumentException('El cierre o su versión no son válidos.');
        }
        $lunesPost = $_POST['lunes'] ?? null;
        if (!is_string($lunesPost)) {
            throw new InvalidArgumentException('La fecha de semana no es válida.');
        }
        $lunes = validar_lunes_semana($lunesPost);
        $accion = $_POST['accion'] ?? '';
        if (!in_array($accion, ['guardar', 'conciliar'], true)) {
            throw new InvalidArgumentException('La acción solicitada no es válida.');
        }
        $observacion = is_string($_POST['observacion'] ?? null) ? $_POST['observacion'] : '';
        $motivo = is_string($_POST['motivo_conciliacion'] ?? null) ? $_POST['motivo_conciliacion'] : '';
        guardar_rendicion(
            $pdo,
            (int)$cierreId,
            (int)$versionCierre,
            (int)$versionRendicion,
            validar_importe_rendicion($_POST['efectivo_rendido'] ?? null, 'El efectivo rendido'),
            validar_importe_rendicion($_POST['transferencias_verificadas'] ?? null, 'Las transferencias verificadas'),
            $observacion,
            $accion === 'conciliar',
            $motivo
        );
        flash_set($accion === 'conciliar'
            ? 'La rendición fue conciliada y el cambio quedó auditado.'
            : 'La rendición fue guardada y el cambio quedó auditado.');
    } catch (PDOException $e) {
        error_log('[cierres] rendiciones.php: ' . $e->getMessage());
        flash_set('No se pudo guardar la rendición. No se aplicaron cambios.', 'error');
    } catch (InvalidArgumentException | RuntimeException | LogicException $e) {
        flash_set($e->getMessage(), 'error');
    }
    header('Location: rendiciones.php?lunes=' . rawurlencode($lunes));
    exit;
}

$st = $pdo->prepare(
    "SELECT c.id, c.zona, c.fecha_inicio, c.saldo_favor, c.descuento_creditos,
            c.porcentaje_comision, c.version, r.id AS rendicion_id,
            r.efectivo_rendido, r.transferencias_verificadas, r.esperado_efectivo,
            r.esperado_transferencias, r.diferencia, r.estado, r.observacion,
            r.motivo_conciliacion, r.registrado_por, r.registrado_en,
            r.conciliada_por, r.conciliada_en, r.version AS version_rendicion,
            r.version_cierre
       FROM cierres_semanales c
       LEFT JOIN rendiciones r ON r.cierre_id = c.id
      WHERE c.tipo = 'cobranza' AND c.vigente = 1 AND c.fecha_inicio = ?
      ORDER BY c.zona"
);
$st->execute([$lunes]);
$cierres = $st->fetchAll();

$stDias = $pdo->prepare('SELECT efectivo, transferencia, gasto_monto FROM detalles_diarios WHERE cierre_id = ? ORDER BY dia_semana');
$pendientesSemana = 0;
$faltanteSemana = 0.0;
$faltantePorZona = [];
foreach ($cierres as &$cierre) {
    $stDias->execute([(int)$cierre['id']]);
    $resumen = resumen_rendicion_cierre($cierre, $stDias->fetchAll());
    $cierre['resumen_rendicion'] = $resumen;
    $cierre['version_obsoleta'] = $cierre['rendicion_id'] !== null
        && (int)$cierre['version_cierre'] !== (int)$cierre['version'];
    if ($cierre['rendicion_id'] !== null) {
        $cierre['conciliacion_actual'] = conciliar_rendicion(
            $cierre['efectivo_rendido'],
            $cierre['transferencias_verificadas'],
            $resumen['esperado_efectivo'],
            $resumen['esperado_transferencias']
        );
    } else {
        $cierre['conciliacion_actual'] = null;
    }
    if ($cierre['rendicion_id'] === null
        || $cierre['version_obsoleta']
        || $cierre['estado'] !== 'conciliada') {
        $pendientesSemana++;
    }
    if ($cierre['conciliacion_actual'] !== null) {
        $faltante = max(0.0, -$cierre['conciliacion_actual']['diferencia']);
        $faltanteSemana = redondear($faltanteSemana + $faltante);
        if ($faltante > 0) {
            $faltantePorZona[$cierre['zona']] = redondear(($faltantePorZona[$cierre['zona']] ?? 0) + $faltante);
        }
    }
}
unset($cierre);
arsort($faltantePorZona);

$flash = flash_get();
$esAdminRendicion = puede('rendiciones.conciliar');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Rendiciones</title>
    <link rel="stylesheet" href="<?= asset('assets/css/skyline.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/imperio.css') ?>">
    <script src="<?= asset('assets/vendor/lucide-1.84.0.min.js') ?>"></script>
    <script src="<?= asset('assets/js/main.js') ?>" defer></script>
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>
<main class="imp-main">
    <?= toast_container($flash['m'] ?? null, $flash['t'] ?? 'success') ?>
    <div class="imp-page">
        <div class="imp-page-head">
            <span class="imp-kicker sage">Control financiero</span>
            <h1>Rendiciones de cobranzas</h1>
            <p>Registrá el efectivo recibido y verificá las transferencias contra los importes esperados de cada liquidación.</p>
        </div>
        <?php if ($errorConsulta !== null): ?>
            <div class="imp-errores" role="alert"><?= e($errorConsulta) ?> Se muestra la última semana completa.</div>
        <?php endif; ?>
        <form method="get" class="imp-section" style="margin-bottom:16px;">
            <div class="imp-row">
                <label class="field">Semana (lunes)
                    <input class="input on-light" type="date" name="lunes" value="<?= e($lunes) ?>" required>
                </label>
                <button class="btn btn-primary" type="submit">Revisar semana</button>
            </div>
        </form>

        <section class="imp-hist-kpis" aria-label="Resumen de rendiciones de la semana">
            <div class="imp-hist-kpi"><span>Rendiciones pendientes</span><strong><?= $pendientesSemana ?></strong></div>
            <div class="imp-hist-kpi"><span>Faltantes detectados</span><strong><?= e(formatCurrency($faltanteSemana)) ?></strong></div>
        </section>
        <?php if ($faltantePorZona): ?>
            <section class="imp-section" style="margin-bottom:14px;">
                <h2>Faltantes por cobrador</h2>
                <ul>
                    <?php foreach ($faltantePorZona as $zona => $faltante): ?>
                        <li><?= e($zona) ?>: <strong><?= e(formatCurrency($faltante)) ?></strong></li>
                    <?php endforeach; ?>
                </ul>
            </section>
        <?php endif; ?>

        <?php if (!$cierres): ?>
            <p class="imp-empty">No hay cierres de cobranza vigentes para esta semana.</p>
        <?php endif; ?>
        <?php foreach ($cierres as $cierre): ?>
            <?php
            $conciliacion = $cierre['conciliacion_actual'];
            // Conciliada y sin cambios en la liquidación: solo un administrador puede modificarla
            $soloLectura = !$esAdminRendicion
                && rendicion_conciliada_vigente($cierre['estado'] ?? null, $cierre['version_cierre'] ?? -1, $cierre['version']);
            $estadoVisible = $cierre['version_obsoleta']
                ? 'Pendiente de revisar'
                : (($cierre['estado'] ?? null) === 'conciliada'
                    ? ($cierre['resumen_rendicion']['empresa_debe'] > 0 ? 'Empresa debe al cobrador' : 'Conciliada')
                    : (($conciliacion && $conciliacion['diferencia'] != 0) ? ucfirst($conciliacion['estado']) : 'Pendiente'));
            ?>
            <section class="imp-section" style="margin-bottom:14px;">
                <div class="imp-row" style="justify-content:space-between;align-items:flex-start;">
                    <div>
                        <span class="imp-kicker sage">Cierre #<?= (int)$cierre['id'] ?></span>
                        <h2><?= e($cierre['zona']) ?></h2>
                        <p>Estado: <strong><?= e($estadoVisible) ?></strong>
                            <?php if ($cierre['conciliada_en']): ?>
                                · conciliada el <?= e($cierre['conciliada_en']) ?>
                            <?php endif; ?>
                        </p>
                        <?php if ($cierre['version_obsoleta']): ?>
                            <p class="imp-errores" role="status">La liquidación cambió después de la rendición. Revisá los nuevos importes y guardá de nuevo para conciliarla.</p>
                        <?php endif; ?>
                    </div>
                    <div>
                        <p>Efectivo esperado: <strong><?= e(formatCurrency($cierre['resumen_rendicion']['esperado_efectivo'])) ?></strong></p>
                        <?php if ($cierre['resumen_rendicion']['empresa_debe'] > 0): ?>
                            <p>La empresa debe al cobrador: <strong><?= e(formatCurrency($cierre['resumen_rendicion']['empresa_debe'])) ?></strong></p>
                        <?php endif; ?>
                        <p>Transferencias esperadas: <strong><?= e(formatCurrency($cierre['resumen_rendicion']['esperado_transferencias'])) ?></strong></p>
                    </div>
                </div>
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="lunes" value="<?= e($lunes) ?>">
                    <input type="hidden" name="cierre_id" value="<?= (int)$cierre['id'] ?>">
                    <input type="hidden" name="version_cierre" value="<?= (int)$cierre['version'] ?>">
                    <input type="hidden" name="version_rendicion" value="<?= (int)($cierre['version_rendicion'] ?? 0) ?>">
                    <div class="imp-row">
                        <label class="field">Efectivo rendido
                            <input class="input on-light" type="number" name="efectivo_rendido" min="0" max="99999999.99" step="0.01" value="<?= e((string)($cierre['efectivo_rendido'] ?? '0.00')) ?>" required<?= $soloLectura ? ' readonly' : '' ?>>
                        </label>
                        <label class="field">Transferencias verificadas
                            <input class="input on-light" type="number" name="transferencias_verificadas" min="0" max="99999999.99" step="0.01" value="<?= e((string)($cierre['transferencias_verificadas'] ?? '0.00')) ?>" required<?= $soloLectura ? ' readonly' : '' ?>>
                        </label>
                        <label class="field">Observación
                            <input class="input on-light" type="text" name="observacion" maxlength="255" value="<?= e($cierre['observacion'] ?? '') ?>"<?= $soloLectura ? ' readonly' : '' ?>>
                        </label>
                    </div>
                    <?php if ($conciliacion): ?>
                        <p>Diferencia actual: <strong><?= e(formatCurrency($conciliacion['diferencia'])) ?></strong>
                            <?php if ($cierre['conciliada_por']): ?> · conciliada por usuario ID <?= (int)$cierre['conciliada_por'] ?><?php endif; ?>
                        </p>
                    <?php endif; ?>
                    <div class="imp-row">
                        <?php if ($soloLectura): ?>
                            <p role="status">Rendición conciliada: solo un administrador puede modificarla.</p>
                        <?php else: ?>
                            <button class="btn btn-secondary" type="submit" name="accion" value="guardar">Guardar rendición</button>
                        <?php endif; ?>
                        <?php if ($esAdminRendicion): ?>
                            <label class="field">Motivo si hay diferencia (obligatorio, 10–255 caracteres)
                                <input class="input on-light" type="text" name="motivo_conciliacion" minlength="10" maxlength="255">
                            </label>
                            <button class="btn btn-primary" type="submit" name="accion" value="conciliar">Conciliar</button>
                        <?php endif; ?>
                    </div>
                </form>
            </section>
        <?php endforeach; ?>
    </div>
</main>
</body>
</html>
