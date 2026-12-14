<?php

declare(strict_types=1);

/**
 * Asistencia sobre la base de datos (migración 008): horario, marcas de la semana, y las marcas que carga o anula
 * el administrador. Las reglas de las horas están en asistencia.php (funciones puras).
 *
 * Candado: las marcas de un empleado y una semana quedan cerradas cuando existe su liquidación por fichaje vigente
 * (cierres_semanales.origen = 'fichaje'), y también cuando la semana entera se cerró (semanas_estado). Para corregir
 * hay que anular la liquidación o reabrir la semana, que ya piden motivo y quedan auditadas.
 */

const ESQUEMA_ASISTENCIA = 8;

/**
 * Sal para el hash de los PIN, desde el .env (ASIS_PIN_SALT). Una cadena aleatoria larga:
 *   php -r "echo bin2hex(random_bytes(24));"
 * Si se cambia después, hay que volver a cargar el PIN de todos los empleados.
 */
function asis_pin_salt(): string
{
    $sal = (string)($_ENV['ASIS_PIN_SALT'] ?? '');
    if (strlen($sal) < 16) {
        throw new RuntimeException('Falta ASIS_PIN_SALT en el .env (una cadena aleatoria de al menos 16 caracteres).');
    }
    return $sal;
}

/** Horario y tolerancia vigentes (con los valores por defecto donde falte algo). */
function asis_config(PDO $pdo): array
{
    return asis_config_normalizar($pdo->query('SELECT clave, valor FROM asis_config')->fetchAll(PDO::FETCH_KEY_PAIR));
}

/**
 * Marcas vigentes (no anuladas) de la semana que empieza en $lunes, agrupadas por empleado y fecha.
 *
 * @return array<int, array<string, string[]>> empleado_id => fecha => ['AAAA-MM-DD HH:MM:SS', …] en orden
 */
function asis_marcas_de_semana(PDO $pdo, string $lunes, ?int $empleadoId = null, bool $bloquear = false): array
{
    $sql = 'SELECT empleado_id, momento FROM asis_marcas WHERE anulada = 0 AND momento >= ? AND momento < ?'
         . ($empleadoId !== null ? ' AND empleado_id = ?' : '') . ' ORDER BY momento' . ($bloquear ? ' FOR UPDATE' : '');
    $params = [$lunes . ' 00:00:00', sumar_dias($lunes, 7) . ' 00:00:00'];
    if ($empleadoId !== null) {
        $params[] = $empleadoId;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);

    $salida = [];
    foreach ($st->fetchAll() as $m) {
        $salida[(int)$m['empleado_id']][substr((string)$m['momento'], 0, 10)][] = (string)$m['momento'];
    }
    return $salida;
}

/** La semana de un empleado armada con sus marcas (ver asis_semana()). $hoy solo cambia en las pruebas. */
function asis_semana_empleado(PDO $pdo, int $empleadoId, string $lunes, ?string $hoy = null): array
{
    $marcas = asis_marcas_de_semana($pdo, $lunes, $empleadoId)[$empleadoId] ?? [];
    return asis_semana($lunes, $marcas, asis_config($pdo), $hoy ?? date('Y-m-d'));
}

/**
 * La liquidación de jornal vigente que salió de las marcas de ese empleado y semana, o null.
 * Las liquidaciones cargadas a mano (origen 'manual') no cierran las marcas.
 *
 * Con $bloquear = true (dentro de una transacción) lee lo último confirmado, no la foto del comienzo de la transacción.
 *
 * @return array<string, mixed>|null
 */
function asis_liquidacion_por_fichaje(PDO $pdo, int $empleadoId, string $lunes, bool $bloquear = false): ?array
{
    $st = $pdo->prepare(
        "SELECT id, version, valor_hora, liquidado_en FROM cierres_semanales
          WHERE tipo = 'jornal' AND origen = 'fichaje' AND empleado_id = ? AND fecha_inicio = ? AND vigente = 1"
        . ($bloquear ? ' FOR UPDATE' : '')
    );
    $st->execute([$empleadoId, semana_lunes($lunes)]);
    return $st->fetch() ?: null;
}

/**
 * Corta si las marcas de esa fecha ya no se pueden tocar. Hay que llamarla DENTRO de una transacción: toma el candado
 * de la semana, el mismo que toma la liquidación, así que nadie liquida mientras se corrige una marca.
 *
 * @throws RuntimeException
 */
