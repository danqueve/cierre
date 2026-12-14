<?php
require __DIR__ . '/includes/db.php';
requiere_permiso('semanas.gestionar');
exigir_esquema($pdo, ESQUEMA_SEMANAS_CERRADAS);

$lunesPredeterminado = semana_lunes(sumar_dias(date('Y-m-d'), -7));
$lunes = $lunesPredeterminado;
$errorConsulta = null;
$fechaConsulta = $_GET['lunes'] ?? null;
if ($fechaConsulta !== null) {
    try {
        if (!is_string($fechaConsulta)) {
            throw new InvalidArgumentException('La fecha de semana no es válida.');
        }
        $lunes = validar_lunes_semana($fechaConsulta);
    } catch (InvalidArgumentException $e) {
        $errorConsulta = $e->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!form_token_consumir()) {
        flash_set('Este formulario ya se procesó. Actualizá la página antes de continuar.', 'error');
        header('Location: semanas.php?lunes=' . rawurlencode($lunes));
        exit;
    }

    try {
        $lunesPost = $_POST['lunes'] ?? null;
        if (!is_string($lunesPost)) {
            throw new InvalidArgumentException('La fecha de semana no es válida.');
        }
        $lunesPost = validar_lunes_semana($lunesPost);
        $lunes = $lunesPost;
        $version = filter_var($_POST['version'] ?? null, FILTER_VALIDATE_INT);
        if ($version === false || $version === null || $version < 0) {
            throw new InvalidArgumentException('La versión de semana no es válida.');
        }
        $accion = $_POST['accion'] ?? '';
        if ($accion === 'cerrar') {
            if (($_POST['confirmar'] ?? '') !== '1') {
                throw new InvalidArgumentException('Confirmá que revisaste el checklist antes de cerrar.');
            }
            cerrar_semana($pdo, $lunesPost, $version, ($_POST['confirmar_zonas'] ?? '') === '1');
            flash_set('La semana quedó cerrada y el cambio se registró en auditoría.');
        } elseif ($accion === 'reabrir') {
            $motivo = is_string($_POST['motivo'] ?? null) ? $_POST['motivo'] : '';
            reabrir_semana($pdo, $lunesPost, $version, $motivo);
            flash_set('La semana fue reabierta. El motivo quedó registrado en auditoría.');
        } else {
            throw new InvalidArgumentException('La acción solicitada no es válida.');
        }
        header('Location: semanas.php?lunes=' . rawurlencode($lunesPost));
        exit;
    } catch (PDOException $e) {
        error_log('[cierres] semanas.php: ' . $e->getMessage());
        flash_set('No se pudo actualizar el estado de la semana. No se aplicaron cambios.', 'error');
    } catch (InvalidArgumentException | RuntimeException | LogicException $e) {
        flash_set($e->getMessage(), 'error');
    }
}

