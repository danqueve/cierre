<?php
require __DIR__ . '/includes/db.php';
requiere_permiso('asistencia.gestionar');
exigir_esquema($pdo, ESQUEMA_ASISTENCIA);

$nueva = null;   // tablet recién creada: su enlace se muestra solo en esta respuesta, el token no se guarda en ningún lado

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $campo = static fn(string $nombre): string => is_string($_POST[$nombre] ?? null) ? $_POST[$nombre] : '';
    if (!form_token_consumir()) {
        flash_set('Este formulario ya se procesó. Revisá el resultado antes de repetirlo.', 'error');
        header('Location: asistencia_ajustes.php');
        exit;
    }
    $accion = $campo('accion');
    try {
        if ($accion === 'horario') {
            $errores = [];
            $config = asis_validar_config($campo('hora_entrada'), $campo('hora_salida'), $campo('tolerancia_min'), $errores);
            if ($config === null) {
                flash_set(implode(' ', $errores), 'error');
            } else {
                flash_set(asis_config_guardar($pdo, $config) ? 'Horario guardado.' : 'El horario no cambió.');
            }
        } elseif ($accion === 'carga_manual') {
            $permitir = $campo('permitir') === '1';
            flash_set(asis_carga_manual_guardar($pdo, $permitir)
                ? ($permitir ? 'Se puede volver a cargar a mano a quienes fichan.' : 'Desde ahora, quien fichó se liquida solo con sus fichajes.')
                : 'No cambió nada.');
        } elseif ($accion === 'crear_tablet') {
            $nueva = asis_dispositivo_crear($pdo, $campo('nombre'), (int)$_SESSION['user_id']);
        } elseif ($accion === 'baja_tablet') {
            asis_dispositivo_baja($pdo, (int)$campo('dispositivo_id'), (int)$_SESSION['user_id']);
            flash_set('Tablet dada de baja: ya no puede fichar.');
        } else {
            throw new InvalidArgumentException('La acción solicitada no es válida.');
        }
    } catch (PDOException $e) {
        error_log('[cierres] asistencia_ajustes.php: ' . $e->getMessage());
        flash_set('No se pudo guardar. No se aplicaron cambios.', 'error');
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash_set($e->getMessage(), 'error');
    }
    if ($nueva === null) {
        header('Location: asistencia_ajustes.php');
        exit;
    }
}

$faltaSal = false;
try {
    asis_pin_salt();
} catch (RuntimeException $e) {
    $faltaSal = true;
}
$config = asis_config($pdo);
$tablets = asis_tablets($pdo);
$manualPermitida = asis_carga_manual_permitida($pdo);
$tokenForm = form_token();
$flash = flash_get();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Ajustes de asistencia</title>
    <link rel="stylesheet" href="<?= asset('assets/css/skyline.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/imperio.css') ?>">
    <script src="<?= asset('assets/vendor/lucide-1.84.0.min.js') ?>"></script>
    <script src="<?= asset('assets/js/asistencia.js') ?>" defer></script>
    <script src="<?= asset('assets/js/main.js') ?>" defer></script>
