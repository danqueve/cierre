<?php

declare(strict_types=1);

/**
 * Asistencia: fichaje de entrada y salida con PIN en una tablet (migración 008).
 *
 * Funciones puras: no tocan la base ni la sesión (lo que usa la base está en asistencia_bd.php).
 * Reglas acordadas (docs/PLAN_ASISTENCIA.md):
 *  - Una jornada por día. La ENTRADA es la primera marca del día y la SALIDA es la última; las del medio no cuentan.
 *  - Lunes a sábado. El domingo no se ficha ni se liquida.
 *  - Se paga todo el tiempo fichado, también antes de la hora de entrada o después de la de salida.
 *  - La tolerancia vale solo para la entrada: si llega hasta N minutos tarde se cuenta desde la hora de entrada;
 *    si llega más tarde se cuenta desde la hora real y queda marcada la tardanza.
 *  - Ninguna jornada cruza la medianoche: cada día se arma con las marcas de su propia fecha.
 *  - Todo se calcula al minuto, como lo ve el empleado en el reloj: 08:05:59 es 08:05.
 *
 * Qué entra a la liquidación: asis_a_detalles() devuelve los días en el mismo formato que detalles_diarios, así que
 * liquidar_jornal() y todo lo que ya lee jornales (recibo, reportes, historial) sigue funcionando sin cambios.
 */

const ASIS_PIN_LARGO       = 5;
const ASIS_TOLERANCIA_MAX  = 60;   // minutos
const ASIS_SEPARACION_MIN  = 2;    // dos marcas a menos de 2 minutos son el mismo toque (la tablet ya lo bloquea)
const ASIS_JORNADA_CORTA   = 60;   // una jornada de menos de 1 hora se avisa (puede ser un toque de más)
const ASIS_CONFIG_DEFECTO  = ['hora_entrada' => '08:00', 'hora_salida' => '17:00', 'tolerancia_min' => 5];

/** Avisos que impiden liquidar hasta que el administrador corrija las marcas. */
const ASIS_AVISOS_A_REVISAR = ['falta_salida', 'jornada_larga', 'domingo'];

// ═══════════════════════════════════════════════════════
//  CONFIGURACIÓN DE HORARIO
// ═══════════════════════════════════════════════════════

/** minutos desde las 00:00 -> 'HH:MM' */
function asis_hhmm(int $minutos): string
{
    return sprintf('%02d:%02d', intdiv($minutos, 60), $minutos % 60);
}

/**
 * Configuración con tipos y valores por defecto a partir de las filas de asis_config (clave => texto).
 * Un valor que falta o no es válido se reemplaza por el de ASIS_CONFIG_DEFECTO.
 *
 * @param array<string, mixed> $filas
 * @return array{hora_entrada: string, hora_salida: string, tolerancia_min: int}
 */
function asis_config_normalizar(array $filas): array
{
    $cfg = ASIS_CONFIG_DEFECTO;

    $entrada = hora_a_minutos($filas['hora_entrada'] ?? null);
    $salida  = hora_a_minutos($filas['hora_salida'] ?? null);
    if ($entrada !== null && $salida !== null && $salida > $entrada) {
        $cfg['hora_entrada'] = asis_hhmm($entrada);
        $cfg['hora_salida']  = asis_hhmm($salida);
    }

    $tolerancia = filter_var($filas['tolerancia_min'] ?? null, FILTER_VALIDATE_INT);
    if ($tolerancia !== false && $tolerancia >= 0 && $tolerancia <= ASIS_TOLERANCIA_MAX) {
        $cfg['tolerancia_min'] = $tolerancia;
    }
    return $cfg;
}

/**
 * Valida lo que escribe el administrador en Ajustes. Devuelve la configuración o null (con los errores cargados).
 *
 * @param mixed $entrada
 * @param mixed $salida
 * @param mixed $tolerancia
 * @return array{hora_entrada: string, hora_salida: string, tolerancia_min: int}|null
 */
