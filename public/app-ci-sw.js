/* SYDRACI web : ouverture hors ligne de l'application (page et fichiers), jamais de cache pour l'API. */
var CACHE = 'sydraci-web-v1';
var FICHIERS = ['/app-ci', '/pwa/app.css', '/pwa/app.js', '/pwa/manifest.json', '/pwa/icone-180.png', '/pwa/icone-192.png', '/pwa/icone-512.png'];

self.addEventListener('install', function (e) {
    e.waitUntil(caches.open(CACHE).then(function (c) { return c.addAll(FICHIERS); }).then(function () { return self.skipWaiting(); }));
});
self.addEventListener('activate', function (e) {
    e.waitUntil(caches.keys().then(function (cles) {
        return Promise.all(cles.filter(function (k) { return k !== CACHE; }).map(function (k) { return caches.delete(k); }));
    }).then(function () { return self.clients.claim(); }));
});
// Réseau d'abord (toujours la dernière version déployée), cache seulement sans réseau
self.addEventListener('fetch', function (e) {
    var url = new URL(e.request.url);
    if (e.request.method !== 'GET' || url.origin !== location.origin || url.pathname.indexOf('/api/') === 0) return;
    if (url.pathname !== '/app-ci' && url.pathname.indexOf('/pwa/') !== 0) return;
    e.respondWith(fetch(e.request).then(function (r) {
        if (r.ok) {
            var copie = r.clone();
            caches.open(CACHE).then(function (c) { c.put(e.request, copie); c.put(url.pathname, r.clone()); }).catch(function () {});
        }
        return r;
    }).catch(function () {
        return caches.match(e.request).then(function (r) { return r || caches.match(url.pathname); });
    }));
});
