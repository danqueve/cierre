/**
 * cargar_horas.js - Carga de jornales (cargar_horas.php): horas y total en vivo, repetir el lunes y fechas.
 * Es solo la vista previa: el servidor valida y recalcula todo al guardar.
 */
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
function dm(d) { return String(d.getDate()).padStart(2, '0') + '/' + String(d.getMonth() + 1).padStart(2, '0'); }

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

// Cualquier campo que se escribe vuelve a calcular las horas (antes lo hacía un oninput en cada campo)
document.addEventListener('input', function(e) {
    if (e.target instanceof HTMLInputElement) calcularHoras();
});

window.addEventListener('load', function() {
    actualizarFechas();
    actualizarEmpleado();
    calcularHoras();
    const repetir = document.getElementById('btn-repetir-lunes');
    if (repetir) repetir.addEventListener('click', repetirLunes);
    document.querySelector('input[name="fecha_inicio"]').addEventListener('change', actualizarFechas);
    document.querySelectorAll('input[name="zona"]').forEach(r => r.addEventListener('change', actualizarEmpleado));
});
