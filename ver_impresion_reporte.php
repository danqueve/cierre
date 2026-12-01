<?php
require __DIR__ . '/includes/db.php';
// 1. Validar Sesión
requiere_permiso('reportes.ver');

// 2. Filtros y datos (misma lógica que reportes_mensuales.php)
require __DIR__ . '/includes/reporte_datos.php';
$mostrar_comision = ($zona_filtro !== 'todas');
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" type="image/png" href="assets/img/logo.png">
    <title>Imprimir Reporte - <?= e($meses[$mes_actual]) ?> <?= $anio_actual ?></title>
    <link rel="stylesheet" href="<?= asset('assets/css/skyline.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/imperio.css') ?>">
    <script src="<?= asset('assets/vendor/lucide-1.84.0.min.js') ?>"></script>
    <script src="<?= asset('assets/js/main.js') ?>" defer></script>
</head>
<body data-auto-print="1">
    <?php include __DIR__ . '/includes/header.php'; ?>

    <main class="imp-main">
        <div class="sheet-page">
            <div class="sheet-toolbar no-print">
                <div class="imp-page-head">
                    <span class="imp-kicker">Vista de impresión · A4</span>
                    <h2>Reporte de <?= e($meses[$mes_actual]) ?> <?= $anio_actual ?></h2>
                </div>
                <button type="button" data-print class="btn btn-primary">
                    <i data-lucide="printer" style="width:16px; height:16px;"></i> Imprimir / Guardar PDF
                </button>
            </div>

            <?php require __DIR__ . '/includes/reporte_hoja.php'; ?>
        </div>
    </main>

</body>
</html>
