/* Rapprochement : lecture locale du fichier opérateur et comparaison avec le journal validé. */
import { readSpreadsheetFile } from './lib/xlsx-reader.js';
import { detectSheetStructure, extractOperatorRows, pickBestSheetIndex, reconcileOperations } from './lib/reconcile.js';

const C = window.RAPPRO;
const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const fmt = (n) => Math.round(Math.abs(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
const fcfa = (n, s = false) => (n < 0 ? '−' : s && n > 0 ? '+' : '') + fmt(n) + ' F';
const digits8 = (s) => String(s || '').replace(/\D/g, '').slice(-8);
const LABELS = { achat_uv: 'Achat', retour_uv: 'Retour', annulation_uv: 'Retour doublon', appro_uv: "Réception d'UV", envoi_uv: "Envoi d'UV" };

const state = { wb: null, sheetIdx: 0, structure: null, journal: null, tdp: null, res: null, tab: 'missing_journal' };

function link(base, params) {
  const u = new URL(base, window.location.origin);
  Object.entries(params).forEach(([k, v]) => { if (v !== null && v !== undefined && v !== '') u.searchParams.set(k, v); });
  return u.toString();
}

async function loadJournal() {
  if (state.journal) return;
  const r = await fetch(C.opsUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
  if (!r.ok) throw new Error('Impossible de charger le journal (connexion ?).');
  const j = await r.json();
  state.journal = j.operations || [];
  state.tdp = j.tdp;
}

async function handleFile(file) {
  try {
    await loadJournal();
    const wb = await readSpreadsheetFile(file);
    if (!wb.sheets || wb.sheets.length === 0) throw new Error('Aucun onglet lisible dans ce fichier.');
    state.wb = wb;
    $('sheetSelect').innerHTML = wb.sheets.map((s, i) => `<option value="${i}">${esc(s.name)} (${s.rows.length} lignes)</option>`).join('');
    state.sheetIdx = Math.max(0, pickBestSheetIndex(wb.sheets, state.tdp));
    $('sheetSelect').value = String(state.sheetIdx);
    $('workspace').classList.remove('hidden');
    $('dropzone').classList.add('hidden');
    prepareSheet();
  } catch (e) {
    alert(`Lecture impossible : ${e.message}`);
  }
}

function prepareSheet() {
  const sheet = state.wb.sheets[state.sheetIdx];
  if (!sheet) return;
  state.structure = detectSheetStructure(sheet.rows);
  const opts = '<option value="-1">— Aucune —</option>' + state.structure.headers.map((h, i) => `<option value="${i}">${esc(h)}</option>`).join('');
  [['colRef', 'ref'], ['colPdv', 'pdv'], ['colMontant', 'montant']].forEach(([id, k]) => {
    $(id).innerHTML = opts;
    $(id).value = String(state.structure.mapping[k]);
  });
  run();
}

function run() {
  const sheet = state.wb.sheets[state.sheetIdx];
  const rows = extractOperatorRows(sheet.rows, state.structure.headerIdx, state.structure.mapping);
  const res = reconcileOperations(rows, state.journal);
  state.res = res;
  const stat = (lbl, v, bad) => `<div class="kpi"><div class="lbl">${lbl}</div><div class="val ${v > 0 && bad ? 'neg' : ''}">${v}</div></div>`;
  $('summary').innerHTML =
    stat('Rapprochées', res.counts.matched, false) +
    stat('Manquantes au journal', res.counts.missingInJournal, true) +
    stat('Écarts / anomalies', res.counts.mismatches, true) +
    stat("Absentes chez l'opérateur", res.counts.missingInOperator, true) +
    `<div class="kpi"><div class="lbl">Écart total</div><div class="val ${res.totals.ecart ? 'neg' : ''}">${fcfa(res.totals.ecart, true)}</div><div class="meta">Opérateur ${fcfa(res.totals.operator)} · journal ${fcfa(res.totals.journalUv)}</div></div>`;
  const counts = { missing_journal: res.counts.missingInJournal, mismatches: res.counts.mismatches, missing_operator: res.counts.missingInOperator, matched: res.counts.matched };
  document.querySelectorAll('#recTabs [data-tab]').forEach((a) => {
    a.textContent = a.textContent.replace(/\s*\(\d+\)$/, '') + ` (${counts[a.dataset.tab] ?? 0})`;
  });
  render();
}

function render() {
  const res = state.res;
  const head = $('recHead');
  const body = $('recBody');
  const empty = (n, msg) => `<tr><td colspan="${n}" class="empty">${msg}</td></tr>`;

  if (state.tab === 'missing_journal') {
    head.innerHTML = '<tr><th>Heure</th><th>PDV (opérateur)</th><th class="num">Montant</th><th>Réf.</th><th>Libellé</th><th class="actions">Action</th></tr>';
    body.innerHTML = res.missingInJournal.length === 0 ? empty(6, 'Aucune opération opérateur manquante dans le journal.') :
      res.missingInJournal.map((r) => `<tr>
        <td>${esc(r.heure || '—')}</td><td><strong>${esc(r.pdv || '—')}</strong></td><td class="num"><strong>${fcfa(r.montant)}</strong></td>
        <td><code>${esc(r.reference || '—')}</code></td><td>${esc(r.typeText || '—')}</td>
        <td class="actions">
          <a class="btn btn-sm btn-primary" href="${esc(link(C.saisieUrl, { type_op: r.suggestedTypeOp || 'achat_uv', reglement: r.suggestedTypeOp === 'retour_uv' ? 'especes' : r.suggestedTypeOp === 'appro_uv' ? 'banque' : r.suggestedTypeOp === 'annulation_uv' ? 'aucun' : 'especes', pdv: digits8(r.pdv), montant: r.montant, heure: r.heure, ref: r.reference, commentaire: r.typeText ? `Rapprochement : ${r.typeText}` : '' }))}">Ajouter</a>
          <a class="btn btn-sm" href="${esc(link(C.reclamationUrl, { pdv: digits8(r.pdv), categorie: 'autre', operateur: r.montant, ref: r.reference, description: `Opération opérateur (${r.heure || '—'}) absente du journal : ${r.typeText || fcfa(r.montant)}` }))}">Réclamer</a>
        </td></tr>`).join('');
    return;
  }

  if (state.tab === 'mismatches') {
    const all = [...res.amountMismatches.map((m) => ({ kind: 'amount', ...m })), ...(res.nearPdvMatches || []).map((m) => ({ kind: 'near', ...m }))];
    head.innerHTML = '<tr><th>Anomalie</th><th>PDV</th><th class="num">Opérateur</th><th class="num">Journal</th><th class="num">Écart</th><th class="actions">Action</th></tr>';
    body.innerHTML = all.length === 0 ? empty(6, 'Aucun écart ni anomalie détecté.') :
      all.map((m) => `<tr>
        <td><span class="badge ${m.kind === 'near' ? 'badge-warn' : 'badge-danger'}">${esc(m.note || 'Écart')}</span><span class="sub"><code>${esc(m.operator.reference || '—')}</code></span></td>
        <td><strong>${esc(m.operator.pdv || m.journal.pdv_numero || '—')}</strong>${m.kind === 'near' ? `<span class="sub">Journal : ${esc(m.journal.pdv_numero)}</span>` : ''}</td>
        <td class="num">${fcfa(m.operator.montant)}</td><td class="num">${fcfa(m.journal.montant)}</td>
        <td class="num"><strong class="neg">${m.kind === 'near' ? 'N° PDV' : fcfa(m.diff, true)}</strong></td>
        <td class="actions"><a class="btn btn-sm" href="${esc(link(C.reclamationUrl, { operation_id: m.journal.id, pdv: digits8(m.operator.pdv || m.journal.pdv_numero), categorie: m.kind === 'near' ? 'erreur_numero_pdv' : 'ecart_montant', declare: m.journal.montant, operateur: m.operator.montant, ref: m.operator.reference || m.journal.reference_op, description: m.note || 'Écart journal / opérateur' }))}">Réclamer</a></td>
      </tr>`).join('');
    return;
  }

  if (state.tab === 'missing_operator') {
    head.innerHTML = '<tr><th>Heure</th><th>Opération</th><th>PDV / compte</th><th class="num">Montant</th><th>Réf.</th><th class="actions">Action</th></tr>';
    body.innerHTML = res.missingInOperator.length === 0 ? empty(6, "Toutes les opérations UV du journal figurent dans le fichier opérateur.") :
      res.missingInOperator.map((j) => `<tr>
        <td>${esc(j.heure || '—')}</td><td>${esc(LABELS[j.type_op] || j.type_op)}</td><td><strong>${esc(j.pdv_numero || j.compte_libelle || '—')}</strong></td>
        <td class="num">${fcfa(j.montant)}</td><td><code>${esc(j.reference_op || '—')}</code></td>
        <td class="actions"><a class="btn btn-sm btn-primary" href="${esc(link(C.reclamationUrl, { operation_id: j.id, pdv: j.pdv_numero, categorie: 'retour_non_confirme', declare: j.montant, operateur: 0, ref: j.reference_op, description: `${LABELS[j.type_op] || j.type_op} de ${fcfa(j.montant)} non confirmé dans le relevé opérateur (${j.heure || '—'}).` }))}">Réclamer</a></td>
      </tr>`).join('');
    return;
  }

  head.innerHTML = '<tr><th>Heure</th><th>PDV</th><th class="num">Montant</th><th>Réf.</th><th>Correspondance</th></tr>';
  body.innerHTML = res.matched.length === 0 ? empty(5, 'Aucune correspondance trouvée.') :
    res.matched.map((m) => `<tr><td>${esc(m.journal.heure || m.operator.heure || '—')}</td><td><strong>${esc(m.journal.pdv_numero || m.operator.pdv || '—')}</strong></td>
      <td class="num">${fcfa(m.operator.montant)}</td><td><code>${esc(m.operator.reference || m.journal.reference_op || '—')}</code></td><td><span class="badge badge-ok">${esc(m.matchBy)}</span></td></tr>`).join('');
}

/* ---------- Événements ---------- */
const drop = $('dropzone');
$('pickBtn').addEventListener('click', () => $('fileInput').click());
$('fileInput').addEventListener('change', (e) => { if (e.target.files[0]) handleFile(e.target.files[0]); });
drop.addEventListener('dragover', (e) => { e.preventDefault(); drop.classList.add('over'); });
drop.addEventListener('dragleave', () => drop.classList.remove('over'));
drop.addEventListener('drop', (e) => { e.preventDefault(); drop.classList.remove('over'); if (e.dataTransfer.files[0]) handleFile(e.dataTransfer.files[0]); });
$('sheetSelect').addEventListener('change', (e) => { state.sheetIdx = Number(e.target.value) || 0; prepareSheet(); });
[['colRef', 'ref'], ['colPdv', 'pdv'], ['colMontant', 'montant']].forEach(([id, k]) =>
  $(id).addEventListener('change', () => { state.structure.mapping[k] = Number($(id).value); run(); }));
document.querySelectorAll('#recTabs [data-tab]').forEach((a) => a.addEventListener('click', (e) => {
  e.preventDefault();
  state.tab = a.dataset.tab;
  document.querySelectorAll('#recTabs [data-tab]').forEach((x) => x.classList.toggle('active', x === a));
  render();
}));
$('clearBtn').addEventListener('click', () => {
  state.wb = null; state.res = null; $('fileInput').value = '';
  $('workspace').classList.add('hidden'); $('dropzone').classList.remove('hidden');
});
