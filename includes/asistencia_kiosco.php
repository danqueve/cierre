<?php

declare(strict_types=1);

/**
 * Lo que necesita la tablet de fichaje (migración 008): los dispositivos con su token, el estado que se baja a la
 * tablet y la recepción de cada marca. No usa sesión ni roles de Cierres: la tablet se identifica solo con el token
 * de su dispositivo (cabecera X-Device-Token), que se guarda hasheado.
 *
 * El PIN se verifica en la tablet (con la copia de los hash, para poder fichar sin internet) y otra vez en el
 * servidor: cada marca trae el hash del PIN y tiene que coincidir con el del empleado. Así una marca no se acepta
 * por un empleado sin PIN, inactivo o con el PIN cambiado.
 */

const ASIS_TOKEN_LARGO    = 48;                    // caracteres hexadecimales
const ASIS_MARCA_MAX_DIAS = 31;                    // más vieja que esto no se acepta (el reloj de la tablet está roto)
const ASIS_DIAS_FICHAJE   = [1, 2, 3, 4, 5, 6];    // lunes (1) a sábado (6), como date('N'); el domingo no se ficha

/** ¿Tiene el formato de un token de tablet (48 hexadecimales en minúscula)? */
function asis_token_valido($token): bool
{
    return is_string($token) && preg_match('/^[a-f0-9]{' . ASIS_TOKEN_LARGO . '}$/', $token) === 1;
}

/** Entero de un valor que viene de JSON (entero, decimal o texto numérico). 0 si no es un número razonable. */
function asis_entero($valor): int
{
    if (is_int($valor)) {
        return $valor;
    }
    if (is_float($valor) || (is_string($valor) && is_numeric($valor))) {
        $f = (float)$valor;
        if (is_finite($f) && abs($f) < 1.0e15) {
            return (int)floor($f);
        }
    }
    return 0;
}

/**
 * Revisa lo que manda la tablet y lo deja en limpio. Función pura: no toca la base.
 *
 * @param mixed $entrada lo que salió de json_decode
 * @param float $ahora   hora del servidor, en segundos (con decimales)
 * @return array{ok: true, uuid: string, empleado_id: int, pin_hash: string, momento: int, demora_seg: int}
 *       | array{ok: false, estado: int, error: string}
 */
function asis_validar_entrada_tablet($entrada, float $ahora): array
{
    $rechazo = static function (int $estado, string $error): array {
        return ['ok' => false, 'estado' => $estado, 'error' => $error];
    };
    if (!is_array($entrada)) {
        return $rechazo(400, 'json_invalido');
    }

    $uuid     = is_string($entrada['uuid'] ?? null) ? strtolower($entrada['uuid']) : '';
    $pinHash  = is_string($entrada['pin_hash'] ?? null) ? strtolower($entrada['pin_hash']) : '';
    $empleado = asis_entero($entrada['empleado_id'] ?? null);
    $ms       = asis_entero($entrada['momento_ms'] ?? null);
    if (
        preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid) !== 1
        || preg_match('/^[0-9a-f]{64}$/', $pinHash) !== 1
        || $empleado < 1 || $ms < 1
    ) {
        return $rechazo(422, 'datos_invalidos');
    }

    $ahoraSeg = (int)floor($ahora);
    $momento  = intdiv($ms, 1000);
    if ($momento > $ahoraSeg) {
        $momento = $ahoraSeg;                                   // reloj de la tablet adelantado: nunca se guardan marcas a futuro
    }
    if ($momento < $ahoraSeg - ASIS_MARCA_MAX_DIAS * 86400) {
        return $rechazo(422, 'marca_muy_vieja');
    }
    if (!in_array((int)date('N', $momento), ASIS_DIAS_FICHAJE, true)) {
        return $rechazo(422, 'domingo');
    }

    return [
        'ok'          => true,
        'uuid'        => $uuid,
        'empleado_id' => $empleado,
        'pin_hash'    => $pinHash,
        'momento'     => $momento,
        'demora_seg'  => max(0, $ahoraSeg - $momento),
    ];
}

// ── dispositivos (tablets) ───────────────────────────────────────────────────

/**
 * Da de alta una tablet. Devuelve su token UNA sola vez: en la base queda solo el hash, así que no se puede volver
 * a mostrar (si se pierde, se da de baja y se crea otra).
 *
 * @param mixed $nombre
 * @return array{id: int, nombre: string, token: string}
 * @throws InvalidArgumentException nombre inválido
 */