function asis_validar_config($entrada, $salida, $tolerancia, array &$errores): ?array
{
    $antes = count($errores);
    $e = hora_a_minutos(is_string($entrada) ? $entrada : null);
    $s = hora_a_minutos(is_string($salida) ? $salida : null);
    if ($e === null) {
        $errores[] = 'La hora de entrada no es válida.';
    }
    if ($s === null) {
        $errores[] = 'La hora de salida no es válida.';
    }
    if ($e !== null && $s !== null && $s <= $e) {
        $errores[] = 'La hora de salida tiene que ser posterior a la de entrada.';
    }
    $t = filter_var(is_string($tolerancia) ? trim($tolerancia) : $tolerancia, FILTER_VALIDATE_INT);
    if ($t === false || $t < 0 || $t > ASIS_TOLERANCIA_MAX) {
        $errores[] = 'La tolerancia tiene que ser un número de minutos entre 0 y ' . ASIS_TOLERANCIA_MAX . '.';
    }
    if (count($errores) > $antes) {
        return null;
    }
    return ['hora_entrada' => asis_hhmm((int)$e), 'hora_salida' => asis_hhmm((int)$s), 'tolerancia_min' => (int)$t];
}

// ═══════════════════════════════════════════════════════
//  UNA JORNADA
// ═══════════════════════════════════════════════════════

/**
 * Arma la jornada de un día con sus marcas.
 *
 * @param string   $fecha   AAAA-MM-DD
 * @param string[] $marcas  'AAAA-MM-DD HH:MM:SS' del empleado (sin las anuladas); en cualquier orden.
 *                          Las que no son de $fecha se ignoran.
 * @param array    $cfg     ver asis_config_normalizar()
 * @param string   $hoy     AAAA-MM-DD: un día de hoy con una sola marca está "en curso", no es un error
 *
 * estado: sin_marcas | completa | en_curso | falta_salida | domingo
 * avisos: falta_salida, jornada_larga, domingo (hay que corregir antes de liquidar: a_revisar = true)
 *         jornada_corta, marca_de_mas, tardanza (se muestran, pero no impiden liquidar)
 *
 * @return array{
 *   fecha: string, dia: ?string, estado: string, marcas: string[],
 *   entrada_real: ?string, salida_real: ?string, entrada: ?string, salida: ?string,
 *   minutos: int, tardanza: int, tolerancia: bool, marcas_de_mas: int, avisos: string[], a_revisar: bool
 * }
 */
function asis_jornada(string $fecha, array $marcas, array $cfg, string $hoy): array
{
    $dia = dia_de_fecha($fecha);   // null = domingo; lanza excepción si la fecha no es válida

    $mins = [];
    foreach ($marcas as $m) {
        $m = (string)$m;
        if (substr($m, 0, 10) !== $fecha) {
            continue;
        }
        $min = hora_a_minutos(substr($m, 11, 5));
        if ($min !== null) {
            $mins[] = $min;
        }
    }
    sort($mins);

    $jornada = [
        'fecha'         => $fecha,
        'dia'           => $dia,
        'estado'        => 'sin_marcas',
        'marcas'        => array_map('asis_hhmm', $mins),
        'entrada_real'  => null,
        'salida_real'   => null,
        'entrada'       => null,
        'salida'        => null,
        'minutos'       => 0,
        'tardanza'      => 0,
        'tolerancia'    => false,
        'marcas_de_mas' => 0,
        'avisos'        => [],
        'a_revisar'     => false,
    ];
    if ($mins === []) {
        return $jornada;
    }

    $n = count($mins);
    $primera = $mins[0];
    $ultima  = $mins[$n - 1];
    $jornada['entrada_real'] = asis_hhmm($primera);

    if ($dia === null) {
        $jornada['estado'] = 'domingo';
        $jornada['avisos'] = ['domingo'];
        $jornada['a_revisar'] = true;
        return $jornada;
    }

    // Tolerancia: solo en la entrada. Llegar antes de la hora se paga desde la hora real.
    $inicio = (int)hora_a_minutos($cfg['hora_entrada'] ?? ASIS_CONFIG_DEFECTO['hora_entrada']);
    $tolerancia = (int)($cfg['tolerancia_min'] ?? ASIS_CONFIG_DEFECTO['tolerancia_min']);
    $entrada = $primera;
    if ($primera > $inicio) {
        if ($primera <= $inicio + $tolerancia) {
            $entrada = $inicio;
            $jornada['tolerancia'] = true;
        } else {
            $jornada['tardanza'] = $primera - $inicio;
        }
    }
    $jornada['entrada'] = asis_hhmm($entrada) . ':00';

    // Con un solo toque (o varios pegados) no hay salida: hoy es "en curso", otro día es un error
    $completa = ($ultima - $primera) >= ASIS_SEPARACION_MIN;
    $avisos = [];
    if ($completa) {
        $jornada['estado'] = 'completa';
        $jornada['salida_real'] = asis_hhmm($ultima);
        $jornada['salida'] = asis_hhmm($ultima) . ':00';
        $jornada['minutos'] = $ultima - $entrada;
        $jornada['marcas_de_mas'] = $n - 2;
        if ($jornada['minutos'] > MAX_MINUTOS_TURNO) {
            $avisos[] = 'jornada_larga';
        }
        if ($jornada['minutos'] < ASIS_JORNADA_CORTA) {
            $avisos[] = 'jornada_corta';
        }
    } else {
        $jornada['marcas_de_mas'] = $n - 1;
        if ($fecha === $hoy) {
            $jornada['estado'] = 'en_curso';
        } else {
            $jornada['estado'] = 'falta_salida';
            $avisos[] = 'falta_salida';
        }
    }
    if ($jornada['marcas_de_mas'] > 0) {
        $avisos[] = 'marca_de_mas';
    }
    if ($jornada['tardanza'] > 0) {
        $avisos[] = 'tardanza';
    }

    $jornada['avisos'] = $avisos;
    $jornada['a_revisar'] = array_intersect($avisos, ASIS_AVISOS_A_REVISAR) !== [];
    return $jornada;
}

