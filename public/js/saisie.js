/* Saisie des opérations : tuiles, aides et garde-fous (même comportement que l'application d'origine).
   Les règles définitives (soldes, verrous) sont toujours vérifiées par le serveur. */
(function () {
  'use strict';
  const D = window.SAISIE || {};
  const form = document.getElementById('opForm');
  if (!form) return;

  const $ = (id) => document.getElementById(id);
  const tileInput = $('tileInput');
  const pdvInput = $('pdvInput');
  const pdvHint = $('pdvLookupHint');
  const pdvGuard = $('pdvGuardBar');
  const pdvDebt = $('pdvDebtAlert');
  const montantInput = $('montantInput');
  const preview = $('montantPreview');
  const thousands = $('thousandsGuard');
  const compteInput = $('compteInput');
  const compteSelect = $('compteTdpSelect');
  const autoWrap = $('autoReceiveTdpWrap');


  const fmt = (n) => Math.round(Math.abs(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  const fcfa = (n, signed = false) => (n < 0 ? '−' : signed && n > 0 ? '+' : '') + fmt(n) + ' F';
  const spaced = (n) => Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  const digits = (s) => String(s || '').replace(/\D/g, '');
  const parseMontant = () => { const d = digits(montantInput.value); return d === '' ? null : parseInt(d, 10); };
  const fmtPdv = (d) => d.replace(/(\d{2})(?=\d)/g, '$1 ');
  // Échappement HTML des données venant de la base ou d'un import (noms de PDV, de tête de pont…)
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
  const showGuard = (el, html, danger) => { el.innerHTML = html; el.className = 'inline-guard' + (danger ? ' guard-danger' : ''); };
  const hideGuard = (el) => { if (el) { el.innerHTML = ''; el.className = 'inline-guard hidden'; } };

  /* Garde-fou « montant en milliers » (mêmes bornes que le serveur) */
  const confirmInput = $('montantConfirme');
  const [PETIT_MIN, PETIT_MAX] = D.petitMontant || [100, 25000];
  const needsThousandsChoice = (m) => m !== null && m >= PETIT_MIN && m <= PETIT_MAX
    && !(D.editingId && Number(D.editingMontant) === m); // modification sans changer le montant
  // Montant anormalement élevé (erreur de zéros) : confirmation obligatoire aussi
  const MONTANT_ELEVE = Number(D.montantEleve || 20000000);
  const needsBigChoice = (m) => m !== null && m >= MONTANT_ELEVE && !(D.editingId && Number(D.editingMontant) === m);
  const needsAmountChoice = (m) => needsThousandsChoice(m) || needsBigChoice(m);
  const pdvNewInput = $('pdvNouveauConfirme');
  const shake = (el) => {
    el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    el.classList.add('guard-shake');
    setTimeout(() => el.classList.remove('guard-shake'), 600);
  };

  function deltas(type, reglement, m) {
    let c = 0, u = 0;
    switch (type) {
      case 'achat_uv': u = -m; if (reglement === 'especes') c = m; break;
      case 'retour_uv': u = m; if (reglement === 'especes') c = -m; break;
      case 'reglement_especes': case 'apport_caisse': c = m; break;
      case 'annulation_uv': case 'appro_uv': u = m; break;
      case 'envoi_uv': u = -m; break;
      case 'depot_caisse': c = -m; break;
    }
    return { c, u };
  }
  const tile = () => (D.tiles || {})[tileInput.value] || null;

  /* ---------- Tuiles ---------- */
  function selectTile(key, focus = true) {
    const t = (D.tiles || {})[key];
    if (!t) return;
    tileInput.value = key;
    document.querySelectorAll('[data-tile-key]').forEach((b) => b.classList.toggle('active', b.dataset.tileKey === key));
    $('opExplainText').textContent = t.description;
    $('opExplainImpacts').innerHTML = t.impacts.map(([l, tone]) => `<span class="impact-chip impact-${tone}">${l}</span>`).join('');
    $('pdvFieldWrap').classList.toggle('hidden', !t.needs_pdv);
    $('compteFieldWrap').classList.toggle('hidden', t.needs_pdv);
    if (!t.needs_pdv) {
      $('compteLabel').textContent = t.compte_label || 'Compte / origine';
      compteInput.placeholder = t.compte_placeholder || 'Opérateur / Banque';
      // Seul un « Envoi d'UV » par la tête de pont peut viser une autre tête de pont (transfert lié) ;
      // les réceptions venant d'une tête de pont arrivent d'elles-mêmes, à accepter dans « Opérations ».
      const tdpCapable = t.type_op === 'envoi_uv' && !D.isAgent;
      compteSelect.classList.toggle('hidden', !tdpCapable || compteSelect.options.length <= 1);
      if (!tdpCapable) compteSelect.value = '';
      $('compteHelper').textContent = t.type_op === 'envoi_uv' ? 'Transfert sortant (hors vente PDV)' : t.type_op === 'appro_uv' ? 'Approvisionnement (opérateur, banque). Un envoi d’une tête de pont arrive tout seul dans « Opérations ».' : 'Opération hors PDV';
    }
    syncCompteSelect();
    refresh();
    if (focus) (t.needs_pdv ? pdvInput : montantInput).focus();
  }
  document.querySelectorAll('[data-tile-key]').forEach((b) => b.addEventListener('click', () => selectTile(b.dataset.tileKey)));

  function syncCompteSelect() {
    if (!compteSelect) return;
    const t = tile();
    const opt = compteSelect.selectedOptions[0];
    if (opt && opt.value) compteInput.value = opt.dataset.label || opt.textContent;
    compteInput.classList.toggle('hidden', Boolean(opt && opt.value));
    if (autoWrap) {
      // Envoi vers une tête de pont : transfert lié, que le destinataire devra accepter
      const show = t && t.type_op === 'envoi_uv' && Boolean(opt && opt.value);
      autoWrap.classList.toggle('hidden', !show);
      if (show) autoWrap.querySelector('[data-dest]').textContent = opt.textContent;
    }
  }
  compteSelect?.addEventListener('change', () => {
    if (!compteSelect.value) compteInput.value = '';
    syncCompteSelect();
  });

  /* ---------- Montant ---------- */
  function formatMontantField() {
    const d = digits(montantInput.value);
    montantInput.value = d === '' ? '' : spaced(parseInt(d, 10));
  }
  montantInput.addEventListener('input', () => { formatMontantField(); refresh(); });
  // Boutons « + » : on ajoute au montant déjà saisi pour composer vite (ex. +1 M +500 000 = 1 500 000)
  document.querySelectorAll('[data-quick-amt]').forEach((b) =>
    b.addEventListener('click', () => {
      const add = parseInt(b.dataset.quickAmt, 10);
      let current = parseMontant() || 0;
      // Un petit montant déjà tapé (probablement en milliers) ne doit pas fausser l'addition
      if (needsThousandsChoice(current) && Number(confirmInput.value) !== current) current = 0;
      montantInput.value = spaced(current + add);
      refresh();
      b.classList.remove('quick-amt-pop');
      void b.offsetWidth; // relance l'animation
      b.classList.add('quick-amt-pop');
    })
  );
  $('montantResetBtn')?.addEventListener('click', () => {
    montantInput.value = '';
    confirmInput.value = '';
    refresh();
    montantInput.focus();
  });
  $('opClearBtn').addEventListener('click', () => {
    pdvInput.value = '';
    montantInput.value = '';
    compteInput.value = '';
    if (compteSelect) compteSelect.value = '';
    ['heureInput', 'refInput', 'commentaireInput'].forEach((id) => { if ($(id)) $(id).value = ''; });
    pdvInput.classList.remove('input-invalid');
    montantInput.classList.remove('input-invalid');
    pdvHint.textContent = '';
    hideGuard(pdvGuard); hideGuard(pdvDebt);
    syncCompteSelect();
    refresh();
    (tile()?.needs_pdv ? pdvInput : montantInput).focus();
  });

  function refresh() {
    const t = tile();
    const m = parseMontant();

    // Garde-fou milliers : entre 100 et 25 000 F, il faut choisir explicitement (« × 1 000 » ou « montant exact »)
    if (needsThousandsChoice(m)) {
      const ok = confirmInput.value !== '' && Number(confirmInput.value) === m;
      if (ok) {
        showGuard(thousands, `<span>✓ Montant de <strong>${fcfa(m)}</strong> confirmé comme exact.</span><button type="button" id="applyThousandsBtn">Non : × 1 000 → ${fcfa(m * 1000)}</button>`);
      } else {
        showGuard(thousands,
          `<span><strong>Montant en milliers ?</strong> ${fcfa(m)} semble très petit. Les SMS « Retour 1300 » valent 1 300 000 F.</span>`
          + `<button type="button" id="applyThousandsBtn" class="guard-main">× 1 000 → ${fcfa(m * 1000)}</button>`
          + `<button type="button" id="keepAmountBtn" class="guard-sec">Le montant est exact : ${fcfa(m)}</button>`, true);
        $('keepAmountBtn').addEventListener('click', () => { confirmInput.value = String(m); refresh(); });
      }
      $('applyThousandsBtn').addEventListener('click', () => {
        montantInput.value = spaced(m * 1000);
        confirmInput.value = '';
        refresh();
        montantInput.focus();
      });
    } else if (needsBigChoice(m)) {
      if (confirmInput.value !== '' && Number(confirmInput.value) === m) {
        showGuard(thousands, `<span>✓ Montant élevé de <strong>${fcfa(m)}</strong> confirmé comme exact.</span>`);
      } else {
        showGuard(thousands,
          `<span><strong>Montant très élevé :</strong> ${fcfa(m)}. Vérifiez le nombre de zéros (« 2 million 500 » = 2 500 000 F).</span>`
          + `<button type="button" id="keepAmountBtn" class="guard-sec">Le montant est exact : ${fcfa(m)}</button>`, true);
        $('keepAmountBtn').addEventListener('click', () => { confirmInput.value = String(m); refresh(); });
      }
    } else {
      hideGuard(thousands);
    }

    montantInput.classList.remove('input-invalid');
    preview.className = 'field-helper muted';
    if (!t || !D.available) { preview.textContent = D.isAgent ? 'Saisie bloquée : aucun solde ouvert sur votre tête de pont' : ''; if (D.isAgent) preview.className = 'field-helper error'; return; }
    const pend = D.isAgent ? ' · En attente' : '';
    const probe = deltas(t.type_op, t.reglement, 1);
    const { c, u } = deltas(t.type_op, t.reglement, m || 0);
    if (probe.u < 0) {
      if (m && D.available.uv + u < 0) {
        preview.textContent = `Stock d'UV insuffisant sur la tête de pont : disponible ${fcfa(D.available.uv)}, demandé ${fcfa(m)}.`;
        preview.className = 'field-helper error';
        montantInput.classList.add('input-invalid');
      } else {
        preview.textContent = `Disponible UV : ${fcfa(D.available.uv)}${pend}`;
      }
    } else if (probe.c < 0) {
      if (m && D.available.especes + c < 0) {
        preview.textContent = `Solde caisse (espèces) insuffisant sur la tête de pont : disponible ${fcfa(D.available.especes)}, demandé ${fcfa(m)}.`;
        preview.className = 'field-helper error';
        montantInput.classList.add('input-invalid');
      } else {
        preview.textContent = `Disponible caisse : ${fcfa(D.available.especes)}${pend}`;
      }
    } else {
      preview.textContent = m ? `${fcfa(m)}${pend}` : '';
    }
  }

  /* ---------- PDV ---------- */
  let pdvMap = null;
  let pdvLoading = null;
  function loadPdvs() {
    if (pdvMap) return Promise.resolve();
    if (!pdvLoading) {
      pdvLoading = fetch(D.pdvLookupUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then((r) => (r.ok ? r.json() : {}))
        .then((j) => { pdvMap = j || {}; })
        .catch(() => { pdvMap = {}; });
    }
    return pdvLoading;
  }
  function nearPdv(d) {
    for (const num of Object.keys(pdvMap || {})) {
      if (num.length !== 8 || num === d) continue;
      let diff = 0;
      for (let i = 0; i < 8 && diff < 2; i++) if (num[i] !== d[i]) diff++;
      if (diff === 1) return num;
    }
    return null;
  }

  async function pdvCheck() {
    const d = digits(pdvInput.value).slice(0, 8);
    pdvInput.value = fmtPdv(d);
    pdvInput.classList.remove('input-invalid');
    pdvHint.className = 'field-helper';
    hideGuard(pdvGuard); hideGuard(pdvDebt);
    if (d.length === 0) { pdvHint.textContent = ''; return; }
    if (d.length < 8) { pdvHint.textContent = `${d.length}/8 chiffres`; pdvHint.className = 'field-helper muted'; return; }

    const tdpHit = (D.tdpNumbers || []).find((t) => t.numero === d);
    if (tdpHit) {
      pdvHint.textContent = '';
      showGuard(pdvGuard, `<span>Ce numéro est celui de la tête de pont <strong>${esc(tdpHit.nom)}</strong> : utilisez « Envoi d'UV » ou « Réception d'UV ».</span>`, true);
      pdvInput.classList.add('input-invalid');
      return;
    }
    await loadPdvs();
    if (Object.prototype.hasOwnProperty.call(pdvMap, d)) {
      pdvHint.textContent = pdvMap[d] ? pdvMap[d] : 'PDV répertorié (sans nom)';
    } else if (D.editingPdv === d || pdvNewInput.value === d) {
      pdvHint.textContent = D.editingPdv === d ? 'PDV de l\'opération modifiée.' : '✓ Nouveau PDV confirmé : il sera ajouté à l\'annuaire.';
      pdvHint.className = 'field-helper muted';
    } else {
      // Numéro inconnu : faute de frappe probable → confirmation obligatoire (sinon faux PDV et fausse dette)
      pdvHint.textContent = '';
      const near = nearPdv(d);
      const nearHtml = near
        ? ` Vouliez-vous dire <strong>${fmtPdv(near)}</strong>${pdvMap[near] ? ` (${esc(pdvMap[near])})` : ''} ? <button type="button" id="usePdvSuggest" class="guard-main">Utiliser ${fmtPdv(near)}</button>`
        : '';
      showGuard(pdvGuard, `<span><strong>PDV inconnu :</strong> ${fmtPdv(d)} n'est pas dans l'annuaire.${nearHtml}</span>`
        + `<button type="button" id="confirmNewPdv" class="guard-sec">Oui, c'est un nouveau PDV</button>`, true);
      $('usePdvSuggest')?.addEventListener('click', () => { pdvInput.value = fmtPdv(near); pdvCheck(); });
      $('confirmNewPdv').addEventListener('click', () => { pdvNewInput.value = d; pdvCheck(); });
    }
    const debt = (D.debts || {})[d];
    if (debt) {
      showGuard(pdvDebt, `<span>Dette non soldée : <strong>${fcfa(debt.reste_du)}</strong> · ${debt.never_returned ? 'aucun paiement depuis le dernier crédit' : `dernier paiement le ${esc(debt.last_retour_date || '—')}`} · retard ${debt.days_overdue} j</span>`, debt.days_overdue >= 3);
    }
  }
  pdvInput.addEventListener('input', pdvCheck);
  pdvInput.addEventListener('focus', loadPdvs, { once: true });
  if (pdvInput.value) pdvCheck();

  /* ---------- Confirmations avant envoi ---------- */
  let sending = false;
  const submitBtn = $('opSubmitBtn');
  const submitLabel = submitBtn.textContent;
  let slowTimer = null;

  // Retour arrière du navigateur (page restaurée depuis le cache) : rendre le bouton à nouveau utilisable.
  window.addEventListener('pageshow', (ev) => {
    if (!ev.persisted) return;
    sending = false;
    clearTimeout(slowTimer);
    submitBtn.disabled = false;
    submitBtn.classList.remove('is-sending');
    submitBtn.textContent = submitLabel;
  });

  form.addEventListener('submit', (e) => {
    // Un envoi est déjà en cours (connexion lente) : on ignore tout nouvel appui.
    if (sending) { e.preventDefault(); return; }
    const t = tile();
    const m = parseMontant();

    // Montant suspect (trop petit ou trop grand) non confirmé : on bloque et on montre le choix à faire
    if (needsAmountChoice(m) && Number(confirmInput.value) !== m) {
      e.preventDefault();
      refresh();
      shake(thousands);
      ($('applyThousandsBtn') || $('keepAmountBtn'))?.focus();
      if (window.showToast) window.showToast(`Montant de ${fcfa(m)} : vérifiez-le et confirmez-le avant d'enregistrer.`, 'error');
      return;
    }
    // Numéro de PDV inconnu non confirmé
    const dPdv = t && t.needs_pdv ? digits(pdvInput.value) : '';
    if (dPdv.length === 8 && pdvMap && !Object.prototype.hasOwnProperty.call(pdvMap, dPdv) && pdvNewInput.value !== dPdv && D.editingPdv !== dPdv) {
      e.preventDefault();
      pdvCheck();
      shake(pdvGuard);
      if (window.showToast) window.showToast(`PDV ${fmtPdv(dPdv)} inconnu : corrigez le numéro ou confirmez le nouveau PDV.`, 'error');
      return;
    }
    const d = t && t.needs_pdv ? digits(pdvInput.value) : '';
    if (!t || !m) return;

    if (t.type_op === 'achat_uv' && t.reglement === 'credit' && d && (D.debts || {})[d]) {
      const debt = D.debts[d];
      const ok = window.confirm(
        `Alerte impayé sur le PDV ${fmtPdv(d)}${debt.responsable ? ` (${debt.responsable})` : ''} !\n\n` +
          `• Dette actuelle non soldée : ${fcfa(debt.reste_du)}\n` +
          `• Statut : ${debt.never_returned ? 'Aucun retour / paiement depuis le dernier crédit' : `Dernier retour le ${debt.last_retour_date}`}\n` +
          `• Retard : ${debt.days_overdue} jour(s)\n\n` +
          `Voulez-vous quand même accorder un nouveau crédit de ${fcfa(m)} ?`
      );
      if (!ok) { e.preventDefault(); return; }
    }

    const dup = (D.dayOps || []).find(
      (o) => o.id !== D.editingId && o.type_op === t.type_op && o.reglement === t.reglement && Number(o.montant) === m && (o.pdv_numero || '') === d
    );
    if (dup && !window.confirm(
      `Doublon potentiel détecté !\nUne opération identique (${fcfa(m)}${d ? ` · PDV ${fmtPdv(d)}` : ''}) existe déjà aujourd'hui à ${dup.heure || '—'}.\n\nVoulez-vous quand même l'enregistrer ?`
    )) {
      e.preventDefault();
      return;
    }
    sending = true;
    // Désactivé juste après le départ de l'envoi (un bouton désactivé trop tôt ne serait pas transmis).
    setTimeout(() => { submitBtn.disabled = true; }, 0);
    submitBtn.classList.add('is-sending');
    submitBtn.textContent = 'Enregistrement…';
    form.setAttribute('aria-busy', 'true');
    slowTimer = setTimeout(() => {
      submitBtn.textContent = 'Connexion lente… patientez';
      if (window.showToast) window.showToast("Connexion lente : l'enregistrement est en cours, n'appuyez pas une seconde fois.");
    }, 4000);
  });

  /* Remplissage depuis un SMS (panneau « SMS du jour ») : l'agent vérifie puis enregistre lui-même,
     avec les contrôles habituels (PDV inconnu, montant en milliers, doublon, dette…). */
  window.saisieRemplir = function (s) {
    const tiles = D.tiles || {};
    const cur = tile();
    if (s.tile && tiles[s.tile]) {
      // Un retour est déjà choisi (espèces, paiement en UV, doublon) : on garde le choix de l'agent
      const dejaRetour = cur && (cur.type_op === 'retour_uv' || cur.type_op === 'annulation_uv') && tiles[s.tile].type_op === 'retour_uv';
      if (!dejaRetour) selectTile(s.tile, false);
    } else if (s.pdv && cur && !cur.needs_pdv) {
      selectTile('achat_uv:especes', false); // opération hors PDV choisie : on revient sur une opération PDV
    }
    const t = tile();
    if (t && t.needs_pdv) {
      pdvInput.value = s.pdv ? fmtPdv(String(s.pdv)) : '';
      pdvNewInput.value = '';
      pdvCheck();
    }
    montantInput.value = s.montant ? spaced(Number(s.montant)) : '';
    confirmInput.value = '';
    const heure = $('heureInput');
    const ref = $('refInput');
    if (heure) heure.value = s.heure || '';
    if (ref) ref.value = s.ref || '';
    if ((s.heure || s.ref) && heure) heure.closest('details')?.setAttribute('open', '');
    refresh();
    [pdvInput, montantInput].forEach((el) => {
      el.classList.remove('rempli-sms');
      void el.offsetWidth; // relance l'animation
      el.classList.add('rempli-sms');
    });
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
    ((t && t.needs_pdv && !s.pdv) ? pdvInput : montantInput).focus();
  };

  selectTile(tileInput.value, false);
})();
