<?php
/**
 * Exportación de los reportes mensuales a CSV para Excel (castellano).
 *   exportar.php?tipo=cobranzas&mes=11&anio=2026&zona=todas&criterio=semana
 *   exportar.php?tipo=jornales&mes=11&anio=2026
 *   exportar.php?tipo=fichajes&lunes=2026-11-30        (asistencia: las marcas de una semana)
 * Usa las mismas funciones que las pantallas (includes/reportes_bd.php): el archivo siempre coincide con lo que se ve.
 * Las filas se arman en includes/exportar.php, donde las prueban los tests.
 */
require __DIR__ . '/includes/db.php';
requiere_permiso('reportes.ver');

$tipo = $_GET['tipo'] ?? '';
$tipo = in_array($tipo, ['jornales', 'fichajes'], true) ? $tipo : 'cobranzas';

if ($tipo === 'fichajes') {
    if (!puede('asistencia.ver')) {
        denegar_acceso();
    }
    exigir_esquema($pdo, ESQUEMA_ASISTENCIA);
    $pedida = $_GET['lunes'] ?? null;
    $lunes = semana_lunes(is_string($pedida) && fecha_valida($pedida) && $pedida >= FECHA_MINIMA_CARGA ? $pedida : date('Y-m-d'));
    $filas = filas_csv_fichajes(asis_resumen_semana($pdo, $lunes), $lunes);
    $nombre = csv_nombre_archivo('fichajes_' . $lunes);
} elseif ($tipo === 'jornales') {
    $reporte = armar_reporte_jornales($pdo, $_GET);
    $filas = filas_csv_jornales($reporte);
    $nombre = nombre_csv_reporte($tipo, $reporte);
} else {
    $reporte = armar_reporte_cobranzas($pdo, $_GET);
    $filas = filas_csv_cobranzas($reporte);
    $nombre = nombre_csv_reporte($tipo, $reporte);
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $nombre . '"');
header('Cache-Control: no-store');
echo csv_documento($filas);
