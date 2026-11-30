<?php

declare(strict_types=1);

/**
 * A true only when the row contains meaningful data for its closure type.
 */
function consolidar_dia_tiene_datos(array $dia, string $tipo): bool
{
    if ($tipo === 'jornal') {
        return trim((string)($dia['hora_entrada'] ?? '')) !== ''
            || trim((string)($dia['hora_salida'] ?? '')) !== '';
    }
    return (float)($dia['efectivo'] ?? 0) > 0
        || (float)($dia['transferencia'] ?? 0) > 0
        || (float)($dia['gasto_monto'] ?? 0) > 0;
}

/**
 * Preview a replace-merge without writing to the database.
 */
function previsualizar_consolidacion(array $destino, array $diasDestino, array $origen, array $diasOrigen): array
{
    $tipo = tipo_de_cierre($destino);
    if ($tipo !== tipo_de_cierre($origen)) {
        throw new InvalidArgumentException('No se pueden fusionar cierres de distinto tipo.');
    }

    $porDia = [];
    foreach ($diasDestino as $dia) {
        $porDia[$dia['dia_semana']] = $dia;
    }
    $conflictos = [];
    foreach ($diasOrigen as $dia) {
        if (!consolidar_dia_tiene_datos($dia, $tipo)) {
            continue;
        }
        $nombreDia = $dia['dia_semana'];
        if (isset($porDia[$nombreDia]) && consolidar_dia_tiene_datos($porDia[$nombreDia], $tipo)) {
            $conflictos[] = $nombreDia;
        }
        $porDia[$nombreDia] = array_merge($porDia[$nombreDia] ?? [], $dia);
    }

    $diasFinales = [];
    foreach (DIAS as $dia) {
        if (isset($porDia[$dia])) {
            $diasFinales[] = $porDia[$dia];
        }
    }
    $liquidar = static function (array $cierre, array $detalles): float {
        $liq = tipo_de_cierre($cierre) === 'jornal'
            ? liquidar_jornal(
                turnos_desde_detalles($detalles),
                $cierre['valor_hora'],
                $cierre['saldo_favor'],
                $cierre['descuento_creditos']
            )
            : liquidar_cobranza(
                $detalles,
                $cierre['saldo_favor'],
                $cierre['descuento_creditos'],
                $cierre['porcentaje_comision']
            );
        return tipo_de_cierre($cierre) === 'jornal' ? $liq['total'] : $liq['bruto'];
    };

    return [
        'tipo' => $tipo,
        'dias_conflicto' => $conflictos,
        'importe_destino_antes' => $liquidar($destino, $diasDestino),
        'importe_origen' => $liquidar($origen, $diasOrigen),
        'importe_destino_despues' => $liquidar($destino, $diasFinales),
        'fecha_destino_despues' => semana_lunes((string)$destino['fecha_inicio']),
        'dias_despues' => $diasFinales,
    ];
}

/**
 * Move active daily data into the canonical closure, keep its header, and annul the source.
 * The expected versions make the confirmation stale-safe.
 */
