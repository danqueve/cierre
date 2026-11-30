<?php

declare(strict_types=1);

function validar_importe_rendicion($valor, string $campo): float
{
    if (!is_string($valor) && !is_int($valor) && !is_float($valor)) {
        throw new InvalidArgumentException($campo . ' no es válido.');
    }
    $texto = (string)$valor;
    if (!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/', $texto)) {
        throw new InvalidArgumentException($campo . ' debe ser un importe no negativo con hasta dos decimales.');
    }
    return redondear($texto);
}

function resumen_rendicion_cierre(array $cierre, array $dias): array
{
    $liquidacion = liquidar_cobranza(
        $dias,
        $cierre['saldo_favor'] ?? 0,
        $cierre['descuento_creditos'] ?? 0,
        $cierre['porcentaje_comision'] ?? COMISION_DEFAULT
    );
    return [
        'esperado_efectivo' => $liquidacion['efectivo_a_rendir'],
        'esperado_transferencias' => $liquidacion['transferencia'],
        'neto_rendir' => $liquidacion['neto_rendir'],
        'empresa_debe' => max(0.0, -$liquidacion['efectivo_a_rendir']),
    ];
}

function calcular_estado_rendicion(array $conciliacion, bool $conciliar): string
{
    if ($conciliacion['diferencia'] !== 0.0) {
        return $conciliar ? 'conciliada' : 'con_diferencia';
    }
    return $conciliar ? 'conciliada' : 'pendiente';
}

/**
 * Una rendición está conciliada y vigente si se concilió y la liquidación no cambió desde entonces: la versión del
 * cierre es la misma que tenía al conciliar. Si el cierre se editó, hay que revisarla de nuevo.
 * No depende de triggers: alcanza con comparar versiones.
 *
 * @param mixed $versionCierreRendicion versión del cierre cuando se rindió (-1 si un trigger la invalidó)
 * @param mixed $versionCierre          versión actual del cierre
 */
function rendicion_conciliada_vigente(?string $estado, $versionCierreRendicion, $versionCierre): bool
{
    return $estado === 'conciliada' && (int)$versionCierreRendicion === (int)$versionCierre;
}

