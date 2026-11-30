<?php
require __DIR__ . '/includes/db.php';
requiere_login();
exigir_esquema($pdo, 4);

$aviso = null;   // aviso para el toast: ['m' => texto, 't' => tipo]
$dias = DIAS;
$empleados = empleados_activos($pdo);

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
            $errores[] = DIAS_LBL[$dia] . ': el turno supera 14 horas.';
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
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cargar Horarios</title>
    <link rel="stylesheet" href="assets/css/skyline.css">
    <link rel="stylesheet" href="assets/css/imperio.css">
    <script src="assets/vendor/lucide-1.84.0.min.js"></script>
    <script src="assets/js/main.js" defer></script>
    <script>
        var DIAS = ['LUNES', 'MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES', 'SABADO'];

        function calcularHoras() {
            let totalMinutosSemana = 0;
            const valorHora = parseFloat(document.getElementById('valor_hora').value) || 0;
            const saldoFavor = parseFloat(document.getElementById('saldo_favor').value) || 0;
            const descuento = parseFloat(document.getElementById('descuento').value) || 0;

            DIAS.forEach(dia => {
                const e1 = document.getElementsByName(`horas[${dia}][entrada]`)[0].value;
                const s1 = document.getElementsByName(`horas[${dia}][salida]`)[0].value;

                const spanTotal = document.getElementById(`total_${dia}`);
                const barra = document.getElementById(`barra_${dia}`);
                let minutosDia = 0;

                if (e1 && s1) {
                    minutosDia += calcularDiferencia(e1, s1);
                }

                if (minutosDia > 0) {
                    const h = Math.floor(minutosDia / 60);
                    const m = minutosDia % 60;
                    spanTotal.innerText = `${h}h ${m}m`;
                    spanTotal.classList.add('on');
                    totalMinutosSemana += minutosDia;

                    // Barra de turno: left = inicio/24h, width = duración/24h
                    const partes = e1.split(':');
                    const inicio = parseInt(partes[0]) * 60 + parseInt(partes[1]);
                    const ancho = Math.min(minutosDia, 1440 - inicio);
                    barra.style.left = (inicio / 1440 * 100) + '%';
                    barra.style.width = (ancho / 1440 * 100) + '%';
                } else {
                    spanTotal.innerText = '0h 0m';
                    spanTotal.classList.remove('on');
                    barra.style.left = '0';
                    barra.style.width = '0';
                }
            });

            // Totales Generales
            const totalHorasDecimal = totalMinutosSemana / 60;
            const sueldoBruto = totalHorasDecimal * valorHora;
            const totalNeto = sueldoBruto + saldoFavor - descuento;

            const horasTotales = Math.floor(totalMinutosSemana / 60);
            const minutosTotales = totalMinutosSemana % 60;

            // Actualizar UI
            document.getElementById('t_horas').innerText = `${horasTotales}h ${minutosTotales}m`;

            const formatter = new Intl.NumberFormat('es-AR', { style: 'currency', currency: 'ARS' });

            document.getElementById('t_bruto').innerText = formatter.format(sueldoBruto);
            document.getElementById('t_saldo').innerText = formatter.format(saldoFavor);
            document.getElementById('t_desc').innerText = formatter.format(descuento);
            document.getElementById('t_neto').innerText = formatter.format(totalNeto);
        }

        function calcularDiferencia(inicio, fin) {
            const start = new Date(`2000-01-01T${inicio}`);
            const end = new Date(`2000-01-01T${fin}`);
            let diff = (end - start) / 1000 / 60;
            if (diff < 0) diff += 24 * 60;
            return diff;
        }

        // Copia entrada/salida del lunes a martes–viernes (no al sábado)
        function repetirLunes() {
            const e = document.getElementsByName('horas[LUNES][entrada]')[0].value;
            const s = document.getElementsByName('horas[LUNES][salida]')[0].value;
            ['MARTES', 'MIERCOLES', 'JUEVES', 'VIERNES'].forEach(dia => {
                document.getElementsByName(`horas[${dia}][entrada]`)[0].value = e;
                document.getElementsByName(`horas[${dia}][salida]`)[0].value = s;
            });
            calcularHoras();
        }

        function sumarDias(d, n) { const r = new Date(d); r.setDate(d.getDate() + n); return r; }
        function dm(d) { return String(d.getDate()).padStart(2,'0') + '/' + String(d.getMonth()+1).padStart(2,'0'); }

        function actualizarFechas() {
            const v = document.querySelector('input[name="fecha_inicio"]').value;
            const p = v ? v.split('-') : null;
            const lunes = p ? new Date(parseInt(p[0]), parseInt(p[1]) - 1, parseInt(p[2])) : null;
            document.querySelectorAll('[data-dia-idx]').forEach(el => {
                el.innerText = lunes ? dm(sumarDias(lunes, parseInt(el.getAttribute('data-dia-idx')))) : '';
            });
        }

        function actualizarEmpleado() {
            const z = document.querySelector('input[name="zona"]:checked');
            if (z) {
                document.getElementById('r_emp').innerText = z.value;
                const valor = z.dataset.valorHora;
                if (valor && !document.getElementById('valor_hora').dataset.editado) {
                    document.getElementById('valor_hora').value = valor;
                    calcularHoras();
                }
            }
        }

        window.addEventListener('load', function() {
            lucide.createIcons();
            actualizarFechas();
            actualizarEmpleado();
            calcularHoras();
            document.querySelector('input[name="fecha_inicio"]').addEventListener('change', actualizarFechas);
            document.querySelectorAll('input[name="zona"]').forEach(r => r.addEventListener('change', actualizarEmpleado));
        });
    </script>
