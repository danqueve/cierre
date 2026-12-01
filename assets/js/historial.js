/**
 * historial.js - Historial en calendario (includes/historial_cal.php): panel de detalle, búsqueda y anulación.
 * Los datos de cada cierre llegan en un bloque <script type="application/json" id="datos-historial">:
 * es un dato (no se ejecuta), así que la política de contenido no necesita permitir scripts en línea.
 * Todo el texto se arma con textContent, nunca con innerHTML.
 */
var ITEMS = {};
try {
    ITEMS = JSON.parse(document.getElementById('datos-historial').textContent) || {};
} catch (e) {
    console.error('No se pudieron leer los datos del historial.');   // el calendario se ve igual; solo falla el panel de detalle
}
var seleccionado = null;

function fila(clase, k, v) {
    var d = document.createElement('div');
    if (clase) d.className = clase;
    var a = document.createElement('span'); a.textContent = k;
    var b = document.createElement('strong'); b.textContent = v;
    d.appendChild(a); d.appendChild(b);
    return d;
}

function seleccionar(id) {
    var it = ITEMS[id];
    if (!it) return;
    seleccionado = id;
    document.querySelectorAll('[data-id]').forEach(function(el) { el.classList.toggle('active', el.getAttribute('data-id') == id); });
    document.querySelectorAll('[data-week]').forEach(function(el) {
        el.classList.toggle('sel', !!el.querySelector('[data-id="' + id + '"]'));
    });
    document.getElementById('selNone').hidden = true;
    document.getElementById('selHas').hidden = false;
    document.getElementById('selKicker').textContent = it.kicker;
    document.getElementById('selNombre').textContent = it.nombre;
    document.getElementById('selSemana').textContent = 'Semana del ' + it.semana;
    document.getElementById('selTotal').textContent = it.total;
    var dias = document.getElementById('selDias'); dias.textContent = '';
    it.dias.forEach(function(d) { dias.appendChild(fila('', d[0], d[1])); });
    var lin = document.getElementById('selLineas'); lin.textContent = '';
    it.lineas.forEach(function(l) { lin.appendChild(fila('', l[0], l[1])); });
    var ver = document.getElementById('selVer'); ver.href = it.ver; ver.textContent = it.verLbl;
    var ed = document.getElementById('selEditar'); ed.hidden = !it.editar; if (it.editar) ed.href = it.editar;
    var del = document.getElementById('selEliminar'); del.hidden = !it.puedeEliminar;
}

document.addEventListener('click', function(e) {
    var b = e.target.closest('[data-id]');
    if (b) seleccionar(b.getAttribute('data-id'));
});

document.getElementById('selEliminar').addEventListener('click', function() {
    if (seleccionado && ITEMS[seleccionado].puedeEliminar) openModal(seleccionado);
});

// --- Búsqueda en vivo (atenúa los cierres que no coinciden) ---
function filterItems() {
    var q = document.getElementById('searchInput').value.toLowerCase().trim();
    var n = 0;
    document.querySelectorAll('[data-search]').forEach(function(el) {
        var ok = !q || el.getAttribute('data-search').indexOf(q) !== -1;
        el.classList.toggle('dim', !ok);
        if (ok) n++;
    });
    document.getElementById('search-count').textContent = q ? n + (n === 1 ? ' resultado' : ' resultados') : '';
}
document.getElementById('searchInput').addEventListener('input', filterItems);

// --- Modal de confirmación ---
function openModal(id) {
    document.getElementById('deleteId').value = id;
    document.getElementById('deleteVersion').value = ITEMS[id].version;
    document.getElementById('deleteModal').hidden = false;
    document.body.style.overflow = 'hidden';
}
function closeModal() {
    document.getElementById('deleteModal').hidden = true;
    document.body.style.overflow = '';
}
document.getElementById('deleteCancel').addEventListener('click', closeModal);
document.getElementById('deleteModal').addEventListener('click', function(e) { if (e.target === this) closeModal(); });
document.addEventListener('keydown', function(e) { if (e.key === 'Escape') closeModal(); });
