/* Saisie des opérations : sélection des tuiles, aides et garde-fous.
   Les règles définitives (soldes, verrous) sont toujours vérifiées par le serveur. */
(function () {
  'use strict';
  const D = window.SAISIE || {};
  const form = document.getElementById('opForm');
  if (!form) return;

  const $ = (id) => document.getElementById(id);
  const tileInput = $('tileInput');
  const pdvInput = $('pdvInput');
  const pdvHint = $('pdvHint');
  const montantInput = $('montantInput');
  const montantHelp = $('montantHelp');
  const guard = $('thousandsGuard');
  const compteInput = $('compteInput');

  const fmt = (n) => Math.round(Math.abs(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  const fcfa = (n, signed = false) => (n < 0 ? '−' : signed && n > 0 ? '+' : '') + fmt(n) + ' F';
  const digits = (s) => String(s || '').replace(/\D/g, '');
  const parseMontant = () => { const d = digits(montantInput.value); return d === '' ? null : parseInt(d, 10); };
  const fmtPdv = (d) => d.replace(/(\d{2})(?=\d)/g, '$1 ');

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
  function selectTile(key) {
    const t = (D.tiles || {})[key];
    if (!t) return;
    tileInput.value = key;
    document.querySelectorAll('[data-tile]').forEach((b) => {
      const on = b.dataset.tile === key;
      b.classList.toggle('selected', on);
      b.setAttribute('aria-checked', on ? 'true' : 'false');
    });
    $('tileDescription').textContent = t.description;
    $('tileImpacts').innerHTML = t.impacts.map(([l, tone]) => `<span class="impact ${tone}">${l}</span>`).join('');
    $('pdvBlock').classList.toggle('hidden', !t.needs_pdv);
    $('compteBlock').classList.toggle('hidden', t.needs_pdv);
    if (!t.needs_pdv) {
      $('compteLabel').textContent = t.compte_label || 'Compte';
      compteInput.placeholder = t.compte_placeholder || '';
    }
    const mirror = $('mirrorBlock');
    if (mirror) {
      const show = t.type_op === 'envoi_uv' && !D.editingId && !D.isAgent && document.querySelectorAll('#mirrorTdp option').length > 0;
      mirror.classList.toggle('hidden', !show);
    }
    refresh();
    (t.needs_pdv ? pdvInput : montantInput).focus();
  }
  document.querySelectorAll('[data-tile]').forEach((b) => b.addEventListener('click', () => selectTile(b.dataset.tile)));

  /* ---------- Montant ---------- */
  function formatMontantField() {
    const d = digits(montantInput.value);
    montantInput.value = d === '' ? '' : parseInt(d, 10).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  }
  montantInput.addEventListener('input', () => { formatMontantField(); refresh(); });
  document.querySelectorAll('[data-quick]').forEach((b) =>
    b.addEventListener('click', () => {
      if (b.dataset.quick === 'clear') montantInput.value = '';
      else montantInput.value = String((parseMontant() || 0) + parseInt(b.dataset.quick, 10));
      formatMontantField();
      refresh();
      montantInput.focus();
    })
  );

  function refresh() {
    const t = tile();
    const m = parseMontant();

    // Montant probablement saisi en milliers (ex. 1 300 au lieu de 1 300 000)
    if (m !== null && m >= 100 && m <= 25000) {
      guard.classList.remove('hidden');
      guard.innerHTML = `<span>Montant en milliers ? ${fcfa(m)} semble petit.</span><button type="button" class="btn btn-sm" id="x1000">× 1 000 → ${fcfa(m * 1000)}</button>`;
      $('x1000').addEventListener('click', () => { montantInput.value = String(m * 1000); formatMontantField(); refresh(); });
    } else {
      guard.classList.add('hidden');
      guard.innerHTML = '';
    }

    montantInput.classList.remove('invalid');
    montantHelp.className = 'help';
    if (!t || !D.available) { montantHelp.textContent = ''; return; }
    const { c, u } = deltas(t.type_op, t.reglement, m || 0);
    const pend = D.isAgent ? ' (opérations en attente comprises)' : '';
    if (u < 0 || (m === null && deltas(t.type_op, t.reglement, 1).u < 0)) {
      const after = D.available.uv + u;
      montantHelp.textContent = `Stock UV disponible : ${fcfa(D.available.uv)}${pend}` + (m ? ` → après : ${fcfa(after)}` : '');
      if (m && after < 0) { montantHelp.textContent = `Stock d'UV insuffisant : disponible ${fcfa(D.available.uv)}, demandé ${fcfa(m)}.`; montantHelp.className = 'help error'; montantInput.classList.add('invalid'); }
    } else if (c < 0 || (m === null && deltas(t.type_op, t.reglement, 1).c < 0)) {
      const after = D.available.especes + c;
      montantHelp.textContent = `Espèces disponibles : ${fcfa(D.available.especes)}${pend}` + (m ? ` → après : ${fcfa(after)}` : '');
      if (m && after < 0) { montantHelp.textContent = `Solde espèces insuffisant : disponible ${fcfa(D.available.especes)}, demandé ${fcfa(m)}.`; montantHelp.className = 'help error'; montantInput.classList.add('invalid'); }
    } else {
      montantHelp.textContent = m ? fcfa(m) : '';
    }
  }

  /* ---------- PDV ---------- */
  let pdvMap = null;
  let pdvLoading = null;
  function loadPdvs() {
    if (pdvMap || pdvLoading) return pdvLoading;
    pdvLoading = fetch(D.pdvLookupUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then((r) => (r.ok ? r.json() : {}))
      .then((j) => { pdvMap = j || {}; })
      .catch(() => { pdvMap = {}; });
    return pdvLoading;
  }

  function nearPdv(d) {
    if (!pdvMap) return null;
    for (const num of Object.keys(pdvMap)) {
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
    pdvInput.classList.remove('invalid');
    pdvHint.className = 'help';
    if (d.length === 0) { pdvHint.textContent = ''; return; }
    if (d.length < 8) { pdvHint.textContent = `${d.length}/8 chiffres`; return; }

    const tdpHit = (D.tdpNumbers || []).find((t) => t.numero === d);
    if (tdpHit) {
      pdvHint.textContent = `Ce numéro est celui de la tête de pont « ${tdpHit.nom} » : utilisez « Envoi d'UV » ou « Réception d'UV ».`;
      pdvHint.className = 'help error';
      pdvInput.classList.add('invalid');
      return;
    }
    await loadPdvs();
    const parts = [];
    let cls = 'help';
    if (pdvMap && Object.prototype.hasOwnProperty.call(pdvMap, d)) {
      parts.push(pdvMap[d] ? `PDV : ${pdvMap[d]}` : 'PDV répertorié (sans nom)');
    } else {
      const near = nearPdv(d);
      if (near) { parts.push(`PDV non répertorié. Vouliez-vous dire ${fmtPdv(near)}${pdvMap[near] ? ` (${pdvMap[near]})` : ''} ?`); cls = 'help warn'; }
      else { parts.push('Nouveau PDV : il sera ajouté à l\'annuaire.'); }
    }
    const debt = (D.debts || {})[d];
    if (debt) { parts.push(`Dette en cours : ${fcfa(debt.reste_du)} · ${debt.days_overdue} jour(s)`); cls = 'help warn'; }
    pdvHint.textContent = parts.join(' · ');
    pdvHint.className = cls;
  }
  if (pdvInput) {
    pdvInput.addEventListener('input', pdvCheck);
    pdvInput.addEventListener('focus', loadPdvs, { once: true });
    if (pdvInput.value) pdvCheck();
  }

  /* ---------- Confirmations avant envoi ---------- */
  form.addEventListener('submit', (e) => {
    const t = tile();
    const m = parseMontant();
    const d = t && t.needs_pdv ? digits(pdvInput.value) : '';
    if (!t || !m) return;

    if (t.type_op === 'achat_uv' && t.reglement === 'credit' && d && (D.debts || {})[d]) {
      const debt = D.debts[d];
      const ok = window.confirm(
        `Alerte impayé sur le PDV ${fmtPdv(d)}${debt.responsable ? ` (${debt.responsable})` : ''}.\n\n` +
          `• Dette non soldée : ${fcfa(debt.reste_du)}\n• Retard : ${debt.days_overdue} jour(s)\n\n` +
          `Accorder quand même un nouveau crédit de ${fcfa(m)} ?`
      );
      if (!ok) { e.preventDefault(); return; }
    }

    const dup = (D.dayOps || []).find(
      (o) => o.id !== D.editingId && o.type_op === t.type_op && o.reglement === t.reglement && Number(o.montant) === m && (o.pdv_numero || '') === d
    );
    if (dup && !window.confirm(`Doublon possible : une opération identique (${fcfa(m)}${d ? ` · PDV ${fmtPdv(d)}` : ''}) existe déjà à ${dup.heure || '—'}.\n\nL'enregistrer quand même ?`)) {
      e.preventDefault();
      return;
    }
    $('submitBtn').disabled = true;
    $('submitBtn').textContent = 'Enregistrement…';
  });

  refresh();
})();
