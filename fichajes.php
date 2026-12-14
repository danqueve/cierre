<?php
require __DIR__ . '/includes/db.php';
requiere_permiso('asistencia.ver');
exigir_esquema($pdo, ESQUEMA_ASISTENCIA);

$hoy = date('Y-m-d');
$esAdmin = puede('asistencia.gestionar');
$enlaceLiquidar = static fn(int $empleadoId, string $lunes): string => 'cargar_horas.php?fichaje=' . $empleadoId . '&lunes=' . rawurlencode($lunes);

// Cualquier fecha sirve: se muestra su semana
$pedida = $_GET['lunes'] ?? null;
$pedida = is_string($pedida) && fecha_valida($pedida) && $pedida >= FECHA_MINIMA_CARGA ? $pedida : $hoy;
$lunes = semana_lunes($pedida);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requiere_permiso('asistencia.gestionar');
    csrf_verify();
    $texto = static fn(string $campo): string => is_string($_POST[$campo] ?? null) ? $_POST[$campo] : '';
    $empleadoId = (int)$texto('empleado_id');
    $destino = 'fichajes.php?lunes=' . rawurlencode($lunes) . ($empleadoId > 0 ? '#emp-' . $empleadoId : '');

    if (!form_token_consumir()) {
        flash_set('Este formulario ya se procesó. Revisá las marcas antes de repetirlo.', 'error');
        header('Location: ' . $destino);
        exit;
    }
    try {
        if ($texto('accion') === 'agregar') {
            asis_agregar_marca_manual($pdo, $empleadoId, $texto('fecha'), $texto('hora'), $texto('motivo'), (int)$_SESSION['user_id']);
            flash_set('Marca agregada.');
        } elseif ($texto('accion') === 'anular') {
            asis_anular_marca($pdo, (int)$texto('marca_id'), $texto('motivo'), (int)$_SESSION['user_id']);
            flash_set('Marca anulada. Queda en el registro, pero ya no cuenta.');
        } else {
            throw new InvalidArgumentException('La acción solicitada no es válida.');
        }
    } catch (PDOException $e) {
        error_log('[cierres] fichajes.php: ' . $e->getMessage());
        flash_set('No se pudo guardar. No se aplicaron cambios.', 'error');
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash_set($e->getMessage(), 'error');
    }
    header('Location: ' . $destino);
    exit;
}

$resumen = asis_resumen_semana($pdo, $lunes, $hoy);
$cerrada = semana_esta_cerrada($pdo, $lunes);
$sabado = sumar_dias($lunes, 5);
$anterior = sumar_dias($lunes, -7);
$siguiente = sumar_dias($lunes, 7);

// "Cargar salida" abre el formulario de ese empleado con el día ya elegido
$agregarA = (int)($_GET['agregar'] ?? 0);
$fechaElegida = is_string($_GET['fecha'] ?? null) ? $_GET['fecha'] : '';

