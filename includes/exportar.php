<?php

declare(strict_types=1);

/**
 * Exportación a CSV para Excel en castellano (es-AR). Funciones puras.
 *
 *  - UTF-8 con BOM, para que Excel respete las tildes.
 *  - Separador ";" y coma decimal, como espera Excel con la configuración regional argentina.
 *  - Los importes van con dos decimales y SIN separador de miles, así Excel los toma como número.
 *  - Un texto que empieza con = + - @ (o tabulación / retorno) se neutraliza con un apóstrofo: Excel lo interpretaría
 *    como una fórmula (inyección de fórmulas con nombres de zona o conceptos cargados por usuarios).
 */

/** Importe como texto de Excel es-AR: 1234.5 → "1234,50". @param mixed $valor */
function csv_importe($valor): string
{
    $v = redondear($valor);
    if (abs($v) < 0.005) {
        $v = 0.0;   // evita "-0,00"
    }
    return number_format($v, 2, ',', '');
}

/**
 * Una celda lista para escribir. Los enteros van tal cual, los decimales como importe y el resto como texto.
 * @param mixed $valor
 */
function csv_celda($valor): string
{
    if ($valor === null) {
        return '';
    }
    if (is_int($valor)) {
        return (string)$valor;
    }
    if (is_float($valor)) {
        return csv_importe($valor);
    }
    $texto = (string)$valor;
    if ($texto !== '' && strpos("=+-@\t\r", $texto[0]) !== false) {
        $texto = "'" . $texto;
    }
    if (strpbrk($texto, ";\"\r\n") !== false) {
        $texto = '"' . str_replace('"', '""', $texto) . '"';
    }
    return $texto;
}

/** Una fila del CSV (termina en CRLF). @param array<int, mixed> $celdas */
function csv_fila(array $celdas): string
{
    return implode(';', array_map('csv_celda', $celdas)) . "\r\n";
}

/** Documento completo con el BOM de UTF-8. @param array<int, array<int, mixed>> $filas */
function csv_documento(array $filas): string
{
    $salida = "\xEF\xBB\xBF";
    foreach ($filas as $fila) {
        $salida .= csv_fila($fila);
    }
    return $salida;
}

/**
 * Filas del CSV del reporte mensual de cobranzas: las mismas cifras que la pantalla (salen del mismo $reporte).
 *
 * @param array<string, mixed> $reporte lo que devuelve armar_reporte_cobranzas()
 * @return array<int, array<int, mixed>>
 */
function filas_csv_cobranzas(array $reporte): array
{
    $periodo = MESES_ES[$reporte['mes']] . ' ' . $reporte['anio'];
    $criterio = $reporte['criterio'] === 'fecha'
        ? 'Por fecha de cobro (cada día en su mes; saldo y descuento en el mes del sábado)'
        : 'Por semana (cada cierre entero en el mes de su lunes)';
    $filas = [
        ['Reporte mensual de cobranzas'],
        ['Periodo', $periodo],
        ['Zona', $reporte['zona'] === 'todas' ? 'Todas las zonas' : $reporte['zona']],
        ['Criterio', $criterio],
        [],
        [$reporte['es_detalle'] ? 'Semana del' : 'Zona', 'Cierres', 'Efectivo', 'Transferencias', 'Total bruto', 'Comisión', 'Gastos', 'Saldo a favor', 'Descuento de créditos', 'Neto final'],
    ];
    foreach ($reporte['desglose']['filas'] as $f) {
        $titulo = $reporte['es_detalle'] ? date('d/m/Y', strtotime($f['clave'])) : $f['clave'];
        if (!empty($f['compartida_con'])) {
            $titulo .= ' (compartida con ' . mb_strtolower(nombre_mes_de_clave($f['compartida_con'])) . ')';
        }
        $filas[] = [$titulo, $f['cierres'], $f['efectivo'], $f['transferencia'], $f['bruto'], $f['comision'], $f['gastos'], $f['saldo'], $f['descuento'], $f['neto']];
    }
    $t = $reporte['desglose']['totales'];
    $filas[] = ['TOTALES', $t['cierres'], $t['efectivo'], $t['transferencia'], $t['bruto'], $t['comision'], $t['gastos'], $t['saldo'], $t['descuento'], $t['neto']];
    $c = $reporte['comparacion'];
    $filas[] = [];
    $filas[] = ['Total bruto del mes con cada criterio'];
    $filas[] = ['Por semana', $c['semana']['bruto']];
    $filas[] = ['Por fecha de cobro', $c['fecha']['bruto']];
    $filas[] = ['Diferencia', $c['diferencia_bruto']];
    return $filas;
}

/**
 * Filas del CSV del reporte mensual de jornales por empleado.
 *
 * @param array<string, mixed> $reporte lo que devuelve armar_reporte_jornales()
 * @return array<int, array<int, mixed>>
 */
