<?php
require __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/consolidar.php';
requiere_permiso('datos.revisar');
exigir_esquema($pdo, 4);

$destinosAprobados = [
    34 => 32,
    37 => 32,
    163 => 147,
    183 => 210,
    184 => 211,
    243 => 220,
    267 => 266,
    269 => 244,
    328 => 327,
    353 => 350,
];
$idMover = 265;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!form_token_consumir()) {
        flash_set('Este formulario ya se procesó. Actualizá la página antes de continuar.', 'error');
        header('Location: revision_datos.php');
        exit;
    }

    $accion = is_string($_POST['accion'] ?? null) ? $_POST['accion'] : '';
    $origenId = (int)($_POST['origen_id'] ?? 0);
    $motivo = is_string($_POST['motivo'] ?? null) ? trim($_POST['motivo']) : '';
    if (empty($_POST['confirmar'])) {
        flash_set('Confirmá que revisaste la vista previa antes de aplicar.', 'error');
    } elseif ($accion === 'mover' && $origenId === $idMover) {
        try {
            $lunes = mover_cierre_a_lunes(
                $pdo,
                $origenId,
                (int)($_POST['version_origen'] ?? -1),
                $motivo
            );
            flash_set('Cierre #' . $origenId . ' normalizado al lunes ' . date('d/m/Y', strtotime($lunes)) . '.');
        } catch (PDOException $e) {
            error_log('[cierres] revision_datos move: ' . $e->getMessage());
            flash_set('No se pudo mover el cierre. No se aplicaron cambios.', 'error');
        } catch (InvalidArgumentException | RuntimeException $e) {
            flash_set($e->getMessage(), 'error');
        }
    } elseif ($accion === 'fusionar'
        && isset($destinosAprobados[$origenId])
        && (int)($_POST['destino_id'] ?? 0) === $destinosAprobados[$origenId]) {
        try {
            $resultado = consolidar_reemplazando_dias(
                $pdo,
                $origenId,
                $destinosAprobados[$origenId],
                (int)($_POST['version_origen'] ?? -1),
                (int)($_POST['version_destino'] ?? -1),
                $motivo
            );
            flash_set(
                'Cierre #' . $origenId . ' fusionado en #' . $destinosAprobados[$origenId]
                . '. Importe del destino: $' . number_format($resultado['importe_destino_antes'], 2, ',', '.')
                . ' → $' . number_format($resultado['importe_destino_despues'], 2, ',', '.') . '.'
            );
        } catch (PDOException $e) {
            error_log('[cierres] revision_datos merge: ' . $e->getMessage());
            flash_set('No se pudo fusionar el cierre. No se aplicaron cambios.', 'error');
        } catch (InvalidArgumentException | RuntimeException $e) {
            flash_set($e->getMessage(), 'error');
        }
    } else {
        http_response_code(400);
        flash_set('La acción o el destino no está autorizado.', 'error');
    }

    header('Location: revision_datos.php');
    exit;
}