/** Texto para mostrar de cada aviso. Un código desconocido se devuelve tal cual. */
function asis_texto_aviso(string $codigo): string
{
    $textos = [
        'falta_salida'  => 'Falta la salida: cargala a mano para que el día cuente',
        'jornada_larga' => 'Jornada de más de ' . intdiv(MAX_MINUTOS_TURNO, 60) . ' horas: revisá las marcas',
        'domingo'       => 'Marcas en domingo: no se liquidan, anulalas si son un error',
        'jornada_corta' => 'Jornada de menos de 1 hora',
        'marca_de_mas'  => 'Hay marcas de más: cuentan solo la primera y la última',
        'tardanza'      => 'Llegó tarde',
    ];
    return $textos[$codigo] ?? $codigo;
}

// ═══════════════════════════════════════════════════════
//  UNA SEMANA DE UN EMPLEADO
// ═══════════════════════════════════════════════════════

/**
 * Jornadas de lunes a sábado de un empleado (y el domingo solo si tiene marcas, para avisarlo) con sus totales.
 *
 * @param string                  $lunes          lunes de la semana
 * @param array<string, string[]> $marcasPorFecha fecha => marcas 'AAAA-MM-DD HH:MM:SS' (sin las anuladas)
 *
 * lista = tiene marcas, ningún día pide revisión y no hay un día de hoy todavía en curso: se puede liquidar.
 *
 * @return array{
 *   lunes: string, dias: array<string, array>, minutos: int, dias_trabajados: int, tardanzas: int, min_tardanza: int,
 *   dias_a_revisar: int, en_curso: bool, con_marcas: bool, lista: bool
 * }
 */
