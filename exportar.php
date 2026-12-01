<?php
/**
 * Exportación de los reportes mensuales a CSV para Excel (castellano).
 *   exportar.php?tipo=cobranzas&mes=11&anio=2026&zona=todas&criterio=semana
 *   exportar.php?tipo=jornales&mes=11&anio=2026
 * Usa las mismas funciones que las pantallas (includes/reportes_bd.php): el archivo siempre coincide con lo que se ve.
 * Las filas se arman en includes/exportar.php, donde las prueban los tests.
 */
require __DIR__ . '/includes/db.php';
requiere_permiso('reportes.ver');

$tipo = (($_GET['tipo'] ?? '') === 'jornales') ? 'jornales' : 'cobranzas';

if ($tipo === 'jornales') {
    $reporte = armar_reporte_jornales($pdo, $_GET);
    $filas = filas_csv_jornales($reporte);
} else {
    $reporte = armar_reporte_cobranzas($pdo, $_GET);
    $filas = filas_csv_cobranzas($reporte);
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . nombre_csv_reporte($tipo, $reporte) . '"');
header('Cache-Control: no-store');
echo csv_documento($filas);
