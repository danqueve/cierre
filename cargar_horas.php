<?php
require __DIR__ . '/includes/db.php';
requiere_permiso('cargar');
exigir_esquema($pdo, 4);

$aviso = null;   // aviso para el toast: ['m' => texto, 't' => tipo]
$dias = DIAS;
$empleados = empleados_activos($pdo);

// Asistencia (migración 008): liquidar con lo que se fichó en la tablet
$conAsistencia = migracion_aplicada($pdo, ESQUEMA_ASISTENCIA);
$puedeLiquidarFichajes = $conAsistencia && puede('asistencia.gestionar');
$manualPermitida = !$conAsistencia || asis_carga_manual_permitida($pdo);
$fichaje = null;          // datos del formulario en modo fichaje (null = carga a mano de siempre)
$valoresEnviados = null;  // lo que se escribió, para no perderlo si algo falla al liquidar

// Modo edición: cargar datos existentes si se pasa ?id=X
$editando    = false;
$cierre_edit = null;
$horas_edit  = [];

if (isset($_GET['id']) && is_numeric($_GET['id'])) {
    $stmtE = $pdo->prepare("SELECT * FROM cierres_semanales WHERE id = ?");
    $stmtE->execute([$_GET['id']]);
    $cierre_edit = $stmtE->fetch();
    if ($cierre_edit && tipo_de_cierre($cierre_edit) === 'jornal' && (int)($cierre_edit['vigente'] ?? 1) === 1) {
        if (semana_esta_cerrada($pdo, semana_lunes((string)$cierre_edit['fecha_inicio']))) {
            flash_set('La semana está cerrada. Un administrador debe reabrirla antes de editar la liquidación.', 'error');
            header('Location: historial_horas.php');
            exit;
        }
        if (($cierre_edit['origen'] ?? 'manual') === 'fichaje' && !$puedeLiquidarFichajes) {
            flash_set('Esa liquidación salió de los fichajes: solo el administrador la puede cambiar.', 'error');
            header('Location: historial_horas.php');
            exit;
        }
        $editando = true;
        $stmtH = $pdo->prepare("SELECT * FROM detalles_diarios WHERE cierre_id = ?");
        $stmtH->execute([$cierre_edit['id']]);
        foreach ($stmtH->fetchAll() as $row) {
            $horas_edit[$row['dia_semana']] = $row;
        }
    } else {
        $cierre_edit = null;
    }
}

