/* Kiosco de fichaje — Imperio Cierres
 * - Valida el PIN contra una copia local de los empleados (sirve sin internet).
 * - Cada marca se guarda primero en la tablet (cola) y después se envía al servidor, que la verifica de nuevo.
 * - El servidor ignora reintentos (uuid) y dobles toques (< 2 minutos).
 * - El primer toque del día es la ENTRADA y los siguientes son SALIDA (vale el último). El domingo no se ficha.
 */
(function () {
  'use strict';

  var API = '../api/';
  var TZ = 'America/Argentina/Buenos_Aires';
  var K = { token: 'asist_token', cola: 'asist_cola', cache: 'asist_cache', rechazadas: 'asist_rechazadas' };
  var MS_CONFIRMACION = 4500;
  var MAX_FALLOS = 5;                              // PIN equivocados seguidos antes de frenar el teclado
  var MS_BLOQUEO = 30 * 1000;
  var MS_RECHAZADAS = 48 * 3600 * 1000;            // cuánto tiempo se muestra el aviso de una marca rechazada
  var MOTIVOS = {
    pin_incorrecto: 'el PIN ya no coincide',
    empleado_inactivo: 'el empleado está dado de baja',
    empleado_inexistente: 'el empleado no existe',
    domingo: 'es domingo',
    marca_muy_vieja: 'tiene más de 31 días',
    datos_invalidos: 'datos inválidos',
    json_invalido: 'datos inválidos'
  };

  var estado = null;         // copia de api/estado.php
  var offset = 0;            // diferencia reloj servidor - reloj tablet
  var pin = '';
  var enLinea = false;
  var sincronizando = false;
  var ocupado = false;
  var timerVolver = null;
  var fallos = 0;
  var bloqueadoHasta = 0;

  var $ = function (id) { return document.getElementById(id); };

  // ---------- almacenamiento local ----------
  function leer(k, d) { try { var v = localStorage.getItem(k); return v ? JSON.parse(v) : d; } catch (e) { return d; } }
  function guardar(k, v) { try { localStorage.setItem(k, JSON.stringify(v)); return true; } catch (e) { return false; } }
  function token() { try { return localStorage.getItem(K.token) || ''; } catch (e) { return ''; } }

  // ---------- activación ----------
  // El enlace de activación lleva el token después de "#": el navegador no lo manda al servidor, así no queda en sus registros.
  (function activarDesdeUrl() {
    var m = location.hash.match(/[#&]activar=([a-f0-9]{48})/);
    if (m) {
      try { localStorage.setItem(K.token, m[1]); } catch (e) {}
      history.replaceState(null, '', location.pathname + location.search);
    }
  })();

  // Si el enlace se pega con la tablet ya abierta, el navegador solo cambia lo que va después de "#" y no recarga
  window.addEventListener('hashchange', function () {
    if (/[#&]activar=[a-f0-9]{48}/.test(location.hash)) location.reload();
  });

  function mostrar(vista) {
    ['vista-principal', 'vista-ok', 'vista-activar'].forEach(function (id) {
      $(id).classList.toggle('oculto', id !== vista);
    });
  }

  // ---------- hora ----------
  function ahora() { return Math.round(Date.now() + offset); }
  var fmtHora = new Intl.DateTimeFormat('es-AR', { timeZone: TZ, hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });
  var fmtFecha = new Intl.DateTimeFormat('es-AR', { timeZone: TZ, weekday: 'long', day: 'numeric', month: 'long' });
  var fmtISO = new Intl.DateTimeFormat('en-CA', { timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit' });

  function partesHora(ms) {
    var p = {};
    fmtHora.formatToParts(new Date(ms)).forEach(function (x) { p[x.type] = x.value; });
    if (p.hour === '24') p.hour = '00';
    return p;
  }
  function horaCorta(ms) { var p = partesHora(ms); return p.hour + ':' + p.minute; }
  function fechaISO(ms) { return fmtISO.format(new Date(ms)); }
  function diaSemana(ms) { return new Date(fechaISO(ms) + 'T12:00:00Z').getUTCDay() || 7; }   // 1 = lunes … 7 = domingo

  function config() { return (estado && estado.config) || {}; }
  function pinLargo() { return config().pin_largo || 5; }
  function separacionMs() { return (config().separacion_min || 2) * 60 * 1000; }
  function diaLaboral(ms) { return (config().dias_laborales || [1, 2, 3, 4, 5, 6]).indexOf(diaSemana(ms)) !== -1; }

  function tic() {
    var t = ahora();
    var p = partesHora(t);
    $('reloj').firstChild.nodeValue = p.hour + ':' + p.minute;
    $('seg').textContent = ':' + p.second;
    var f = fmtFecha.format(new Date(t));
    $('fecha').textContent = f.charAt(0).toUpperCase() + f.slice(1);
    pintarDia(t);
  }

  function pintarDia(t) {
    var laboral = diaLaboral(t);
    $('aviso-dia').classList.toggle('oculto', laboral);
    $('teclado').classList.toggle('apagado', !laboral);
  }

  // ---------- estado del servidor ----------
  function aplicarEstado(e) {
    estado = e;
    // Si la copia es de otro día, las marcas de "hoy" ya no valen
    if (estado.fecha !== fechaISO(ahora())) estado.marcas_hoy = {};
    armarPuntos();
  }

  function refrescar() {
    var t0 = Date.now();
    return pedir('GET', 'estado.php').then(function (r) {
      var rtt = Date.now() - t0;
      offset = r.ahora_ms + rtt / 2 - Date.now();
      r.offset = offset;
      aplicarEstado(r);
      guardar(K.cache, r);
      ponerEnLinea(true);
    }).catch(function (err) {
      if (err && err.status === 401) return noActivada();
      ponerEnLinea(false);
    });
  }

  function pedir(metodo, ruta, cuerpo) {
    var ctrl = window.AbortController ? new AbortController() : null;
    var to = setTimeout(function () { if (ctrl) ctrl.abort(); }, 12000);
    return fetch(API + ruta, {
      method: metodo,
      headers: { 'X-Device-Token': token(), 'Content-Type': 'application/json' },
      body: cuerpo ? JSON.stringify(cuerpo) : undefined,
      cache: 'no-store',
      signal: ctrl ? ctrl.signal : undefined
    }).then(function (res) {
      clearTimeout(to);
      return res.json().catch(function () { return {}; }).then(function (j) {
        if (!res.ok) { var e = new Error(j.error || 'http'); e.status = res.status; e.body = j; throw e; }
        return j;
      });
    }, function (err) { clearTimeout(to); throw err; });
  }

  function noActivada() {
    try { localStorage.removeItem(K.token); } catch (e) {}
    mostrar('vista-activar');
  }

  function ponerEnLinea(v) {
    enLinea = v;
    pintarEstado();
  }

  function pintarEstado() {
    var pend = leer(K.cola, []).length;
    var el = $('estado');
    el.classList.toggle('en-linea', enLinea);
    el.classList.toggle('sin-red', !enLinea);
    var txt = enLinea ? 'En línea' : 'Sin conexión — las marcas se guardan en la tablet';
    if (pend) txt += ' · ' + pend + (pend === 1 ? ' marca pendiente' : ' marcas pendientes');
    $('estado-txt').textContent = txt;
    pintarRechazadas();
  }

  // ---------- marcas rechazadas por el servidor ----------
  function rechazadasVigentes() {
    var limite = Date.now() - MS_RECHAZADAS;
    var lista = leer(K.rechazadas, []).filter(function (x) { return x.en > limite; });
    return lista;
  }

  function pintarRechazadas() {
    var caja = $('rechazadas');
    var lista = rechazadasVigentes();
    while (caja.firstChild) caja.removeChild(caja.firstChild);
    caja.classList.toggle('oculto', !lista.length);
    if (!lista.length) return;
    var titulo = document.createElement('b');
    titulo.textContent = lista.length === 1 ? 'Una marca no se pudo registrar. Avisá al administrador:' : lista.length + ' marcas no se pudieron registrar. Avisá al administrador:';
    caja.appendChild(titulo);
    lista.slice(-4).forEach(function (x) {
      var linea = document.createElement('div');
      linea.textContent = x.nombre + ' · ' + x.fecha.slice(8, 10) + '/' + x.fecha.slice(5, 7) + ' ' + x.hora + ' (' + x.motivo + ')';
      caja.appendChild(linea);
    });
  }

  function descartar(item, codigo) {
    quitarDeCola(item.uuid);
    var lista = rechazadasVigentes();
    lista.push({
      nombre: item.nombre || 'Empleado ' + item.empleado_id,
      fecha: fechaISO(item.momento_ms),
      hora: horaCorta(item.momento_ms),
      motivo: MOTIVOS[codigo] || 'la rechazó el servidor',
      en: Date.now()
    });
    guardar(K.rechazadas, lista);
    pintarEstado();
  }

  // ---------- cola de marcas ----------
  function esRechazoDefinitivo(err) {
    // 4xx salvo "no autorizada" (la tablet se desactiva) y los que se resuelven reintentando
    return err && err.status >= 400 && err.status < 500 && err.status !== 401 && err.status !== 408 && err.status !== 429;
  }

  function sincronizar() {
    if (sincronizando) return;
    var cola = leer(K.cola, []);
    if (!cola.length) { pintarEstado(); return; }
    sincronizando = true;
    var item = cola[0];
    pedir('POST', 'fichar.php', item).then(function (r) {
      // Hasta el próximo refresco, la marca enviada sigue contando para saber si toca entrada o salida
      if (!r.repetida && estado && fechaISO(item.momento_ms) === estado.fecha) {
        estado.marcas_hoy = estado.marcas_hoy || {};
        (estado.marcas_hoy[item.empleado_id] = estado.marcas_hoy[item.empleado_id] || []).push(item.momento_ms);
      }
      quitarDeCola(item.uuid);
      ponerEnLinea(true);
      sincronizando = false;
      sincronizar();
    }).catch(function (err) {
      sincronizando = false;
      if (err && err.status === 401) return noActivada();
      if (esRechazoDefinitivo(err)) {
        // El servidor no la acepta y reintentar no cambia nada: se saca para no trabar la cola y se avisa
        descartar(item, err.body && err.body.error);
        return sincronizar();
      }
      ponerEnLinea(false);
    });
  }

  function quitarDeCola(uuid) {
    guardar(K.cola, leer(K.cola, []).filter(function (x) { return x.uuid !== uuid; }));
    pintarEstado();
  }

  function marcasDeHoy(empId) {
    var hoy = fechaISO(ahora());
    var base = (estado && estado.fecha === hoy && estado.marcas_hoy && estado.marcas_hoy[empId]) || [];
    var lista = base.slice();
    var segundos = lista.map(function (ms) { return Math.floor(ms / 1000); });
    leer(K.cola, []).forEach(function (x) {
      if (x.empleado_id === empId && fechaISO(x.momento_ms) === hoy && segundos.indexOf(Math.floor(x.momento_ms / 1000)) === -1) lista.push(x.momento_ms);
    });
    return lista.sort(function (a, b) { return a - b; });
  }

  // ---------- PIN ----------
  function armarPuntos() {
    var cont = $('puntos');
    var largo = pinLargo();
    if (cont.children.length === largo) return;
    while (cont.firstChild) cont.removeChild(cont.firstChild);
    for (var n = 0; n < largo; n++) cont.appendChild(document.createElement('i'));
    pin = '';
    pintarPuntos();
  }

  function pintarPuntos() {
    var i = $('puntos').children;
    for (var n = 0; n < i.length; n++) i[n].classList.toggle('lleno', n < pin.length);
  }

  function mensaje(txt) {
    $('msg-pin').textContent = txt;
    setTimeout(function () { if (!pin) $('msg-pin').innerHTML = '&nbsp;'; }, 3000);
  }

  function errorPin(msg) {
    var p = $('puntos');
    $('msg-pin').textContent = msg;
    p.classList.remove('error'); void p.offsetWidth; p.classList.add('error');
    setTimeout(function () { p.classList.remove('error'); pin = ''; pintarPuntos(); }, 450);
    setTimeout(function () { if (!pin) $('msg-pin').innerHTML = '&nbsp;'; }, 3000);
  }

  function tecla(k) {
    if (ocupado) return;
    var t = ahora();
    if (!diaLaboral(t)) return mensaje('Hoy no se ficha');
    if (bloqueadoHasta > Date.now()) return mensaje('Demasiados intentos. Esperá ' + Math.ceil((bloqueadoHasta - Date.now()) / 1000) + ' s');
    if (k === 'borrar') pin = pin.slice(0, -1);
    else if (k === 'limpiar') pin = '';
    else if (pin.length < pinLargo()) pin += k;
    $('msg-pin').innerHTML = '&nbsp;';
    pintarPuntos();
    if (pin.length === pinLargo()) { ocupado = true; setTimeout(validarPin, 120); }
  }

  function sha256(texto) {
    if (window.crypto && crypto.subtle) {
      return crypto.subtle.digest('SHA-256', new TextEncoder().encode(texto)).then(function (buf) {
        return Array.prototype.map.call(new Uint8Array(buf), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
      });
    }
    return Promise.resolve(window.sha256hex(texto));   // página sin https: crypto.subtle no existe
  }

  function validarPin() {
    if (!estado) { ocupado = false; return errorPin('Esperando conexión con el servidor…'); }
    sha256(estado.pin_salt + ':' + pin).then(function (h) {
      var emp = null;
      estado.empleados.forEach(function (e) { if (e.pin_hash === h) emp = e; });
      if (!emp) {
        ocupado = false;
        if (++fallos >= MAX_FALLOS) {
          fallos = 0;
          bloqueadoHasta = Date.now() + MS_BLOQUEO;
          return errorPin('Demasiados intentos. Esperá 30 s');
        }
        return errorPin('PIN incorrecto');
      }
      fallos = 0;
      fichar(emp, h);
    }).catch(function () { ocupado = false; errorPin('Error al validar el PIN'); });
  }

  // ---------- fichar ----------
  function fichar(emp, pinHash) {
    var t = ahora();
    var previas = marcasDeHoy(emp.id);
    var ultima = previas[previas.length - 1];

    if (ultima && t - ultima < separacionMs()) {
      var hace = Math.max(1, Math.round((t - ultima) / 1000));
      confirmar({ emp: emp, aviso: true, tipo: 'YA FICHASTE', hora: horaCorta(ultima), nota: 'Tu marca ya quedó registrada hace ' + hace + ' segundos' });
      return;
    }

    var n = previas.length;
    var item = { uuid: uuid(), empleado_id: emp.id, nombre: emp.nombre, momento_ms: t, pin_hash: pinHash };
    var cola = leer(K.cola, []);
    cola.push(item);
    if (!guardar(K.cola, cola)) {
      confirmar({ emp: emp, aviso: true, tipo: 'NO SE GUARDÓ', hora: horaCorta(t), nota: 'Probá de nuevo o avisá al administrador' });
      return;
    }

    confirmar({ emp: emp, tipo: n === 0 ? 'ENTRADA' : 'SALIDA', hora: horaCorta(t), salida: n > 0, nota: notaTardanza(n, t) });
    sincronizar();
  }

  function notaTardanza(n, t) {
    var c = config();
    if (n !== 0 || !c.hora_entrada) return '';
    var p = partesHora(t);
    var min = (+p.hour) * 60 + (+p.minute);
    var hm = c.hora_entrada.split(':');
    var tarde = min - ((+hm[0]) * 60 + (+hm[1]));
    if (tarde > c.tolerancia_min) return 'Llegaste ' + (tarde >= 60 ? Math.floor(tarde / 60) + ' h ' + (tarde % 60) + ' min' : tarde + ' min') + ' tarde';
    return '';
  }

  function confirmar(o) {
    var v = $('vista-ok');
    v.className = 'confirmacion' + (o.aviso ? ' aviso' : o.salida ? ' salida' : '');
    var h = +partesHora(ahora()).hour;
    $('ok-saludo').textContent = h < 13 ? 'Buen día' : h < 20 ? 'Buenas tardes' : 'Buenas noches';
    $('ok-inicial').textContent = o.emp.nombre.charAt(0).toUpperCase();
    $('ok-nombre').textContent = o.emp.nombre;
    $('ok-tipo').textContent = o.tipo;
    $('ok-hora').textContent = o.hora;
    $('ok-nota').textContent = o.nota || '';
    $('ok-nota').className = 'ok-nota' + (o.nota && !o.aviso ? ' tarde' : '');
    mostrar('vista-ok');
    clearTimeout(timerVolver);
    timerVolver = setTimeout(volver, MS_CONFIRMACION);
  }

  function volver() {
    pin = ''; ocupado = false; pintarPuntos();
    $('msg-pin').innerHTML = '&nbsp;';
    mostrar('vista-principal');
  }

  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    var b = crypto.getRandomValues(new Uint8Array(16));
    b[6] = (b[6] & 15) | 64; b[8] = (b[8] & 63) | 128;
    var h = Array.prototype.map.call(b, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
    return h.slice(0, 8) + '-' + h.slice(8, 12) + '-' + h.slice(12, 16) + '-' + h.slice(16, 20) + '-' + h.slice(20);
  }

  // ---------- inicio ----------
  function init() {
    if (!token()) { mostrar('vista-activar'); return; }
    var cache = leer(K.cache, null);
    if (cache) { offset = cache.offset || 0; aplicarEstado(cache); }

    $('teclado').addEventListener('click', function (ev) {
      var b = ev.target.closest('button');
      if (b) tecla(b.getAttribute('data-k'));
    });
    document.addEventListener('keydown', function (ev) {
      if (/^[0-9]$/.test(ev.key)) tecla(ev.key);
      else if (ev.key === 'Backspace') tecla('borrar');
    });
    $('vista-ok').addEventListener('click', function () { clearTimeout(timerVolver); volver(); });

    tic(); setInterval(tic, 1000);
    refrescar().then(sincronizar);
    setInterval(function () { refrescar().then(sincronizar); }, 60 * 1000);
    setInterval(sincronizar, 15 * 1000);
    window.addEventListener('online', function () { refrescar().then(sincronizar); });
    window.addEventListener('offline', function () { ponerEnLinea(false); });
    pintarEstado();

    if ('serviceWorker' in navigator) navigator.serviceWorker.register('sw.js').catch(function () {});
  }

  init();
})();
