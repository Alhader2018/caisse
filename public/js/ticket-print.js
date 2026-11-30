/* Impression du ticket POS.
   1. Si l'agent « Caisse UV Print » tourne sur ce poste (http://127.0.0.1:9310), le ticket est
      demandé au serveur au format ESC/POS et imprimé directement : pas de fenêtre, coupe du papier,
      tiroir-caisse.
   2. Sinon, repli sur l'impression du navigateur (ticket HTML 80 mm dans un cadre invisible).
   Utilisé par la page Opérations et par Paramètres → Ticket de caisse. */
(function () {
  'use strict';
  var AGENT = 'http://127.0.0.1:9310';
  var cache = null;          // { ok: bool, info: {...}, at: ms }
  var CACHE_OK = 60000, CACHE_KO = 20000;

  function toast(msg, type) { if (window.showToast) window.showToast(msg, type); }

  function withTimeout(ms) {
    if (!window.AbortController) return {};
    var c = new AbortController();
    setTimeout(function () { c.abort(); }, ms);
    return { signal: c.signal };
  }

  /** État de l'agent : Promise<{ok, info}> (résultat gardé quelques secondes). */
  function status(force) {
    if (!force && cache && Date.now() - cache.at < (cache.ok ? CACHE_OK : CACHE_KO)) {
      return Promise.resolve(cache);
    }
    var opts = withTimeout(1500);
    opts.cache = 'no-store';
    return fetch(AGENT + '/status', opts)
      .then(function (r) { return r.ok ? r.json() : Promise.reject(r.status); })
      .then(function (j) { return (cache = { ok: !!j.ok, info: j, at: Date.now() }); })
      .catch(function () { return (cache = { ok: false, info: null, at: Date.now() }); });
  }

  function addParam(href, kv) { return href + (href.indexOf('?') < 0 ? '?' : '&') + kv; }

  /* ---------- Repli : impression du navigateur via un cadre invisible ---------- */
  function browserPrint(href) {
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
        window.open(addParam(href, 'auto=1'), '_blank');
      }
    };
    f.src = href;
    document.body.appendChild(f);
  }

  /* ---------- Impression directe par l'agent ---------- */
  function agentPrint(href) {
    return fetch(addParam(href, 'format=escpos'), {
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
    })
      .then(function (r) { return r.ok ? r.json() : Promise.reject(new Error('Ticket indisponible (' + r.status + ').')); })
      .then(function (j) {
        if (!j.data) throw new Error('Ticket indisponible.');
        var opts = withTimeout(20000);
        opts.method = 'POST';
        opts.headers = { 'Content-Type': 'application/json' };
        opts.body = JSON.stringify({ data: j.data, titre: j.titre || 'Ticket' });
        return fetch(AGENT + '/print', opts);
      })
      .then(function (r) {
        return r.json().catch(function () { return {}; }).then(function (j) {
          if (!r.ok || !j.ok) throw new Error(j.error || "L'agent d'impression a refusé le ticket.");
          return j;
        });
      });
  }

  /** Imprime le ticket situé à l'adresse href (route operations.ticket ou admin.ticket.test). */
  function print(href) {
    if (!href) return Promise.resolve(false);
    return status().then(function (st) {
      if (!st.ok) { browserPrint(href); return 'navigateur'; }
      return agentPrint(href).then(function (j) {
        toast('Ticket imprimé' + (j.printer ? ' sur ' + j.printer : '') + '.');
        return 'agent';
      }, function (err) {
        cache = null;   // l'état de l'agent sera revérifié au prochain ticket
        toast((err && err.message ? err.message : 'Impression directe impossible.') + ' Impression par le navigateur.', 'error');
        browserPrint(href);
        return 'navigateur';
      });
    });
  }

  window.CaisseTicket = { print: print, status: status, browserPrint: browserPrint, agentUrl: AGENT };
})();
