<?php

declare(strict_types=1);

const ESQUEMA_SEMANAS_CERRADAS = 6;
const ESQUEMA_RENDICIONES = 7;

function validar_lunes_semana(string $fecha): string
{
    if (!fecha_valida($fecha) || semana_lunes($fecha) !== $fecha) {
        throw new InvalidArgumentException('La semana debe comenzar en una fecha válida de lunes.');
    }
    return $fecha;
}

function estado_semana(PDO $pdo, string $fecha): ?array
{
    if (esquema_version($pdo) < ESQUEMA_SEMANAS_CERRADAS) {
        return null;
    }
    $lunes = validar_lunes_semana($fecha);
    $st = $pdo->prepare('SELECT * FROM semanas_estado WHERE fecha_inicio = ?');
    $st->execute([$lunes]);
    return $st->fetch() ?: null;
}

function semana_esta_cerrada(PDO $pdo, string $fecha): bool
{
    $estado = estado_semana($pdo, $fecha);
    return $estado !== null && $estado['estado'] === 'cerrada';
}

function asegurar_estado_semana_bloqueado(PDO $pdo, string $lunes): array
{
    if (esquema_version($pdo) < ESQUEMA_SEMANAS_CERRADAS) {
        throw new RuntimeException('La migración 006 es necesaria para controlar semanas cerradas.');
    }
    if (!$pdo->inTransaction()) {
        throw new LogicException('El control de semana debe ejecutarse dentro de una transacción.');
    }
    $lunes = validar_lunes_semana($lunes);
    $pdo->prepare("INSERT IGNORE INTO semanas_estado (fecha_inicio, estado) VALUES (?, 'abierta')")
        ->execute([$lunes]);
    $st = $pdo->prepare('SELECT * FROM semanas_estado WHERE fecha_inicio = ? FOR UPDATE');
    $st->execute([$lunes]);
    $estado = $st->fetch();
    if (!$estado) {
        throw new RuntimeException('No se pudo bloquear el estado de la semana.');
    }
    return $estado;
}

function exigir_semana_abierta(PDO $pdo, string $fecha): void
{
    if (!fecha_valida($fecha)) {
        throw new InvalidArgumentException('La fecha de la semana no es válida.');
    }
    if (esquema_version($pdo) < ESQUEMA_SEMANAS_CERRADAS) {
        return;
    }
    $lunes = semana_lunes($fecha);
    $estado = asegurar_estado_semana_bloqueado($pdo, $lunes);
    if ($estado['estado'] === 'cerrada') {
        throw new RuntimeException('La semana está cerrada. Un administrador debe reabrirla con un motivo antes de modificarla.');
    }
}