function consolidar_reemplazando_dias(
    PDO $pdo,
    int $origenId,
    int $destinoId,
    int $versionOrigen,
    int $versionDestino,
    string $motivo
): array {
    $motivo = trim($motivo);
    if ($origenId < 1 || $destinoId < 1 || $origenId === $destinoId) {
        throw new InvalidArgumentException('Los cierres de origen y destino no son válidos.');
    }
    if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 255) {
        throw new InvalidArgumentException('El motivo debe tener entre 10 y 255 caracteres.');
    }
    if (esquema_version($pdo) < 4) {
        throw new RuntimeException('La migración 004 es necesaria para consolidar cierres.');
    }

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT id, fecha_inicio FROM cierres_semanales WHERE id IN (?, ?)');
        $st->execute([$origenId, $destinoId]);
        $semanas = [];
        foreach ($st->fetchAll() as $fila) {
            $semanas[(int)$fila['id']] = semana_lunes((string)$fila['fecha_inicio']);
        }
        if (!isset($semanas[$origenId], $semanas[$destinoId])
            || $semanas[$origenId] !== $semanas[$destinoId]) {
            throw new RuntimeException('El destino debe pertenecer a la misma semana.');
        }
        exigir_semana_abierta($pdo, $semanas[$origenId]);

        $st = $pdo->prepare('SELECT * FROM cierres_semanales WHERE id IN (?, ?) ORDER BY id FOR UPDATE');
        $st->execute([$origenId, $destinoId]);
        $cierres = [];
        foreach ($st->fetchAll() as $cierre) {
            $cierres[(int)$cierre['id']] = $cierre;
        }
        $origen = $cierres[$origenId] ?? null;
        $destino = $cierres[$destinoId] ?? null;
        if (!$origen || !$destino || (int)$origen['vigente'] !== 1 || (int)$destino['vigente'] !== 1) {
            throw new RuntimeException('El cierre de origen o destino ya no está vigente.');
        }
        if ((int)$origen['version'] !== $versionOrigen || (int)$destino['version'] !== $versionDestino) {
            throw new RuntimeException('Los cierres cambiaron desde la vista previa. Actualizá la página y revisá el impacto nuevamente.');
        }
        $tipo = tipo_de_cierre($origen);
        $columnaEntidad = $tipo === 'jornal' ? 'empleado_id' : 'zona_id';
        if ($tipo !== tipo_de_cierre($destino)
            || (int)$origen[$columnaEntidad] !== (int)$destino[$columnaEntidad]
            || semana_lunes($origen['fecha_inicio']) !== semana_lunes($destino['fecha_inicio'])) {
            throw new RuntimeException('El destino debe ser del mismo tipo, entidad y semana.');
        }

        $antesOrigen = snapshot_cierre($pdo, $origenId, true);
        $antesDestino = snapshot_cierre($pdo, $destinoId, true);
        $vista = previsualizar_consolidacion(
            $destino,
            $antesDestino['dias'],
            $origen,
            $antesOrigen['dias']
        );

        foreach ($antesOrigen['dias'] as $dia) {
            if (!consolidar_dia_tiene_datos($dia, $tipo)) {
                continue;
            }
            if ($tipo === 'jornal') {
                $st = $pdo->prepare('SELECT id FROM detalles_diarios WHERE cierre_id = ? AND dia_semana = ?');
                $st->execute([$destinoId, $dia['dia_semana']]);
                $existente = $st->fetch();
                if ($existente) {
                    $pdo->prepare(
                        'UPDATE detalles_diarios
                            SET hora_entrada = ?, hora_salida = ?, cruza_medianoche = ?
                          WHERE id = ?'
                    )->execute([
                        $dia['hora_entrada'],
                        $dia['hora_salida'],
                        (int)$dia['cruza_medianoche'],
                        (int)$existente['id'],
                    ]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO detalles_diarios
                            (cierre_id, dia_semana, hora_entrada, hora_salida, cruza_medianoche)
                         VALUES (?, ?, ?, ?, ?)'
                    )->execute([
                        $destinoId,
                        $dia['dia_semana'],
                        $dia['hora_entrada'],
                        $dia['hora_salida'],
                        (int)$dia['cruza_medianoche'],
                    ]);
                }
            } else {
                $st = $pdo->prepare('SELECT id FROM detalles_diarios WHERE cierre_id = ? AND dia_semana = ?');
                $st->execute([$destinoId, $dia['dia_semana']]);
                $existente = $st->fetch();
                if ($existente) {
                    $pdo->prepare(
                        'UPDATE detalles_diarios
                            SET efectivo = ?, transferencia = ?, gasto_monto = ?, gasto_concepto = ?
                          WHERE id = ?'
                    )->execute([
                        redondear($dia['efectivo']),
                        redondear($dia['transferencia']),
                        redondear($dia['gasto_monto']),
                        $dia['gasto_concepto'],
                        (int)$existente['id'],
                    ]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO detalles_diarios
                            (cierre_id, dia_semana, efectivo, transferencia, gasto_monto, gasto_concepto)
                         VALUES (?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $destinoId,
                        $dia['dia_semana'],
                        redondear($dia['efectivo']),
                        redondear($dia['transferencia']),
                        redondear($dia['gasto_monto']),
                        $dia['gasto_concepto'],
                    ]);
                }
            }
        }

        $usuarioId = (int)($_SESSION['user_id'] ?? 0);
        if ($usuarioId < 1) {
            throw new RuntimeException('La sesión no identifica al usuario que realiza la consolidación.');
        }
        $pdo->prepare(
            'UPDATE cierres_semanales
                SET fecha_inicio = ?, actualizado_por = ?, actualizado_en = NOW(), version = version + 1
              WHERE id = ?'
        )->execute([$vista['fecha_destino_despues'], $usuarioId, $destinoId]);
        $motivoAnulacion = mb_substr('Consolidado en cierre #' . $destinoId . ': ' . $motivo, 0, 255);
        $pdo->prepare(
            'UPDATE cierres_semanales
                SET vigente = NULL, anulado_en = NOW(), anulado_por = ?, motivo_anulacion = ?
              WHERE id = ?'
        )->execute([$usuarioId, $motivoAnulacion, $origenId]);

        $despuesOrigen = snapshot_cierre($pdo, $origenId);
        $despuesDestino = snapshot_cierre($pdo, $destinoId);
        auditar(
            $pdo,
            'consolidar_origen',
            'cierre',
            $origenId,
            $antesOrigen,
            $despuesOrigen,
            'Consolidado en #' . $destinoId . ': ' . $motivo
        );
        auditar(
            $pdo,
            'consolidar_destino',
            'cierre',
            $destinoId,
            $antesDestino,
            $despuesDestino,
            'Datos de #' . $origenId . ' reemplazaron los días coincidentes: ' . $motivo
        );
        $pdo->commit();

        return $vista;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Normalize an isolated active closure to Monday without changing its details.
 */