function asis_exigir_marcas_editables(PDO $pdo, int $empleadoId, string $fecha): void
{
    $lunes = semana_lunes($fecha);
    exigir_semana_abierta($pdo, $lunes);
    if (asis_liquidacion_por_fichaje($pdo, $empleadoId, $lunes, true) !== null) {
        throw new RuntimeException('Esa semana ya está liquidada para este empleado. Anulá la liquidación para corregir los horarios.');
    }
}

/**
 * Carga a mano una marca (por ejemplo, la salida que alguien no fichó). Queda auditada con su motivo.
 * Devuelve el id de la marca.
 *
 * @param mixed $fecha
 * @param mixed $hora
 * @param mixed $motivo
 * @param string|null $ahora 'AAAA-MM-DD HH:MM:SS'; solo cambia en las pruebas
 * @throws InvalidArgumentException datos inválidos
 * @throws RuntimeException         empleado inactivo, semana cerrada o liquidada, marca repetida
 */
function asis_agregar_marca_manual(PDO $pdo, int $empleadoId, $fecha, $hora, $motivo, int $usuarioId, ?string $ahora = null): int
{
    $errores = [];
    $dato = asis_validar_marca_manual($fecha, $hora, $motivo, $ahora ?? date('Y-m-d H:i:s'), $errores);
    if ($dato === null) {
        throw new InvalidArgumentException(implode(' ', $errores));
    }
    if ($empleadoId < 1 || $usuarioId < 1) {
        throw new InvalidArgumentException('El empleado o el usuario no son válidos.');
    }

    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        asis_exigir_marcas_editables($pdo, $empleadoId, substr($dato['momento'], 0, 10));

        $st = $pdo->prepare('SELECT id, nombre FROM empleados WHERE id = ? AND activo = 1');
        $st->execute([$empleadoId]);
        $empleado = $st->fetch();
        if (!$empleado) {
            throw new RuntimeException('Elegí un empleado activo.');
        }

        $st = $pdo->prepare('SELECT id FROM asis_marcas WHERE empleado_id = ? AND anulada = 0 AND momento = ?');
        $st->execute([$empleadoId, $dato['momento']]);
        if ($st->fetch()) {
            throw new RuntimeException('Ese empleado ya tiene una marca a esa hora.');
        }

        $pdo->prepare(
            "INSERT INTO asis_marcas (uuid, empleado_id, momento, origen, recibido_en, motivo, usuario_id)
             VALUES (?, ?, ?, 'manual', NOW(), ?, ?)"
        )->execute([asis_uuid_v4(), $empleadoId, $dato['momento'], $dato['motivo'], $usuarioId]);
        $marcaId = (int)$pdo->lastInsertId();

        auditar(
            $pdo, 'agregar_marca', 'marca', $marcaId, null,
            ['empleado_id' => $empleadoId, 'empleado' => $empleado['nombre'], 'momento' => $dato['momento']],
            $dato['motivo']
        );
        if ($transaccionPropia) {
            $pdo->commit();
        }
        return $marcaId;
    } catch (Throwable $e) {
        if ($transaccionPropia && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Anula una marca con motivo. La marca no se borra: deja de contar y queda en la auditoría.
 *
 * @param mixed $motivo
 * @throws InvalidArgumentException sin motivo
 * @throws RuntimeException         la marca no existe o ya estaba anulada, semana cerrada o liquidada
 */
function asis_anular_marca(PDO $pdo, int $marcaId, $motivo, int $usuarioId): void
{
    $motivo = limpiar_texto($motivo);
    if (mb_strlen($motivo) < 5) {
        throw new InvalidArgumentException('Indicá el motivo de la anulación (al menos 5 letras).');
    }
    if ($marcaId < 1 || $usuarioId < 1) {
        throw new InvalidArgumentException('La marca o el usuario no son válidos.');
    }

    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        $st = $pdo->prepare('SELECT empleado_id, momento FROM asis_marcas WHERE id = ? AND anulada = 0');
        $st->execute([$marcaId]);
        $marca = $st->fetch();
        if (!$marca) {
            throw new RuntimeException('La marca no existe o ya estaba anulada.');
        }
        asis_exigir_marcas_editables($pdo, (int)$marca['empleado_id'], substr((string)$marca['momento'], 0, 10));

        $st = $pdo->prepare('SELECT id, empleado_id, momento, origen, motivo, anulada FROM asis_marcas WHERE id = ? FOR UPDATE');
        $st->execute([$marcaId]);
        $antes = $st->fetch();
        if (!$antes || (int)$antes['anulada'] !== 0) {
            throw new RuntimeException('La marca no existe o ya estaba anulada.');
        }

        $pdo->prepare(
            'UPDATE asis_marcas SET anulada = 1, anulada_por = ?, anulada_en = NOW(), motivo_anulacion = ? WHERE id = ?'
        )->execute([$usuarioId, $motivo, $marcaId]);

        $despues = $antes;
        $despues['anulada'] = 1;
        auditar($pdo, 'anular_marca', 'marca', $marcaId, $antes, $despues, $motivo);
        if ($transaccionPropia) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($transaccionPropia && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// ═══════════════════════════════════════════════════════
//  LO QUE MUESTRAN Y GUARDAN LAS PANTALLAS
// ═══════════════════════════════════════════════════════

/** @return list<array{id: int, nombre: string, activo: bool, tiene_pin: bool}> en el orden del catálogo */
function asis_empleados_para_pantalla(PDO $pdo): array
{
    $filas = $pdo->query(
        'SELECT id, nombre, activo, pin_hash IS NOT NULL AS tiene_pin FROM empleados ORDER BY activo DESC, orden, nombre'
    )->fetchAll();
    return array_map(static function (array $e): array {
        return ['id' => (int)$e['id'], 'nombre' => (string)$e['nombre'], 'activo' => (int)$e['activo'] === 1, 'tiene_pin' => (int)$e['tiene_pin'] === 1];
    }, $filas);
}

/**
 * Todas las marcas de la semana con su detalle, también las anuladas, por empleado y fecha.
 *
 * @return array<int, array<string, list<array<string, mixed>>>>
 */
function asis_marcas_detalle(PDO $pdo, string $lunes): array
{
    $st = $pdo->prepare(
        'SELECT id, empleado_id, momento, origen, motivo, recibido_en, demora_seg, anulada, motivo_anulacion
           FROM asis_marcas WHERE momento >= ? AND momento < ? ORDER BY momento, id'
    );
    $st->execute([$lunes . ' 00:00:00', sumar_dias($lunes, 7) . ' 00:00:00']);

    $salida = [];
    foreach ($st->fetchAll() as $m) {
        $momento = (string)$m['momento'];
        $salida[(int)$m['empleado_id']][substr($momento, 0, 10)][] = [
            'id'               => (int)$m['id'],
            'momento'          => $momento,
            'hora'             => substr($momento, 11, 5),
            'origen'           => (string)$m['origen'],
            'motivo'           => $m['motivo'],
            'recibido_en'      => (string)$m['recibido_en'],
            'demora_seg'       => $m['demora_seg'] === null ? null : (int)$m['demora_seg'],
            'anulada'          => (int)$m['anulada'] === 1,
            'motivo_anulacion' => $m['motivo_anulacion'],
        ];
    }
    return $salida;
}

/** Los momentos vigentes (no anulados) de asis_marcas_detalle(), en el formato que espera asis_semana(). */
function asis_momentos_vigentes(array $detallePorFecha): array
{
    $salida = [];
    foreach ($detallePorFecha as $fecha => $marcas) {
        foreach ($marcas as $m) {
            if (!$m['anulada']) {
                $salida[$fecha][] = $m['momento'];
            }
        }
    }
    return $salida;
}

/**
 * La semana de cada empleado para la pantalla Fichajes: los activos con PIN y cualquiera que tenga marcas esa semana.
 *
 * editable: se pueden agregar y anular marcas (no está liquidado por fichaje ni la semana cerrada).
 * liquidable: está lista, no tiene ya una liquidación cargada a mano y llegó el sábado de la semana.
 * liquidado: los horarios que se pagaron (ver asis_liquidado_desde_detalles()), o null si no está liquidado.
 * liquidacion_id: su liquidación por fichaje; manual_id: una liquidación cargada a mano de esa semana (no cierra nada).
 * llegaron_tarde: ids de las marcas que llegaron después de liquidar (la tablet estuvo sin internet).
 * demoradas: cuántas marcas vigentes tardaron en llegar (ver asis_texto_demora()), esté o no liquidado.
 *
 * @return list<array<string, mixed>>
 */
function asis_resumen_semana(PDO $pdo, string $lunes, ?string $hoy = null): array
{
    $hoy = $hoy ?? date('Y-m-d');
    $cfg = asis_config($pdo);
    $detalle = asis_marcas_detalle($pdo, $lunes);
    $cerrada = semana_esta_cerrada($pdo, $lunes);

    $filasDia = $pdo->prepare('SELECT dia_semana, hora_entrada, hora_salida, cruza_medianoche FROM detalles_diarios WHERE cierre_id = ?');
    $st = $pdo->prepare(
        "SELECT id, empleado_id, origen, liquidado_en FROM cierres_semanales
          WHERE tipo = 'jornal' AND vigente = 1 AND fecha_inicio = ? AND empleado_id IS NOT NULL ORDER BY id"
    );
    $st->execute([$lunes]);
    $porFichaje = $aMano = [];
    foreach ($st->fetchAll() as $c) {
        if ($c['origen'] === 'fichaje') {
            $porFichaje[(int)$c['empleado_id']] = $c;
        } else {
            $aMano[(int)$c['empleado_id']] = (int)$c['id'];
        }
    }

    $salida = [];
    foreach (asis_empleados_para_pantalla($pdo) as $e) {
        $marcas = $detalle[$e['id']] ?? [];
        if ($marcas === [] && !($e['activo'] && $e['tiene_pin'])) {
            continue;
        }
        $semana = asis_semana($lunes, asis_momentos_vigentes($marcas), $cfg, $hoy);
        $liquidacion = $porFichaje[$e['id']] ?? null;

        $tarde = [];
        if ($liquidacion !== null) {
            foreach ($marcas as $delDia) {
                foreach ($delDia as $m) {
                    if (!$m['anulada'] && $m['recibido_en'] > (string)$liquidacion['liquidado_en']) {
                        $tarde[] = $m['id'];
                    }
                }
            }
        }

        $demoradas = 0;
        foreach ($marcas as $delDia) {
            foreach ($delDia as $m) {
                if (!$m['anulada'] && asis_texto_demora($m['demora_seg']) !== null) {
                    $demoradas++;
                }
            }
        }

        $liquidado = null;
        if ($liquidacion !== null) {
            $filasDia->execute([(int)$liquidacion['id']]);
            $liquidado = asis_liquidado_desde_detalles($filasDia->fetchAll());
        }
        $situacion = asis_situacion_semana($semana, $liquidacion !== null, $cerrada);

        $salida[] = $e + [
            'marcas'         => $marcas,
            'semana'         => $semana,
            'situacion'      => $situacion,
            'editable'       => $liquidacion === null && !$cerrada,
            'liquidable'     => $situacion['codigo'] === 'lista' && !isset($aMano[$e['id']]) && $hoy >= asis_liquidable_desde($lunes),
            'liquidado'      => $liquidado,
            'liquidacion_id' => $liquidacion !== null ? (int)$liquidacion['id'] : null,
            'manual_id'      => $aMano[$e['id']] ?? null,
            'llegaron_tarde' => $tarde,
            'demoradas'      => $demoradas,
        ];
    }
    return $salida;
}

/**
 * Quién fichó hoy. sin_pin son los activos sin PIN y sin marcas: no pueden fichar y no cuentan como ausentes.
 *
 * @return array{empleados: list<array<string, mixed>>, sin_pin: list<string>}
 */
function asis_resumen_hoy(PDO $pdo, string $hoy): array
{
    $cfg = asis_config($pdo);
    $detalle = asis_marcas_detalle($pdo, semana_lunes($hoy));

    $empleados = $sinPin = [];
    foreach (asis_empleados_para_pantalla($pdo) as $e) {
        $marcas = asis_momentos_vigentes($detalle[$e['id']] ?? [])[$hoy] ?? [];
        if ($marcas === []) {
            if (!$e['activo']) {
                continue;
            }
            if (!$e['tiene_pin']) {
                $sinPin[] = $e['nombre'];
                continue;
            }
        }
        $jornada = asis_jornada($hoy, $marcas, $cfg, $hoy);
        $empleados[] = $e + ['jornada' => $jornada, 'situacion' => asis_situacion_hoy($jornada)];
    }
    return ['empleados' => $empleados, 'sin_pin' => $sinPin];
}

/**
 * Las tablets, con el tiempo que hace que no se conectan. callada: activa y sin conectarse hace más de 5 minutos.
 * La diferencia la calcula la base, así no depende de la zona horaria.
 *
 * @return list<array<string, mixed>>
 */
function asis_tablets(PDO $pdo): array
{
    $filas = $pdo->query(
        'SELECT id, nombre, activo, creado_en, TIMESTAMPDIFF(SECOND, ultimo_contacto, NOW()) AS sin_contacto
           FROM asis_dispositivos ORDER BY activo DESC, id DESC'
    )->fetchAll();
    return array_map(static function (array $t): array {
        $seg = $t['sin_contacto'] === null ? null : max(0, (int)$t['sin_contacto']);
        $activo = (int)$t['activo'] === 1;
        return [
            'id' => (int)$t['id'], 'nombre' => (string)$t['nombre'], 'activo' => $activo, 'creado_en' => (string)$t['creado_en'],
            'sin_contacto_seg' => $seg, 'callada' => $activo && ($seg === null || $seg > ASIS_TABLET_SILENCIO_SEG),
        ];
    }, $filas);
}

/**
 * Guarda el horario y la tolerancia (ya validados con asis_validar_config()). false si no cambió nada.
 * Cambia el cálculo de las semanas sin liquidar; las liquidadas ya guardaron sus horas.
 *
 * @param array{hora_entrada: string, hora_salida: string, tolerancia_min: int} $config
 */
function asis_config_guardar(PDO $pdo, array $config): bool
{
    $antes = asis_config($pdo);
    if ($antes == $config) {
        return false;
    }
    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        $st = $pdo->prepare('INSERT INTO asis_config (clave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = ?');
        foreach (array_keys(ASIS_CONFIG_DEFECTO) as $clave) {
            $st->execute([$clave, (string)$config[$clave], (string)$config[$clave]]);
        }
        auditar($pdo, 'editar_horario', 'asistencia', null, $antes, $config);
        if ($transaccionPropia) {
            $pdo->commit();
        }
        return true;
    } catch (Throwable $e) {
        if ($transaccionPropia && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Hash para guardar el PIN de un empleado (0 = todavía no existe): lo valida y controla que nadie más lo use,
 * porque la tablet reconoce a la persona solo por el PIN.
 *
 * @param mixed $pin
 * @return string|null el hash, o null con el error cargado
 * @throws RuntimeException falta ASIS_PIN_SALT
 */
function asis_pin_para_empleado(PDO $pdo, int $empleadoId, $pin, array &$errores): ?string
{
    $pin = asis_validar_pin($pin, $errores);
    if ($pin === null) {
        return null;
    }
    $hash = asis_pin_hash($pin, asis_pin_salt());
    $st = $pdo->prepare('SELECT COUNT(*) FROM empleados WHERE pin_hash = ? AND id <> ?');
    $st->execute([$hash, $empleadoId]);
    if ((int)$st->fetchColumn() > 0) {
        $errores[] = 'Ese PIN ya lo usa otro empleado (puede ser uno inactivo). Elegí otro.';
        return null;
    }
    return $hash;
}

// ═══════════════════════════════════════════════════════
//  LIQUIDAR DESDE LOS FICHAJES
// ═══════════════════════════════════════════════════════

/**
 * Todo lo que hace falta para liquidar a un empleado con lo que fichó esa semana. Los horarios salen siempre de las
 * marcas: nunca de lo que mande el navegador.
 *
 * Con $bloquear = true (al guardar, dentro de una transacción) lee lo último confirmado.
 *
 * @return array{empleado: array{id: int, nombre: string, valor_hora: ?float}, semana: array, detalles: array, huella: string}
 * @throws InvalidArgumentException la semana no es un lunes
 * @throws RuntimeException         no se puede liquidar (el mensaje dice por qué)
 */
function asis_preparar_liquidacion(PDO $pdo, int $empleadoId, string $lunes, ?string $hoy = null, bool $bloquear = false): array
{
    $hoy = $hoy ?? date('Y-m-d');
    $lunes = validar_lunes_semana($lunes);
    $desde = asis_liquidable_desde($lunes);

    $st = $pdo->prepare('SELECT id, nombre, valor_hora FROM empleados WHERE id = ?');
    $st->execute([$empleadoId]);
    $empleado = $st->fetch();
    if (!$empleado) {
        throw new RuntimeException('El empleado no existe.');
    }
    if (semana_esta_cerrada($pdo, $lunes)) {
        throw new RuntimeException('La semana está cerrada. Un administrador debe reabrirla antes de liquidar.');
    }
    $st = $pdo->prepare(
        "SELECT origen FROM cierres_semanales WHERE tipo = 'jornal' AND empleado_id = ? AND fecha_inicio = ? AND vigente = 1"
        . ($bloquear ? ' FOR UPDATE' : '')
    );
    $st->execute([$empleadoId, $lunes]);
    $origen = $st->fetchColumn();
    if ($origen !== false) {
        throw new RuntimeException($origen === 'fichaje'
            ? $empleado['nombre'] . ' ya está liquidado esa semana.'
            : $empleado['nombre'] . ' ya tiene una liquidación cargada a mano esa semana. Anulala si querés liquidar con los fichajes.');
    }
    if ($hoy < $desde) {
        throw new RuntimeException('Esa semana se puede liquidar desde el sábado ' . date('d/m', strtotime($desde)) . '.');
    }

    $marcas = asis_marcas_de_semana($pdo, $lunes, $empleadoId, $bloquear)[$empleadoId] ?? [];
    $semana = asis_semana($lunes, $marcas, asis_config($pdo), $hoy);
    if (!$semana['lista']) {
        throw new RuntimeException($empleado['nombre'] . ': ' . mb_strtolower(asis_situacion_semana($semana, false, false)['texto']) . '. Revisalo en Fichajes antes de liquidar.');
    }
    $detalles = asis_a_detalles($semana);
    if ($detalles === []) {
        throw new RuntimeException('No hay horas completas para liquidar esa semana.');
    }

    return [
        'empleado' => [
            'id' => (int)$empleado['id'], 'nombre' => (string)$empleado['nombre'],
            'valor_hora' => $empleado['valor_hora'] !== null ? (float)$empleado['valor_hora'] : null,
        ],
        'semana' => $semana, 'detalles' => $detalles, 'huella' => asis_huella($detalles),
    ];
}

/**
 * Los importes de la liquidación, ya validados como números por el formulario.
 *
 * @param array{valor_hora: float, extras: float, extras_concepto: string, descuento: float, descuento_concepto: string} $i
 * @return list<mixed> en el orden de las columnas valor_hora, saldo_favor, saldo_concepto, descuento_creditos, su concepto
 */
function asis_columnas_importes(array $i): array
{
    if ($i['valor_hora'] <= 0) {
        throw new InvalidArgumentException('Poné el valor hora.');
    }
    if ($i['extras'] < 0 || $i['descuento'] < 0) {
        throw new InvalidArgumentException('Los importes no pueden ser negativos.');
    }
    $extrasConcepto = limpiar_texto($i['extras_concepto']);
    $descuentoConcepto = limpiar_texto($i['descuento_concepto']);
    return [
        $i['valor_hora'], $i['extras'], $extrasConcepto !== '' ? $extrasConcepto : null,
        $i['descuento'], $descuentoConcepto !== '' ? $descuentoConcepto : null,
    ];
}

/**
 * Liquida a un empleado con sus fichajes de la semana. Crea el cierre de jornal de siempre (origen 'fichaje') y con eso
 * sus marcas de la semana quedan cerradas. Devuelve el id del cierre.
 *
 * @param array  $importes ver asis_columnas_importes()
 * @param string $huella   la que se mostró en el formulario (ver asis_huella())
 * @param string|null $hoy solo cambia en las pruebas
 * @throws InvalidArgumentException|RuntimeException
 */
function asis_liquidar(PDO $pdo, int $empleadoId, string $lunes, array $importes, string $huella, int $usuarioId, ?string $hoy = null): int
{
    $columnas = asis_columnas_importes($importes);
    $lunes = validar_lunes_semana($lunes);
    if ($usuarioId < 1) {
        throw new InvalidArgumentException('El usuario no es válido.');
    }

    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        // El mismo candado que toman las correcciones de marcas: nadie agrega ni anula mientras se liquida
        exigir_semana_abierta($pdo, $lunes);
        $datos = asis_preparar_liquidacion($pdo, $empleadoId, $lunes, $hoy, true);
        if (!hash_equals($datos['huella'], $huella)) {
            throw new RuntimeException('Los fichajes cambiaron desde que abriste el formulario. Revisá los horarios y guardá otra vez.');
        }

        $pdo->prepare(
            "INSERT INTO cierres_semanales
                (tipo, zona, empleado_id, fecha_inicio, valor_hora, saldo_favor, saldo_concepto,
                 descuento_creditos, descuento_creditos_concepto, creado_por, origen, liquidado_en)
             VALUES ('jornal', ?, ?, ?, ?, ?, ?, ?, ?, ?, 'fichaje', NOW())"
        )->execute(array_merge([$datos['empleado']['nombre'], $empleadoId, $lunes], $columnas, [$usuarioId]));
        $cierreId = (int)$pdo->lastInsertId();

        $st = $pdo->prepare('INSERT INTO detalles_diarios (cierre_id, dia_semana, hora_entrada, hora_salida, cruza_medianoche) VALUES (?, ?, ?, ?, 0)');
        foreach ($datos['detalles'] as $dia => $turno) {
            $st->execute([$cierreId, $dia, $turno['entrada'], $turno['salida']]);
        }

        auditar($pdo, 'crear_cierre', 'cierre', $cierreId, null, snapshot_cierre($pdo, $cierreId), 'Liquidación desde fichajes ' . $datos['empleado']['nombre']);
        if ($transaccionPropia) {
            $pdo->commit();
        }
        return $cierreId;
    } catch (Throwable $e) {
        if ($transaccionPropia && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Cambia el valor hora, los extras y los descuentos de una liquidación por fichaje. Los horarios NO se tocan: salen de
 * las marcas, y para corregirlos hay que anular la liquidación y volver a liquidar.
 *
 * @param array $importes ver asis_columnas_importes()
 * @throws InvalidArgumentException|RuntimeException
 */
function asis_editar_liquidacion(PDO $pdo, int $cierreId, int $version, array $importes, int $usuarioId): void
{
    $columnas = asis_columnas_importes($importes);
    if ($cierreId < 1 || $usuarioId < 1) {
        throw new InvalidArgumentException('La liquidación o el usuario no son válidos.');
    }

    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        $sql = "SELECT fecha_inicio FROM cierres_semanales WHERE id = ? AND tipo = 'jornal' AND origen = 'fichaje' AND vigente = 1";
        $st = $pdo->prepare($sql);
        $st->execute([$cierreId]);
        $fecha = $st->fetchColumn();
        if ($fecha === false) {
            throw new RuntimeException('Liquidación inexistente o anulada.');
        }
        exigir_semana_abierta($pdo, semana_lunes((string)$fecha));

        $st = $pdo->prepare("SELECT version, zona FROM cierres_semanales WHERE id = ? AND vigente = 1 FOR UPDATE");
        $st->execute([$cierreId]);
        $actual = $st->fetch();
        if (!$actual || (int)$actual['version'] !== $version) {
            throw new RuntimeException('La liquidación cambió desde que abriste el formulario. Actualizá y revisá los datos antes de guardar.');
        }

        $antes = snapshot_cierre($pdo, $cierreId, true);
        $pdo->prepare(
            'UPDATE cierres_semanales
                SET valor_hora = ?, saldo_favor = ?, saldo_concepto = ?, descuento_creditos = ?, descuento_creditos_concepto = ?,
                    actualizado_por = ?, actualizado_en = NOW(), version = version + 1
              WHERE id = ?'
        )->execute(array_merge($columnas, [$usuarioId, $cierreId]));
        auditar($pdo, 'editar_cierre', 'cierre', $cierreId, $antes, snapshot_cierre($pdo, $cierreId), 'Importes de liquidación por fichaje ' . $actual['zona']);
        if ($transaccionPropia) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($transaccionPropia && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Durante la prueba en paralelo se puede seguir cargando a mano a quien fichó (para comparar). Se apaga en Ajustes.
 */
function asis_carga_manual_permitida(PDO $pdo): bool
{
    return $pdo->query("SELECT valor FROM asis_config WHERE clave = 'carga_manual'")->fetchColumn() !== '0';
}

/** false si no cambió nada. */
function asis_carga_manual_guardar(PDO $pdo, bool $permitida): bool
{
    $antes = asis_carga_manual_permitida($pdo);
    if ($antes === $permitida) {
        return false;
    }
    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        $valor = $permitida ? '1' : '0';
        $pdo->prepare("INSERT INTO asis_config (clave, valor) VALUES ('carga_manual', ?) ON DUPLICATE KEY UPDATE valor = ?")
            ->execute([$valor, $valor]);
        auditar($pdo, 'editar_carga_manual', 'asistencia', null, ['carga_manual' => $antes], ['carga_manual' => $permitida]);
        if ($transaccionPropia) {
            $pdo->commit();
        }
        return true;
    } catch (Throwable $e) {
        if ($transaccionPropia && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** ¿Tiene alguna marca vigente de lunes a sábado de esa semana? */
function asis_ficho_en_semana(PDO $pdo, int $empleadoId, string $lunes): bool
{
    $lunes = semana_lunes($lunes);
    $st = $pdo->prepare('SELECT 1 FROM asis_marcas WHERE empleado_id = ? AND anulada = 0 AND momento >= ? AND momento < ? LIMIT 1');
    $st->execute([$empleadoId, $lunes . ' 00:00:00', sumar_dias($lunes, 6) . ' 00:00:00']);
    return (bool)$st->fetchColumn();
}

/**
 * Quiénes ficharon en cada semana desde $desdeLunes, para avisar en el formulario de carga a mano.
 *
 * @return array<string, list<int>> lunes => ids de empleados
 */
function asis_fichajes_recientes(PDO $pdo, string $desdeLunes): array
{
    $st = $pdo->prepare('SELECT DISTINCT empleado_id, DATE(momento) AS dia FROM asis_marcas WHERE anulada = 0 AND momento >= ?');
    $st->execute([$desdeLunes . ' 00:00:00']);
    $semanas = [];
    foreach ($st->fetchAll() as $f) {
        if (dia_de_fecha((string)$f['dia']) === null) {
            continue;   // el domingo no se liquida
        }
        $semanas[semana_lunes((string)$f['dia'])][(int)$f['empleado_id']] = true;
    }
    return array_map('array_keys', $semanas);
}

/**
 * Empleados que ficharon esa semana y no tienen ninguna liquidación vigente (ni por fichaje ni a mano).
 * Cerrar la semana los dejaría sin liquidar.
 *
 * @return list<array{id: int, nombre: string}>
 */
function asis_sin_liquidar(PDO $pdo, string $lunes): array
{
    $st = $pdo->prepare(
        "SELECT e.id, e.nombre FROM empleados e
          WHERE EXISTS (SELECT 1 FROM asis_marcas m
                         WHERE m.empleado_id = e.id AND m.anulada = 0 AND m.momento >= ? AND m.momento < ?)
            AND NOT EXISTS (SELECT 1 FROM cierres_semanales c
                             WHERE c.tipo = 'jornal' AND c.empleado_id = e.id AND c.fecha_inicio = ? AND c.vigente = 1)
          ORDER BY e.orden, e.nombre"
    );
    $st->execute([$lunes . ' 00:00:00', sumar_dias($lunes, 6) . ' 00:00:00', $lunes]);
    return array_map(static function (array $e): array {
        return ['id' => (int)$e['id'], 'nombre' => (string)$e['nombre']];
    }, $st->fetchAll());
}

/**
 * ¿Se agregaron o anularon marcas de esa semana después de anular esta liquidación por fichaje? Si es así, al
 * restaurarla vuelven los horarios viejos. Hay que preguntarlo ANTES de restaurar (restaurar borra la fecha de anulación).
 */
function asis_marcas_cambiadas_desde_anulacion(PDO $pdo, int $cierreId): bool
{
    $st = $pdo->prepare(
        "SELECT empleado_id, fecha_inicio, anulado_en FROM cierres_semanales
          WHERE id = ? AND origen = 'fichaje' AND vigente IS NULL AND anulado_en IS NOT NULL"
    );
    $st->execute([$cierreId]);
    $c = $st->fetch();
    if (!$c) {
        return false;
    }
    $lunes = semana_lunes((string)$c['fecha_inicio']);
    $st = $pdo->prepare(
        'SELECT 1 FROM asis_marcas
          WHERE empleado_id = ? AND momento >= ? AND momento < ?
            AND (recibido_en >= ? OR (anulada = 1 AND anulada_en >= ?)) LIMIT 1'
    );
    $st->execute([(int)$c['empleado_id'], $lunes . ' 00:00:00', sumar_dias($lunes, 7) . ' 00:00:00', $c['anulado_en'], $c['anulado_en']]);
    return (bool)$st->fetchColumn();
}