$flash = flash_get();
$formatoImporteExacto = static function ($importe): string {
    return '$ ' . number_format((float)$importe, 2, ',', '.');
};
$cierres = $pdo->query(
    'SELECT * FROM cierres_semanales
      WHERE vigente = 1 AND WEEKDAY(fecha_inicio) <> 0
      ORDER BY fecha_inicio, id'
)->fetchAll();
$buscarCierre = $pdo->prepare('SELECT * FROM cierres_semanales WHERE id = ?');
$buscarDias = $pdo->prepare(
    'SELECT * FROM detalles_diarios WHERE cierre_id = ?
      ORDER BY FIELD(dia_semana, "LUNES", "MARTES", "MIERCOLES", "JUEVES", "VIERNES", "SABADO")'
);
$datos = [];
foreach ($cierres as $cierre) {
    $id = (int)$cierre['id'];
    $buscarDias->execute([$id]);
    $dias = $buscarDias->fetchAll();
    $tipo = tipo_de_cierre($cierre);
    $importe = $tipo === 'jornal'
        ? liquidar_jornal(
            turnos_desde_detalles($dias),
            $cierre['valor_hora'],
            $cierre['saldo_favor'],
            $cierre['descuento_creditos']
        )['total']
        : liquidar_cobranza(
            $dias,
            $cierre['saldo_favor'],
            $cierre['descuento_creditos'],
            $cierre['porcentaje_comision']
        )['bruto'];

    $registro = [
        'cierre' => $cierre,
        'dias' => $dias,
        'tipo' => $tipo,
        'importe' => $importe,
        'lunes' => semana_lunes($cierre['fecha_inicio']),
        'accion' => 'investigar',
        'destino' => null,
        'preview' => null,
        'nota' => 'Sin decisión aprobada para aplicar.',
    ];

    if ($id === $idMover) {
        $registro['accion'] = 'mover';
        $registro['nota'] = 'Normalizar la fecha al lunes; no hay otro cierre activo de la misma entidad en esa semana.';
    } elseif (isset($destinosAprobados[$id])) {
        $destinoId = $destinosAprobados[$id];
        $buscarCierre->execute([$destinoId]);
        $destino = $buscarCierre->fetch();
        $buscarDias->execute([$destinoId]);
        $diasDestino = $buscarDias->fetchAll();
        if ($destino && (int)$destino['vigente'] === 1) {
            $registro['accion'] = 'fusionar';
            $registro['destino'] = $destino;
            $registro['preview'] = previsualizar_consolidacion($destino, $diasDestino, $cierre, $dias);
            $registro['nota'] = 'El cierre suelto reemplaza solo sus días coincidentes; la cabecera y tarifa del destino se conservan.';
        } else {
            $registro['nota'] = 'El destino #' . $destinoId . ' no está vigente; no se ofrece aplicar la fusión.';
        }
    } elseif ($id === 266) {
        $registro['nota'] = 'Destino aprobado para el cierre #267. Se normalizará a lunes al fusionar #267.';
    }

    $datos[] = $registro;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Revisión de datos</title>
    <link rel="stylesheet" href="<?= asset('assets/css/skyline.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/imperio.css') ?>">
    <script src="<?= asset('assets/vendor/lucide-1.84.0.min.js') ?>"></script>
    <script src="<?= asset('assets/js/main.js') ?>" defer></script>
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>
<main class="imp-main">
    <?= toast_container($flash['m'] ?? null, $flash['t'] ?? 'success') ?>
    <div class="imp-page">
        <div class="imp-dash-head">
            <div class="imp-page-head">
                <span class="imp-kicker sage">Fase 2 · solo admin</span>
                <h1>Revisión de cierres fuera de lunes</h1>
                <p>La vista previa no escribe datos. Cada acción requiere motivo, confirmación y conserva auditoría antes/después.</p>
            </div>
        </div>
        <?php foreach ($datos as $registro):
            $cierre = $registro['cierre'];
            $id = (int)$cierre['id'];
            $preview = $registro['preview'];
        ?>
        <section class="imp-section" style="margin-bottom:16px;">
            <div class="imp-page-head">
                <span class="imp-kicker"><?= e($registro['tipo'] === 'jornal' ? 'Jornal' : 'Cobranza') ?> · #<?= $id ?></span>
                <h2><?= e($cierre['zona']) ?> · <?= date('d/m/Y', strtotime($cierre['fecha_inicio'])) ?></h2>
                <p>Semana normalizada: <?= date('d/m/Y', strtotime($registro['lunes'])) ?> · Importe actual: <?= $formatoImporteExacto($registro['importe']) ?></p>
            </div>
            <p><?= e($registro['nota']) ?></p>
            <?php if ($preview): ?>
                <p>
                    Destino #<?= (int)$registro['destino']['id'] ?>:
                    <?= $formatoImporteExacto($preview['importe_destino_antes']) ?> →
                        <strong><?= $formatoImporteExacto($preview['importe_destino_despues']) ?></strong>
                    <?php if ($preview['dias_conflicto']): ?>
                        · Días reemplazados: <?= e(implode(', ', array_map(static fn($dia) => DIAS_LBL[$dia], $preview['dias_conflicto']))) ?>
                    <?php else: ?>
                        · Sin colisión diaria; se agregan los días con datos del cierre suelto.
                    <?php endif; ?>
                    <?php if ($preview['fecha_destino_despues'] !== $registro['destino']['fecha_inicio']): ?>
                        · El destino quedará fechado el lunes <?= date('d/m/Y', strtotime($preview['fecha_destino_despues'])) ?>.
                    <?php endif; ?>
                </p>
            <?php endif; ?>

            <?php if ($registro['accion'] === 'fusionar' && $preview): ?>
                <form method="POST" class="imp-row" style="align-items:flex-end;gap:12px;flex-wrap:wrap;">
                    <?= csrf_field() ?><?= form_token() ?>
                    <input type="hidden" name="accion" value="fusionar">
                    <input type="hidden" name="origen_id" value="<?= $id ?>">
                    <input type="hidden" name="destino_id" value="<?= (int)$registro['destino']['id'] ?>">
                    <input type="hidden" name="version_origen" value="<?= (int)$cierre['version'] ?>">
                    <input type="hidden" name="version_destino" value="<?= (int)$registro['destino']['version'] ?>">
                    <div class="field" style="flex:1 1 280px;">
                        <label for="motivo-<?= $id ?>">Motivo</label>
                        <input class="input" id="motivo-<?= $id ?>" name="motivo" minlength="10" maxlength="255" required>
                    </div>
                    <label><input type="checkbox" name="confirmar" value="1" required> Revisé la vista previa</label>
                    <button class="btn btn-primary" type="submit">Fusionar #<?= $id ?> en #<?= (int)$registro['destino']['id'] ?></button>
                </form>
            <?php elseif ($registro['accion'] === 'mover'): ?>
                <form method="POST" class="imp-row" style="align-items:flex-end;gap:12px;flex-wrap:wrap;">
                    <?= csrf_field() ?><?= form_token() ?>
                    <input type="hidden" name="accion" value="mover">
                    <input type="hidden" name="origen_id" value="<?= $id ?>">
                    <input type="hidden" name="version_origen" value="<?= (int)$cierre['version'] ?>">
                    <div class="field" style="flex:1 1 280px;">
                        <label for="motivo-<?= $id ?>">Motivo</label>
                        <input class="input" id="motivo-<?= $id ?>" name="motivo" minlength="10" maxlength="255" required>
                    </div>
                    <label><input type="checkbox" name="confirmar" value="1" required> Revisé la vista previa</label>
                    <button class="btn btn-primary" type="submit">Normalizar al lunes</button>
                </form>
            <?php endif; ?>
        </section>
        <?php endforeach; ?>
    </div>
</main>
</body>
</html>