$etiquetas = [
    'liquidada' => 'tag-marino', 'lista' => 'tag-niebla', 'revisar' => 'imp-tag-alerta',
    'en_curso' => 'tag-outline', 'sin_marcas' => 'tag-neutral', 'cerrada' => 'tag-neutral',
];
// Un solo token por página: después de guardar se vuelve a cargar y sale uno nuevo
$tokenForm = $esAdmin ? form_token() : '';
$flash = flash_get();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Fichajes de la semana</title>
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
                <span class="imp-kicker sage">Asistencia</span>
                <h1>Fichajes</h1>
                <p>Semana del <?= e(date('d/m/Y', strtotime($lunes))) ?> al <?= e(date('d/m/Y', strtotime($sabado))) ?></p>
            </div>
            <?php include __DIR__ . '/includes/asistencia_tabs.php'; ?>
        </div>

        <form method="get" class="imp-weeknav">
            <a class="imp-circle-btn" href="fichajes.php?lunes=<?= e($anterior) ?>" aria-label="Semana anterior">‹</a>
            <input class="input" type="date" name="lunes" value="<?= e($lunes) ?>" min="<?= e(FECHA_MINIMA_CARGA) ?>" data-autosubmit aria-label="Elegir semana">
            <?php if ($siguiente <= $hoy): ?>
                <a class="imp-circle-btn" href="fichajes.php?lunes=<?= e($siguiente) ?>" aria-label="Semana siguiente">›</a>
            <?php endif; ?>
            <?php if ($lunes !== semana_lunes($hoy)): ?>
                <a class="btn btn-secondary imp-btn-today" href="fichajes.php">Esta semana</a>
            <?php endif; ?>
            <?php if ($resumen && puede('reportes.ver')): ?>
                <a class="btn btn-secondary imp-btn-today" href="exportar.php?tipo=fichajes&amp;lunes=<?= e($lunes) ?>">Exportar CSV</a>
            <?php endif; ?>
        </form>

        <?php if ($cerrada): ?>
            <p class="imp-nota" role="status">La semana está cerrada: las marcas no se pueden cambiar.
                <?php if (puede('semanas.gestionar')): ?><a href="semanas.php?lunes=<?= e($lunes) ?>">Ver el cierre</a>.<?php endif; ?></p>
        <?php endif; ?>

        <?php if (array_sum(array_column($resumen, 'demoradas')) > 0): ?>
            <p class="imp-nota" role="status">
                Hay marcas <strong>con demora</strong>: llegaron al sistema más de <?= intdiv(ASIS_DEMORA_AVISO_SEG, 60) ?> minutos después de la hora que registran.
                Suele ser que la tablet estuvo sin internet; si no fue así, revisá que no le hayan cambiado la hora.
            </p>
        <?php endif; ?>

        <?php if (!$resumen): ?>
            <section class="imp-section">
                <p class="imp-empty">No hay empleados con PIN ni marcas en esta semana.
                    <?php if (puede('catalogos.gestionar')): ?><a href="catalogos.php">Cargar los PIN en Catálogos</a>.<?php endif; ?></p>
            </section>
        <?php else: ?>
            <section class="imp-section">
                <div class="imp-scroll">
                    <table class="table imp-asis-tabla">
                        <thead><tr><th>Empleado</th><th>Horas</th><th class="imp-extra">Días</th><th class="imp-extra">Tardanzas</th><th>Estado</th></tr></thead>
                        <tbody>
                        <?php foreach ($resumen as $emp): $s = $emp['semana']; $pagado = $emp['liquidado']; ?>
                            <tr>
                                <th scope="row"><a href="#emp-<?= (int)$emp['id'] ?>"><?= e($emp['nombre']) ?></a></th>
                                <td><?= e(formatHoras($pagado['minutos'] ?? $s['minutos'])) ?></td>
                                <td class="imp-extra"><?= $pagado !== null ? count($pagado['dias']) : (int)$s['dias_trabajados'] ?></td>
                                <td class="imp-extra"><?= (int)$s['tardanzas'] ?></td>
                                <td>
                                    <span class="tag <?= $etiquetas[$emp['situacion']['codigo']] ?? 'tag-neutral' ?>"><?= e($emp['situacion']['texto']) ?></span>
                                    <?php if ($esAdmin && $emp['liquidable']): ?>
                                        <a class="btn btn-primary imp-liquidar" href="<?= e($enlaceLiquidar($emp['id'], $lunes)) ?>">Liquidar</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        <?php endif; ?>

        <?php foreach ($resumen as $emp):
            $s = $emp['semana'];
            $pagado = $emp['liquidado'];
            $editable = $esAdmin && $emp['editable'];
            // Días en los que se puede cargar una marca: de lunes a sábado, hasta hoy
            $diasCargables = [];
            for ($i = 0; $i < 6; $i++) {
                $f = sumar_dias($lunes, $i);
                if ($f <= $hoy) {
                    $diasCargables[] = $f;
                }
            }
            $abrirAlta = $agregarA === $emp['id'];
            $preElegida = $abrirAlta && in_array($fechaElegida, $diasCargables, true) ? $fechaElegida : (string)end($diasCargables);
        ?>
            <section class="imp-section" id="emp-<?= (int)$emp['id'] ?>">
                <div class="imp-asis-cabeza">
                    <h2><?= e($emp['nombre']) ?></h2>
                    <span class="tag <?= $etiquetas[$emp['situacion']['codigo']] ?? 'tag-neutral' ?>"><?= e($emp['situacion']['texto']) ?></span>
                    <span class="imp-asis-total"><?= e(formatHoras($pagado['minutos'] ?? $s['minutos'])) ?></span>
                    <?php if ($esAdmin && $emp['liquidable']): ?>
                        <a class="btn btn-primary" href="<?= e($enlaceLiquidar($emp['id'], $lunes)) ?>">Liquidar</a>
                    <?php elseif ($esAdmin && $emp['situacion']['codigo'] === 'lista' && $emp['manual_id'] === null): ?>
                        <small>Se liquida desde el sábado <?= e(date('d/m', strtotime(asis_liquidable_desde($lunes)))) ?></small>
                    <?php endif; ?>
                    <?php if ($emp['liquidacion_id'] !== null && puede('jornales.ver')): ?>
                        <a href="liquidar_horas.php?id=<?= (int)$emp['liquidacion_id'] ?>">Ver liquidación</a>
                    <?php endif; ?>
                    <?php if ($emp['manual_id'] !== null && puede('jornales.ver')): ?>
                        <a href="liquidar_horas.php?id=<?= (int)$emp['manual_id'] ?>">Tiene una liquidación cargada a mano</a>
                    <?php endif; ?>
                </div>

                <?php if ($emp['llegaron_tarde']): ?>
                    <p class="imp-nota alerta" role="status">
                        <?= count($emp['llegaron_tarde']) === 1 ? 'Una marca llegó' : count($emp['llegaron_tarde']) . ' marcas llegaron' ?>
                        después de liquidar (por ejemplo, la tablet estuvo sin internet). Si cambian las horas, anulá la liquidación y volvé a liquidar.
                    </p>
                <?php endif; ?>

                <div class="imp-scroll">
                    <table class="table imp-asis-tabla imp-asis-dias">
                        <thead><tr><th>Día</th><th>Marcas</th><th><?= $pagado !== null ? 'Se liquidó' : 'Se liquida' ?></th><th>Horas</th><th>Avisos</th></tr></thead>
                        <tbody>
                        <?php foreach ($s['dias'] as $fecha => $j):
                            $marcas = $emp['marcas'][$fecha] ?? [];
                            // Liquidado: se muestra lo que se pagó, aunque después haya cambiado el horario o llegado una marca
                            $pago = $pagado !== null && $j['dia'] !== null ? ($pagado['dias'][$j['dia']] ?? null) : null;
                            $muestra = $pagado !== null
                                ? ($pago !== null ? ['estado' => 'completa', 'entrada' => $pago['entrada'], 'salida' => $pago['salida'], 'minutos' => $pago['minutos']] : ['estado' => 'sin_marcas'])
                                : $j;
                        ?>
                            <tr<?= $j['a_revisar'] ? ' class="revisar"' : '' ?>>
                                <th scope="row"><?= e(asis_fecha_corta($fecha)) ?></th>
                                <td>
                                    <?php if (!$marcas): ?>—<?php endif; ?>
                                    <?php foreach ($marcas as $m): ?>
                                        <div class="imp-marca<?= $m['anulada'] ? ' anulada' : '' ?>">
                                            <span class="hora"><?= e($m['hora']) ?></span>
                                            <?php if ($m['anulada']): ?>
                                                <small>anulada: <?= e($m['motivo_anulacion']) ?></small>
                                            <?php else: ?>
                                                <?php if ($m['origen'] === 'manual'): ?><small>a mano: <?= e($m['motivo']) ?></small><?php endif; ?>
                                                <?php
                                                $aviso = asis_texto_demora($m['demora_seg']);
                                                if (in_array($m['id'], $emp['llegaron_tarde'], true)) {
                                                    $aviso = $aviso === null ? 'llegó después de liquidar' : $aviso . ', después de liquidar';
                                                }
                                                ?>
                                                <?php if ($aviso !== null): ?><small class="imp-tarde"><?= e($aviso) ?></small><?php endif; ?>
                                                <?php if ($editable): ?>
                                                    <details class="imp-anular">
                                                        <summary>Anular</summary>
                                                        <form method="POST" action="fichajes.php?lunes=<?= e($lunes) ?>">
                                                            <?= csrf_field() ?><?= $tokenForm ?>
                                                            <input type="hidden" name="accion" value="anular">
                                                            <input type="hidden" name="empleado_id" value="<?= (int)$emp['id'] ?>">
                                                            <input type="hidden" name="marca_id" value="<?= (int)$m['id'] ?>">
                                                            <input class="input" name="motivo" required minlength="5" maxlength="255" placeholder="Motivo" aria-label="Motivo de la anulación">
                                                            <button class="btn btn-danger" type="submit">Anular <?= e($m['hora']) ?></button>
                                                        </form>
                                                    </details>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </td>
                                <td data-titulo="<?= $pagado !== null ? 'Se liquidó' : 'Se liquida' ?>"<?= in_array($muestra['estado'], ['completa', 'en_curso'], true) ? '' : ' class="vacia"' ?>>
                                    <?php if ($muestra['estado'] === 'completa'): ?>
                                        <?= e(substr((string)$muestra['entrada'], 0, 5)) ?> – <?= e(substr((string)$muestra['salida'], 0, 5)) ?>
                                    <?php elseif ($muestra['estado'] === 'en_curso'): ?>
                                        desde las <?= e(substr((string)$muestra['entrada'], 0, 5)) ?>
                                    <?php else: ?>—<?php endif; ?>
                                </td>
                                <td data-titulo="Horas"<?= $muestra['estado'] === 'completa' ? '' : ' class="vacia"' ?>><?= $muestra['estado'] === 'completa' ? e(formatHoras($muestra['minutos'])) : '—' ?></td>
                                <td<?= $j['avisos'] ? '' : ' class="vacia"' ?>>
                                    <?php foreach ($j['avisos'] as $aviso): ?>
                                        <div class="imp-aviso-dia"><?= e($aviso === 'tardanza' ? 'Llegó ' . asis_duracion($j['tardanza']) . ' tarde' : asis_texto_aviso($aviso)) ?></div>
                                    <?php endforeach; ?>
                                    <?php if ($editable && $j['estado'] === 'falta_salida'): ?>
                                        <a class="btn btn-secondary" href="fichajes.php?lunes=<?= e($lunes) ?>&amp;agregar=<?= (int)$emp['id'] ?>&amp;fecha=<?= e($fecha) ?>#emp-<?= (int)$emp['id'] ?>">Cargar salida</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($editable && $emp['activo'] && $diasCargables): ?>
                    <details class="imp-alta-marca"<?= $abrirAlta ? ' open' : '' ?>>
                        <summary>Agregar una marca a mano</summary>
                        <form method="POST" action="fichajes.php?lunes=<?= e($lunes) ?>" class="imp-row">
                            <?= csrf_field() ?><?= $tokenForm ?>
                            <input type="hidden" name="accion" value="agregar">
                            <input type="hidden" name="empleado_id" value="<?= (int)$emp['id'] ?>">
                            <label class="field">Día
                                <select class="input" name="fecha" required>
                                    <?php foreach ($diasCargables as $f): ?>
                                        <option value="<?= e($f) ?>"<?= $f === $preElegida ? ' selected' : '' ?>><?= e(asis_fecha_corta($f)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label class="field">Hora
                                <input class="input" type="time" name="hora" required>
                            </label>
                            <label class="field imp-crece">Motivo
                                <input class="input" name="motivo" required minlength="5" maxlength="255" placeholder="Se olvidó de fichar la salida">
                            </label>
                            <button class="btn btn-primary" type="submit">Agregar marca</button>
                        </form>
                    </details>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
</main>
</body>
</html>
