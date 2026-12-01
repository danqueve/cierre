<?php
/**
 * Validación de lo que se carga en los formularios. Funciones puras (sin base de datos ni sesión).
 *
 * Todas reciben el texto tal como llega por POST y acumulan los problemas en $errores (mensajes en castellano,
 * listos para mostrar). Nunca confían en el navegador: el servidor valida siempre.
 * Los importes se devuelven redondeados a centavos (redondear() de calculos.php).
 */

/** Importe máximo aceptado en un campo de dinero (DECIMAL(10,2) admite hasta 99.999.999,99). */
const IMPORTE_MAXIMO = 99999999.99;

/** Primera fecha que se acepta al cargar datos. */
const FECHA_MINIMA_CARGA = '2024-01-01';

/**
 * Recorta y limpia un texto libre (concepto, observación, motivo, nombre de catálogo). El escape para mostrarlo se hace
 * en la salida. Quita los caracteres de 4 bytes (emojis y símbolos fuera del plano básico): hay columnas de texto
 * utf8mb3 que no los admiten y, con el modo SQL estricto, el guardado entero fallaría con el error 1366.
 * Los acentos, la ñ y los símbolos comunes no se tocan.
 */
function limpiar_texto($valor, int $maximo = 255): string
{
    $t = trim((string)($valor ?? ''));
    $t = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $t) ?? '';   // sin caracteres de control
    $t = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $t) ?? '';              // sin emojis ni otros de 4 bytes
    $t = trim(preg_replace('/\s+/u', ' ', $t) ?? '');   // el recorte va al final: al quitar un emoji puede quedar un espacio suelto
    return mb_substr($t, 0, $maximo);
}

/**
 * Importe de dinero >= 0. Vacío = 0. Un valor inválido suma un error y devuelve 0.
 * @param mixed $valor
 */
function validar_importe($valor, string $etiqueta, array &$errores, float $maximo = IMPORTE_MAXIMO): float
{
    $t = trim((string)($valor ?? ''));
    if ($t === '') {
        return 0.0;
    }
    if (!is_numeric($t)) {
        $errores[] = "$etiqueta no es un número.";
        return 0.0;
    }
    $n = (float)$t;
    if (!is_finite($n)) {
        $errores[] = "$etiqueta no es un número válido.";
        return 0.0;
    }
    if ($n < 0) {
        $errores[] = "$etiqueta no puede ser negativo.";
        return 0.0;
    }
    if ($n > $maximo) {
        $errores[] = "$etiqueta es demasiado grande.";
        return 0.0;
    }
    return redondear($n);
}

/**
 * Porcentaje entre 0 y 100. Vacío = $porDefecto.
 * @param mixed $valor
 */
function validar_porcentaje($valor, string $etiqueta, array &$errores, float $porDefecto = COMISION_DEFAULT): float
{
    $t = trim((string)($valor ?? ''));
    if ($t === '') {
        return $porDefecto;
    }
    if (!is_numeric($t) || (float)$t < 0 || (float)$t > 100) {
        $errores[] = "$etiqueta tiene que ser un número entre 0 y 100.";
        return $porDefecto;
    }
    return redondear((float)$t);
}

/**
 * Hora 'HH:MM' o 'HH:MM:SS' -> 'HH:MM:SS' para guardar. Vacío = null (sin dato). Inválida: error y null.
 * @param mixed $valor
 */
function validar_hora($valor, string $etiqueta, array &$errores): ?string
{
    $t = trim((string)($valor ?? ''));
    if ($t === '') {
        return null;
    }
    $min = hora_a_minutos($t);
    if ($min === null) {
        $errores[] = "$etiqueta no es una hora válida.";
        return null;
    }
    return sprintf('%02d:%02d:00', intdiv($min, 60), $min % 60);
}

/**
 * Fecha de carga AAAA-MM-DD: real, no anterior a FECHA_MINIMA_CARGA y no posterior a hoy.
 * Devuelve la fecha o null (con el error cargado).
 * @param mixed $valor
 */
function validar_fecha_carga($valor, string $etiqueta, array &$errores, string $hoy): ?string
{
    $t = trim((string)($valor ?? ''));
    if ($t === '' || !fecha_valida($t)) {
        $errores[] = "$etiqueta no es una fecha válida.";
        return null;
    }
    if ($t < FECHA_MINIMA_CARGA) {
        $errores[] = "$etiqueta es anterior al " . date('d/m/Y', strtotime(FECHA_MINIMA_CARGA)) . '.';
        return null;
    }
    if ($t > $hoy) {
        $errores[] = "$etiqueta no puede ser una fecha futura.";
        return null;
    }
    return $t;
}

/** 'LUNES'…'SABADO' o null si no es uno de los días válidos. @param mixed $valor */
function validar_dia($valor): ?string
{
    $d = (string)($valor ?? '');
    return in_array($d, DIAS, true) ? $d : null;
}

/** Exige un concepto cuando hay un importe mayor a cero (gasto, saldo a favor, descuento). */
function exigir_concepto(float $importe, string $concepto, string $etiqueta, array &$errores): void
{
    if ($importe > 0 && $concepto === '') {
        $errores[] = "Falta el concepto de $etiqueta.";
    }
}

function validar_motivo_cierre(string $motivo): string
{
    $motivo = trim($motivo);
    if (mb_strlen($motivo) > 255) {
        throw new InvalidArgumentException('El motivo debe tener entre 10 y 255 caracteres.');
    }
    $motivo = limpiar_texto($motivo);
    if (mb_strlen($motivo) < 10) {
        throw new InvalidArgumentException('El motivo debe tener entre 10 y 255 caracteres.');
    }
    return $motivo;
}