function asis_semana(string $lunes, array $marcasPorFecha, array $cfg, string $hoy): array
{
    if (semana_lunes($lunes) !== $lunes) {
        throw new InvalidArgumentException('La semana debe comenzar en un lunes.');
    }

    $fechas = [];
    for ($i = 0; $i < 6; $i++) {
        $fechas[] = sumar_dias($lunes, $i);
    }
    $domingo = sumar_dias($lunes, 6);
    if (!empty($marcasPorFecha[$domingo])) {
        $fechas[] = $domingo;
    }

    $semana = [
        'lunes' => $lunes, 'dias' => [], 'minutos' => 0, 'dias_trabajados' => 0, 'tardanzas' => 0, 'min_tardanza' => 0,
        'dias_a_revisar' => 0, 'en_curso' => false, 'con_marcas' => false, 'lista' => false,
    ];
    foreach ($fechas as $fecha) {
        $j = asis_jornada($fecha, $marcasPorFecha[$fecha] ?? [], $cfg, $hoy);
        $semana['dias'][$fecha] = $j;
        $semana['minutos'] += $j['minutos'];
        if ($j['estado'] === 'completa' && $j['minutos'] > 0) {
            $semana['dias_trabajados']++;
        }
        if ($j['tardanza'] > 0) {
            $semana['tardanzas']++;
            $semana['min_tardanza'] += $j['tardanza'];
        }
        if ($j['a_revisar']) {
            $semana['dias_a_revisar']++;
        }
        if ($j['estado'] === 'en_curso') {
            $semana['en_curso'] = true;
        }
        if ($j['estado'] !== 'sin_marcas') {
            $semana['con_marcas'] = true;
        }
    }
    $semana['lista'] = $semana['con_marcas'] && $semana['dias_a_revisar'] === 0 && !$semana['en_curso'];
    return $semana;
}

/**
 * Los días completos de la semana en el formato de detalles_diarios y de turnos_desde_detalles():
 * dia_semana => ['entrada' => 'HH:MM:00', 'salida' => 'HH:MM:00', 'cruza' => false].
 * La entrada ya trae la tolerancia aplicada. Los días sin salida y el domingo no entran.
 *
 * @return array<string, array{entrada: string, salida: string, cruza: bool}>
 */
function asis_a_detalles(array $semana): array
{
    $salida = [];
    foreach ($semana['dias'] as $j) {
        if ($j['estado'] === 'completa' && $j['dia'] !== null) {
            $salida[$j['dia']] = ['entrada' => (string)$j['entrada'], 'salida' => (string)$j['salida'], 'cruza' => false];
        }
    }
    return $salida;
}

// ═══════════════════════════════════════════════════════
//  LIQUIDAR DESDE LOS FICHAJES
// ═══════════════════════════════════════════════════════

/** Desde qué día se puede liquidar una semana: su sábado. Antes, todavía falta trabajar. */
function asis_liquidable_desde(string $lunes): string
{
    return sumar_dias($lunes, 5);
}

/**
 * Huella de los horarios que se van a liquidar (ver asis_a_detalles()). El formulario la manda al guardar: si las
 * marcas cambiaron mientras estaba abierto, no coincide y no se liquida algo distinto de lo que se revisó.
 *
 * @param array<string, array{entrada: string, salida: string, cruza: bool}> $detalles
 */
function asis_huella(array $detalles): string
{
    ksort($detalles);
    return hash('sha256', (string)json_encode($detalles));
}

/**
 * Los horarios ya liquidados (filas de detalles_diarios), para mostrar lo que de verdad se pagó.
 *
 * @param array<int, array<string, mixed>> $filas
 * @return array{dias: array<string, array{entrada: string, salida: string, minutos: int}>, minutos: int}
 */
function asis_liquidado_desde_detalles(array $filas): array
{
    $dias = [];
    $total = 0;
    foreach ($filas as $f) {
        $entrada = substr((string)($f['hora_entrada'] ?? ''), 0, 5);
        $salida = substr((string)($f['hora_salida'] ?? ''), 0, 5);
        $minutos = minutos_turno($entrada, $salida, !empty($f['cruza_medianoche']));
        if ($entrada === '' || $salida === '' || $minutos === null) {
            continue;
        }
        $dias[(string)$f['dia_semana']] = ['entrada' => $entrada, 'salida' => $salida, 'minutos' => $minutos];
        $total += $minutos;
    }
    return ['dias' => $dias, 'minutos' => $total];
}

// ═══════════════════════════════════════════════════════
//  PIN
// ═══════════════════════════════════════════════════════

/**
 * PIN de 5 números. Rechaza los obvios: el mismo número repetido (00000), las secuencias que suben o bajan de a uno
 * (12345, 54321, 67890) y los que alternan dos números (12121).
 * Devuelve el PIN o null (con el error cargado).
 *
 * @param mixed $pin
 */
