<?php
require __DIR__ . '/includes/db.php';
requiere_login();
exigir_esquema($pdo, 4);

$hoy = date('Y-m-d');
$lunesActual = date('Y-m-d', strtotime('monday this week'));
$zonas = zonas_activas($pdo);
$errores  = [];
$conflicto = null;   // se completa si lo cargado pisaría datos que ya existen: hay que confirmar
$cierrePrecargado = null;
$diasPrecargados = [];
$valoresPrecargados = [];
$notificacionPrecarga = null;
$modoSolicitud = (($_GET['modo_carga'] ?? '') === 'diario') ? 'diario' : 'semanal';
$zonaSolicitud = is_string($_GET['zona'] ?? null) ? buscar_zona($pdo, $_GET['zona']) : null;
$fechaSolicitud = $modoSolicitud === 'diario'
    ? ($_GET['fecha_cobro'] ?? $hoy)
    : ($_GET['fecha_inicio'] ?? $lunesActual);
$fechaSolicitud = is_string($fechaSolicitud)
    && fecha_valida($fechaSolicitud)
    && $fechaSolicitud >= FECHA_MINIMA_CARGA
    && $fechaSolicitud <= $hoy
    ? $fechaSolicitud
    : ($modoSolicitud === 'diario' ? $hoy : $lunesActual);
$fechaInicioFormulario = semana_lunes($fechaSolicitud);
$fechaCobroFormulario = $modoSolicitud === 'diario' ? $fechaSolicitud : $hoy;