function asis_dispositivo_crear(PDO $pdo, $nombre, int $usuarioId): array
{
    $nombre = limpiar_texto((string)$nombre);
    if (mb_strlen($nombre) < 2 || mb_strlen($nombre) > 100) {
        throw new InvalidArgumentException('El nombre de la tablet tiene que tener entre 2 y 100 caracteres.');
    }

    $token = bin2hex(random_bytes(ASIS_TOKEN_LARGO / 2));
    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare('INSERT INTO asis_dispositivos (nombre, token_hash, creado_por) VALUES (?, ?, ?)')
            ->execute([$nombre, hash('sha256', $token), $usuarioId > 0 ? $usuarioId : null]);
        $id = (int)$pdo->lastInsertId();
        auditar($pdo, 'crear_tablet', 'dispositivo', $id, null, ['nombre' => $nombre]);
        if ($transaccionPropia) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($transaccionPropia && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    return ['id' => $id, 'nombre' => $nombre, 'token' => $token];
}

/**
 * El dispositivo dueño de ese token, o null si el token no existe, tiene mal formato o la tablet está dada de baja.
 * Anota el contacto (para avisar cuando una tablet lleva rato sin conectarse).
 *
 * @param mixed $token
 * @return array{id: int, nombre: string}|null
 */
function asis_dispositivo_autenticar(PDO $pdo, $token): ?array
{
    if (!asis_token_valido($token)) {
        return null;
    }
    $st = $pdo->prepare('SELECT id, nombre FROM asis_dispositivos WHERE token_hash = ? AND activo = 1');
    $st->execute([hash('sha256', $token)]);
    $d = $st->fetch();
    if (!$d) {
        return null;
    }
    $pdo->prepare('UPDATE asis_dispositivos SET ultimo_contacto = NOW() WHERE id = ?')->execute([$d['id']]);
    return ['id' => (int)$d['id'], 'nombre' => (string)$d['nombre']];
}

/**
 * Da de baja una tablet: su token deja de servir. Las marcas que ya mandó se conservan.
 *
 * @throws RuntimeException la tablet no existe o ya estaba dada de baja
 */
function asis_dispositivo_baja(PDO $pdo, int $dispositivoId, int $usuarioId): void
{
    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        $st = $pdo->prepare('SELECT id, nombre, activo FROM asis_dispositivos WHERE id = ? FOR UPDATE');
        $st->execute([$dispositivoId]);
        $d = $st->fetch();
        if (!$d || (int)$d['activo'] !== 1) {
            throw new RuntimeException('Esa tablet no existe o ya estaba dada de baja.');
        }
        $pdo->prepare('UPDATE asis_dispositivos SET activo = 0 WHERE id = ?')->execute([$dispositivoId]);
        auditar($pdo, 'baja_tablet', 'dispositivo', $dispositivoId, ['activo' => 1, 'nombre' => $d['nombre']], ['activo' => 0]);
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

// ── lo que baja y lo que sube la tablet ──────────────────────────────────────

/**
 * Todo lo que la tablet necesita para fichar, también sin internet: la hora del servidor, el horario, los empleados
 * con PIN (con el hash del PIN) y las marcas de hoy de cada uno (para saber si toca ENTRADA o SALIDA).
 *
 * @param array{id: int, nombre: string} $dispositivo
 * @param float $ahora hora del servidor, en segundos (con decimales)
 * @throws RuntimeException falta ASIS_PIN_SALT en el .env
 */
function asis_estado_tablet(PDO $pdo, array $dispositivo, float $ahora): array
{
    $sal = asis_pin_salt();
    $hoy = date('Y-m-d', (int)floor($ahora));
    $cfg = asis_config($pdo);

    $empleados = [];
    $conPin    = [];
    $filas = $pdo->query('SELECT id, nombre, pin_hash FROM empleados WHERE activo = 1 AND pin_hash IS NOT NULL ORDER BY nombre')->fetchAll();
    foreach ($filas as $e) {
        $empleados[]            = ['id' => (int)$e['id'], 'nombre' => (string)$e['nombre'], 'pin_hash' => (string)$e['pin_hash']];
        $conPin[(int)$e['id']] = true;
    }

    $st = $pdo->prepare('SELECT empleado_id, momento FROM asis_marcas WHERE anulada = 0 AND momento >= ? AND momento <= ? ORDER BY momento');
    $st->execute([$hoy . ' 00:00:00', $hoy . ' 23:59:59']);
    $marcasHoy = [];
    foreach ($st->fetchAll() as $m) {
        $id = (int)$m['empleado_id'];
        if (isset($conPin[$id])) {
            $marcasHoy[$id][] = strtotime($m['momento']) * 1000;
        }
    }

    return [
        'ok'          => true,
        'ahora_ms'    => (int)round($ahora * 1000),
        'fecha'       => $hoy,
        'dispositivo' => $dispositivo['nombre'],
        'pin_salt'    => $sal,
        'config'      => [
            'hora_entrada'   => $cfg['hora_entrada'],
            'tolerancia_min' => $cfg['tolerancia_min'],
            'dias_laborales' => ASIS_DIAS_FICHAJE,
            'separacion_min' => ASIS_SEPARACION_MIN,
            'pin_largo'      => ASIS_PIN_LARGO,
        ],
        'empleados'   => $empleados,
        'marcas_hoy'  => (object)$marcasHoy,
    ];
}

/**
 * Guarda una marca que manda la tablet. Es idempotente: si la tablet reintenta (corte de internet a mitad del envío)
 * la marca no se duplica, y un doble toque a menos de ASIS_SEPARACION_MIN minutos se ignora.
 *
 * Una marca que llega tarde (la tablet estuvo sin internet) se guarda igual, aunque su semana ya esté liquidada o
 * cerrada: la tablet no debe perder un toque. La demora queda en demora_seg y Fichajes la señala.
 *
 * @param array{id: int, nombre: string} $dispositivo
 * @param mixed $entrada lo que salió de json_decode del cuerpo del pedido
 * @return array{0: int, 1: array} estado HTTP y cuerpo de la respuesta
 */
function asis_recibir_marca(PDO $pdo, array $dispositivo, $entrada, float $ahora): array
{
    $v = asis_validar_entrada_tablet($entrada, $ahora);
    if (!$v['ok']) {
        return [$v['estado'], ['ok' => false, 'error' => $v['error']]];
    }

    $st = $pdo->prepare('SELECT id FROM asis_marcas WHERE uuid = ?');
    $st->execute([$v['uuid']]);
    if ($st->fetch()) {
        return [200, ['ok' => true, 'repetida' => true]];
    }

    $st = $pdo->prepare('SELECT activo, pin_hash FROM empleados WHERE id = ?');
    $st->execute([$v['empleado_id']]);
    $empleado = $st->fetch();
    if (!$empleado) {
        return [422, ['ok' => false, 'error' => 'empleado_inexistente']];
    }
    if ((int)$empleado['activo'] !== 1) {
        return [422, ['ok' => false, 'error' => 'empleado_inactivo']];
    }
    if ($empleado['pin_hash'] === null || !hash_equals((string)$empleado['pin_hash'], $v['pin_hash'])) {
        return [422, ['ok' => false, 'error' => 'pin_incorrecto']];
    }

    $momento = date('Y-m-d H:i:s', $v['momento']);
    $margen  = ASIS_SEPARACION_MIN * 60;
    $st = $pdo->prepare('SELECT 1 FROM asis_marcas WHERE empleado_id = ? AND anulada = 0 AND momento > ? AND momento < ? LIMIT 1');
    $st->execute([$v['empleado_id'], date('Y-m-d H:i:s', $v['momento'] - $margen), date('Y-m-d H:i:s', $v['momento'] + $margen)]);
    if ($st->fetch()) {
        return [200, ['ok' => true, 'repetida' => true]];
    }

    try {
        $pdo->prepare(
            "INSERT INTO asis_marcas (uuid, empleado_id, momento, origen, dispositivo_id, recibido_en, demora_seg)
             VALUES (?, ?, ?, 'kiosco', ?, ?, ?)"
        )->execute([$v['uuid'], $v['empleado_id'], $momento, $dispositivo['id'], date('Y-m-d H:i:s', (int)floor($ahora)), $v['demora_seg']]);
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1062) {        // dos reintentos a la vez: el otro ganó
            return [200, ['ok' => true, 'repetida' => true]];
        }
        throw $e;
    }

    return [200, ['ok' => true, 'id' => (int)$pdo->lastInsertId(), 'momento' => $momento, 'demora_seg' => $v['demora_seg']]];
}