function asis_validar_pin($pin, array &$errores): ?string
{
    $pin = trim((string)($pin ?? ''));
    if (!preg_match('/^\d{' . ASIS_PIN_LARGO . '}$/', $pin)) {
        $errores[] = 'El PIN debe tener exactamente ' . ASIS_PIN_LARGO . ' números.';
        return null;
    }
    $d = array_map('intval', str_split($pin));
    $suben = $bajan = true;
    for ($i = 1; $i < ASIS_PIN_LARGO; $i++) {
        $suben = $suben && $d[$i] === ($d[$i - 1] + 1) % 10;
        $bajan = $bajan && $d[$i] === ($d[$i - 1] + 9) % 10;
    }
    if (count(array_unique($d)) === 1 || $suben || $bajan || ($d[0] === $d[2] && $d[2] === $d[4] && $d[1] === $d[3])) {
        $errores[] = 'Elegí un PIN menos obvio: sin números repetidos, secuencias ni alternados.';
        return null;
    }
    return $pin;
}

/**
 * Hash del PIN que se guarda en empleados.pin_hash: SHA-256 de "sal:PIN". La tablet calcula el mismo hash
 * (crypto.subtle.digest) para validar el PIN aunque no tenga internet.
 */
function asis_pin_hash(string $pin, string $sal): string
{
    return hash('sha256', $sal . ':' . $pin);
}

// ═══════════════════════════════════════════════════════
//  MARCAS CARGADAS A MANO
// ═══════════════════════════════════════════════════════

/**
 * Valida una marca que carga el administrador (por ejemplo, la salida que alguien se olvidó de fichar).
 * Devuelve ['momento' => 'AAAA-MM-DD HH:MM:00', 'motivo' => texto] o null (con los errores cargados).
 *
 * @param mixed  $fecha
 * @param mixed  $hora
 * @param mixed  $motivo
 * @param string $ahora 'AAAA-MM-DD HH:MM:SS': no se aceptan marcas posteriores
 * @return array{momento: string, motivo: string}|null
 */
function asis_validar_marca_manual($fecha, $hora, $motivo, string $ahora, array &$errores): ?array
{
    $antes = count($errores);
    $fecha = trim((string)($fecha ?? ''));
    $min = hora_a_minutos(is_string($hora) ? $hora : null);

    if (!fecha_valida($fecha)) {
        $errores[] = 'La fecha no es válida.';
    } elseif ($fecha < FECHA_MINIMA_CARGA) {
        $errores[] = 'La fecha es anterior al ' . date('d/m/Y', strtotime(FECHA_MINIMA_CARGA)) . '.';
    } elseif (dia_de_fecha($fecha) === null) {
        $errores[] = 'Los domingos no se ficha.';
    }
    if ($min === null) {
        $errores[] = 'La hora no es válida.';
    }
    $momento = null;
    if (count($errores) === $antes) {
        $momento = $fecha . ' ' . asis_hhmm((int)$min) . ':00';
        if ($momento > $ahora) {
            $errores[] = 'No se pueden cargar marcas a futuro.';
        }
    }
    $motivo = limpiar_texto($motivo);
    if (mb_strlen($motivo) < 5) {
        $errores[] = 'Indicá el motivo (por ejemplo: se olvidó de fichar la salida).';
    }
    return count($errores) > $antes ? null : ['momento' => (string)$momento, 'motivo' => $motivo];
}

