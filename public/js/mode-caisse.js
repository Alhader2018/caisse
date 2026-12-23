/* « Mode caisse » de la tête de pont (écran tactile), partagé par les pages Saisie et Validation :
   - entrée / sortie (plein écran), retenue sur ce poste ;
   - nombre d'opérations à valider sur l'onglet « Opérations », mis à jour toutes les 8 s ;
   - sur la page Saisie, avertit quand un commercial envoie une nouvelle opération. */
(function () {
  'use strict';
  var root = document.documentElement;
  var barre = document.querySelector('.pos-onglets') || document.querySelector('.mc-barre');
  var nb = document.getElementById('mcNb');
  var surValidation = !!document.getElementById('valLive');

  function actif() { return root.classList.contains('mode-caisse'); }
  function setMode(on) {
    root.classList.toggle('mode-caisse', on);
    try { localStorage.setItem('modeCaisse', on ? '1' : '0'); } catch (e) { /* stockage indisponible */ }
    if (on && root.requestFullscreen && !document.fullscreenElement) root.requestFullscreen().catch(function () {});
    if (!on && document.fullscreenElement && document.exitFullscreen) document.exitFullscreen().catch(function () {});
    document.dispatchEvent(new CustomEvent('modecaisse', { detail: on }));
  }
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-mode-caisse]')) setMode(true);
    else if (e.target.closest('[data-mode-caisse-off]')) setMode(false);
  });

  function afficher(n) {
    if (!nb) return;
    nb.textContent = n;
    nb.hidden = !n;
  }
  window.CaisseMode = { actif: actif, afficher: afficher };

  // La page Validation actualise elle-même sa liste (et ce compteur) : rien à interroger ici
  if (surValidation || !barre || !window.fetch) return;
  var dernier = nb ? parseInt(nb.textContent, 10) || 0 : 0;
  setInterval(function () {
    if (document.hidden || (!actif() && !root.classList.contains('tdp-pos'))) return;
    fetch(barre.dataset.compteUrl, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
      .then(function (r) { return r.ok && !r.redirected ? r.json() : null; })
      .then(function (j) {
        if (!j) return;
        var n = parseInt(j.en_attente, 10) || 0;
        if (n > dernier && window.showToast) {
          window.showToast(n - dernier === 1 ? 'Nouvelle opération à valider (onglet Opérations).' : (n - dernier) + ' nouvelles opérations à valider.');
        }
        dernier = n;
        afficher(n);
      })
      .catch(function () {});
  }, 8000);
})();