</head>
<body>

    <?php include __DIR__ . '/includes/header.php'; ?>

    <main class="imp-main">

        <?= toast_container($aviso['m'] ?? null, $aviso['t'] ?? 'success') ?>

        <div class="imp-page">
            <div class="imp-dash-head">
                <div class="imp-page-head">
                    <span class="imp-kicker sage">Jornales</span>
                    <h1><?= $editando ? 'Editar liquidación de jornales' : 'Nueva liquidación de jornales' ?></h1>
                    <p>Cargá entrada y salida de cada día; las horas y el total se calculan solos.</p>
                </div>
                <?php if($editando): ?>
                    <a href="historial_horas.php" class="btn btn-secondary imp-btn-today">&larr; Volver al historial</a>
                <?php endif; ?>
            </div>

            <form method="POST" class="imp-layout">
                <?= csrf_field() ?>
                <?= form_token() ?>
                <?php if($editando): ?>
                    <input type="hidden" name="cierre_id" value="<?= $cierre_edit['id'] ?>">
                    <input type="hidden" name="version" value="<?= (int)$cierre_edit['version'] ?>">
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
                                        <input type="radio" name="zona" value="<?= e($empNombre) ?>" data-valor-hora="<?= e($emp['valor_hora'] ?? '') ?>" required <?= $emp_sel === $empNombre ? 'checked' : '' ?>>
                                        <span><i class="ini"><?= e(mb_substr($empNombre, 0, 1)) ?></i><?= e($empNombre) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="imp-row">
                            <div class="field" style="flex:0 1 220px;">
                                <label for="fecha_inicio">Inicio de semana (lunes)</label>
                                <input type="date" id="fecha_inicio" name="fecha_inicio" required class="input on-light"
                                       value="<?= $editando ? e($cierre_edit['fecha_inicio']) : date('Y-m-d', strtotime('monday this week')) ?>">
                            </div>
                            <div class="field" style="flex:0 1 200px;">
                                <label for="valor_hora" class="imp-label-strong">Valor hora</label>
                                <div class="imp-money sage"><i>$</i>
                                    <input type="number" id="valor_hora" name="valor_hora" step="0.01" inputmode="decimal"
                                           class="input calculable" oninput="calcularHoras()" placeholder="0.00"
                                           <?= $editando ? 'data-editado="1"' : '' ?>
                                           value="<?= $editando && $cierre_edit['valor_hora'] > 0
                                               ? e($cierre_edit['valor_hora'])
                                               : e($valor_hora_sugerido) ?>">
                                </div>
                            </div>
                            <button type="button" class="btn btn-secondary imp-btn-today" style="margin-left:auto;" onclick="repetirLunes()">
                                <i data-lucide="copy" style="width:16px; height:16px;"></i> Repetir horario del lunes
                            </button>
                        </div>
                    </section>

                    <!-- 2. Grilla de días -->
                    <div class="imp-hgrid">
                        <?php foreach($dias as $i => $dia):
                            $valEntrada = ($editando && isset($horas_edit[$dia])) ? substr($horas_edit[$dia]['hora_entrada'] ?? '', 0, 5) : '';
                            $valSalida  = ($editando && isset($horas_edit[$dia])) ? substr($horas_edit[$dia]['hora_salida']  ?? '', 0, 5) : '';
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
                                    <input type="time" name="horas[<?= $dia ?>][entrada]" oninput="calcularHoras()" class="input" value="<?= e($valEntrada) ?>">
                                </div>
                                <div class="field">
                                    <label>Salida</label>
                                    <input type="time" name="horas[<?= $dia ?>][salida]" oninput="calcularHoras()" class="input" value="<?= e($valSalida) ?>">
                                </div>
                                <label style="grid-column:1/-1;">
                                    <input type="checkbox" name="horas[<?= $dia ?>][cruza_medianoche]" value="1"
                                           <?= $editando && !empty($horas_edit[$dia]['cruza_medianoche']) ? 'checked' : '' ?>>
                                    Cruza medianoche
                                </label>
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
                                <input type="number" id="saldo_favor" name="saldo_favor" step="0.01" oninput="calcularHoras()" placeholder="0.00" class="input on-light"
                                       value="<?= $editando && $cierre_edit['saldo_favor'] > 0 ? e($cierre_edit['saldo_favor']) : '' ?>">
                            </div>
                            <div class="field">
                                <label>Concepto</label>
                                <input type="text" name="saldo_concepto" placeholder="Concepto" class="input on-light"
                                       value="<?= $editando ? e($cierre_edit['saldo_concepto']) : '' ?>">
                            </div>
                        </div>
                        <div class="imp-adjust minus">
                            <div class="imp-adjust-title"><span class="imp-adjust-sign">−</span> Descuentos / adelantos</div>
                            <div class="field">
                                <label>Monto</label>
                                <input type="number" id="descuento" name="descuento" step="0.01" oninput="calcularHoras()" placeholder="0.00" class="input on-light"
                                       value="<?= $editando && $cierre_edit['descuento_creditos'] > 0 ? e($cierre_edit['descuento_creditos']) : '' ?>">
                            </div>
                            <div class="field">
                                <label>Concepto</label>
                                <input type="text" name="descuento_concepto" placeholder="Concepto" class="input on-light"
                                       value="<?= $editando ? e($cierre_edit['descuento_creditos_concepto']) : '' ?>">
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
                        <?= $editando ? 'Actualizar y ver liquidación' : 'Guardar y ver liquidación' ?>
                    </button>
                </aside>
            </form>
        </div>
    </main>
</body>
</html>
