// Guarda la pantalla del kiosco para que abra aunque no haya internet.
// Red primero (así una versión nueva de app.js llega sola); si no hay conexión, la última copia guardada.
// La API nunca se guarda en caché.
var CACHE = 'kiosco-v3';
var ARCHIVOS = ['./', 'manifest.json', 'icono.svg'];

// El CSS y el JavaScript llevan la versión en la URL (?v=...), así que se sacan de la propia pantalla. Hay que
// guardarlos al instalar: en la primera visita se bajan antes de que exista este service worker, y sin copia la
// tablet no arrancaría sin internet hasta haberse cargado dos veces.
function guardarPantalla(cache) {
  return cache.addAll(ARCHIVOS)
    .then(function () { return cache.match('./'); })
    .then(function (res) { return res.text(); })
    .then(function (html) {
      var urls = [], patron = /(?:href|src)="([^"]+\.(?:css|js)\?v=\d+)"/g, m;
      while ((m = patron.exec(html))) urls.push(m[1]);
      return cache.addAll(urls);
    });
}

self.addEventListener('install', function (e) {
  e.waitUntil(caches.open(CACHE).then(guardarPantalla).then(function () { return self.skipWaiting(); }));
});

self.addEventListener('activate', function (e) {
  e.waitUntil(caches.keys().then(function (ks) {
    return Promise.all(ks.filter(function (k) { return k !== CACHE; }).map(function (k) { return caches.delete(k); }));
  }).then(function () { return self.clients.claim(); }));
});

self.addEventListener('fetch', function (e) {
  var url = new URL(e.request.url);
  if (e.request.method !== 'GET' || url.origin !== location.origin || url.pathname.indexOf('/api/') !== -1) return;
  e.respondWith(
    fetch(e.request).then(function (res) {
      if (res && res.ok && res.type === 'basic') {
        var copia = res.clone();
        caches.open(CACHE).then(function (c) { c.put(e.request, copia); });
      }
      return res;
    }).catch(function () {
      return caches.match(e.request).then(function (r) {
        return r || (e.request.mode === 'navigate' ? caches.match('./') : undefined);
      });
    })
  );
});
