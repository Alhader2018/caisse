/* Page « Opérations » (validation) : actualisation rapide en AJAX.
   - la liste se met à jour toute seule (toutes les 15 s quand l'onglet est visible) ;
   - « Validé », « Annuler », les filtres et « Actualiser » ne rechargent plus toute la page ;
   - sans JavaScript, tout continue de fonctionner avec des formulaires classiques. */
(function () {
  'use strict';
  var live = document.getElementById('valLive');
  if (!live || !window.fetch || !window.DOMParser) return;

  var dlg = document.getElementById('cancelOpModal');
  var cancelForm = document.getElementById('cancelOpForm');
  var motifInput = document.getElementById('cancelMotifInput');
  var chips = dlg.querySelectorAll('[data-motif]');
  var AUTO_MS = 15000;
  var url = location.href;
  var loading = false;
  var acting = false;
  var lastOk = 0;

  function toast(msg, type) { if (window.showToast) window.showToast(msg, type); }
  function hhmmss(d) { return d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit', second: '2-digit' }); }
  function setStatus(text, isError) {
    var el = document.getElementById('valRefreshStatus');
    if (!el) return;
    el.textContent = text;
    el.classList.toggle('is-error', !!isError);
  }
  function csrf() {
    var m = document.querySelector('meta[name="csrf-token"]');
    return m ? m.content : '';
  }

  /* Remplace la zone de la page (et les compteurs du menu) par la version reçue du serveur */
  function swap(html) {
    var doc = new DOMParser().parseFromString(html, 'text/html');
    var fresh = doc.getElementById('valLive');
    if (!fresh) return false;
    live.innerHTML = fresh.innerHTML;

    var newTabs = doc.querySelectorAll('.main-tabs .main-tab');
    var curTabs = document.querySelectorAll('.main-tabs .main-tab');
    if (newTabs.length === curTabs.length) {
      for (var i = 0; i < curTabs.length; i++) curTabs[i].innerHTML = newTabs[i].innerHTML;
    }
    var newPill = doc.querySelector('.slim-session-pill');
    var curPill = document.querySelector('.slim-session-pill');
    if (newPill && curPill) curPill.outerHTML = newPill.outerHTML;

    var token = doc.querySelector('meta[name="csrf-token"]');
    var meta = document.querySelector('meta[name="csrf-token"]');
    if (token && meta) meta.content = token.content;
    return true;
  }

  function refresh(opts) {
    opts = opts || {};
    if (loading) return Promise.resolve();
    loading = true;
    if (!opts.silent) live.classList.add('is-loading');
    return fetch(url, {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' }
    })
      .then(function (r) {
        // Session expirée : le serveur renvoie vers la connexion
        if (r.redirected && /\/connexion(\?|$)/.test(r.url)) { location.href = r.url; return null; }
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r.text();
      })
      .then(function (html) {
        if (html === null) return;
        if (!swap(html)) { location.reload(); return; }
        lastOk = Date.now();
        setStatus('Actualisé à ' + hhmmss(new Date()));
      })
      .catch(function () {
        setStatus('Hors connexion · nouvel essai automatique', true);
      })
      .then(function () {
        loading = false;
        live.classList.remove('is-loading');
      });
  }

  /* Envoi d'une action (Validé / Annuler) sans recharger la page */
  function send(form, button) {
    if (acting) return;
    acting = true;
    var label = button ? button.textContent : '';
    if (button) { button.disabled = true; button.textContent = '…'; }

    var data = new FormData(form);
    data.set('_token', csrf());
    fetch(form.action, {
      method: 'POST',
      body: data,
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf() }
    })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (j) { j.status = r.status; return j; });
      })
      .then(function (j) {
        if (j.ok) {
          toast(j.message || 'Enregistré.');
          if (dlg.open) dlg.close();
        } else if (j.error) {
          // Message métier (opération déjà traitée, session close…) ou page expirée
          toast(j.error, 'error');
        } else if (j.status === 404) {
          toast("Cette opération n'existe plus (supprimée entre-temps). La liste a été actualisée.", 'error');
        } else if (j.status === 403) {
          toast("Action non autorisée pour votre compte.", 'error');
        } else {
          toast("Action refusée par le serveur (" + j.status + "). La liste a été actualisée.", 'error');
        }
        return refresh();
      })
      .catch(function () {
        toast("Connexion perdue : l'action n'a peut-être pas été enregistrée. La liste va être vérifiée.", 'error');
        if (button) { button.disabled = false; button.textContent = label; }
        return refresh();
      })
      .then(function () { acting = false; });
  }

  /* ---------- Délégation d'événements (le contenu est remplacé à chaque actualisation) ---------- */
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!form.hasAttribute || !form.hasAttribute('data-val-action')) return;
    e.preventDefault();
    var btn = e.submitter || form.querySelector('[type="submit"]');
    send(form, btn);
  });

  live.addEventListener('click', function (e) {
    var a = e.target.closest('a[data-val-filter], a[data-val-refresh]');
    if (a) {
      e.preventDefault();
      url = a.href;
      if (a.hasAttribute('data-val-filter')) history.replaceState(null, '', url);
      refresh();
      return;
    }
    var b = e.target.closest('[data-cancel]');
    if (b) {
      cancelForm.action = b.dataset.cancel;
      document.getElementById('cancelOpSummary').textContent = b.dataset.summary;
      motifInput.value = '';
      chips.forEach(function (c) { c.classList.remove('active'); });
      dlg.showModal();
      motifInput.focus();
    }
  });

  chips.forEach(function (c) {
    c.addEventListener('click', function () {
      motifInput.value = c.dataset.motif;
      chips.forEach(function (x) { x.classList.toggle('active', x === c); });
      motifInput.focus();
    });
  });
  dlg.querySelectorAll('[data-close]').forEach(function (b) { b.addEventListener('click', function () { dlg.close(); }); });
  dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });

  /* ---------- Actualisation automatique ---------- */
  function tick() {
    // Pas pendant la saisie d'un motif d'annulation ni quand l'onglet est en arrière-plan
    if (document.hidden || dlg.open || acting) return;
    refresh({ silent: true });
  }
  setInterval(tick, AUTO_MS);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden && Date.now() - lastOk > 5000) tick();
  });
  window.addEventListener('online', tick);

  lastOk = Date.now();
  setStatus('Actualisation auto · 15 s');
})();