if ($_SERVER['REQUEST_METHOD'] === 'GET' && semana_esta_cerrada($pdo, $fechaInicioFormulario)) {
    flash_set('La semana está cerrada. Un administrador debe reabrirla antes de cargar cambios.', 'error');
    header('Location: historial.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $zonaSolicitud = $zonaSolicitud ?: ($zonas[0] ?? null);
    if ($zonaSolicitud) {
        $stPrecarga = $pdo->prepare(
            "SELECT * FROM cierres_semanales
              WHERE tipo = 'cobranza' AND zona_id = ? AND fecha_inicio = ? AND vigente = 1"
        );
        $stPrecarga->execute([$zonaSolicitud['id'], $fechaInicioFormulario]);
        $cierrePrecargado = $stPrecarga->fetch() ?: null;
        if ($cierrePrecargado) {
            $stDias = $pdo->prepare('SELECT * FROM detalles_diarios WHERE cierre_id = ?');
            $stDias->execute([(int)$cierrePrecargado['id']]);
            foreach ($stDias->fetchAll() as $fila) {
                $diasPrecargados[$fila['dia_semana']] = $fila;
            }
            $valoresPrecargados = [
                'saldo_favor' => $cierrePrecargado['saldo_favor'],
                'saldo_concepto' => $cierrePrecargado['saldo_concepto'] ?? '',
                'descuento_creditos' => $cierrePrecargado['descuento_creditos'],
                'descuento_creditos_concepto' => $cierrePrecargado['descuento_creditos_concepto'] ?? '',
                'porcentaje_comision' => $cierrePrecargado['porcentaje_comision'],
            ];
            $diaPrecargado = dia_de_fecha($fechaSolicitud);
            if ($diaPrecargado !== null && isset($diasPrecargados[$diaPrecargado])) {
                $valoresPrecargados['dia_efectivo'] = $diasPrecargados[$diaPrecargado]['efectivo'];
                $valoresPrecargados['dia_transferencia'] = $diasPrecargados[$diaPrecargado]['transferencia'];
                $valoresPrecargados['dia_gasto_monto'] = $diasPrecargados[$diaPrecargado]['gasto_monto'];
                $valoresPrecargados['dia_gasto_concepto'] = $diasPrecargados[$diaPrecargado]['gasto_concepto'] ?? '';
            }
            $notificacionPrecarga = 'Se precargó el cierre vigente de ' . $zonaSolicitud['nombre'] . ' para la semana del '
                . date('d/m/Y', strtotime($fechaInicioFormulario)) . '.';
        } elseif (($_GET['precargar'] ?? '') === '1') {
            $notificacionPrecarga = 'No hay un cierre vigente para la zona y semana seleccionadas.';
        }
    }
}

/** ¿La fila de detalles_diarios tiene algún importe? */
function dia_con_importes(?array $fila): bool
{
    return $fila && ((float)$fila['efectivo'] > 0 || (float)$fila['transferencia'] > 0 || (float)$fila['gasto_monto'] > 0);
}

// ═══════════════════════════════════════════════════════
//  PROCESAR GUARDADO
//  Post/Redirect/Get: al terminar bien se redirige, así F5 no vuelve a enviar el formulario.
//  Si hay errores o hace falta confirmar, se vuelve a mostrar el formulario con lo que se cargó.
// ═══════════════════════════════════════════════════════
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    // Un envío ya procesado (doble clic, "atrás" y reenviar) no se guarda dos veces
    if (!form_token_consumir()) {
        flash_set('Ese formulario ya se había enviado. Revisá el historial antes de cargar de nuevo.', 'error');
        header('Location: cargar.php');
        exit;
    }

    $modo = (($_POST['modo_carga'] ?? '') === 'diario') ? 'diario' : 'semanal';

    // ── Validación (el servidor no confía en el navegador) ──
    $zona = buscar_zona($pdo, (string)($_POST['zona'] ?? ''));
    if (!$zona) {
        $errores[] = 'Elegí una zona de la lista.';
    }

    $fecha = validar_fecha_carga(
        $_POST[$modo === 'diario' ? 'fecha_cobro' : 'fecha_inicio'] ?? '',
        $modo === 'diario' ? 'La fecha del cobro' : 'La semana',
        $errores, $hoy
    );
    $lunes = $fecha !== null ? semana_lunes($fecha) : null;   // cualquier día se lleva al lunes de su semana
    $diaCobro = null;
    if ($fecha !== null && $modo === 'diario') {
        $diaCobro = dia_de_fecha($fecha);
        if ($diaCobro === null) {
            $errores[] = 'Los domingos no se cobra: elegí una fecha de lunes a sábado.';
        }
    }

    $saldo = validar_importe($_POST['saldo_favor'] ?? '', 'El saldo a favor', $errores);
    $desc  = validar_importe($_POST['descuento_creditos'] ?? '', 'El descuento de créditos', $errores);
    $saldoConcepto = limpiar_texto($_POST['saldo_concepto'] ?? '');
    $descConcepto  = limpiar_texto($_POST['descuento_creditos_concepto'] ?? '');
    exigir_concepto($saldo, $saldoConcepto, 'el saldo a favor', $errores);
    exigir_concepto($desc, $descConcepto, 'el descuento de créditos', $errores);
    $pct = validar_porcentaje($_POST['porcentaje_comision'] ?? '', 'El % de cobranza', $errores, $zona['porcentaje_comision'] ?? COMISION_DEFAULT);

    // Días a guardar: dia => [efectivo, transferencia, gasto, concepto]
    $diasNuevos = [];
    if ($modo === 'semanal') {
        foreach (DIAS as $d) {
            $n = DIAS_LBL[$d];
            $gm = validar_importe($_POST['data'][$d]['gasto_monto'] ?? '', "El gasto del $n", $errores);
            $gc = limpiar_texto($_POST['data'][$d]['gasto_concepto'] ?? '');
            exigir_concepto($gm, $gc, "el gasto del $n", $errores);
            $diasNuevos[$d] = [
                validar_importe($_POST['data'][$d]['efectivo'] ?? '', "El efectivo del $n", $errores),
                validar_importe($_POST['data'][$d]['transferencia'] ?? '', "La transferencia del $n", $errores),
                $gm, $gc,
            ];
        }
    } elseif ($diaCobro !== null) {
        $gm = validar_importe($_POST['dia_gasto_monto'] ?? '', 'El gasto', $errores);
        $gc = limpiar_texto($_POST['dia_gasto_concepto'] ?? '');
        exigir_concepto($gm, $gc, 'el gasto', $errores);
        $diasNuevos[$diaCobro] = [
            validar_importe($_POST['dia_efectivo'] ?? '', 'El efectivo', $errores),
            validar_importe($_POST['dia_transferencia'] ?? '', 'La transferencia', $errores),
            $gm, $gc,
        ];
    }

    // ── Guardado ──
    if (!$errores) {
        try {
            $pdo->beginTransaction();
            exigir_semana_abierta($pdo, $lunes);

            $st = $pdo->prepare("SELECT * FROM cierres_semanales WHERE tipo = 'cobranza' AND zona_id = ? AND fecha_inicio = ? AND vigente = 1 FOR UPDATE");
            $st->execute([$zona['id'], $lunes]);
            $existente = $st->fetch() ?: null;
            $idPrecargado = filter_var($_POST['cierre_precargado_id'] ?? null, FILTER_VALIDATE_INT);
            $versionEnviada = $_POST['version_cierre'] ?? '';
            if ($idPrecargado === false || $idPrecargado === null || $idPrecargado < 0 || !is_string($versionEnviada)) {
                throw new RuntimeException('La versión del cierre no es válida. Volvé a precargar los datos.');
            }
            $versionEsperada = $versionEnviada === '' ? null : filter_var($versionEnviada, FILTER_VALIDATE_INT);
            if ($existente && (
                (int)$existente['id'] !== $idPrecargado
                || $versionEsperada === false
                || $versionEsperada === null
                || (int)$existente['version'] !== $versionEsperada
            )) {
                throw new RuntimeException('El cierre cambió desde que lo precargaste. Volvé a cargar los datos y revisá el impacto.');
            }
            if (!$existente && ($idPrecargado > 0 || $versionEsperada !== null)) {
                throw new RuntimeException('El cierre precargado ya no está vigente. Volvé a cargar los datos antes de guardar.');
            }

            $antes = $existente ? snapshot_cierre($pdo, (int)$existente['id'], true) : null;
            $filasPorDia = [];
            foreach ($antes['dias'] ?? [] as $fila) {
                $filasPorDia[$fila['dia_semana']] = $fila;
            }
            $resolucion = (string)($_POST['resolucion'] ?? '');

            // ¿Esto pisaría datos que ya están cargados? Entonces se pide confirmación y no se guarda nada todavía.
            if ($existente) {
                if ($modo === 'semanal') {
                    $conDatos = array_filter($filasPorDia, 'dia_con_importes');
                    if ($conDatos && $resolucion !== 'reemplazar_semana') {
                        $liqActual = liquidar_cobranza(array_values($filasPorDia), $existente['saldo_favor'], $existente['descuento_creditos'], $existente['porcentaje_comision']);
                        $conflicto = ['tipo' => 'semana', 'dias' => count($conDatos), 'bruto' => $liqActual['bruto']];
                    }
                } elseif (dia_con_importes($filasPorDia[$diaCobro] ?? null) && !in_array($resolucion, ['reemplazar', 'sumar'], true)) {
                    $conflicto = ['tipo' => 'dia', 'fila' => $filasPorDia[$diaCobro], 'nuevo' => $diasNuevos[$diaCobro]];
                }
            }

            if ($conflicto) {
                $pdo->rollBack();   // nada se guardó: se vuelve a mostrar el formulario con la pregunta
            } else {
                $uid = (int)$_SESSION['user_id'];

                // Cabecera
                if (!$existente) {
                    $pdo->prepare(
                        "INSERT INTO cierres_semanales (tipo, zona, zona_id, fecha_inicio, saldo_favor, saldo_concepto, descuento_creditos, descuento_creditos_concepto, porcentaje_comision, creado_por)
                         VALUES ('cobranza', ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                    )->execute([$zona['nombre'], $zona['id'], $lunes, $saldo, $saldoConcepto !== '' ? $saldoConcepto : null, $desc, $descConcepto !== '' ? $descConcepto : null, $pct, $uid]);
                    $cierreId = (int)$pdo->lastInsertId();
                    $accion = 'crear_cierre';
                } else {
                    $cierreId = (int)$existente['id'];
                    if ($modo === 'semanal') {
                        // Semana completa: la cabecera queda como se cargó
                        $pdo->prepare(
                            "UPDATE cierres_semanales SET saldo_favor = ?, saldo_concepto = ?, descuento_creditos = ?, descuento_creditos_concepto = ?, porcentaje_comision = ?,
                                    actualizado_por = ?, actualizado_en = NOW(), version = version + 1 WHERE id = ?"
                        )->execute([$saldo, $saldoConcepto !== '' ? $saldoConcepto : null, $desc, $descConcepto !== '' ? $descConcepto : null, $pct, $uid, $cierreId]);
                        $accion = 'reemplazar_semana';
                    } else {
                        // Día por día: solo se tocan los ajustes que se completaron (y nunca el % de un cierre que ya existe)
                        $pdo->prepare(
                            "UPDATE cierres_semanales SET
                                    saldo_favor = IF(? > 0, ?, saldo_favor), saldo_concepto = IF(? > 0, ?, saldo_concepto),
                                    descuento_creditos = IF(? > 0, ?, descuento_creditos), descuento_creditos_concepto = IF(? > 0, ?, descuento_creditos_concepto),
                                    actualizado_por = ?, actualizado_en = NOW(), version = version + 1 WHERE id = ?"
                        )->execute([
                            $saldo, $saldo, $saldo, $saldoConcepto !== '' ? $saldoConcepto : null,
                            $desc, $desc, $desc, $descConcepto !== '' ? $descConcepto : null,
                            $uid, $cierreId,
                        ]);
                        $accion = $resolucion === 'sumar' ? 'sumar_dia' : ($resolucion === 'reemplazar' ? 'reemplazar_dia' : 'cargar_dia');
                    }
                }

                // Días
                $insertar = $pdo->prepare('INSERT INTO detalles_diarios (cierre_id, dia_semana, efectivo, transferencia, gasto_monto, gasto_concepto) VALUES (?, ?, ?, ?, ?, ?)');
                $actualizar = $pdo->prepare('UPDATE detalles_diarios SET efectivo = ?, transferencia = ?, gasto_monto = ?, gasto_concepto = ? WHERE cierre_id = ? AND dia_semana = ?');
                foreach ($diasNuevos as $d => [$ef, $tr, $gm, $gc]) {
                    $fila = $filasPorDia[$d] ?? null;
                    if ($fila && $modo === 'diario' && $resolucion === 'sumar') {
                        $conceptos = array_values(array_unique(array_filter([trim((string)$fila['gasto_concepto']), $gc], 'strlen')));
                        $ef += (float)$fila['efectivo'];
                        $tr += (float)$fila['transferencia'];
                        $gm += (float)$fila['gasto_monto'];
                        $gc = mb_substr(implode(' / ', $conceptos), 0, 255);
                    }
                    $valores = [redondear($ef), redondear($tr), redondear($gm), $gc !== '' ? $gc : null];
                    if ($fila) {
                        $actualizar->execute(array_merge($valores, [$cierreId, $d]));
                    } else {
                        $insertar->execute(array_merge([$cierreId, $d], $valores));
                    }
                }

                $detalleMotivo = $modo === 'diario' ? DIAS_LBL[$diaCobro] . ' ' . date('d/m', strtotime($fecha)) . ' (' . $zona['nombre'] . ')' : 'Semana del ' . date('d/m', strtotime($lunes)) . ' (' . $zona['nombre'] . ')';
                auditar($pdo, $accion, 'cierre', $cierreId, $antes, snapshot_cierre($pdo, $cierreId), $detalleMotivo);

                $pdo->commit();
                flash_set([
                    'crear_cierre'      => '¡Datos guardados correctamente!',
                    'cargar_dia'        => '¡Día guardado correctamente!',
                    'reemplazar_dia'    => 'Listo: el día quedó con lo que cargaste ahora.',
                    'sumar_dia'         => 'Listo: lo que cargaste se sumó a lo que ya estaba.',
                    'reemplazar_semana' => 'Listo: la semana quedó con lo que cargaste ahora.',
                ][$accion] ?? '¡Datos guardados correctamente!');
                header('Location: cargar.php');
                exit;
            }
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // El detalle técnico va al log del servidor, no a la pantalla
            error_log('[cierres] cargar.php: ' . $e->getMessage());
            flash_set('No se pudieron guardar los datos. Revisá lo cargado y probá de nuevo; si sigue fallando, avisale al administrador.', 'error');
            header('Location: cargar.php');
            exit;
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errores[] = $e->getMessage();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[cierres] cargar.php: ' . $e->getMessage());
            flash_set('No se pudieron guardar los datos. Revisá lo cargado y probá de nuevo; si sigue fallando, avisale al administrador.', 'error');
            header('Location: cargar.php');
            exit;
        }
    }
}

$flash = flash_get() ?? ($notificacionPrecarga ? ['m' => $notificacionPrecarga, 't' => 'info'] : null);

// Valores a mostrar en el formulario: lo que se envió (si hubo errores o hay que confirmar) o los valores por defecto
$old = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : [];
$valor = static function (string $clave, string $porDefecto = '') use ($old, $valoresPrecargados): string {
    if (isset($old[$clave]) && is_string($old[$clave])) {
        return $old[$clave];
    }
    if (array_key_exists($clave, $valoresPrecargados)) {
        return (string)($valoresPrecargados[$clave] ?? '');
    }
    return $porDefecto;
};
$valorDia = static function (string $dia, string $campo) use ($old, $diasPrecargados): string {
    if (isset($old['data'][$dia][$campo]) && is_string($old['data'][$dia][$campo])) {
        return $old['data'][$dia][$campo];
    }
    return (string)($diasPrecargados[$dia][$campo] ?? '');
};
$zonaElegida = $valor('zona', $zonaSolicitud['nombre'] ?? ($zonas[0]['nombre'] ?? ''));
$pctPorDefecto = COMISION_DEFAULT;
foreach ($zonas as $z) {
    if ($z['nombre'] === $zonaElegida) {
        $pctPorDefecto = $z['porcentaje_comision'];
    }
}
$modoElegido = $valor('modo_carga', $modoSolicitud) === 'diario' ? 'diario' : 'semanal';
$fechaInicioFormulario = $valor('fecha_inicio', $fechaInicioFormulario);
$fechaCobroFormulario = $valor('fecha_cobro', $fechaCobroFormulario);
$versionFormulario = isset($old['version_cierre']) && is_string($old['version_cierre'])
    ? $old['version_cierre']
    : ($cierrePrecargado ? (string)$cierrePrecargado['version'] : '');
$idPrecargadoFormulario = isset($old['cierre_precargado_id']) && is_string($old['cierre_precargado_id'])
    ? $old['cierre_precargado_id']
    : (string)($cierrePrecargado['id'] ?? 0);
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cargar Cierre Semanal</title>
    <link rel="stylesheet" href="assets/css/skyline.css">
    <link rel="stylesheet" href="assets/css/imperio.css">
    <script src="assets/vendor/lucide-1.84.0.min.js"></script>
    <script src="assets/js/main.js" defer></script>
    <script>
        var DIAS_NOM = ['Lunes','Martes','Miércoles','Jueves','Viernes','Sábado'];
        var PCT_DEFECTO = <?= json_encode((float)COMISION_DEFAULT) ?>;

        function modoActual() { return document.querySelector('input[name="modo_carga"]:checked').value; }

        function toggleModo() {
            var diario = modoActual() === 'diario';
            var contenedorSemanal = document.getElementById('contenedor-semanal');
            var contenedorDiario  = document.getElementById('contenedor-diario');
            var bloqueSemana      = document.getElementById('bloque-semana');
            contenedorSemanal.style.display = diario ? 'none' : '';
            contenedorDiario.style.display  = diario ? '' : 'none';
            bloqueSemana.style.display      = diario ? 'none' : '';
            enableInputs(contenedorSemanal, !diario);
            enableInputs(contenedorDiario, diario);
            enableInputs(bloqueSemana, !diario);
            actualizarFechas();
            calcularTotales();
        }

        function enableInputs(container, enable) {
            container.querySelectorAll('input, select').forEach(function(i) { i.disabled = !enable; });
        }

        function fmtMoneda(v) {
            return new Intl.NumberFormat('es-AR', { style:'currency', currency:'ARS', minimumFractionDigits:0 }).format(v);
        }

        function calcularTotales() {
            var totalEf = 0, totalTr = 0, totalGasto = 0;
            document.querySelectorAll('.calculable:not(:disabled)').forEach(function(input) {
                var val = parseFloat(input.value) || 0;
                if (input.name.indexOf('[efectivo]') !== -1      || input.name === 'dia_efectivo')     totalEf    += val;
                if (input.name.indexOf('[transferencia]') !== -1 || input.name === 'dia_transferencia') totalTr    += val;
                if (input.name.indexOf('[gasto_monto]') !== -1   || input.name === 'dia_gasto_monto')   totalGasto += val;
            });
            var saldo = parseFloat(document.querySelector('input[name="saldo_favor"]').value) || 0;
            var desc  = parseFloat(document.querySelector('input[name="descuento_creditos"]').value) || 0;
            var set = function(id, txt) { var el = document.getElementById(id); if (el) el.innerText = txt; };
            set('t_efectivo', fmtMoneda(totalEf));
            set('t_transf',   fmtMoneda(totalTr));
            set('t_total',    fmtMoneda(totalEf + totalTr));
            var pctEl = document.getElementById('porcentaje_comision');
            var pct = pctEl && pctEl.value !== '' ? (parseFloat(pctEl.value) || 0) : PCT_DEFECTO;
            set('r_pct',      String(pct).replace('.', ','));
            set('t_comision', fmtMoneda((totalEf + totalTr) * pct / 100));
            set('t_gastos',   fmtMoneda(totalGasto));
            set('t_saldo',    fmtMoneda(saldo));
            set('t_desc',     fmtMoneda(desc));
        }

        // ── Fechas: el servidor lleva cualquier fecha al lunes de su semana; acá solo se muestra lo mismo ──
        function leerFecha(nombre) {
            var el = document.querySelector('input[name="' + nombre + '"]');
            if (!el || !el.value) return null;
            var p = el.value.split('-');
            return new Date(parseInt(p[0]), parseInt(p[1]) - 1, parseInt(p[2]));
        }
        function lunesDe(d) { var r = new Date(d.getFullYear(), d.getMonth(), d.getDate()); r.setDate(r.getDate() - ((r.getDay() + 6) % 7)); return r; }
        function sumarDias(d, n) { var r = new Date(d); r.setDate(d.getDate() + n); return r; }
        function dm(d)  { return String(d.getDate()).padStart(2,'0') + '/' + String(d.getMonth()+1).padStart(2,'0'); }
        function dmy(d) { return dm(d) + '/' + d.getFullYear(); }
        function iso(d) { return d.getFullYear() + '-' + String(d.getMonth()+1).padStart(2,'0') + '-' + String(d.getDate()).padStart(2,'0'); }

        function actualizarFechas() {
            var diario = modoActual() === 'diario';
            var base = leerFecha(diario ? 'fecha_cobro' : 'fecha_inicio');
            var lunes = base ? lunesDe(base) : null;

            document.querySelectorAll('[data-dia-idx]').forEach(function(el) {
                el.innerText = lunes ? dm(sumarDias(lunes, parseInt(el.getAttribute('data-dia-idx')))) : '';
            });
            var tag = document.getElementById('semana-label');
            if (tag) tag.innerText = lunes ? 'Semana del ' + dm(lunes) + ' al ' + dmy(sumarDias(lunes, 5)) : '';

            // Día por día: marca el círculo del día de la fecha elegida y avisa si es domingo
            var info = document.getElementById('fecha-dia-info');
            var idx = base ? (base.getDay() + 6) % 7 : -1;   // 0 = lunes … 6 = domingo
            document.querySelectorAll('input[name="dia_ayuda"]').forEach(function(r) { r.checked = (parseInt(r.value) === idx); });
            if (!base)          info.innerHTML = '';
            else if (idx === 6) info.innerHTML = '<strong>Los domingos no se cobra.</strong> Elegí una fecha de lunes a sábado.';
            else                info.innerHTML = 'Se carga el <strong>' + DIAS_NOM[idx] + ' ' + dmy(base) + '</strong>';
        }

        function actualizarZona() {
            var z = document.querySelector('input[name="zona"]:checked');
            var el = document.getElementById('r_zona');
            if (el && z) el.innerText = z.value;
            // Propone el % de comisión de la zona, salvo que ya lo hayan tocado a mano
            var pctEl = document.getElementById('porcentaje_comision');
            if (z && pctEl && pctEl.dataset.editado !== '1' && z.dataset.pct) {
                pctEl.value = z.dataset.pct;
                calcularTotales();
            }
        }

        function precargarCierreExistente() {
            var modo = modoActual();
            var zona = document.querySelector('input[name="zona"]:checked');
            var fecha = document.querySelector('input[name="' + (modo === 'diario' ? 'fecha_cobro' : 'fecha_inicio') + '"]');
            if (!zona || !fecha || !fecha.value) return;

            var campos = document.querySelectorAll(
                'input[name^="data["], input[name^="dia_"], input[name="saldo_favor"], input[name="saldo_concepto"], input[name="descuento_creditos"], input[name="descuento_creditos_concepto"]'
            );
            var hayDatos = Array.prototype.some.call(campos, function(campo) { return campo.value.trim() !== ''; });
            if (hayDatos && !window.confirm('Se recargarán los datos guardados y se perderán los cambios que todavía no guardaste. ¿Continuar?')) {
                return;
            }

            var parametros = new URLSearchParams({
                precargar: '1',
                zona: zona.value,
                modo_carga: modo
            });
            parametros.set(modo === 'diario' ? 'fecha_cobro' : 'fecha_inicio', fecha.value);
            window.location.href = 'cargar.php?' + parametros.toString();
        }

        window.onload = function() {
            toggleModo();
            actualizarZona();
            document.querySelector('input[name="fecha_inicio"]').addEventListener('change', actualizarFechas);
            document.querySelector('input[name="fecha_cobro"]').addEventListener('change', actualizarFechas);
            document.querySelectorAll('input[name="zona"]').forEach(function(r) { r.addEventListener('change', actualizarZona); });
            document.getElementById('porcentaje_comision').addEventListener('input', function() { this.dataset.editado = '1'; });
            // Los círculos de días eligen la fecha dentro de la semana de la fecha actual
            document.querySelectorAll('input[name="dia_ayuda"]').forEach(function(r) {
                r.addEventListener('change', function() {
                    var campo = document.querySelector('input[name="fecha_cobro"]');
                    var base = leerFecha('fecha_cobro') || new Date();
                    campo.value = iso(sumarDias(lunesDe(base), parseInt(r.value)));
                    actualizarFechas();
                });
            });
            if (typeof lucide !== 'undefined') lucide.createIcons();
        };
    </script>
</head>
<body>

    <?php include __DIR__ . '/includes/header.php'; ?>

    <main class="imp-main">
        <?= toast_container($flash['m'] ?? null, $flash['t'] ?? 'success') ?>

        <div class="imp-page">
            <!-- Encabezado -->
            <div class="imp-page-head">
                <span class="imp-kicker">Cobranzas</span>
                <h1>Carga de cobranzas</h1>
                <p>Registrá los montos cobrados por zona y semana.</p>
            </div>

            <?php if ($errores): ?>
                <div class="imp-errores" role="alert">
                    <strong>No se guardó nada. Revisá estos datos:</strong>
                    <ul><?php foreach (array_slice($errores, 0, 8) as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
                    <?php if (count($errores) > 8): ?><li>…y <?= count($errores) - 8 ?> más.</li><?php endif; ?></ul>
                </div>
            <?php endif; ?>

            <form method="POST" class="imp-layout" data-no-loading>
                <?= csrf_field() ?>
                <?= form_token() ?>
                <input type="hidden" name="cierre_precargado_id" value="<?= e($idPrecargadoFormulario) ?>">
                <input type="hidden" name="version_cierre" value="<?= e($versionFormulario) ?>">

                <?php if ($conflicto && $conflicto['tipo'] === 'dia'): ?>
                    <?php $f = $conflicto['fila']; $n = $conflicto['nuevo']; ?>
                    <div class="dialog-backdrop" role="dialog" aria-modal="true" aria-labelledby="conflicto-titulo">
                        <div class="dialog">
                            <span class="imp-dialog-icon"><i data-lucide="triangle-alert" style="width:22px; height:22px;"></i></span>
                            <div class="dialog-title" id="conflicto-titulo">Ese día ya tiene datos</div>
                            <div class="dialog-body">
                                <p>El <strong><?= e(DIAS_LBL[$diaCobro] . ' ' . date('d/m/Y', strtotime($fecha))) ?></strong> de <strong><?= e($zona['nombre']) ?></strong> ya tiene cargado:</p>
                                <p class="imp-conflicto-monto">Efectivo <?= formatCurrency($f['efectivo']) ?> · Transferencia <?= formatCurrency($f['transferencia']) ?> · Gastos <?= formatCurrency($f['gasto_monto']) ?></p>
                                <p>Lo que estás cargando ahora:</p>
                                <p class="imp-conflicto-monto">Efectivo <?= formatCurrency($n[0]) ?> · Transferencia <?= formatCurrency($n[1]) ?> · Gastos <?= formatCurrency($n[2]) ?></p>
                                <p><strong>Reemplazar</strong> deja el día solo con lo nuevo. <strong>Sumar</strong> lo agrega a lo que ya estaba (por ejemplo, un segundo cobro del mismo día).</p>
                            </div>
                            <div class="dialog-actions">
                                <a href="cargar.php" class="btn btn-secondary" style="min-height:44px;">Cancelar</a>
                                <button type="submit" name="resolucion" value="reemplazar" class="btn btn-danger" style="min-height:44px;">Reemplazar</button>
                                <button type="submit" name="resolucion" value="sumar" class="btn btn-primary" style="min-height:44px;">Sumar</button>
                            </div>
                        </div>
                    </div>
                <?php elseif ($conflicto && $conflicto['tipo'] === 'semana'): ?>
                    <div class="dialog-backdrop" role="dialog" aria-modal="true" aria-labelledby="conflicto-titulo">
                        <div class="dialog">
                            <span class="imp-dialog-icon"><i data-lucide="triangle-alert" style="width:22px; height:22px;"></i></span>
                            <div class="dialog-title" id="conflicto-titulo">Esa semana ya tiene datos</div>
                            <div class="dialog-body">
                                <p><strong><?= e($zona['nombre']) ?></strong> ya tiene cargados <strong><?= (int)$conflicto['dias'] ?> día(s)</strong> en la semana del <?= e(date('d/m/Y', strtotime($lunes))) ?>, por un total de <strong><?= formatCurrency($conflicto['bruto']) ?></strong>.</p>
                                <p>Si seguís, <strong>todos los días</strong> quedan con lo que cargaste ahora y lo anterior se pierde. Para agregar un cobro suelto, usá <em>Día por día</em>.</p>
                            </div>
                            <div class="dialog-actions">
                                <a href="cargar.php" class="btn btn-secondary" style="min-height:44px;">Cancelar</a>
                                <button type="submit" name="resolucion" value="reemplazar_semana" class="btn btn-danger" style="min-height:44px;">Reemplazar la semana</button>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="imp-col">

                    <!-- Configuración: zona, fecha y modo -->
                    <section class="imp-section">
                        <div style="display:flex; flex-direction:column; gap:10px;">
                            <span class="imp-label">Zona de cobranza</span>
                            <?php if (!$zonas): ?>
                                <p class="text-muted">No hay zonas activas. Pedile a un administrador que agregue alguna en Catálogos.</p>
                            <?php endif; ?>
                            <div class="imp-chips">
                                <?php foreach($zonas as $z): ?>
                                    <label class="imp-chip">
                                        <input type="radio" name="zona" value="<?= e($z['nombre']) ?>" data-pct="<?= e((string)$z['porcentaje_comision']) ?>" required <?= $z['nombre'] === $zonaElegida ? 'checked' : '' ?>>
                                        <span><?= e($z['nombre']) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <div class="imp-row">
                            <div class="field" style="flex:0 1 240px;" id="bloque-semana">
                                <label for="fecha_inicio">Semana (elegí un día de esa semana)</label>
                                <input type="date" id="fecha_inicio" name="fecha_inicio" required class="input on-light"
                                       min="<?= FECHA_MINIMA_CARGA ?>" max="<?= $hoy ?>"
                                       value="<?= e($valor('fecha_inicio', $fechaInicioFormulario)) ?>">
                            </div>
                            <button type="button" class="btn btn-secondary" style="margin-top:18px;" onclick="precargarCierreExistente()">Precargar cierre existente</button>
                            <div class="field" style="flex:0 1 150px;">
                                <label for="porcentaje_comision" class="imp-label-strong">% de cobranza</label>
                                <div class="imp-money sage"><i>%</i>
                                    <input type="number" id="porcentaje_comision" name="porcentaje_comision" step="0.01" min="0" max="100"
                                           inputmode="decimal" class="input" value="<?= e($valor('porcentaje_comision', (string)$pctPorDefecto)) ?>"
                                           <?= isset($old['porcentaje_comision']) || $cierrePrecargado ? 'data-editado="1"' : '' ?> oninput="calcularTotales()">
                                </div>
                            </div>
                            <span class="tag tag-accent-2 imp-tag-semana" id="semana-label"></span>

                            <?php if ($cierrePrecargado): ?>
                                <span class="tag tag-accent-2">Cierre precargado · versión <?= (int)$cierrePrecargado['version'] ?></span>
                            <?php endif; ?>
                            <div class="seg" style="margin-left:auto;">
                                <label class="seg-opt">
                                    <input type="radio" name="modo_carga" id="modo_semanal" value="semanal" <?= $modoElegido === 'semanal' ? 'checked' : '' ?> onchange="toggleModo()">Semana completa
                                </label>
                                <label class="seg-opt">
                                    <input type="radio" name="modo_carga" id="modo_diario" value="diario" <?= $modoElegido === 'diario' ? 'checked' : '' ?> onchange="toggleModo()">Día por día
                                </label>
                            </div>
                        </div>
                    </section>

                    <!-- ═══ MODO SEMANAL ═══ -->
                    <section id="contenedor-semanal" class="imp-days">
                        <div class="imp-days-head">
                            <span>Día</span><span>Efectivo</span><span>Transferencia</span><span class="gasto">Gasto</span><span>Concepto gasto</span>
                        </div>
                        <?php foreach(DIAS as $i => $dia): ?>
                        <div class="imp-day">
                            <div class="imp-day-id">
                                <span class="imp-day-badge"><?= DIAS_CORTO[$dia] ?></span>
                                <div>
                                    <strong><?= DIAS_LBL[$dia] ?></strong>
                                    <small data-dia-idx="<?= $i ?>"></small>
                                </div>
                            </div>
                            <div>
                                <span class="mlabel">Efectivo</span>
                                <div class="imp-money"><i>$</i>
                                    <input type="number" step="0.01" min="0" inputmode="decimal"
                                           name="data[<?= $dia ?>][efectivo]" value="<?= e($valorDia($dia, 'efectivo')) ?>"
                                           class="input on-bg calculable"
                                           oninput="calcularTotales()" placeholder="0">
                                </div>
                            </div>
                            <div>
                                <span class="mlabel">Transferencia</span>
                                <div class="imp-money"><i>$</i>
                                    <input type="number" step="0.01" min="0" inputmode="decimal"
                                           name="data[<?= $dia ?>][transferencia]" value="<?= e($valorDia($dia, 'transferencia')) ?>"
                                           class="input on-bg calculable"
                                           oninput="calcularTotales()" placeholder="0">
                                </div>
                            </div>
                            <div>
                                <span class="mlabel">Gasto</span>
                                <div class="imp-money gasto"><i>$</i>
                                    <input type="number" step="0.01" min="0" inputmode="decimal"
                                           name="data[<?= $dia ?>][gasto_monto]" value="<?= e($valorDia($dia, 'gasto_monto')) ?>"
                                           class="input calculable"
                                           oninput="calcularTotales()" placeholder="0">
                                </div>
                            </div>
                            <div class="imp-concepto">
                                <span class="mlabel">Concepto gasto</span>
                                <input type="text" name="data[<?= $dia ?>][gasto_concepto]" maxlength="255" value="<?= e($valorDia($dia, 'gasto_concepto')) ?>"
                                       class="input on-bg" placeholder="Detalle…">
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </section>

                    <!-- ═══ MODO DIARIO ═══ -->
                    <section id="contenedor-diario" class="imp-section light" style="display:none;">
                        <div style="display:flex; flex-direction:column; gap:10px;">
                            <div class="field" style="max-width:260px;">
                                <label for="fecha_cobro">Fecha del cobro</label>
                                <input type="date" id="fecha_cobro" name="fecha_cobro" required class="input"
                                       min="<?= FECHA_MINIMA_CARGA ?>" max="<?= $hoy ?>"
                                       value="<?= e($valor('fecha_cobro', $fechaCobroFormulario)) ?>">
                            </div>
                            <span class="imp-label">…o tocá el día de esa semana</span>
                            <div class="imp-daypick">
                                <?php foreach(DIAS as $i => $dia): ?>
                                    <label>
                                        <input type="radio" name="dia_ayuda" value="<?= $i ?>">
                                        <span><b><?= DIAS_CORTO[$dia] ?></b><small data-dia-idx="<?= $i ?>"></small></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <div id="fecha-dia-info" class="imp-fechapago"></div>
                        </div>

                        <div class="imp-grid-fit">
                            <div class="field">
                                <label>Monto efectivo</label>
                                <input type="number" step="0.01" min="0" name="dia_efectivo" value="<?= e($valor('dia_efectivo')) ?>" class="input calculable"
                                       oninput="calcularTotales()" placeholder="0.00">
                            </div>
                            <div class="field">
                                <label>Monto transferencia</label>
                                <input type="number" step="0.01" min="0" name="dia_transferencia" value="<?= e($valor('dia_transferencia')) ?>" class="input calculable"
                                       oninput="calcularTotales()" placeholder="0.00">
                            </div>
                            <div class="field">
                                <label>Gasto (monto)</label>
                                <input type="number" step="0.01" min="0" name="dia_gasto_monto" value="<?= e($valor('dia_gasto_monto')) ?>" class="input gasto calculable"
                                       oninput="calcularTotales()" placeholder="0.00">
                            </div>
                            <div class="field">
                                <label>Concepto gasto</label>
                                <input type="text" name="dia_gasto_concepto" maxlength="255" value="<?= e($valor('dia_gasto_concepto')) ?>" class="input" placeholder="Ej. Nafta">
                            </div>
                        </div>
                    </section>

                    <!-- ═══ AJUSTES FINALES ═══ -->
                    <div class="imp-h3">
                        <h3>Ajustes finales</h3><small>Opcional</small>
                    </div>

                    <div class="imp-adjust-grid">
                        <!-- Saldo a favor -->
                        <div class="imp-adjust plus">
                            <div class="imp-adjust-title"><span class="imp-adjust-sign">+</span> Saldo a favor</div>
                            <div class="field">
                                <label>Monto</label>
                                <input type="number" step="0.01" min="0" name="saldo_favor" value="<?= e($valor('saldo_favor')) ?>" class="input on-light"
                                       oninput="calcularTotales()" placeholder="0.00">
                            </div>
                            <div class="field">
                                <label>Concepto</label>
                                <input type="text" name="saldo_concepto" maxlength="255" value="<?= e($valor('saldo_concepto')) ?>" class="input on-light"
                                       placeholder="Ej. Bono por objetivos">
                            </div>
                        </div>

                        <!-- Descuento créditos -->
                        <div class="imp-adjust minus">
                            <div class="imp-adjust-title"><span class="imp-adjust-sign">−</span> Descuento créditos</div>
                            <div class="field">
                                <label>Monto</label>
                                <input type="number" step="0.01" min="0" name="descuento_creditos" value="<?= e($valor('descuento_creditos')) ?>" class="input on-light"
                                       oninput="calcularTotales()" placeholder="0.00">
                            </div>
                            <div class="field">
                                <label>Concepto</label>
                                <input type="text" name="descuento_creditos_concepto" maxlength="255" value="<?= e($valor('descuento_creditos_concepto')) ?>" class="input on-light"
                                       placeholder="Ej. Cuota 1/3 Préstamo">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ═══ PANEL RESUMEN ═══ -->
                <aside class="imp-summary">
                    <span class="imp-kicker">Resumen · <span id="r_zona"><?= e($zonaElegida) ?></span></span>
                    <div class="imp-summary-total">
                        <small>Total cobrado</small>
                        <span class="imp-money-big" id="t_total">$ 0</span>
                    </div>
                    <div class="imp-summary-rows">
                        <div><span>Efectivo</span><strong class="imp-num" id="t_efectivo">$ 0</strong></div>
                        <div><span>Transferencia</span><strong class="imp-num" id="t_transf">$ 0</strong></div>
                        <div class="good"><span>Comisión (<span id="r_pct">6</span>%)</span><strong class="imp-num" id="t_comision">$ 0</strong></div>
                        <div class="warn"><span>Gastos</span><strong class="imp-num" id="t_gastos">$ 0</strong></div>
                        <hr>
                        <div class="good"><span>Saldo a favor (+)</span><strong class="imp-num" id="t_saldo">$ 0</strong></div>
                        <div class="warn"><span>Descuento créditos (−)</span><strong class="imp-num" id="t_desc">$ 0</strong></div>
                    </div>
                    <button type="submit" class="btn btn-primary">
                        <i data-lucide="save" style="width:18px; height:18px;"></i> Guardar datos
                    </button>
                </aside>
            </form>
        </div>
    </main>
</body>
</html>
