/* Garde la page « vivante » : renouvelle régulièrement le jeton de sécurité des formulaires
   (et la session) pour qu'une page laissée ouverte (tablette, caisse) ne finisse pas en erreur 419. */
(function () {
  'use strict';
  var meta = document.querySelector('meta[name="csrf-token"]');
  var url = document.querySelector('meta[name="csrf-refresh-url"]');
  if (!meta || !url) return;
  var last = Date.now();

  function refresh() {
    fetch(url.content, { credentials: 'same-origin', headers: { Accept: 'application/json' }, cache: 'no-store' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (j) {
        if (!j || !j.token) return;
        last = Date.now();
        meta.content = j.token;
        document.querySelectorAll('input[name="_token"]').forEach(function (i) { i.value = j.token; });
      })
      .catch(function () { /* hors connexion : on réessaiera */ });
  }

  // Toutes les 15 minutes, et au retour sur l'onglet après plus de 5 minutes d'absence
  setInterval(refresh, 15 * 60 * 1000);
  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible' && Date.now() - last > 5 * 60 * 1000) refresh();
  });
  window.addEventListener('online', refresh);
})();