</head>
<body>
<?php include __DIR__ . '/includes/header.php'; ?>
<main class="imp-main">
    <?= toast_container($flash['m'] ?? null, $flash['t'] ?? 'success') ?>
    <div class="imp-page">
        <div class="imp-dash-head">
            <div class="imp-page-head">
                <span class="imp-kicker sage">Asistencia</span>
                <h1>Ajustes</h1>
                <p>Horario, tolerancia y tablets para fichar.</p>
            </div>
            <?php include __DIR__ . '/includes/asistencia_tabs.php'; ?>
        </div>

        <?php if ($faltaSal): ?>
            <p class="imp-nota alerta" role="alert">
                Falta <strong>ASIS_PIN_SALT</strong> en el archivo <strong>.env</strong> del servidor. Sin esa línea no se pueden cargar PIN y las tablets no funcionan.
            </p>
        <?php endif; ?>

        <?php if ($nueva !== null): ?>
            <section class="imp-section imp-enlace" aria-labelledby="titulo-enlace">
                <h2 id="titulo-enlace">Enlace para activar «<?= e($nueva['nombre']) ?>»</h2>
                <p>Se muestra <strong>una sola vez</strong>. Abrilo en la tablet; no hace falta iniciar sesión ahí. Si lo perdés, dala de baja y creá otra.</p>
                <p class="imp-ayuda">No lo compartas con nadie más: quien lo tenga puede ver los nombres de los empleados y fichar con sus PIN.</p>
                <div class="imp-row">
                    <input class="input imp-crece" id="enlaceTablet" readonly value="kiosco/#activar=<?= e($nueva['token']) ?>" data-url-absoluta aria-label="Enlace de activación">
                    <button class="btn btn-primary" type="button" data-copiar="enlaceTablet">Copiar enlace</button>
                </div>
                <p class="imp-ayuda">¿Estás entrando desde la tablet? <a href="kiosco/#activar=<?= e($nueva['token']) ?>" target="_blank" rel="noopener">Activar este dispositivo</a> y después cerrá tu sesión de Cierres en él.</p>
            </section>
        <?php endif; ?>

        <section class="imp-section">
            <h2>Horario</h2>
            <form method="POST" class="imp-row">
                <?= csrf_field() ?><?= $tokenForm ?><input type="hidden" name="accion" value="horario">
                <label class="field">Entrada
                    <input class="input" type="time" name="hora_entrada" value="<?= e($config['hora_entrada']) ?>" required>
                </label>
                <label class="field">Salida
                    <input class="input" type="time" name="hora_salida" value="<?= e($config['hora_salida']) ?>" required>
                </label>
                <label class="field">Tolerancia (minutos)
                    <input class="input" type="number" name="tolerancia_min" min="0" max="<?= ASIS_TOLERANCIA_MAX ?>" value="<?= (int)$config['tolerancia_min'] ?>" required>
                </label>
                <button class="btn btn-primary" type="submit">Guardar horario</button>
            </form>
            <p class="imp-ayuda">
                Se paga todo lo fichado. La tolerancia vale solo para la entrada: si llega hasta esos minutos tarde, cuenta desde la hora de entrada.
                La hora de salida es de referencia. Un cambio afecta a las semanas que todavía no se liquidaron.
            </p>
        </section>

        <section class="imp-section">
            <h2>Liquidación</h2>
            <form method="POST" class="imp-row">
                <?= csrf_field() ?><?= $tokenForm ?><input type="hidden" name="accion" value="carga_manual">
                <label><input type="checkbox" name="permitir" value="1"<?= $manualPermitida ? ' checked' : '' ?>> Permitir cargar a mano las horas de quienes fichan (prueba en paralelo)</label>
                <button class="btn btn-secondary" type="submit">Guardar</button>
            </form>
            <p class="imp-ayuda">
                Dejalo marcado mientras comparás la tablet con la carga de siempre. Cuando lo desmarques, quien fichó una semana
                solo se liquida desde <a href="fichajes.php">Fichajes</a>. Los empleados sin PIN se siguen cargando a mano.
            </p>
        </section>

        <section class="imp-section">
            <h2>Tablets</h2>
            <?php if (!$tablets): ?>
                <p class="imp-empty">Todavía no hay ninguna tablet.</p>
            <?php else: ?>
                <div class="imp-scroll">
                    <table class="table imp-asis-tabla">
                        <thead><tr><th>Nombre</th><th>Estado</th><th>Última conexión</th><th class="imp-extra">Alta</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($tablets as $t): ?>
                            <tr>
                                <th scope="row"><?= e($t['nombre']) ?></th>
                                <td><span class="tag <?= $t['activo'] ? 'tag-niebla' : 'tag-neutral' ?>"><?= $t['activo'] ? 'Activa' : 'De baja' ?></span></td>
                                <td><?= e(asis_hace($t['sin_contacto_seg'])) ?></td>
                                <td class="imp-extra"><?= e(date('d/m/Y', strtotime($t['creado_en']))) ?></td>
                                <td>
                                    <?php if ($t['activo']): ?>
                                        <form method="POST" data-confirm="¿Dar de baja la tablet «<?= e($t['nombre']) ?>»? Deja de poder fichar. Las marcas que ya mandó se conservan.">
                                            <?= csrf_field() ?><?= $tokenForm ?><input type="hidden" name="accion" value="baja_tablet">
                                            <input type="hidden" name="dispositivo_id" value="<?= (int)$t['id'] ?>">
                                            <button class="btn btn-danger" type="submit">Dar de baja</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <form method="POST" class="imp-row">
                <?= csrf_field() ?><?= $tokenForm ?><input type="hidden" name="accion" value="crear_tablet">
                <label class="field">Nombre de la tablet
                    <input class="input" name="nombre" required minlength="2" maxlength="100" placeholder="Tablet de la entrada">
                </label>
                <button class="btn btn-primary" type="submit">Activar una tablet</button>
            </form>
        </section>
    </div>
</main>
</body>
</html>
