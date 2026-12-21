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
  var CAISSE_MS = 5000;   // mode caisse : les saisies des commerciaux arrivent plus vite à l'écran

  /* ---------- Mode caisse : plein écran tactile, retenu sur ce poste ---------- */
  var root = document.documentElement;
  var confirmDlg = document.getElementById('confirmValModal');
  var aConfirmer = null;
  function modeCaisse() { return root.classList.contains('mode-caisse'); }
  function setModeCaisse(on) {
    root.classList.toggle('mode-caisse', on);
    try { localStorage.setItem('modeCaisse', on ? '1' : '0'); } catch (e) { /* stockage indisponible */ }
    setStatus(on ? 'Actualisation auto · 5 s' : 'Actualisation auto · 15 s');
    if (on && root.requestFullscreen && !document.fullscreenElement) root.requestFullscreen().catch(function () {});
    if (!on && document.fullscreenElement && document.exitFullscreen) document.exitFullscreen().catch(function () {});
  }
  try { if (localStorage.getItem('modeCaisse') === '1') root.classList.add('mode-caisse'); } catch (e) { /* idem */ }
  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-mode-caisse]')) setModeCaisse(true);
    else if (e.target.closest('[data-mode-caisse-off]')) setModeCaisse(false);
  });

  function ouvrirConfirmation(form, btn) {
    var d = form.dataset;
    document.getElementById('cvType').textContent = d.cType || '';
    document.getElementById('cvCible').textContent = d.cCible || '';
    document.getElementById('cvResp').textContent = d.cResp || '';
    document.getElementById('cvMontant').textContent = d.cMontant || '';
    document.getElementById('cvPar').textContent = d.cPar ? 'Saisi par ' + d.cPar : '';
    var al = document.getElementById('cvAlerte');
    al.hidden = !d.cAlerte;
    al.textContent = d.cAlerte ? '⚠ ' + d.cAlerte : '';
    document.getElementById('cvOk').textContent = '✓ ' + (d.cLibelle || 'Valider') + ' et imprimer';
    aConfirmer = { form: form, btn: btn };
    confirmDlg.showModal();
  }
  if (confirmDlg) {
    document.getElementById('cvOk').addEventListener('click', function () {
      if (!aConfirmer) return;
      var f = aConfirmer.form, b = aConfirmer.btn;
      aConfirmer = null;
      confirmDlg.close();
      var h = f.querySelector('input[name="imprimer"]');
      if (!h) { h = document.createElement('input'); h.type = 'hidden'; h.name = 'imprimer'; f.appendChild(h); }
      h.value = '1';
      send(f, b);
    });
    confirmDlg.querySelectorAll('[data-close]').forEach(function (b) { b.addEventListener('click', function () { aConfirmer = null; confirmDlg.close(); }); });
    confirmDlg.addEventListener('click', function (e) { if (e.target === confirmDlg) { aConfirmer = null; confirmDlg.close(); } });
  }
  var url = location.href;
  var loading = false;
  var acting = false;
  var lastOk = 0;

  function toast(msg, type) { if (window.showToast) window.showToast(msg, type); }

  /* ---------- Ticket POS 80 mm : agent « Caisse UV Print » si présent (ticket-print.js),
     sinon impression du navigateur via un cadre invisible (pas de nouvel onglet) ---------- */
  function printTicket(href) {
    if (!href) return;
    if (window.CaisseTicket) { window.CaisseTicket.print(href); return; }
    var old = document.getElementById('ticketFrame');
    if (old) old.remove();
    var f = document.createElement('iframe');
    f.id = 'ticketFrame';
    f.setAttribute('aria-hidden', 'true');
    f.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0;visibility:hidden';
    f.onload = function () {
      try {
        f.contentWindow.focus();
        f.contentWindow.print();
      } catch (e) {
        window.open(href + (href.indexOf('?') < 0 ? '?' : '&') + 'auto=1', '_blank');
      }
    };
    f.src = href;
    document.body.appendChild(f);
  }

  /* ---------- Nouvelles opérations à valider : surbrillance, compteur dans l'onglet, bip ---------- */
  var baseTitle = document.title.replace(/^\(\d+\)\s*/, '');
  var knownIds = null;
  var newUntil = {};
  function beep() {
    try {
      var Ctx = window.AudioContext || window.webkitAudioContext;
      if (!Ctx) return;
      var ctx = beep.ctx || (beep.ctx = new Ctx());
      [0, 0.18].forEach(function (t) {
        var o = ctx.createOscillator(), g = ctx.createGain();
        o.frequency.value = 880;
        g.gain.setValueAtTime(0.0001, ctx.currentTime + t);
        g.gain.exponentialRampToValueAtTime(0.25, ctx.currentTime + t + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + t + 0.14);
        o.connect(g); g.connect(ctx.destination);
        o.start(ctx.currentTime + t); o.stop(ctx.currentTime + t + 0.15);
      });
    } catch (e) { /* son indisponible */ }
  }
  function trackPending(announce) {
    var list = live.querySelector('.vcards');
    if (!list) return;
    var count = parseInt(list.dataset.pendingCount || '0', 10) || 0;
    document.title = (count > 0 ? '(' + count + ') ' : '') + baseTitle;
    var ids = (list.dataset.pendingIds || '').split(',').filter(Boolean);
    var now = Date.now();
    if (knownIds && announce) {
      var fresh = ids.filter(function (id) { return knownIds.indexOf(id) < 0; });
      fresh.forEach(function (id) { newUntil[id] = now + 10000; });
      if (fresh.length) {
        toast(fresh.length === 1 ? 'Nouvelle opération à valider.' : fresh.length + ' nouvelles opérations à valider.');
        beep();
      }
    }
    // Surbrillance maintenue 10 s, même si une actualisation remplace la liste entre-temps
    Object.keys(newUntil).forEach(function (id) {
      if (newUntil[id] < now) { delete newUntil[id]; return; }
      var card = live.querySelector('.vcard[data-op-id="' + id + '"]');
      if (card) card.classList.add('vcard-new');
    });
    // On cumule : une opération déjà vue ne sera plus annoncée, même si on change de filtre
    knownIds = (knownIds || []).concat(ids.filter(function (id) { return (knownIds || []).indexOf(id) < 0; }));
  }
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
        trackPending(true);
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
    var isValidate = form.hasAttribute('data-validate');
    var card = form.closest('.vcard');
    if (button) { button.disabled = true; button.textContent = isValidate ? 'Validation…' : '…'; }
    if (card) card.classList.add('is-busy');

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
          if (card) card.classList.add('is-done');
          if (j.ticket_url) printTicket(j.ticket_url);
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
        if (card) card.classList.remove('is-busy');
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
    // Mode caisse : la validation passe par la confirmation en grand (puis ticket)
    if (modeCaisse() && confirmDlg && form.hasAttribute('data-validate')) { ouvrirConfirmation(form, btn); return; }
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
    var t = e.target.closest('a[data-ticket]');
    if (t) {
      e.preventDefault();
      printTicket(t.href);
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
    if (document.hidden || dlg.open || acting || (confirmDlg && confirmDlg.open)) return;
    if (!modeCaisse() && Date.now() - lastOk < AUTO_MS - 500) return;
    refresh({ silent: true });
  }
  setInterval(tick, CAISSE_MS);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden && Date.now() - lastOk > 5000) tick();
  });
  window.addEventListener('online', tick);

  lastOk = Date.now();
  setStatus(modeCaisse() ? 'Actualisation auto · 5 s' : 'Actualisation auto · 15 s');
  trackPending(false);
  // Validation faite sans JavaScript (formulaire classique) : ticket transmis par la redirection
  if (live.dataset.ticketUrl) printTicket(live.dataset.ticketUrl);
})();
