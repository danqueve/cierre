<?php
// Datos del reporte mensual de cobranzas (compartido por reportes_mensuales.php y ver_impresion_reporte.php).
// Los cálculos y la lectura de la base están en includes/reportes.php y includes/reportes_bd.php; la exportación a CSV
// (exportar.php) usa las mismas funciones, así los números nunca difieren entre la pantalla, la hoja impresa y el archivo.

$reporte = armar_reporte_cobranzas($pdo, $_GET);

$mes_actual   = sprintf('%02d', $reporte['mes']);
$anio_actual  = $reporte['anio'];
$zona_filtro  = $reporte['zona'];            // 'todas' o una zona del catálogo
$criterio     = $reporte['criterio'];        // 'semana' | 'fecha'
$zonas_lista  = $reporte['zonas_lista'];
$es_detalle   = $reporte['es_detalle'];
$comparacion  = $reporte['comparacion'];     // los dos criterios lado a lado y las semanas que explican la diferencia

$meses = [];
foreach (MESES_ES as $numero => $nombre) {
    $meses[sprintf('%02d', $numero)] = $nombre;
}
$etiqueta_criterio = $criterio === 'fecha' ? 'por fecha de cobro' : 'por semana';
$titulo_reporte    = $reporte['titulo'];
$columna_principal = $es_detalle ? 'Semana del' : 'Zona';

// Filas ya calculadas para la vista. Mismo neto que el "Total final" de cada liquidación (ver_cierre.php):
// bruto − (comisión + saldo a favor) + retención de créditos.
$filas = [];
foreach ($reporte['desglose']['filas'] as $fila) {
    $filas[] = [
        'titulo'         => $es_detalle ? date('d/m/Y', strtotime($fila['clave'])) : $fila['clave'],
        'efectivo'       => $fila['efectivo'],
        'transf'         => $fila['transferencia'],
        'bruto'          => $fila['bruto'],
        'comision'       => $fila['comision'],
        'gastos'         => $fila['gastos'],
        'neto'           => $fila['neto'],
        'compartida_con' => $fila['compartida_con'],   // 'AAAA-MM' del otro mes si la semana se reparte entre dos
    ];
}

$totales    = $reporte['desglose']['totales'];
$g_efectivo = $totales['efectivo'];
$g_transf   = $totales['transferencia'];
$g_bruto    = $totales['bruto'];
$g_comision = $totales['comision'];
$g_gastos   = $totales['gastos'];
$g_neto     = $totales['neto'];