function mover_cierre_a_lunes(
    PDO $pdo,
    int $cierreId,
    int $version,
    string $motivo
): string {
    $motivo = trim($motivo);
    if (mb_strlen($motivo) < 10 || mb_strlen($motivo) > 255) {
        throw new InvalidArgumentException('El motivo debe tener entre 10 y 255 caracteres.');
    }
    if (esquema_version($pdo) < 4) {
        throw new RuntimeException('La migración 004 es necesaria para normalizar cierres.');
    }

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare('SELECT fecha_inicio FROM cierres_semanales WHERE id = ?');
        $st->execute([$cierreId]);
        $fechaOriginal = $st->fetchColumn();
        if ($fechaOriginal === false) {
            throw new RuntimeException('El cierre no existe.');
        }
        $semanaOriginal = semana_lunes((string)$fechaOriginal);
        exigir_semana_abierta($pdo, $semanaOriginal);

        $st = $pdo->prepare('SELECT * FROM cierres_semanales WHERE id = ? FOR UPDATE');
        $st->execute([$cierreId]);
        $cierre = $st->fetch();
        if (!$cierre || (int)$cierre['vigente'] !== 1) {
            throw new RuntimeException('El cierre ya no está vigente.');
        }
        if ((int)$cierre['version'] !== $version) {
            throw new RuntimeException('El cierre cambió desde la vista previa. Actualizá la página y revisá el impacto nuevamente.');
        }
        $lunes = semana_lunes($cierre['fecha_inicio']);
        if ($lunes !== $semanaOriginal) {
            throw new RuntimeException('La semana del cierre cambió. Actualizá la vista previa.');
        }
        if ($lunes === $cierre['fecha_inicio']) {
            throw new RuntimeException('El cierre ya tiene fecha de lunes.');
        }
        $columnaEntidad = tipo_de_cierre($cierre) === 'jornal' ? 'empleado_id' : 'zona_id';
        $st = $pdo->prepare(
            'SELECT id FROM cierres_semanales
              WHERE tipo = ? AND ' . $columnaEntidad . ' = ? AND fecha_inicio = ?
                AND vigente = 1 AND id <> ? FOR UPDATE'
        );
        $st->execute([$cierre['tipo'], $cierre[$columnaEntidad], $lunes, $cierreId]);
        if ($st->fetch()) {
            throw new RuntimeException('Ya existe otro cierre vigente para esa entidad y semana; no se movió.');
        }

        $antes = snapshot_cierre($pdo, $cierreId, true);
        $usuarioId = (int)($_SESSION['user_id'] ?? 0);
        if ($usuarioId < 1) {
            throw new RuntimeException('La sesión no identifica al usuario que realiza el cambio.');
        }
        $pdo->prepare(
            'UPDATE cierres_semanales
                SET fecha_inicio = ?, actualizado_por = ?, actualizado_en = NOW(), version = version + 1
              WHERE id = ?'
        )->execute([$lunes, $usuarioId, $cierreId]);
        auditar(
            $pdo,
            'mover_cierre_lunes',
            'cierre',
            $cierreId,
            $antes,
            snapshot_cierre($pdo, $cierreId),
            $motivo
        );
        $pdo->commit();
        return $lunes;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function anular_cierre(PDO $pdo, int $cierreId, int $version, string $motivo): void
{
    $motivo = validar_motivo_cierre($motivo);
    if ($cierreId < 1 || $version < 0 || esquema_version($pdo) < 4) {
        throw new InvalidArgumentException('El cierre o su versión no son válidos.');
    }

    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        $st = $pdo->prepare('SELECT fecha_inicio FROM cierres_semanales WHERE id = ? AND vigente = 1');
        $st->execute([$cierreId]);
        $fecha = $st->fetchColumn();
        if ($fecha === false) {
            throw new RuntimeException('El cierre no existe o ya está anulado.');
        }
        $semana = semana_lunes((string)$fecha);
        exigir_semana_abierta($pdo, $semana);

        $st = $pdo->prepare('SELECT * FROM cierres_semanales WHERE id = ? FOR UPDATE');
        $st->execute([$cierreId]);
        $cierre = $st->fetch();
        if (!$cierre || (int)$cierre['vigente'] !== 1) {
            throw new RuntimeException('El cierre no existe o ya está anulado.');
        }
        if (semana_lunes((string)$cierre['fecha_inicio']) !== $semana) {
            throw new RuntimeException('La semana del cierre cambió. Actualizá e intentá nuevamente.');
        }
        if ((int)$cierre['version'] !== $version) {
            throw new RuntimeException('El cierre cambió desde que abriste la pantalla. Actualizá e intentá de nuevo.');
        }

        $usuarioId = (int)($_SESSION['user_id'] ?? 0);
        if ($usuarioId < 1) {
            throw new RuntimeException('La sesión no identifica al usuario que realiza la anulación.');
        }
        $antes = snapshot_cierre($pdo, $cierreId, true);
        $pdo->prepare(
            'UPDATE cierres_semanales
                SET vigente = NULL, anulado_en = NOW(), anulado_por = ?, motivo_anulacion = ?,
                    actualizado_por = ?, actualizado_en = NOW(), version = version + 1
              WHERE id = ?'
        )->execute([$usuarioId, $motivo, $usuarioId, $cierreId]);
        auditar($pdo, 'anular_cierre', 'cierre', $cierreId, $antes, snapshot_cierre($pdo, $cierreId), $motivo);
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

function restaurar_cierre(PDO $pdo, int $cierreId, int $version, string $motivo): void
{
    $motivo = validar_motivo_cierre($motivo);
    if ($cierreId < 1 || $version < 0 || esquema_version($pdo) < 4) {
        throw new InvalidArgumentException('El cierre o su versión no son válidos.');
    }

    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        $st = $pdo->prepare('SELECT fecha_inicio FROM cierres_semanales WHERE id = ? AND vigente IS NULL');
        $st->execute([$cierreId]);
        $fecha = $st->fetchColumn();
        if ($fecha === false) {
            throw new RuntimeException('El cierre no existe o ya está vigente.');
        }
        $lunes = semana_lunes((string)$fecha);
        exigir_semana_abierta($pdo, $lunes);

        $st = $pdo->prepare('SELECT * FROM cierres_semanales WHERE id = ? FOR UPDATE');
        $st->execute([$cierreId]);
        $cierre = $st->fetch();
        if (!$cierre || $cierre['vigente'] !== null) {
            throw new RuntimeException('El cierre no existe o ya está vigente.');
        }
        if ((int)$cierre['version'] !== $version) {
            throw new RuntimeException('El cierre cambió desde que abriste la pantalla. Actualizá e intentá de nuevo.');
        }

        $tipo = tipo_de_cierre($cierre);
        $columnaEntidad = $tipo === 'jornal' ? 'empleado_id' : 'zona_id';
        $entidadId = (int)($cierre[$columnaEntidad] ?? 0);
        if ($entidadId < 1) {
            throw new RuntimeException('No se puede restaurar un cierre sin entidad válida.');
        }
        $st = $pdo->prepare(
            'SELECT id FROM cierres_semanales
              WHERE tipo = ? AND ' . $columnaEntidad . ' = ?
                AND fecha_inicio >= ? AND fecha_inicio < DATE_ADD(?, INTERVAL 7 DAY)
                AND vigente = 1 AND id <> ? FOR UPDATE'
        );
        if (semana_lunes((string)$cierre['fecha_inicio']) !== $lunes) {
            throw new RuntimeException('La semana del cierre cambió. Actualizá e intentá nuevamente.');
        }
        $st->execute([$tipo, $entidadId, $lunes, $lunes, $cierreId]);
        if ($st->fetch()) {
            throw new RuntimeException('Ya existe un cierre vigente de esa entidad y semana; no se restauró.');
        }

        $usuarioId = (int)($_SESSION['user_id'] ?? 0);
        if ($usuarioId < 1) {
            throw new RuntimeException('La sesión no identifica al usuario que realiza la restauración.');
        }
        $antes = snapshot_cierre($pdo, $cierreId, true);
        $pdo->prepare(
            'UPDATE cierres_semanales
                SET vigente = 1, fecha_inicio = ?, anulado_en = NULL, anulado_por = NULL, motivo_anulacion = NULL,
                    actualizado_por = ?, actualizado_en = NOW(), version = version + 1
              WHERE id = ?'
        )->execute([$lunes, $usuarioId, $cierreId]);
        auditar($pdo, 'restaurar_cierre', 'cierre', $cierreId, $antes, snapshot_cierre($pdo, $cierreId), $motivo);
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