function checklist_cierre_semana(PDO $pdo, string $fecha): array
{
    if (esquema_version($pdo) < ESQUEMA_SEMANAS_CERRADAS) {
        throw new RuntimeException('La migración 006 es necesaria para revisar el cierre semanal.');
    }
    $lunes = validar_lunes_semana($fecha);

    $st = $pdo->prepare(
        'SELECT z.id, z.nombre
           FROM zonas z
          WHERE z.activo = 1
            AND NOT EXISTS (
                SELECT 1
                  FROM cierres_semanales c
                 WHERE c.tipo = \'cobranza\' AND c.zona_id = z.id
                   AND c.fecha_inicio = ? AND c.vigente = 1
            )
          ORDER BY z.orden, z.nombre'
    );
    $st->execute([$lunes]);
    $zonasFaltantes = $st->fetchAll();

    $st = $pdo->prepare(
        'SELECT c.id, c.zona, d.dia_semana, d.hora_entrada, d.hora_salida, d.cruza_medianoche
           FROM cierres_semanales c
           JOIN detalles_diarios d ON d.cierre_id = c.id
          WHERE c.tipo = \'jornal\' AND c.vigente = 1 AND c.fecha_inicio = ?
          ORDER BY c.zona, d.dia_semana'
    );
    $st->execute([$lunes]);
    $horariosSospechosos = [];
    foreach ($st->fetchAll() as $fila) {
        $entrada = $fila['hora_entrada'];
        $salida = $fila['hora_salida'];
        if (($entrada === null || $entrada === '') && ($salida === null || $salida === '')) {
            continue;
        }
        $minutos = minutos_turno($entrada, $salida, !empty($fila['cruza_medianoche']));
        if ($minutos === null || $minutos > MAX_MINUTOS_TURNO) {
            $horariosSospechosos[] = [
                'cierre_id' => (int)$fila['id'],
                'empleado' => (string)$fila['zona'],
                'dia' => DIAS_LBL[$fila['dia_semana']] ?? (string)$fila['dia_semana'],
                'entrada' => $entrada,
                'salida' => $salida,
                'motivo' => $minutos === null
                    ? 'Horario incompleto o cruce de medianoche sin marcar'
                    : 'El turno supera 14 horas',
            ];
        }
    }

    $rendicionesDisponibles = esquema_version($pdo) >= ESQUEMA_RENDICIONES;
    $rendicionesPendientes = null;
    if ($rendicionesDisponibles) {
        $st = $pdo->prepare(
            'SELECT c.id, c.zona
               FROM cierres_semanales c
               LEFT JOIN rendiciones r ON r.cierre_id = c.id
              WHERE c.tipo = \'cobranza\' AND c.vigente = 1 AND c.fecha_inicio = ?
                AND (r.cierre_id IS NULL OR r.estado <> \'conciliada\' OR r.version_cierre <> c.version)
              ORDER BY c.zona'
        );
        $st->execute([$lunes]);
        $rendicionesPendientes = $st->fetchAll();
    }

    $semanaCompleta = sumar_dias($lunes, 7) <= date('Y-m-d');
    $bloqueada = !$semanaCompleta
        || !$rendicionesDisponibles
        || $zonasFaltantes !== []
        || $horariosSospechosos !== []
        || ($rendicionesPendientes !== null && $rendicionesPendientes !== []);

    return [
        'fecha_inicio' => $lunes,
        'semana_completa' => $semanaCompleta,
        'zonas_faltantes' => $zonasFaltantes,
        'horarios_sospechosos' => $horariosSospechosos,
        'rendiciones_disponibles' => $rendicionesDisponibles,
        'rendiciones_pendientes' => $rendicionesPendientes,
        'bloqueada' => $bloqueada,
    ];
}

function snapshot_estado_semana(array $estado): array
{
    return [
        'fecha_inicio' => $estado['fecha_inicio'],
        'estado' => $estado['estado'],
        'cerrada_por' => $estado['cerrada_por'],
        'cerrada_en' => $estado['cerrada_en'],
        'reabierta_por' => $estado['reabierta_por'],
        'reabierta_en' => $estado['reabierta_en'],
        'motivo_reapertura' => $estado['motivo_reapertura'],
        'version' => (int)$estado['version'],
    ];
}

function cerrar_semana(PDO $pdo, string $fecha, int $versionEsperada): void
{
    if ($versionEsperada < 0) {
        throw new InvalidArgumentException('La versión de la semana no es válida.');
    }
    $lunes = validar_lunes_semana($fecha);
    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        $estado = asegurar_estado_semana_bloqueado($pdo, $lunes);
        if ((int)$estado['version'] !== $versionEsperada) {
            throw new RuntimeException('El estado de la semana cambió. Actualizá y revisá nuevamente el checklist.');
        }
        if ($estado['estado'] === 'cerrada') {
            throw new RuntimeException('La semana ya está cerrada.');
        }
        $checklist = checklist_cierre_semana($pdo, $lunes);
        if ($checklist['bloqueada']) {
            throw new RuntimeException('No se puede cerrar: el checklist tiene elementos pendientes o controles aún no disponibles.');
        }
        $usuarioId = (int)($_SESSION['user_id'] ?? 0);
        if ($usuarioId < 1) {
            throw new RuntimeException('La sesión no identifica al administrador que cierra la semana.');
        }
        $antes = snapshot_estado_semana($estado);
        $pdo->prepare(
            "UPDATE semanas_estado
                SET estado = 'cerrada', cerrada_por = ?, cerrada_en = NOW(),
                    reabierta_por = NULL, reabierta_en = NULL, motivo_reapertura = NULL,
                    version = version + 1
              WHERE fecha_inicio = ?"
        )->execute([$usuarioId, $lunes]);
        $st = $pdo->prepare('SELECT * FROM semanas_estado WHERE fecha_inicio = ?');
        $st->execute([$lunes]);
        $despues = $st->fetch();
        auditar($pdo, 'cerrar_semana', 'semana', null, $antes, snapshot_estado_semana($despues), 'Checklist completo');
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

function reabrir_semana(PDO $pdo, string $fecha, int $versionEsperada, string $motivo): void
{
    $motivo = validar_motivo_cierre($motivo);
    if ($versionEsperada < 0) {
        throw new InvalidArgumentException('El motivo o la versión no son válidos.');
    }
    $lunes = validar_lunes_semana($fecha);
    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        $estado = asegurar_estado_semana_bloqueado($pdo, $lunes);
        if ((int)$estado['version'] !== $versionEsperada) {
            throw new RuntimeException('El estado de la semana cambió. Actualizá antes de reabrir.');
        }
        if ($estado['estado'] !== 'cerrada') {
            throw new RuntimeException('La semana no está cerrada.');
        }
        $usuarioId = (int)($_SESSION['user_id'] ?? 0);
        if ($usuarioId < 1) {
            throw new RuntimeException('La sesión no identifica al administrador que reabre la semana.');
        }
        $antes = snapshot_estado_semana($estado);
        $pdo->prepare(
            "UPDATE semanas_estado
                SET estado = 'abierta', reabierta_por = ?, reabierta_en = NOW(),
                    motivo_reapertura = ?, version = version + 1
              WHERE fecha_inicio = ?"
        )->execute([$usuarioId, $motivo, $lunes]);
        $st = $pdo->prepare('SELECT * FROM semanas_estado WHERE fecha_inicio = ?');
        $st->execute([$lunes]);
        $despues = $st->fetch();
        auditar($pdo, 'reabrir_semana', 'semana', null, $antes, snapshot_estado_semana($despues), $motivo);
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
