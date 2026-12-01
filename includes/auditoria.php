<?php
/**
 * Registro de auditoría (migración 002): quién hizo qué, cuándo y con qué datos antes y después.
 *
 * Solo se agregan filas: la aplicación nunca modifica ni borra la tabla auditoria.
 * Se llama DENTRO de la misma transacción que el cambio: si la auditoría falla, el cambio se deshace.
 * Antes de la migración 002 las funciones no hacen nada, para que el sistema siga andando.
 */

/**
 * Registra un hecho.
 *
 * @param string      $accion     por ejemplo 'crear_cierre', 'editar_cierre', 'eliminar_cierre', 'crear_usuario'
 * @param string      $entidad    'cierre', 'usuario', 'zona', 'empleado'…
 * @param array|null  $antes      estado anterior (nunca incluir contraseñas ni hashes)
 * @param array|null  $despues    estado posterior
 * @param array|null  $actor      ['id' => int, 'nombre' => string] cuando quien actúa todavía no tiene sesión (el ingreso);
 *                                si es null se toma de la sesión
 */
function auditar(PDO $pdo, string $accion, string $entidad, ?int $entidadId, ?array $antes = null, ?array $despues = null, ?string $motivo = null, ?array $actor = null): void
{
    if (esquema_version($pdo) < 2) {
        return;
    }
    $json = static function (?array $v): ?string {
        return $v === null ? null
            : json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    };
    $usuario   = (string)($actor['nombre'] ?? $_SESSION['username'] ?? '');
    $usuarioId = isset($actor['id']) ? (int)$actor['id'] : (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);

    $pdo->prepare(
        'INSERT INTO auditoria (usuario_id, usuario_nombre, accion, entidad, entidad_id, antes, despues, motivo, ip)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $usuarioId,
        $usuario !== '' ? mb_substr($usuario, 0, 50) : null,
        mb_substr($accion, 0, 40),
        mb_substr($entidad, 0, 40),
        $entidadId,
        $json($antes),
        $json($despues),
        $motivo !== null ? mb_substr($motivo, 0, 255) : null,
        substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
    ]);
}

/**
 * Evento de seguridad fuera de una transacción de negocio (ingreso correcto, bloqueo por intentos fallidos).
 * Si no se puede registrar se avisa en el log del servidor y se sigue: un fallo de la auditoría no debe impedir que
 * la gente entre a trabajar. Nunca se guardan contraseñas ni hashes.
 */
function auditar_evento(PDO $pdo, string $accion, ?int $usuarioId, ?array $detalle = null): void
{
    try {
        auditar($pdo, $accion, 'usuario', $usuarioId, null, $detalle);
    } catch (\Throwable $e) {
        error_log('[cierres] No se pudo registrar el evento de seguridad ' . $accion . ': ' . $e->getMessage());
    }
}

/**
 * Foto de un cierre (cabecera + días) para guardarla en la auditoría. null si no existe.
 * Con $bloquear = true toma las filas con FOR UPDATE (dentro de una transacción), para que nadie las cambie en el medio.
 */
function snapshot_cierre(PDO $pdo, int $id, bool $bloquear = false): ?array
{
    $lock = $bloquear ? ' FOR UPDATE' : '';
    $st = $pdo->prepare('SELECT * FROM cierres_semanales WHERE id = ?' . $lock);
    $st->execute([$id]);
    $cierre = $st->fetch();
    if (!$cierre) {
        return null;
    }
    $st = $pdo->prepare('SELECT * FROM detalles_diarios WHERE cierre_id = ? ORDER BY dia_semana' . $lock);
    $st->execute([$id]);
    $dias = [];
    foreach ($st->fetchAll() as $d) {
        unset($d['id'], $d['cierre_id']);
        $dias[] = $d;
    }
    return ['cierre' => $cierre, 'dias' => $dias];
}