// Procesar Guardado
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (!form_token_consumir()) {
        flash_set('Este formulario ya se procesó. Actualizá la página antes de guardar otra vez.', 'error');
        header('Location: cargar_horas.php');
        exit;
    }
    // Una liquidación por fichaje se reconoce por lo que dice la base, no por lo que mande el formulario
    $editaFichaje = $editando && ($cierre_edit['origen'] ?? 'manual') === 'fichaje'
        && (int)($_POST['cierre_id'] ?? 0) === (int)$cierre_edit['id'];
    if (!$editaFichaje && $conAsistencia && (int)($_POST['cierre_id'] ?? 0) > 0) {
        $st = $pdo->prepare('SELECT origen FROM cierres_semanales WHERE id = ?');
        $st->execute([(int)$_POST['cierre_id']]);
        if ($st->fetchColumn() === 'fichaje') {
            flash_set('Esa liquidación salió de los fichajes: abrila desde el historial para cambiar los importes.', 'error');
            header('Location: historial_horas.php');
            exit;
        }
    }
    if ($editaFichaje || isset($_POST['fichaje_empleado'])) {
        if (!$puedeLiquidarFichajes) {
            flash_set('Solo el administrador liquida desde los fichajes.', 'error');
            header('Location: historial_horas.php');
            exit;
        }
        $errores = [];
        $importes = [
            'valor_hora' => (float)validar_importe($_POST['valor_hora'] ?? '', 'El valor hora', $errores),
            'extras' => (float)validar_importe($_POST['saldo_favor'] ?? '', 'Los ingresos extra', $errores),
            'extras_concepto' => limpiar_texto($_POST['saldo_concepto'] ?? ''),
            'descuento' => (float)validar_importe($_POST['descuento'] ?? '', 'El descuento', $errores),
            'descuento_concepto' => limpiar_texto($_POST['descuento_concepto'] ?? ''),
        ];
        exigir_concepto($importes['extras'], $importes['extras_concepto'], 'los ingresos extra', $errores);
        exigir_concepto($importes['descuento'], $importes['descuento_concepto'], 'el descuento', $errores);
        $empleadoId = (int)($_POST['fichaje_empleado'] ?? 0);
        $lunes = is_string($_POST['fichaje_lunes'] ?? null) ? $_POST['fichaje_lunes'] : '';

        if (!$errores) {
            try {
                if ($editaFichaje) {
                    $cierreId = (int)$cierre_edit['id'];
                    asis_editar_liquidacion($pdo, $cierreId, (int)($_POST['version'] ?? -1), $importes, (int)$_SESSION['user_id']);
                    flash_set('Importes actualizados.');
                } else {
                    $huella = is_string($_POST['huella'] ?? null) ? $_POST['huella'] : '';
                    $cierreId = asis_liquidar($pdo, $empleadoId, $lunes, $importes, $huella, (int)$_SESSION['user_id']);
                    flash_set('Liquidado. Sus horarios de la semana quedaron cerrados.');
                }
                header('Location: liquidar_horas.php?id=' . $cierreId);
                exit;
            } catch (PDOException $e) {
                error_log('[cierres] cargar_horas.php: ' . $e->getMessage());
                $errores[] = 'No se pudo guardar la liquidación. No se aplicaron cambios.';
            } catch (InvalidArgumentException | RuntimeException $e) {
                $errores[] = $e->getMessage();
            }
        }
        $aviso = ['m' => implode(' ', $errores), 't' => 'error'];
        $valoresEnviados = [];
        foreach (['valor_hora', 'saldo_favor', 'saldo_concepto', 'descuento', 'descuento_concepto'] as $campo) {
            $valoresEnviados[$campo] = is_string($_POST[$campo] ?? null) ? $_POST[$campo] : '';
        }
        // Se vuelve a mostrar el formulario de fichaje de ese empleado (ver más abajo)
        if (!$editaFichaje) {
            $_GET['fichaje'] = (string)$empleadoId;
            $_GET['lunes'] = $lunes;
        }
    } else {
    $errores = [];
    $empleado = buscar_empleado($pdo, (string)($_POST['zona'] ?? ''));
    if (!$empleado) $errores[] = 'Elegí un empleado activo.';

    $fecha = validar_fecha_carga($_POST['fecha_inicio'] ?? '', 'La semana', $errores, date('Y-m-d'));
    $lunes = $fecha !== null ? semana_lunes($fecha) : null;
    $valorHora = validar_importe($_POST['valor_hora'] ?? '', 'El valor hora', $errores);
    $extras = validar_importe($_POST['saldo_favor'] ?? '', 'Los ingresos extra', $errores);
    $descuento = validar_importe($_POST['descuento'] ?? '', 'El descuento', $errores);
    $extrasConcepto = limpiar_texto($_POST['saldo_concepto'] ?? '');
    $descuentoConcepto = limpiar_texto($_POST['descuento_concepto'] ?? '');
    exigir_concepto($extras, $extrasConcepto, 'los ingresos extra', $errores);
    exigir_concepto($descuento, $descuentoConcepto, 'el descuento', $errores);

    $horarios = [];
    foreach ($dias as $dia) {
        $entrada = validar_hora($_POST['horas'][$dia]['entrada'] ?? '', DIAS_LBL[$dia] . ' entrada', $errores);
        $salida = validar_hora($_POST['horas'][$dia]['salida'] ?? '', DIAS_LBL[$dia] . ' salida', $errores);
        $cruza = !empty($_POST['horas'][$dia]['cruza_medianoche']);
        $minutos = minutos_turno($entrada, $salida, $cruza);
        if ($entrada !== null && $salida !== null && $minutos === null) {
            $errores[] = DIAS_LBL[$dia] . ': marcá cruza medianoche si la salida corresponde al día siguiente.';
        }
        if ($minutos !== null && $minutos > MAX_MINUTOS_TURNO) {
            $errores[] = DIAS_LBL[$dia] . ': el turno supera ' . (int)(MAX_MINUTOS_TURNO / 60) . ' horas.';
        }
        $horarios[$dia] = [$entrada, $salida, $cruza];
    }

    if (!$errores) {
        try {
            $pdo->beginTransaction();
            $uid = (int)$_SESSION['user_id'];
            $cierreIdPost = filter_var($_POST['cierre_id'] ?? 0, FILTER_VALIDATE_INT);
            if ($cierreIdPost === false || $cierreIdPost < 0) {
                throw new InvalidArgumentException('La liquidación indicada no es válida.');
            }

            $semanaOriginal = null;
            if ($cierreIdPost) {
                $st = $pdo->prepare("SELECT fecha_inicio FROM cierres_semanales WHERE id = ? AND tipo = 'jornal' AND vigente = 1");
                $st->execute([$cierreIdPost]);
                $fechaOriginal = $st->fetchColumn();
                if ($fechaOriginal === false) {
                    throw new RuntimeException('Liquidación inexistente o anulada.');
                }
                $semanaOriginal = semana_lunes((string)$fechaOriginal);
            }
            $semanasAfectadas = array_values(array_unique(array_filter([$semanaOriginal, $lunes])));
            sort($semanasAfectadas, SORT_STRING);
            foreach ($semanasAfectadas as $semanaAfectada) {
                exigir_semana_abierta($pdo, $semanaAfectada);
            }

            if ($cierreIdPost) {
                $st = $pdo->prepare("SELECT * FROM cierres_semanales WHERE id = ? AND tipo = 'jornal' AND vigente = 1 FOR UPDATE");
                $st->execute([$cierreIdPost]);
                $existente = $st->fetch();
                if (!$existente) throw new RuntimeException('Liquidación inexistente o anulada.');
                $versionPost = filter_var($_POST['version'] ?? null, FILTER_VALIDATE_INT);
                if ($versionPost === false || $versionPost === null || (int)$existente['version'] !== $versionPost) {
                    throw new RuntimeException('La liquidación cambió desde que abriste el formulario. Actualizá y revisá los datos antes de guardar.');
                }
                if (($existente['origen'] ?? 'manual') === 'fichaje') {
                    throw new RuntimeException('Esa liquidación salió de los fichajes: no se editan sus horarios a mano.');
                }
                if ((int)$existente['empleado_id'] !== (int)$empleado['id']) {
                    throw new RuntimeException('No se puede cambiar el empleado de una liquidación existente.');
                }
                if (semana_lunes((string)$existente['fecha_inicio']) !== $semanaOriginal) {
                    throw new RuntimeException('La semana de la liquidación cambió. Actualizá el formulario antes de guardar.');
                }
            } else {
                $st = $pdo->prepare("SELECT * FROM cierres_semanales WHERE tipo = 'jornal' AND empleado_id = ? AND fecha_inicio = ? AND vigente = 1 FOR UPDATE");
                $st->execute([$empleado['id'], $lunes]);
                $existente = $st->fetch() ?: null;
                if ($existente) {
                    $pdo->rollBack();
                    flash_set('Ya existe una liquidación para ese empleado y semana. Se abrió para que revises y edites la existente.', 'info');
                    header('Location: cargar_horas.php?id=' . (int)$existente['id']);
                    exit;
                }
            }

            if (!$manualPermitida && $semanaOriginal !== $lunes && asis_ficho_en_semana($pdo, (int)$empleado['id'], (string)$lunes)) {
                throw new RuntimeException($empleado['nombre'] . ' fichó en la tablet esa semana: se liquida con sus fichajes, desde Asistencia → Fichajes.');
            }

            $antes = $existente ? snapshot_cierre($pdo, (int)$existente['id'], true) : null;
            if ($existente) {
                $cierreId = (int)$existente['id'];
                $st = $pdo->prepare(
                    "SELECT id FROM cierres_semanales
                      WHERE tipo = 'jornal' AND empleado_id = ? AND fecha_inicio = ?
                        AND vigente = 1 AND id <> ? FOR UPDATE"
                );
                $st->execute([$empleado['id'], $lunes, $cierreId]);
                if ($st->fetch()) {
                    throw new RuntimeException('Ya existe otra liquidación vigente para ese empleado y semana.');
                }
                $pdo->prepare("UPDATE cierres_semanales SET fecha_inicio = ?, zona = ?, empleado_id = ?, valor_hora = ?, saldo_favor = ?, saldo_concepto = ?, descuento_creditos = ?, descuento_creditos_concepto = ?, actualizado_por = ?, actualizado_en = NOW(), version = version + 1 WHERE id = ?")
                    ->execute([$lunes, $empleado['nombre'], $empleado['id'], $valorHora, $extras, $extrasConcepto !== '' ? $extrasConcepto : null, $descuento, $descuentoConcepto !== '' ? $descuentoConcepto : null, $uid, $cierreId]);
                $accion = 'editar_cierre';
            } else {
                $pdo->prepare("INSERT INTO cierres_semanales (tipo, zona, empleado_id, fecha_inicio, valor_hora, saldo_favor, saldo_concepto, descuento_creditos, descuento_creditos_concepto, creado_por)
                               VALUES ('jornal', ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                    ->execute([$empleado['nombre'], $empleado['id'], $lunes, $valorHora, $extras, $extrasConcepto !== '' ? $extrasConcepto : null, $descuento, $descuentoConcepto !== '' ? $descuentoConcepto : null, $uid]);
                $cierreId = (int)$pdo->lastInsertId();
                $accion = 'crear_cierre';
            }

            foreach ($horarios as $dia => [$entrada, $salida, $cruza]) {
                $st = $pdo->prepare('SELECT id FROM detalles_diarios WHERE cierre_id = ? AND dia_semana = ?');
                $st->execute([$cierreId, $dia]);
                $fila = $st->fetch();
                if ($fila) {
                    $pdo->prepare('UPDATE detalles_diarios SET hora_entrada = ?, hora_salida = ?, cruza_medianoche = ? WHERE id = ?')
                        ->execute([$entrada, $salida, $cruza ? 1 : 0, (int)$fila['id']]);
                } elseif ($entrada !== null || $salida !== null) {
                    $pdo->prepare('INSERT INTO detalles_diarios (cierre_id, dia_semana, hora_entrada, hora_salida, cruza_medianoche) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$cierreId, $dia, $entrada, $salida, $cruza ? 1 : 0]);
                }
            }

            auditar($pdo, $accion, 'cierre', $cierreId, $antes, snapshot_cierre($pdo, $cierreId), 'Liquidación de jornal ' . $empleado['nombre']);
            $pdo->commit();
            flash_set('¡Liquidación guardada correctamente!');
            header('Location: liquidar_horas.php?id=' . $cierreId);
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[cierres] cargar_horas.php: ' . $e->getMessage());
            $aviso = ['m' => 'No se pudo guardar la liquidación. Revisá lo cargado y probá de nuevo; si sigue fallando, avisale al administrador.', 't' => 'error'];
        } catch (InvalidArgumentException | RuntimeException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $aviso = ['m' => $e->getMessage(), 't' => 'error'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('[cierres] cargar_horas.php: ' . $e->getMessage());
            $aviso = ['m' => 'No se pudo guardar la liquidación. Revisá lo cargado y probá de nuevo; si sigue fallando, avisale al administrador.', 't' => 'error'];
        }
    } else {
        $aviso = ['m' => implode(' ', $errores), 't' => 'error'];
    }
    }   // fin de la carga a mano
}

// ── Modo fichaje: los horarios salen de las marcas (o de lo ya liquidado) y no se escriben a mano ──
if ($editando && ($cierre_edit['origen'] ?? 'manual') === 'fichaje') {
    $fichaje = [
        'empleado' => ['id' => (int)$cierre_edit['empleado_id'], 'nombre' => (string)$cierre_edit['zona'], 'valor_hora' => (float)$cierre_edit['valor_hora']],
        'lunes' => (string)$cierre_edit['fecha_inicio'], 'semana' => null, 'huella' => '',
    ];
} elseif (!$editando && isset($_GET['fichaje'])) {
    $lunesPedido = is_string($_GET['lunes'] ?? null) && fecha_valida($_GET['lunes']) ? semana_lunes($_GET['lunes']) : '';
    $volver = 'fichajes.php' . ($lunesPedido !== '' ? '?lunes=' . rawurlencode($lunesPedido) : '');
    if (!$puedeLiquidarFichajes) {
        flash_set('Solo el administrador liquida desde los fichajes.', 'error');
        header('Location: cargar_horas.php');
        exit;
    }
    $empleadoPedido = (int)$_GET['fichaje'];
    $ya = $lunesPedido !== '' ? asis_liquidacion_por_fichaje($pdo, $empleadoPedido, $lunesPedido) : null;
    if ($ya !== null) {
        flash_set('Esa semana ya está liquidada.', 'info');
        header('Location: liquidar_horas.php?id=' . (int)$ya['id']);
        exit;
    }
    try {
        $datos = asis_preparar_liquidacion($pdo, $empleadoPedido, $lunesPedido);
    } catch (InvalidArgumentException | RuntimeException $e) {
        flash_set($aviso['m'] ?? $e->getMessage(), 'error');
        header('Location: ' . $volver . ($empleadoPedido > 0 ? '#emp-' . $empleadoPedido : ''));
        exit;
    }
    $fichaje = $datos + ['lunes' => $lunesPedido];
    foreach ($datos['detalles'] as $dia => $turno) {
        $horas_edit[$dia] = ['hora_entrada' => $turno['entrada'], 'hora_salida' => $turno['salida']];
    }
}

$aviso = $aviso ?? flash_get();   // error de este envío o aviso pendiente de otra pantalla
?>
<?php
$dias_lbl   = ['LUNES' => 'Lunes', 'MARTES' => 'Martes', 'MIERCOLES' => 'Miércoles', 'JUEVES' => 'Jueves', 'VIERNES' => 'Viernes', 'SABADO' => 'Sábado'];
$dias_short = ['LUNES' => 'Lu', 'MARTES' => 'Ma', 'MIERCOLES' => 'Mi', 'JUEVES' => 'Ju', 'VIERNES' => 'Vi', 'SABADO' => 'Sá'];
$emp_sel = $editando ? $cierre_edit['zona'] : ($empleados[0]['nombre'] ?? '');
$valor_hora_sugerido = 0;
foreach ($empleados as $emp) {
    if ($emp['nombre'] === $emp_sel) {
        $valor_hora_sugerido = $emp['valor_hora'] ?? 0;
        break;
    }
}
$lunes_form = $editando ? $cierre_edit['fecha_inicio'] : date('Y-m-d', strtotime('monday this week'));
$valor_hora_campo = $editando && $cierre_edit['valor_hora'] > 0 ? $cierre_edit['valor_hora'] : $valor_hora_sugerido;
$saldo_campo = $editando && $cierre_edit['saldo_favor'] > 0 ? $cierre_edit['saldo_favor'] : '';
$saldo_concepto_campo = $editando ? $cierre_edit['saldo_concepto'] : '';
$descuento_campo = $editando && $cierre_edit['descuento_creditos'] > 0 ? $cierre_edit['descuento_creditos'] : '';
$descuento_concepto_campo = $editando ? $cierre_edit['descuento_creditos_concepto'] : '';

$titulo = $editando ? 'Editar liquidación de jornales' : 'Nueva liquidación de jornales';
$avisoSabado = false;
if ($fichaje !== null) {
    // El empleado y la semana son fijos: se muestra solo su ficha
    $emp_sel = $fichaje['empleado']['nombre'];
    $empleados = [['nombre' => $emp_sel, 'valor_hora' => $fichaje['empleado']['valor_hora']]];
    $lunes_form = $fichaje['lunes'];
    if (!$editando) {
        $titulo = 'Liquidar desde los fichajes';
        $valor_hora_campo = $fichaje['empleado']['valor_hora'] ?? '';
        $hoy = date('Y-m-d');
        $avisoSabado = $hoy === asis_liquidable_desde($lunes_form) && $fichaje['semana']['dias'][$hoy]['estado'] === 'sin_marcas';
    } else {
        $titulo = 'Importes de la liquidación';
    }
}
if ($valoresEnviados !== null) {
    $valor_hora_campo = $valoresEnviados['valor_hora'];
    $saldo_campo = $valoresEnviados['saldo_favor'];
    $saldo_concepto_campo = $valoresEnviados['saldo_concepto'];
    $descuento_campo = $valoresEnviados['descuento'];
    $descuento_concepto_campo = $valoresEnviados['descuento_concepto'];
}

// Aviso al cargar a mano: quién fichó en las últimas semanas
$fichajesRecientes = $conAsistencia && !$editando && $fichaje === null
    ? asis_fichajes_recientes($pdo, sumar_dias(semana_lunes(date('Y-m-d')), -7 * 12))
    : null;
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cargar Horarios</title>
    <link rel="stylesheet" href="<?= asset('assets/css/skyline.css') ?>">
    <link rel="stylesheet" href="<?= asset('assets/css/imperio.css') ?>">
    <script src="<?= asset('assets/vendor/lucide-1.84.0.min.js') ?>"></script>
    <script src="<?= asset('assets/js/main.js') ?>" defer></script>
    <script src="<?= asset('assets/js/cargar_horas.js') ?>" defer></script>
</head>
<body>

    <?php include __DIR__ . '/includes/header.php'; ?>

    <main class="imp-main">

        <?= toast_container($aviso['m'] ?? null, $aviso['t'] ?? 'success') ?>

        <div class="imp-page">
            <div class="imp-dash-head">
                <div class="imp-page-head">
                    <span class="imp-kicker sage">Jornales</span>
                    <h1><?= e($titulo) ?></h1>
                    <?php if ($fichaje === null): ?>
                        <p>Cargá entrada y salida de cada día; las horas y el total se calculan solos.</p>
                    <?php else: ?>
                        <p>Los horarios salen de la tablet. Poné el valor hora y, si hace falta, los ajustes.</p>
                    <?php endif; ?>
                </div>
                <?php if($editando): ?>
                    <a href="historial_horas.php" class="btn btn-secondary imp-btn-today">&larr; Volver al historial</a>
                <?php elseif ($fichaje !== null): ?>
                    <a href="fichajes.php?lunes=<?= e($lunes_form) ?>#emp-<?= (int)$fichaje['empleado']['id'] ?>" class="btn btn-secondary imp-btn-today">&larr; Volver a Fichajes</a>
                <?php endif; ?>
            </div>

            <form method="POST" class="imp-layout<?= $fichaje !== null ? ' imp-fichaje' : '' ?>"<?php if ($fichajesRecientes !== null): ?>
                  data-fichajes="<?= e((string)json_encode((object)$fichajesRecientes)) ?>" data-manual="<?= $manualPermitida ? '1' : '0' ?>" data-liquida="<?= $puedeLiquidarFichajes ? '1' : '0' ?>"<?php endif; ?>>
                <?= csrf_field() ?>
                <?= form_token() ?>
                <?php if($editando): ?>
                    <input type="hidden" name="cierre_id" value="<?= $cierre_edit['id'] ?>">
                    <input type="hidden" name="version" value="<?= (int)$cierre_edit['version'] ?>">
                <?php elseif ($fichaje !== null): ?>
                    <input type="hidden" name="fichaje_empleado" value="<?= (int)$fichaje['empleado']['id'] ?>">
                    <input type="hidden" name="fichaje_lunes" value="<?= e($lunes_form) ?>">
                    <input type="hidden" name="huella" value="<?= e($fichaje['huella']) ?>">
                <?php endif; ?>

                <div class="imp-col">

                    <!-- 1. Configuración -->
                    <section class="imp-section">
                        <div style="display:flex; flex-direction:column; gap:10px;">
                            <span class="imp-label">Empleado</span>
                            <div class="imp-chips">
                                <?php foreach($empleados as $emp):
                                    $empNombre = $emp['nombre'];
                                ?>
                                    <label class="imp-chip avatar">
                                        <input type="radio" name="zona" value="<?= e($empNombre) ?>" data-valor-hora="<?= e($emp['valor_hora'] ?? '') ?>" data-emp-id="<?= (int)($emp['id'] ?? 0) ?>" required <?= $emp_sel === $empNombre ? 'checked' : '' ?>>
                                        <span><i class="ini"><?= e(mb_substr($empNombre, 0, 1)) ?></i><?= e($empNombre) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="imp-row">
                            <div class="field" style="flex:0 1 220px;">
                                <label for="fecha_inicio">Inicio de semana (lunes)</label>
                                <input type="date" id="fecha_inicio" name="fecha_inicio" required class="input on-light"<?= $fichaje !== null ? ' readonly' : '' ?>
                                       value="<?= e($lunes_form) ?>">
                            </div>
                            <div class="field" style="flex:0 1 200px;">
                                <label for="valor_hora" class="imp-label-strong">Valor hora</label>
                                <div class="imp-money sage"><i>$</i>
                                    <input type="number" id="valor_hora" name="valor_hora" step="0.01" inputmode="decimal"
                                           class="input calculable" placeholder="0.00"
                                           <?= $editando || $fichaje !== null ? 'data-editado="1"' : '' ?>
                                           value="<?= e($valor_hora_campo) ?>">
                                </div>
                            </div>
                            <?php if ($fichaje === null): ?>
                                <button type="button" class="btn btn-secondary imp-btn-today" style="margin-left:auto;" id="btn-repetir-lunes">
                                    <i data-lucide="copy" style="width:16px; height:16px;"></i> Repetir horario del lunes
                                </button>
                            <?php endif; ?>
                        </div>

                        <?php if ($fichajesRecientes !== null): ?>
                            <p class="imp-nota alerta" id="aviso-fichaje" role="status" hidden>
                                <span id="aviso-fichaje-texto"></span>
                                <a id="aviso-fichaje-enlace" href="fichajes.php" hidden>Liquidar con sus fichajes</a>
                            </p>
                        <?php endif; ?>
                        <?php if ($fichaje !== null && $editando): ?>
                            <p class="imp-nota" role="status">Estos horarios salieron de los fichajes y no se cambian acá. Para corregirlos hay que anular la liquidación, arreglar las marcas y volver a liquidar.</p>
                        <?php elseif ($avisoSabado): ?>
                            <p class="imp-nota alerta" role="status">Hoy es sábado y no hay marcas de hoy. Si todavía va a trabajar, liquidá después.</p>
                        <?php endif; ?>
                    </section>

                    <!-- 2. Grilla de días -->
                    <div class="imp-hgrid">
                        <?php foreach($dias as $i => $dia):
                            $valEntrada = isset($horas_edit[$dia]) ? substr($horas_edit[$dia]['hora_entrada'] ?? '', 0, 5) : '';
                            $valSalida  = isset($horas_edit[$dia]) ? substr($horas_edit[$dia]['hora_salida']  ?? '', 0, 5) : '';
                            // En modo fichaje, lo que hay que mirar antes de pagar ese día
                            $notas = [];
                            $jornada = $fichaje !== null && $fichaje['semana'] !== null ? ($fichaje['semana']['dias'][fecha_de_dia($lunes_form, $dia)] ?? null) : null;
                            if ($jornada !== null && $jornada['estado'] === 'completa') {
                                if ($jornada['tolerancia']) {
                                    $notas[] = 'Fichó ' . $jornada['entrada_real'] . ' (dentro de la tolerancia)';
                                }
                                foreach ($jornada['avisos'] as $codigo) {
                                    $notas[] = $codigo === 'tardanza' ? 'Llegó ' . asis_duracion($jornada['tardanza']) . ' tarde' : asis_texto_aviso($codigo);
                                }
                            }
                        ?>
                        <div class="imp-hcard">
                            <div class="imp-hcard-head">
                                <div class="imp-day-id">
                                    <span class="imp-day-badge sage"><?= $dias_short[$dia] ?></span>
                                    <div>
                                        <strong><?= $dias_lbl[$dia] ?></strong>
                                        <small data-dia-idx="<?= $i ?>"></small>
                                    </div>
                                </div>
                                <span id="total_<?= $dia ?>" class="imp-hpill">0h 0m</span>
                            </div>
                            <div class="imp-time-grid">
                                <div class="field">
                                    <label>Entrada</label>
                                    <input type="time" name="horas[<?= $dia ?>][entrada]" class="input" value="<?= e($valEntrada) ?>"<?= $fichaje !== null ? ' readonly' : '' ?>>
                                </div>
                                <div class="field">
                                    <label>Salida</label>
                                    <input type="time" name="horas[<?= $dia ?>][salida]" class="input" value="<?= e($valSalida) ?>"<?= $fichaje !== null ? ' readonly' : '' ?>>
                                </div>
                                <?php if ($fichaje === null): ?>
                                    <label style="grid-column:1/-1;">
                                        <input type="checkbox" name="horas[<?= $dia ?>][cruza_medianoche]" value="1"
                                               <?= $editando && !empty($horas_edit[$dia]['cruza_medianoche']) ? 'checked' : '' ?>>
                                        Cruza medianoche
                                    </label>
                                <?php endif; ?>
                                <?php foreach ($notas as $nota): ?>
                                    <small class="imp-nota-dia"><?= e($nota) ?></small>
                                <?php endforeach; ?>
                            </div>
                            <div class="imp-shift">
                                <div class="imp-shift-track"><div class="imp-shift-fill" id="barra_<?= $dia ?>"></div></div>
                                <div class="imp-shift-marks"><span>0h</span><span>6h</span><span>12h</span><span>18h</span><span>24h</span></div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <!-- 3. Ajustes -->
                    <div class="imp-h3">
                        <h3>Ajustes</h3><small>Opcional</small>
                    </div>
                    <div class="imp-adjust-grid">
                        <div class="imp-adjust plus">
                            <div class="imp-adjust-title"><span class="imp-adjust-sign">+</span> Ingresos extra</div>
                            <div class="field">
                                <label>Monto</label>
                                <input type="number" id="saldo_favor" name="saldo_favor" step="0.01" placeholder="0.00" class="input on-light"
                                       value="<?= e($saldo_campo) ?>">
                            </div>
                            <div class="field">
                                <label>Concepto</label>
                                <input type="text" name="saldo_concepto" placeholder="Concepto" class="input on-light"
                                       value="<?= e($saldo_concepto_campo) ?>">
                            </div>
                        </div>
                        <div class="imp-adjust minus">
                            <div class="imp-adjust-title"><span class="imp-adjust-sign">−</span> Descuentos / adelantos</div>
                            <div class="field">
                                <label>Monto</label>
                                <input type="number" id="descuento" name="descuento" step="0.01" placeholder="0.00" class="input on-light"
                                       value="<?= e($descuento_campo) ?>">
                            </div>
                            <div class="field">
                                <label>Concepto</label>
                                <input type="text" name="descuento_concepto" placeholder="Concepto" class="input on-light"
                                       value="<?= e($descuento_concepto_campo) ?>">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Panel resumen -->
                <aside class="imp-summary">
                    <span class="imp-kicker sage">Liquidación · <span id="r_emp"><?= e($emp_sel) ?></span></span>
                    <div class="imp-summary-total">
                        <small>Total a pagar</small>
                        <span class="imp-money-big" id="t_neto">$ 0,00</span>
                    </div>
                    <div class="imp-summary-rows">
                        <div><span>Total horas</span><strong class="imp-num" id="t_horas">0h 0m</strong></div>
                        <div><span>Subtotal (horas × valor)</span><strong class="imp-num" id="t_bruto">$ 0,00</strong></div>
                        <hr>
                        <div class="good"><span>Ingresos extra (+)</span><strong class="imp-num" id="t_saldo">$ 0,00</strong></div>
                        <div class="warn"><span>Descuentos (−)</span><strong class="imp-num" id="t_desc">$ 0,00</strong></div>
                    </div>
                    <button type="submit" class="btn btn-primary">
                        <i data-lucide="save" style="width:18px; height:18px;"></i>
                        <?= $editando ? 'Actualizar y ver liquidación' : ($fichaje !== null ? 'Liquidar y ver recibo' : 'Guardar y ver liquidación') ?>
                    </button>
                </aside>
            </form>
        </div>
    </main>
</body>
</html>
