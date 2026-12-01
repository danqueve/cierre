/**
 * cargar.js - Carga de cobranzas (cargar.php): totales en vivo, modo semanal o diario, fechas y precarga.
 * Es solo la vista previa: el servidor valida y recalcula todo al guardar.
 * El porcentaje de comisión por defecto llega como data-pct-defecto en <body> (sin JavaScript en línea).
 */
var DIAS_NOM = ['Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];
var PCT_DEFECTO = parseFloat(document.body.getAttribute('data-pct-defecto'));
if (isNaN(PCT_DEFECTO)) PCT_DEFECTO = 6;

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
    return new Intl.NumberFormat('es-AR', { style: 'currency', currency: 'ARS', minimumFractionDigits: 0 }).format(v);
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
function dm(d)  { return String(d.getDate()).padStart(2, '0') + '/' + String(d.getMonth() + 1).padStart(2, '0'); }
function dmy(d) { return dm(d) + '/' + d.getFullYear(); }
function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }

// Aviso con una parte en negrita, armado con nodos de texto (nunca con innerHTML)
function escribirAviso(el, antes, negrita, despues) {
    el.textContent = '';
    if (antes) el.appendChild(document.createTextNode(antes));
    var fuerte = document.createElement('strong');
    fuerte.textContent = negrita;
    el.appendChild(fuerte);
    if (despues) el.appendChild(document.createTextNode(despues));
}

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
    if (!base)          info.textContent = '';
    else if (idx === 6) escribirAviso(info, '', 'Los domingos no se cobra.', ' Elegí una fecha de lunes a sábado.');
    else                escribirAviso(info, 'Se carga el ', DIAS_NOM[idx] + ' ' + dmy(base), '');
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

// Cualquier campo que se escribe vuelve a calcular los totales (antes lo hacía un oninput en cada campo)
document.addEventListener('input', function(e) {
    if (e.target instanceof HTMLInputElement) calcularTotales();
});

window.addEventListener('load', function() {
    toggleModo();
    actualizarZona();
    document.querySelectorAll('input[name="modo_carga"]').forEach(function(r) { r.addEventListener('change', toggleModo); });
    var precargar = document.getElementById('btn-precargar');
    if (precargar) precargar.addEventListener('click', precargarCierreExistente);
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
});