function filas_csv_jornales(array $reporte): array
{
    $filas = [
        ['Reporte mensual de jornales'],
        ['Periodo', MESES_ES[$reporte['mes']] . ' ' . $reporte['anio']],
        ['Criterio', 'Cada recibo semanal cuenta en el mes de su lunes'],
        [],
        ['Empleado', 'Semanas', 'Horas', 'Subtotal horas', 'Ingresos extra', 'Descuentos', 'Total a pagar', 'Turnos incompletos'],
    ];
    foreach ($reporte['desglose']['filas'] as $f) {
        $filas[] = [$f['clave'], $f['semanas'], (float)round($f['minutos'] / 60, 2), $f['subtotal'], $f['extras'], $f['descuento'], $f['total'], $f['turnos_invalidos']];
    }
    $t = $reporte['desglose']['totales'];
    $filas[] = ['TOTALES', $t['semanas'], (float)round($t['minutos'] / 60, 2), $t['subtotal'], $t['extras'], $t['descuento'], $t['total'], $t['turnos_invalidos']];
    return $filas;
}

/**
 * Filas del CSV de los fichajes de una semana: una por empleado y día con marcas. Los que ya están liquidados salen con
 * los horarios que se pagaron, igual que en la pantalla.
 *
 * @param array<int, array<string, mixed>> $resumen lo que devuelve asis_resumen_semana()
 * @return array<int, array<int, mixed>>
 */
function filas_csv_fichajes(array $resumen, string $lunes): array
{
    $filas = [
        ['Fichajes de la semana'],
        ['Semana del', date('d/m/Y', strtotime($lunes))],
        [],
        ['Empleado', 'Fecha', 'Día', 'Marcas', 'Entrada', 'Salida', 'Horas', 'Tardanza (min)', 'Observaciones', 'Estado de la semana'],
    ];
    foreach ($resumen as $emp) {
        $pagado = $emp['liquidado'];
        foreach ($emp['semana']['dias'] as $fecha => $j) {
            $marcas = $emp['marcas'][$fecha] ?? [];
            $pago = $pagado !== null && $j['dia'] !== null ? ($pagado['dias'][$j['dia']] ?? null) : null;
            if ($marcas === [] && $pago === null) {
                continue;
            }
            $entrada = $salida = '';
            $minutos = 0;
            if ($pagado !== null) {
                if ($pago !== null) {
                    [$entrada, $salida, $minutos] = [$pago['entrada'], $pago['salida'], $pago['minutos']];
                }
            } elseif ($j['estado'] === 'completa') {
                [$entrada, $salida, $minutos] = [substr((string)$j['entrada'], 0, 5), substr((string)$j['salida'], 0, 5), $j['minutos']];
            }

            $horas = [];
            $notas = [];
            foreach ($marcas as $m) {
                if ($m['anulada']) {
                    $notas[] = $m['hora'] . ' anulada: ' . $m['motivo_anulacion'];
                    continue;
                }
                $horas[] = $m['hora'];
                if ($m['origen'] === 'manual') {
                    $notas[] = $m['hora'] . ' a mano: ' . $m['motivo'];
                }
                $demora = asis_texto_demora($m['demora_seg']);
                if ($demora !== null) {
                    $notas[] = $m['hora'] . ' ' . $demora;
                }
            }
            foreach ($j['avisos'] as $aviso) {
                if ($aviso !== 'tardanza') {
                    $notas[] = asis_texto_aviso($aviso);
                }
            }

            $filas[] = [
                $emp['nombre'], date('d/m/Y', strtotime($fecha)), explode(' ', asis_fecha_corta($fecha))[0], implode(' ', $horas),
                $entrada, $salida, (float)round($minutos / 60, 2), (int)$j['tardanza'], implode('. ', $notas), $emp['situacion']['texto'],
            ];
        }
    }
    return $filas;
}

/** Nombre del archivo del reporte: tipo, mes, criterio y, si es el detalle de una zona, la zona. @param array<string, mixed> $reporte */
function nombre_csv_reporte(string $tipo, array $reporte): string
{
    $periodo = $reporte['anio'] . '-' . sprintf('%02d', $reporte['mes']);
    if ($tipo === 'jornales') {
        return csv_nombre_archivo('jornales_' . $periodo);
    }
    return csv_nombre_archivo('cobranzas_' . $periodo . '_' . $reporte['criterio'] . ($reporte['es_detalle'] ? '_' . $reporte['zona'] : ''));
}

/** Nombre de archivo seguro (solo letras, números, guion y guion bajo) con la extensión .csv. */
function csv_nombre_archivo(string $base): string
{
    $limpio = preg_replace('/[^A-Za-z0-9_-]+/', '_', $base) ?? '';
    $limpio = trim($limpio, '_');
    return ($limpio !== '' ? $limpio : 'reporte') . '.csv';
}
