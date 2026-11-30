/*
 * Alerte rouge « Nouveau SMS » sur toutes les pages de la caisse (agent, tête de pont, admin).
 * Interroge /sms-recus/nouveaux.json toutes les 20 s ; un SMS est « vu » quand l'utilisateur ouvre
 * la page SMS reçus ou clique « Vu ». Le texte des SMS est inséré en textContent (jamais en HTML).
 */
(function () {
  var script = document.currentScript;
  if (!script) return;
  var URL_JSON = script.getAttribute('data-url');
  var URL_PAGE = script.getAttribute('data-page');
  var CLE = 'caisse_sms_vu_' + script.getAttribute('data-user');
  var SUR_PAGE_SMS = script.getAttribute('data-sur-page-sms') === '1';
  var INTERVALLE = 20000;

  var memoire = null;
  function lireVu() {
    try { var v = localStorage.getItem(CLE); if (v !== null) return parseInt(v, 10) || 0; } catch (e) {}
    return memoire;
  }
  function ecrireVu(id) {
    memoire = id;
    try { localStorage.setItem(CLE, String(id)); } catch (e) {}
  }

  var style = document.createElement('style');
  style.textContent =
    '.sms-alerte{position:fixed;right:16px;bottom:16px;z-index:9999;width:min(380px,calc(100vw - 32px));' +
    'background:#cd3c14;color:#fff;border-radius:10px;box-shadow:0 8px 28px rgba(0,0,0,.35);padding:12px 14px;' +
    'font-family:inherit;animation:smsAlerteClignote 1s ease-in-out 3}' +
    '.sms-alerte h4{margin:0 0 6px;font-size:16px;display:flex;justify-content:space-between;align-items:center;gap:8px}' +
    '.sms-alerte .sms-alerte-ligne{font-size:14px;line-height:1.35;margin:6px 0;padding-top:6px;border-top:1px solid rgba(255,255,255,.35)}' +
    '.sms-alerte .sms-alerte-ligne b{font-size:15px}' +
    '.sms-alerte .sms-alerte-actions{display:flex;gap:8px;margin-top:8px}' +
    '.sms-alerte button,.sms-alerte a.sms-alerte-voir{background:#fff;color:#cd3c14;border:0;border-radius:6px;padding:6px 12px;' +
    'font-weight:700;font-size:14px;cursor:pointer;text-decoration:none}' +
    '.sms-alerte .sms-alerte-fermer{background:transparent;color:#fff;font-size:20px;padding:0 4px;line-height:1}' +
    '.nav-count-badge.sms-badge-rouge{background:#cd3c14;color:#fff}' +
    '.sms-item.nouveau{background:#fdece8!important;border-color:#cd3c14!important;border-left:5px solid #cd3c14!important}' +
    '.sms-badge-nouveau{background:#cd3c14;color:#fff;border-radius:999px;padding:2px 8px;font-size:12px;font-weight:700}' +
    '@keyframes smsAlerteClignote{0%,100%{transform:scale(1)}50%{transform:scale(1.03)}}' +
    '@media print{.sms-alerte{display:none}}';
  document.head.appendChild(style);

  // Valeurs gardées d'une page à l'autre (l'agent recharge souvent la page) : pas de bip répété
  // ni de réapparition d'une alerte masquée tant qu'aucun SMS plus récent n'arrive
  function lireNombre(suffixe) {
    try { return parseInt(localStorage.getItem(CLE + suffixe) || '0', 10) || 0; } catch (e) { return 0; }
  }
  function ecrireNombre(suffixe, n) {
    try { localStorage.setItem(CLE + suffixe, String(n)); } catch (e) {}
  }

  var titreOrigine = document.title;
  var dernierBip = lireNombre('_bip');
  var masqueJusqua = lireNombre('_masque'); // « × » : alerte masquée jusqu'à l'arrivée d'un SMS plus récent
  var encadre = null;

  function noterBip(id) { dernierBip = id; ecrireNombre('_bip', id); bip(); }

  function onglet() {
    return document.querySelector('.main-tab[data-tab="sms"]');
  }

  function majCompteur(n) {
    var tab = onglet();
    if (tab) {
      var b = tab.querySelector('.sms-badge-rouge');
      if (n > 0) {
        if (!b) { b = document.createElement('span'); b.className = 'nav-count-badge sms-badge-rouge'; tab.appendChild(b); }
        b.textContent = n > 19 ? '20+' : String(n);
      } else if (b) {
        b.remove();
      }
    }
    document.title = n > 0 ? '(' + (n > 19 ? '20+' : n) + ') Nouveau SMS · ' + titreOrigine : titreOrigine;
  }

  function bip() {
    try {
      var Ctx = window.AudioContext || window.webkitAudioContext;
      if (!Ctx) return;
      var ctx = new Ctx();
      [0, 0.25].forEach(function (t) {
        var o = ctx.createOscillator(), g = ctx.createGain();
        o.frequency.value = 880; o.connect(g); g.connect(ctx.destination);
        g.gain.setValueAtTime(0.0001, ctx.currentTime + t);
        g.gain.exponentialRampToValueAtTime(0.3, ctx.currentTime + t + 0.02);
        g.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + t + 0.2);
        o.start(ctx.currentTime + t); o.stop(ctx.currentTime + t + 0.22);
      });
      setTimeout(function () { try { ctx.close(); } catch (e) {} }, 1000);
    } catch (e) {}
  }

  function fermer() {
    if (encadre) { encadre.remove(); encadre = null; }
  }

  function afficher(liste) {
    fermer();
    var max = liste[0].id;
    encadre = document.createElement('div');
    encadre.className = 'sms-alerte';
    encadre.setAttribute('role', 'alert');
    encadre.setAttribute('data-max', String(max)); // pas de réaffichage (ni clignotement) sans nouveau SMS

    var h = document.createElement('h4');
    var t = document.createElement('span');
    t.textContent = liste.length > 1 ? liste.length + (liste.length >= 20 ? '+' : '') + ' nouveaux SMS' : 'Nouveau SMS';
    var x = document.createElement('button');
    x.type = 'button'; x.className = 'sms-alerte-fermer'; x.title = 'Masquer'; x.textContent = '×';
    // Masque sans marquer comme vu : la pastille reste, l'alerte revient au prochain SMS
    x.onclick = function () { masqueJusqua = max; ecrireNombre('_masque', max); fermer(); };
    h.appendChild(t); h.appendChild(x);
    encadre.appendChild(h);

    liste.slice(0, 3).forEach(function (s) {
      var l = document.createElement('div');
      l.className = 'sms-alerte-ligne';
      var b = document.createElement('b');
      b.textContent = s.heure + ' · ' + s.expediteur;
      l.appendChild(b);
      l.appendChild(document.createElement('br'));
      l.appendChild(document.createTextNode(s.extrait));
      encadre.appendChild(l);
    });

    var actions = document.createElement('div');
    actions.className = 'sms-alerte-actions';
    var voir = document.createElement('a');
    voir.className = 'sms-alerte-voir'; voir.href = URL_PAGE; voir.textContent = 'Voir les SMS';
    var vu = document.createElement('button');
    vu.type = 'button'; vu.textContent = 'Vu';
    vu.onclick = function () { ecrireVu(max); majCompteur(0); fermer(); };
    actions.appendChild(voir); actions.appendChild(vu);
    encadre.appendChild(actions);
    document.body.appendChild(encadre);

    if (max > dernierBip) noterBip(max);
  }

  // Page « SMS reçus » : les SMS arrivés depuis la dernière visite sont en rouge, puis marqués vus
  var seuilRouge = null;
  function marquerPage() {
    if (!SUR_PAGE_SMS || seuilRouge === null) return;
    document.querySelectorAll('.sms-item[data-id]').forEach(function (el) {
      var id = parseInt(el.getAttribute('data-id'), 10);
      if (id > seuilRouge && !el.classList.contains('nouveau')) {
        el.classList.add('nouveau');
        var entete = el.querySelector('.sms-entete');
        if (entete) {
          var badge = document.createElement('span');
          badge.className = 'sms-badge-nouveau'; badge.textContent = 'NOUVEAU';
          entete.insertBefore(badge, entete.firstChild);
        }
      }
    });
  }
  window.smsAlerteMarquerPage = marquerPage;

  function verifier() {
    var vu = lireVu();
    var url = URL_JSON + (vu === null ? '' : (URL_JSON.indexOf('?') < 0 ? '?' : '&') + 'apres=' + vu);
    fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
      .then(function (r) { if (!r.ok || r.redirected) throw new Error('http'); return r.json(); })
      .then(function (d) {
        if (vu === null) {
          // Premier passage sur ce navigateur : on part du dernier SMS existant (pas d'alerte pour l'historique)
          ecrireVu(d.dernier_id);
          if (SUR_PAGE_SMS) seuilRouge = d.dernier_id;
          return;
        }
        if (SUR_PAGE_SMS) {
          if (seuilRouge === null) seuilRouge = vu;
          marquerPage();
          ecrireVu(Math.max(vu, d.dernier_id)); // l'utilisateur a la liste sous les yeux
          majCompteur(0);
          if (d.sms.length && d.sms[0].id > dernierBip) noterBip(d.sms[0].id);
          return;
        }
        majCompteur(d.sms.length);
        if (!d.sms.length) fermer();
        else if (d.sms[0].id > masqueJusqua && (!encadre || encadre.getAttribute('data-max') !== String(d.sms[0].id))) afficher(d.sms);
      })
      .catch(function () { /* réseau coupé ou session expirée : nouvel essai au prochain tour */ });
  }

  verifier();
  setInterval(verifier, INTERVALLE);
})();