/** UUID v4 para las marcas cargadas a mano (las de la tablet traen el suyo). */
function asis_uuid_v4(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

// ═══════════════════════════════════════════════════════
//  TEXTOS PARA LAS PANTALLAS
// ═══════════════════════════════════════════════════════

const ASIS_TABLET_SILENCIO_SEG = 300;   // una tablet que hace más de 5 minutos que no se conecta se señala

const ASIS_DEMORA_AVISO_SEG = 300;      // una marca que tarda más de 5 minutos en llegar se señala

/**
 * Aviso de una marca que tardó en llegar al sistema, o null si llegó a tiempo. La tablet envía cada toque enseguida,
 * así que una demora quiere decir que estuvo sin internet o que le cambiaron la hora. Las marcas a mano no tienen.
 */
function asis_texto_demora(?int $segundos): ?string
{
    if ($segundos === null || $segundos <= ASIS_DEMORA_AVISO_SEG) {
        return null;
    }
    $dias = intdiv($segundos, 86400);
    $cuanto = $dias === 0 ? asis_duracion(intdiv($segundos, 60)) : $dias . ($dias === 1 ? ' día' : ' días');
    return 'llegó con ' . $cuanto . ' de demora';
}

/**
 * En qué está hoy un empleado, según su jornada del día.
 *
 * @param array $jornada ver asis_jornada()
 * @return array{codigo: string, texto: string}
 */
function asis_situacion_hoy(array $jornada): array
{
    $textos = [
        'sin_marcas'   => ['sin_fichar', 'Sin fichar'],
        'en_curso'     => ['trabajando', 'Trabajando'],
        'completa'     => ['salio', 'Salió'],
        'falta_salida' => ['revisar', 'Falta la salida'],
        'domingo'      => ['revisar', 'Fichó en domingo'],
    ];
    [$codigo, $texto] = $textos[$jornada['estado']] ?? ['revisar', 'A revisar'];
    return ['codigo' => $codigo, 'texto' => $texto];
}

/**
 * En qué está la semana de un empleado, de cara a la liquidación.
 *
 * @param array $semana    ver asis_semana()
 * @param bool  $liquidada tiene una liquidación por fichaje vigente
 * @param bool  $cerrada   la semana de Cierres está cerrada
 * @return array{codigo: string, texto: string}
 */
function asis_situacion_semana(array $semana, bool $liquidada, bool $cerrada): array
{
    if ($liquidada) {
        return ['codigo' => 'liquidada', 'texto' => 'Liquidado'];
    }
    if ($cerrada) {
        return ['codigo' => 'cerrada', 'texto' => 'Semana cerrada'];
    }
    if (!$semana['con_marcas']) {
        return ['codigo' => 'sin_marcas', 'texto' => 'Sin marcas'];
    }
    if ($semana['dias_a_revisar'] > 0) {
        $n = (int)$semana['dias_a_revisar'];
        return ['codigo' => 'revisar', 'texto' => 'Falta corregir ' . $n . ($n === 1 ? ' día' : ' días')];
    }
    if ($semana['en_curso']) {
        return ['codigo' => 'en_curso', 'texto' => 'Trabajando hoy'];
    }
    return ['codigo' => 'lista', 'texto' => 'Lista para liquidar'];
}

/** "hace 3 min" a partir de los segundos transcurridos (null = nunca). */
function asis_hace(?int $segundos): string
{
    if ($segundos === null) {
        return 'nunca';
    }
    if ($segundos < 60) {
        return 'recién';
    }
    if ($segundos < 3600) {
        return 'hace ' . intdiv($segundos, 60) . ' min';
    }
    if ($segundos < 86400) {
        return 'hace ' . intdiv($segundos, 3600) . ' h';
    }
    $dias = intdiv($segundos, 86400);
    return 'hace ' . $dias . ($dias === 1 ? ' día' : ' días');
}

/** Una demora en palabras: "12 min", "7 h 29 min", "2 h". */
function asis_duracion(int $minutos): string
{
    if ($minutos < 60) {
        return $minutos . ' min';
    }
    $resto = $minutos % 60;
    return intdiv($minutos, 60) . ' h' . ($resto > 0 ? ' ' . $resto . ' min' : '');
}

/** 'Lunes 14/12' (el domingo también tiene nombre, porque puede aparecer con marcas). */
function asis_fecha_corta(string $fecha): string
{
    $dia = dia_de_fecha($fecha);
    return ($dia === null ? 'Domingo' : DIAS_LBL[$dia]) . ' ' . fecha_objeto($fecha)->format('d/m');
}

/**
 * La fila de un empleado sin el hash del PIN, para guardarla en la auditoría: solo se anota si tiene PIN.
 *
 * @param array<string, mixed>|null $fila
 * @return array<string, mixed>|null
 */
function asis_empleado_para_auditoria(?array $fila): ?array
{
    if ($fila === null || !array_key_exists('pin_hash', $fila)) {
        return $fila;
    }
    $fila['pin'] = $fila['pin_hash'] !== null ? 'cargado' : 'sin PIN';
    unset($fila['pin_hash']);
    return $fila;
}
