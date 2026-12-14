<?php
require __DIR__ . '/includes/db.php';
requiere_permiso('asistencia.ver');
exigir_esquema($pdo, ESQUEMA_ASISTENCIA);

$hoy = date('Y-m-d');
$domingo = dia_de_fecha($hoy) === null;
$resumen = asis_resumen_hoy($pdo, $hoy);
$tablets = array_values(array_filter(asis_tablets($pdo), static fn(array $t): bool => $t['activo']));
$esAdmin = puede('asistencia.gestionar');

$cuenta = ['trabajando' => 0, 'salio' => 0, 'sin_fichar' => 0, 'tarde' => 0];
foreach ($resumen['empleados'] as $fila) {
    $codigo = $fila['situacion']['codigo'];
    if (isset($cuenta[$codigo])) {
        $cuenta[$codigo]++;
    }
    if ($fila['jornada']['tardanza'] > 0) {
        $cuenta['tarde']++;
    }
}
$etiquetas = ['trabajando' => 'tag-marino', 'salio' => 'tag-niebla', 'sin_fichar' => 'tag-outline', 'revisar' => 'imp-tag-alerta'];
$flash = flash_get();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Asistencia de hoy</title>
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
        <div class="imp-dash-head">
            <div class="imp-page-head">
                <span class="imp-kicker sage">Asistencia</span>
                <h1>Hoy</h1>
                <p><?= e(asis_fecha_corta($hoy)) ?> · datos de las <?= e(date('H:i')) ?></p>
            </div>
            <div class="imp-row">
                <?php include __DIR__ . '/includes/asistencia_tabs.php'; ?>
                <a class="btn btn-secondary" href="asistencia.php">Actualizar</a>
            </div>
        </div>

        <?php if ($domingo): ?>
            <p class="imp-nota" role="status">Los domingos no se ficha.</p>
        <?php endif; ?>

        <?php if (!$tablets): ?>
            <p class="imp-nota alerta" role="status">
                No hay ninguna tablet activada, así que nadie puede fichar.
                <?php if ($esAdmin): ?><a href="asistencia_ajustes.php">Activar una tablet</a>.<?php else: ?>Pedile a un administrador que la active.<?php endif; ?>
            </p>
        <?php else: ?>
            <?php foreach ($tablets as $t): ?>
                <p class="imp-nota<?= $t['callada'] ? ' alerta' : '' ?>" role="status">
                    Tablet <strong><?= e($t['nombre']) ?></strong>: última conexión <?= e(asis_hace($t['sin_contacto_seg'])) ?>.
                    <?php if ($t['callada']): ?>Puede haber marcas guardadas en la tablet que todavía no llegaron: revisá que tenga internet.<?php endif; ?>
                </p>
            <?php endforeach; ?>
        <?php endif; ?>

        <?php if (!$domingo): ?>
            <div class="imp-kpi-row imp-asis-kpis">
                <div class="imp-kpi-card"><span class="imp-kpi-label">Trabajando</span><span class="imp-kpi-value"><?= $cuenta['trabajando'] ?></span></div>
                <div class="imp-kpi-card"><span class="imp-kpi-label">Ya salieron</span><span class="imp-kpi-value"><?= $cuenta['salio'] ?></span></div>
                <div class="imp-kpi-card"><span class="imp-kpi-label">Sin fichar</span><span class="imp-kpi-value"><?= $cuenta['sin_fichar'] ?></span></div>
                <div class="imp-kpi-card<?= $cuenta['tarde'] ? ' alerta' : '' ?>"><span class="imp-kpi-label">Llegaron tarde</span><span class="imp-kpi-value"><?= $cuenta['tarde'] ?></span></div>
            </div>
        <?php endif; ?>

        <section class="imp-section">
            <?php if (!$resumen['empleados']): ?>
                <p class="imp-empty">Todavía no hay empleados con PIN.
                    <?php if (puede('catalogos.gestionar')): ?><a href="catalogos.php">Cargalos en Catálogos</a>.<?php endif; ?></p>
            <?php else: ?>
                <div class="imp-scroll">
                    <table class="table imp-asis-tabla">
                        <thead><tr><th>Empleado</th><th>Entrada</th><th>Salida</th><th class="imp-extra">Horas</th><th>Estado</th></tr></thead>
                        <tbody>
                        <?php foreach ($resumen['empleados'] as $fila): $j = $fila['jornada']; ?>
                            <tr>
                                <th scope="row"><a href="fichajes.php#emp-<?= (int)$fila['id'] ?>"><?= e($fila['nombre']) ?></a></th>
                                <td>
                                    <?= e($j['entrada_real'] ?? '—') ?>
                                    <?php if ($j['tardanza'] > 0): ?><small class="imp-tarde">tarde <?= e(asis_duracion($j['tardanza'])) ?></small><?php endif; ?>
                                </td>
                                <td><?= e($j['salida_real'] ?? '—') ?></td>
                                <td class="imp-extra"><?= $j['estado'] === 'completa' ? e(formatHoras($j['minutos'])) : '—' ?></td>
                                <td><span class="tag <?= $etiquetas[$fila['situacion']['codigo']] ?? 'tag-neutral' ?>"><?= e($fila['situacion']['texto']) ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php if ($resumen['sin_pin']): ?>
                <p class="imp-ayuda">Sin PIN, no fichan: <?= e(implode(', ', $resumen['sin_pin'])) ?>.</p>
            <?php endif; ?>
        </section>
    </div>
</main>
</body>
</html>
