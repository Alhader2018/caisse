/*
 * Page Saisie : panneau « SMS du jour » à côté du formulaire (plus besoin de changer d'écran).
 * Chaque SMS affiche les opérations proposées (sms-analyse.js) ; un clic remplit le formulaire,
 * l'agent vérifie et enregistre. Une proposition enregistrée est marquée « ✓ » sur ce poste.
 * Les textes des SMS sont insérés en textContent (jamais en HTML).
 */
(function () {
  'use strict';
  var script = document.currentScript;
  var panneau = document.getElementById('smsPanneau');
  if (!script || !panneau || !window.SmsAnalyse) return;
  var URL_JSON = script.getAttribute('data-url');
  var CLE_SAISIS = 'caisse_sms_saisis_' + script.getAttribute('data-user');
  var CLE_MASQUER = 'caisse_sms_masquer_saisis';
  var liste = document.getElementById('smsPanneauListe');
  var compteur = document.getElementById('smsPanneauNb');
  var masquer = document.getElementById('smsPanneauMasquer');
  var form = document.getElementById('opForm');
  var enCours = null;
  var signature = '';
  var derniers = [];

  function lireSaisis() {
    try { return JSON.parse(localStorage.getItem(CLE_SAISIS) || '[]'); } catch (e) { return []; }
  }
  function noterSaisi(cle) {
    var l = lireSaisis();
    if (l.indexOf(cle) < 0) l.push(cle);
    try { localStorage.setItem(CLE_SAISIS, JSON.stringify(l.slice(-2000))); } catch (e) {}
  }
  try { masquer.checked = localStorage.getItem(CLE_MASQUER) === '1'; } catch (e) {}

  // Opération envoyée depuis une proposition : marquée « saisie » si l'enregistrement a réussi
  try {
    var soumise = sessionStorage.getItem('sms_saisie_soumise');
    sessionStorage.removeItem('sms_saisie_soumise');
    if (soumise) {
      if (document.body.getAttribute('data-succes') === '1') noterSaisi(soumise);
      else enCours = soumise; // erreur : le formulaire est réaffiché, on garde le lien avec le SMS
    }
  } catch (e) {}

  if (form) {
    form.addEventListener('submit', function (e) {
      setTimeout(function () {
        if (!e.defaultPrevented && enCours) {
          try { sessionStorage.setItem('sms_saisie_soumise', enCours); } catch (er) {}
        }
      }, 0);
    });
  }
  var effacer = document.getElementById('opClearBtn');
  if (effacer) effacer.addEventListener('click', function () {
    enCours = null;
    var champSms = document.getElementById('smsIdInput');
    if (champSms) champSms.value = '';
    dessiner();
  });

  function el(tag, classe, texte) {
    var n = document.createElement(tag);
    if (classe) n.className = classe;
    if (texte !== undefined) n.textContent = texte;
    return n;
  }

  function dessiner() {
    var saisis = lireSaisis();
    var cacher = masquer.checked;
    var restants = 0;
    liste.textContent = '';
    derniers.forEach(function (sms) {
      var props = window.SmsAnalyse.analyser(sms);
      var exp = String(sms.expediteur).replace(/\D/g, '');
      // Pas de proposition mais un expéditeur qui est un numéro : on propose au moins ce numéro
      if (!props.length && !/[a-z]/i.test(sms.expediteur) && exp.length >= 8) {
        props = [{ tile: null, pdv: exp.slice(-8), montant: null, heure: sms.heure, ref: '', libelle: 'Numéro de l\'expéditeur : ' + exp.slice(-8).replace(/(\d{2})(?=\d)/g, '$1 '), seul: true }];
      }
      var cles = props.map(function (p, i) { return sms.id + ':' + i; });
      // Traité côté serveur (opération saisie depuis ce SMS, ou marqué à la main), ou repère local de ce poste
      var fait = sms.traite === true || saisis.indexOf(String(sms.id)) >= 0 || (cles.length > 0 && cles.every(function (c) { return saisis.indexOf(c) >= 0; }));
      if (!fait && props.length && !props[0].seul) restants++;
      if (fait && cacher) return;

      var item = el('div', 'smsp-item' + (fait ? ' saisi' : '') + (sms.recent ? ' recent' : ''));
      var tete = el('div', 'smsp-tete');
      tete.appendChild(el('strong', '', sms.heure));
      tete.appendChild(document.createTextNode(' · ' + sms.expediteur));
      if (fait) tete.appendChild(el('span', 'smsp-ok', '✓ Traité'));
      item.appendChild(tete);
      item.appendChild(el('div', 'smsp-texte', sms.message));

      if (props.length) {
        var zone = el('div', 'smsp-props');
        props.forEach(function (p, i) {
          var cle = cles[i];
          var b = el('button', 'smsp-prop' + (saisis.indexOf(cle) >= 0 ? ' fait' : '') + (cle === enCours ? ' actif' : '') + (p.rectification || p.aVerifier ? ' attention' : ''));
          b.type = 'button';
          b.textContent = (saisis.indexOf(cle) >= 0 ? '✓ ' : '→ ') + p.libelle;
          b.title = 'Remplir le formulaire avec cette opération (à vérifier avant d\'enregistrer)';
          b.addEventListener('click', function () {
            if (typeof window.saisieRemplir !== 'function') return;
            enCours = cle;
            window.saisieRemplir(p);
            var champSms = document.getElementById('smsIdInput');
            if (champSms) champSms.value = String(sms.id); // SMS marqué traité une fois l'opération enregistrée
            dessiner();
            if (window.showToast) window.showToast('Formulaire rempli depuis le SMS de ' + sms.heure + ' : vérifiez puis enregistrez.');
          });
          zone.appendChild(b);
        });
        item.appendChild(zone);
      }
      liste.appendChild(item);
    });
    if (!liste.childNodes.length) {
      liste.appendChild(el('div', 'smsp-vide', derniers.length ? 'Tous les SMS du jour sont saisis.' : 'Aucun SMS reçu aujourd\'hui.'));
    }
    compteur.textContent = restants > 0 ? String(restants) : '';
    compteur.hidden = restants === 0;
  }

  masquer.addEventListener('change', function () {
    try { localStorage.setItem(CLE_MASQUER, masquer.checked ? '1' : '0'); } catch (e) {}
    dessiner();
  });

  function charger() {
    fetch(URL_JSON, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
      .then(function (r) { if (!r.ok || r.redirected) throw new Error('http'); return r.json(); })
      .then(function (d) {
        var sig = d.sms.map(function (s) { return s.id + (s.recent ? 'r' : ''); }).join(',');
        if (sig === signature) return; // rien de nouveau : pas de redessin (le défilement reste en place)
        signature = sig;
        derniers = d.sms;
        dessiner();
      })
      .catch(function () { /* réseau coupé : nouvel essai au prochain tour */ });
  }
  charger();
  setInterval(charger, 20000);
  window.smsPanneauRecharger = function () { signature = ''; charger(); };
})();