$checklist = checklist_cierre_semana($pdo, $lunes);
$estado = estado_semana($pdo, $lunes);
$estadoActual = $estado['estado'] ?? 'abierta';
$versionActual = (int)($estado['version'] ?? 0);
$flash = flash_get();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cierre semanal</title>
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
        <div class="imp-page-head">
            <span class="imp-kicker sage">Administración</span>
            <h1>Cierre semanal</h1>
            <p>El cierre bloquea las modificaciones. Solo se puede cerrar una semana desde el lunes siguiente, y reabrirla requiere un motivo.</p>
        </div>

        <?php if ($errorConsulta !== null): ?>
            <div class="imp-errores" role="alert"><?= e($errorConsulta) ?> Se muestra la última semana completa.</div>
        <?php endif; ?>

        <form method="get" class="imp-section">
            <div class="imp-row">
                <label class="field">Semana (lunes)
                    <input class="input on-light" type="date" name="lunes" value="<?= e($lunes) ?>" required>
                </label>
                <button class="btn btn-primary" type="submit">Revisar semana</button>
            </div>
        </form>

        <section class="imp-section">
            <div>
                <span class="imp-kicker sage">Semana del <?= e(date('d/m/Y', strtotime($lunes))) ?></span>
                <h2>Estado: <?= $estadoActual === 'cerrada' ? 'Cerrada' : 'Abierta' ?></h2>
                <?php if ($estadoActual === 'cerrada'): ?>
                    <p>Cerrada por usuario ID <?= (int)$estado['cerrada_por'] ?> el <?= e($estado['cerrada_en']) ?>.</p>
                <?php elseif (!empty($estado['reabierta_en'])): ?>
                    <p>Reabierta por usuario ID <?= (int)$estado['reabierta_por'] ?> el <?= e($estado['reabierta_en']) ?>.</p>
                    <p><strong>Motivo:</strong> <?= e($estado['motivo_reapertura']) ?></p>
                <?php endif; ?>
            </div>

            <div>
                <h3>Zonas activas sin cierre</h3>
                <?php if ($checklist['zonas_faltantes']): ?>
                    <ul>
                        <?php foreach ($checklist['zonas_faltantes'] as $zona): ?><li><?= e($zona['nombre']) ?></li><?php endforeach; ?>
                    </ul>
                    <p>No todas las zonas operan todas las semanas. Estas no tienen cobranza cargada: para cerrar la semana hay que confirmar que no tuvieron actividad, y la confirmación queda registrada.</p>
                <?php else: ?>
                    <p>No faltan cierres de cobranza en zonas activas.</p>
                <?php endif; ?>
            </div>

            <div>
                <h3>Horarios sospechosos</h3>
                <?php if ($checklist['horarios_sospechosos']): ?>
                    <ul>
                        <?php foreach ($checklist['horarios_sospechosos'] as $horario): ?>
                            <li>
                                <?= e($horario['empleado']) ?>, <?= e($horario['dia']) ?>:
                                <?= e((string)($horario['entrada'] ?? '—')) ?>–<?= e((string)($horario['salida'] ?? '—')) ?> —
                                <?= e($horario['motivo']) ?> (cierre #<?= (int)$horario['cierre_id'] ?>)
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p>No se detectaron horarios incompletos ni mayores a <?= (int)(MAX_MINUTOS_TURNO / 60) ?> horas.</p>
                <?php endif; ?>
            </div>

            <?php if (migracion_aplicada($pdo, ESQUEMA_ASISTENCIA)): ?>
                <div>
                    <h3>Fichajes sin liquidar</h3>
                    <?php if ($checklist['fichajes_sin_liquidar']): ?>
                        <ul>
                            <?php foreach ($checklist['fichajes_sin_liquidar'] as $pendiente): ?>
                                <li><a href="fichajes.php?lunes=<?= e($lunes) ?>#emp-<?= (int)$pendiente['id'] ?>"><?= e($pendiente['nombre']) ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                        <p>Fichó en la tablet y no tiene liquidación. Liquidalo (o anulá las marcas si son un error) antes de cerrar.</p>
                    <?php else: ?>
                        <p>Todos los que ficharon tienen su liquidación.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div>
                <h3>Rendiciones</h3>
                <?php if (!$checklist['rendiciones_disponibles']): ?>
                    <p role="status">No se puede cerrar hasta habilitar y revisar el control de rendiciones de la Fase 4 (migración 007).</p>
                <?php elseif ($checklist['rendiciones_pendientes']): ?>
                    <ul>
                        <?php foreach ($checklist['rendiciones_pendientes'] as $rendicion): ?>
                            <li><?= e($rendicion['zona']) ?> (cierre #<?= (int)$rendicion['id'] ?>)</li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p>No hay rendiciones pendientes.</p>
                <?php endif; ?>
            </div>

            <?php if (!$checklist['semana_completa']): ?>
                <p class="imp-errores" role="status">La semana todavía no terminó. El cierre se habilita desde el lunes siguiente.</p>
            <?php endif; ?>

            <?php if ($estadoActual === 'cerrada'): ?>
                <form method="post" class="imp-section">
                    <?= csrf_field() ?><?= form_token() ?>
                    <input type="hidden" name="accion" value="reabrir">
                    <input type="hidden" name="lunes" value="<?= e($lunes) ?>">
                    <input type="hidden" name="version" value="<?= $versionActual ?>">
                    <label class="field">Motivo de reapertura (10–255 caracteres)
                        <textarea class="input on-light" name="motivo" minlength="10" maxlength="255" required></textarea>
                    </label>
                    <button class="btn btn-secondary" type="submit">Reabrir semana</button>
                </form>
            <?php elseif (!$checklist['bloqueada']): ?>
                <form method="post" class="imp-section">
                    <?= csrf_field() ?><?= form_token() ?>
                    <input type="hidden" name="accion" value="cerrar">
                    <input type="hidden" name="lunes" value="<?= e($lunes) ?>">
                    <input type="hidden" name="version" value="<?= $versionActual ?>">
                    <?php if ($checklist['requiere_confirmar_zonas']): ?>
                        <label><input type="checkbox" name="confirmar_zonas" value="1" required> Confirmo que estas zonas no tuvieron actividad esta semana: <?= e(implode(', ', array_column($checklist['zonas_faltantes'], 'nombre'))) ?>.</label>
                    <?php endif; ?>
                    <label><input type="checkbox" name="confirmar" value="1" required> Confirmo que revisé el checklist completo.</label>
                    <button class="btn btn-primary" type="submit">Cerrar semana</button>
                </form>
            <?php else: ?>
                <p class="imp-errores" role="status">El cierre está bloqueado hasta resolver todos los puntos pendientes.</p>
            <?php endif; ?>
        </section>
    </div>
</main>
</body>
</html>