function guardar_rendicion(
    PDO $pdo,
    int $cierreId,
    int $versionCierreEsperada,
    int $versionRendicionEsperada,
    float $efectivoRendido,
    float $transferenciasVerificadas,
    string $observacion,
    bool $conciliar,
    string $motivoConciliacion = ''
): void {
    if (esquema_version($pdo) < ESQUEMA_RENDICIONES) {
        throw new RuntimeException('La migración 007 es necesaria para registrar rendiciones.');
    }
    if ($cierreId < 1 || $versionCierreEsperada < 0 || $versionRendicionEsperada < 0) {
        throw new InvalidArgumentException('El cierre o su versión no son válidos.');
    }
    if ($efectivoRendido < 0 || $transferenciasVerificadas < 0) {
        throw new InvalidArgumentException('Los importes rendidos no pueden ser negativos.');
    }
    $observacion = trim($observacion);
    if (mb_strlen($observacion) > 255) {
        throw new InvalidArgumentException('La observación no puede superar los 255 caracteres.');
    }

    $esAdmin = ($_SESSION['role'] ?? '') === 'admin';
    if ($conciliar && !$esAdmin) {
        throw new RuntimeException('Solo un administrador puede conciliar rendiciones.');
    }
    $motivoConciliacion = trim($motivoConciliacion);
    if ($conciliar && $motivoConciliacion !== '') {
        $motivoConciliacion = validar_motivo_cierre($motivoConciliacion);
    }

    $transaccionPropia = !$pdo->inTransaction();
    if ($transaccionPropia) {
        $pdo->beginTransaction();
    }
    try {
        $st = $pdo->prepare('SELECT fecha_inicio FROM cierres_semanales WHERE id = ?');
        $st->execute([$cierreId]);
        $fecha = $st->fetchColumn();
        if (!is_string($fecha) || !fecha_valida($fecha)) {
            throw new RuntimeException('No se encontró la semana del cierre solicitado.');
        }
        exigir_semana_abierta($pdo, $fecha);

        $st = $pdo->prepare(
            "SELECT * FROM cierres_semanales
              WHERE id = ? AND tipo = 'cobranza' AND vigente = 1
              FOR UPDATE"
        );
        $st->execute([$cierreId]);
        $cierre = $st->fetch();
        if (!$cierre) {
            throw new RuntimeException('La cobranza no existe o fue anulada.');
        }
        if ((int)$cierre['version'] !== $versionCierreEsperada) {
            throw new RuntimeException('La liquidación cambió. Actualizá la página y revisá nuevamente los importes esperados.');
        }

        $st = $pdo->prepare(
            'SELECT * FROM detalles_diarios WHERE cierre_id = ? ORDER BY dia_semana FOR UPDATE'
        );
        $st->execute([$cierreId]);
        $resumen = resumen_rendicion_cierre($cierre, $st->fetchAll());

        $st = $pdo->prepare('SELECT * FROM rendiciones WHERE cierre_id = ? FOR UPDATE');
        $st->execute([$cierreId]);
        $anterior = $st->fetch() ?: null;
        $versionActual = $anterior === null ? 0 : (int)$anterior['version'];
        if ($versionActual !== $versionRendicionEsperada) {
            throw new RuntimeException('La rendición fue modificada en otra sesión. Actualizá la página antes de guardar.');
        }
        // Una conciliación vigente solo la puede modificar un administrador (separación de funciones).
        // Si la liquidación cambió después de conciliar, la rendición ya está pendiente y el supervisor puede volver a cargarla.
        if ($anterior !== null && !$esAdmin
            && rendicion_conciliada_vigente($anterior['estado'] ?? null, $anterior['version_cierre'] ?? -1, $cierre['version'])) {
            throw new RuntimeException('Esta rendición ya fue conciliada. Solo un administrador puede modificarla.');
        }

        $conciliacion = conciliar_rendicion(
            $efectivoRendido,
            $transferenciasVerificadas,
            $resumen['esperado_efectivo'],
            $resumen['esperado_transferencias']
        );
        if ($conciliar && $conciliacion['diferencia'] !== 0.0 && $motivoConciliacion === '') {
            throw new InvalidArgumentException('Para conciliar una diferencia distinta de cero, ingresá un motivo de 10 a 255 caracteres.');
        }

        $estado = calcular_estado_rendicion($conciliacion, $conciliar);
        $usuarioId = (int)($_SESSION['user_id'] ?? 0);
        if ($usuarioId < 1) {
            throw new RuntimeException('La sesión no identifica al usuario que registra la rendición.');
        }
        $conciliadaPor = $conciliar ? $usuarioId : null;
        $conciliadaEn = $conciliar ? date('Y-m-d H:i:s') : null;
        $motivoGuardado = $conciliar && $motivoConciliacion !== '' ? $motivoConciliacion : null;

        // INSERT o UPDATE explícitos, no "ON DUPLICATE KEY UPDATE": la fila ya está bloqueada con FOR UPDATE y esta forma
        // funciona igual en MySQL y en MariaDB (la sintaxis "VALUES (...) AS alias" solo existe en MySQL 8.0.19 o superior).
        $valores = [
            $efectivoRendido,
            $transferenciasVerificadas,
            $resumen['esperado_efectivo'],
            $resumen['esperado_transferencias'],
            $conciliacion['diferencia'],
            $estado,
            $observacion !== '' ? $observacion : null,
            $motivoGuardado,
            $usuarioId,
            $conciliadaPor,
            $conciliadaEn,
            (int)$cierre['version'],
            $cierreId,
        ];
        if ($anterior === null) {
            $pdo->prepare(
                'INSERT INTO rendiciones (
                    efectivo_rendido, transferencias_verificadas, esperado_efectivo, esperado_transferencias,
                    diferencia, estado, observacion, motivo_conciliacion, registrado_por, registrado_en,
                    conciliada_por, conciliada_en, version, version_cierre, cierre_id
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, 0, ?, ?)'
            )->execute($valores);
        } else {
            $pdo->prepare(
                'UPDATE rendiciones
                    SET efectivo_rendido = ?, transferencias_verificadas = ?, esperado_efectivo = ?, esperado_transferencias = ?,
                        diferencia = ?, estado = ?, observacion = ?, motivo_conciliacion = ?, registrado_por = ?, registrado_en = NOW(),
                        conciliada_por = ?, conciliada_en = ?, version_cierre = ?, version = version + 1
                  WHERE cierre_id = ?'
            )->execute($valores);
        }

        $st = $pdo->prepare('SELECT * FROM rendiciones WHERE cierre_id = ?');
        $st->execute([$cierreId]);
        $actual = $st->fetch();
        auditar(
            $pdo,
            $conciliar ? 'conciliar_rendicion' : 'guardar_rendicion',
            'rendicion',
            $cierreId,
            $anterior,
            $actual ?: null,
            $motivoGuardado
        );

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
