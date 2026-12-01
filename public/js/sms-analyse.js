/*
 * Lecture des SMS reçus pour PROPOSER des opérations à saisir (numéro de PDV, montant, type).
 * Rien n'est enregistré automatiquement : la proposition remplit le formulaire de saisie, l'agent vérifie
 * et enregistre lui-même (avec les contrôles habituels : PDV inconnu, montant en milliers, doublon…).
 *
 * Exemples reconnus :
 *   « Retour 280.000f 90967657 »             → Retour · 90 96 76 57 · 280 000 F
 *   « 90965663 1000 »                         → 90 96 56 63 · 1 000 F
 *   « Retour 75802816 ( 1.500 mils) »         → Retour · 75 80 28 16 · 1 500 000 F
 *   « Retour  78914024  50 91968825  50000 »  → deux propositions
 *   « 13.229uv », « Versement 20.000 »        → montant seul (PDV = expéditeur)
 */
(function () {
  'use strict';

  function chiffres(s) { return String(s || '').replace(/\D/g, ''); }

  /** Numéro de téléphone malien (8 chiffres, commence par 5 à 9), éventuellement précédé de 223. */
  function numeroTelephone(brut) {
    var d = chiffres(brut);
    if (/[.,]/.test(brut)) return null; // « 280.000 » est un montant
    if (d.length === 11 && d.indexOf('223') === 0) d = d.slice(3);
    return d.length === 8 && /^[5-9]/.test(d) ? d : null;
  }

  var SEP = /\d{1,3}(?:[.,]\d{3})+(?!\d)|\d+/g;

  /** Éléments numériques du texte, dans l'ordre : {type:'pdv'|'montant', valeur} */
  function elements(texte) {
    var res = [];
    // Identifiants de transaction (« ID: CI261201.0930.B12345 ») : pas des montants
    var t = String(texte || '').replace(/\bID\s*:\s*\S+/gi, ' ');
    // « 1,5 M » ou « 2.5 millions »
    t = t.replace(/(\d+)[.,](\d{1,2})\s*(m|millions?)\b/gi, function (_, e, d) {
      return String(Math.round(parseFloat(e + '.' + d) * 1000000));
    });
    var m;
    SEP.lastIndex = 0;
    while ((m = SEP.exec(t)) !== null) {
      var brut = m[0];
      var apres = t.slice(m.index + brut.length, m.index + brut.length + 12);
      var avant = t.slice(Math.max(0, m.index - 2), m.index);
      if (/^\s*(sec|s\b|h\b|min|jours?|%)/i.test(apres) || /[#*]$/.test(avant)) continue; // durées, codes USSD
      if (/[a-z]$/i.test(avant)) continue; // chiffres collés à des lettres (références, codes)
      var tel = numeroTelephone(brut);
      if (tel) { res.push({ type: 'pdv', valeur: tel }); continue; }
      if (chiffres(brut).length > 9) continue; // identifiants, numéros longs
      var v = parseInt(chiffres(brut), 10);
      if (/^\s*(mils?|milles?)\b/i.test(apres)) v *= 1000;            // « 1.500 mils » = 1 500 000
      else if (/^\s*(m|millions?)\b/i.test(apres) && v < 1000) v *= 1000000; // « 2 M »
      if (v > 0 && v <= 500000000) res.push({ type: 'montant', valeur: v });
    }
    return res;
  }

  /** Associe chaque numéro de PDV à son montant (celui qui suit, sinon celui qui précède). */
  function paires(els) {
    var props = [];
    var utilise = {};
    els.forEach(function (e, i) {
      if (e.type !== 'pdv') return;
      var montant = null;
      var suivant = els[i + 1];
      if (suivant && suivant.type === 'montant' && !utilise[i + 1]) { montant = suivant.valeur; utilise[i + 1] = true; }
      else {
        var prec = els[i - 1];
        if (prec && prec.type === 'montant' && !utilise[i - 1]) { montant = prec.valeur; utilise[i - 1] = true; }
      }
      props.push({ pdv: e.valeur, montant: montant });
    });
    var sansPdv = els.filter(function (e, i) { return e.type === 'montant' && !utilise[i]; });
    return { props: props, montantsSeuls: sansPdv.map(function (e) { return e.valeur; }) };
  }

  function espace(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ' '); }
  function fmtPdv(d) { return d.replace(/(\d{2})(?=\d)/g, '$1 '); }

  /**
   * @param {{expediteur:string, message:string, heure?:string}} sms
   * @return {Array<{tile:?string, pdv:string, montant:?number, heure:string, ref:string, libelle:string, rectification:boolean, pdvExpediteur:boolean}>}
   */
  function analyser(sms) {
    var texte = String(sms.message || '');
    var expediteur = String(sms.expediteur || '');
    var nomme = /[a-z]/i.test(expediteur);
    // SMS de l'opérateur (Orange, OrangeMoney…) : seulement les réceptions / dépôts / transferts
    if (nomme && !/(re[çc]u|d[ée]p[oô]t|transfert)/i.test(texte)) return [];

    var retour = /\bretours?\b/i.test(texte);
    var rectif = /rectif/i.test(texte);
    var tile = retour ? 'retour_uv:especes' : null;
    var refMatch = texte.match(/\bID\s*:\s*([A-Z0-9][A-Z0-9.\-]{5,})/i);
    var ref = refMatch ? refMatch[1].replace(/\.$/, '') : '';
    var base = { tile: tile, heure: sms.heure || '', ref: ref, rectification: rectif };

    var r = paires(elements(texte));
    var liste = r.props.map(function (p) { return Object.assign({ pdv: p.pdv, montant: p.montant, pdvExpediteur: false }, base); });

    // Montant sans numéro dans le texte : le PDV est l'expéditeur (« 13.229uv », « Versement 20.000 »)
    if (!liste.length && r.montantsSeuls.length) {
      var exp = nomme ? null : numeroTelephone(expediteur);
      r.montantsSeuls.forEach(function (m) {
        liste.push(Object.assign({ pdv: exp || '', montant: m, pdvExpediteur: !!exp }, base));
      });
    }

    liste.forEach(function (s) {
      var morceaux = [];
      if (s.rectification) morceaux.push('Rectification');
      if (s.tile) morceaux.push('Retour');
      else if (/versement/i.test(texte)) morceaux.push('Versement');
      if (s.pdv) morceaux.push(fmtPdv(s.pdv) + (s.pdvExpediteur ? ' (expéditeur)' : ''));
      // Montant très petit (« 50 », « 250 ») : souvent écrit en milliers, à vérifier avec le PDV
      s.aVerifier = !!s.montant && s.montant < 1000;
      if (s.montant) morceaux.push(espace(s.montant) + ' F' + (s.aVerifier ? ' ⚠ à vérifier' : ''));
      s.libelle = morceaux.join(' · ');
    });
    return liste;
  }

  /** Paramètres d'adresse pour préremplir la page Saisie (?type_op=…&reglement=…&pdv=…&montant=…&heure=…&ref=…). */
  function parametresSaisie(s) {
    var p = [];
    if (s.tile) {
      var t = s.tile.split(':');
      p.push('type_op=' + encodeURIComponent(t[0]), 'reglement=' + encodeURIComponent(t[1]));
    }
    if (s.pdv) p.push('pdv=' + encodeURIComponent(s.pdv));
    if (s.montant) p.push('montant=' + encodeURIComponent(s.montant));
    if (s.heure) p.push('heure=' + encodeURIComponent(s.heure));
    if (s.ref) p.push('ref=' + encodeURIComponent(s.ref));
    return p.join('&');
  }

  window.SmsAnalyse = { analyser: analyser, parametresSaisie: parametresSaisie };
})();
