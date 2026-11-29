/* Rapprochement : lecture locale du fichier opérateur et comparaison avec le journal validé. */
import { readSpreadsheetFile } from './lib/xlsx-reader.js';
import { detectSheetStructure, extractOperatorRows, pickBestSheetIndex, reconcileOperations } from './lib/reconcile.js';

const C = window.RAPPRO;
const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
const fmt = (n) => Math.round(Math.abs(n)).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
const formatF = (n, opts = {}) => (n < 0 ? '−' : opts.signed && n > 0 ? '+' : '') + fmt(n) + ' F';
const digits8 = (s) => String(s || '').replace(/\D/g, '').slice(-8);
const LABELS = { achat_uv: 'Achat', retour_uv: 'Retour', annulation_uv: 'Retour doublon', appro_uv: "Réception d'UV", envoi_uv: "Envoi d'UV" };
const REGLEMENT_FOR = { achat_uv: 'especes', retour_uv: 'especes', appro_uv: 'banque', annulation_uv: 'aucun', envoi_uv: 'banque' };

const state = { wb: null, sheetIdx: 0, structure: null, journal: null, tdp: null, res: null, tab: 'missing_journal' };

function link(base, params) {
  const u = new URL(base, window.location.origin);
  Object.entries(params).forEach(([k, v]) => { if (v !== null && v !== undefined && v !== '') u.searchParams.set(k, v); });
  return u.toString();
}
function toast(msg, type) { if (window.showToast) window.showToast(msg, type); }

async function loadJournal() {
  if (state.journal) return;
  const r = await fetch(C.opsUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
  if (!r.ok) throw new Error('impossible de charger le journal (connexion ?)');
  const j = await r.json();
  state.journal = j.operations || [];
  state.tdp = j.tdp;
}

async function handleOperatorFile(file) {
  try {
    await loadJournal();
    const wb = await readSpreadsheetFile(file);
    if (!wb.sheets || wb.sheets.length === 0) throw new Error('Aucun onglet lisible trouvé dans ce fichier.');
    state.wb = wb;
    $('sheetSelect').innerHTML = wb.sheets.map((s, i) => `<option value="${i}">${esc(s.name)} (${s.rows.length} lignes)</option>`).join('');
    state.sheetIdx = Math.max(0, pickBestSheetIndex(wb.sheets, state.tdp));
    $('sheetSelect').value = String(state.sheetIdx);
    $('reconcileWorkspace').classList.remove('hidden');
    prepareSheetAndReconcile();
    toast(`Fichier « ${file.name} » analysé localement.`);
  } catch (err) {
    toast(`Erreur lecture fichier : ${err.message}`, 'error');
  }
}

function prepareSheetAndReconcile() {
  const sheet = state.wb.sheets[state.sheetIdx];
  if (!sheet) return;
  state.structure = detectSheetStructure(sheet.rows);
  const opts = '<option value="-1">— Aucune —</option>' + state.structure.headers.map((h, i) => `<option value="${i}">${esc(h)}</option>`).join('');
  [['colRefSelect', 'ref'], ['colPdvSelect', 'pdv'], ['colMontantSelect', 'montant']].forEach(([id, k]) => {
    $(id).innerHTML = opts;
    $(id).value = String(state.structure.mapping[k]);
  });
  runCurrentReconciliation();
}

function runCurrentReconciliation() {
  const sheet = state.wb.sheets[state.sheetIdx];
  const rows = extractOperatorRows(sheet.rows, state.structure.headerIdx, state.structure.mapping);
  const res = reconcileOperations(rows, state.journal);
  state.res = res;

  $('reconcileSummary').innerHTML = `
    <div class="rec-stat"><div class="lbl">Rapprochées</div><div class="val" style="color:var(--ok)">${res.counts.matched}</div></div>
    <div class="rec-stat"><div class="lbl">Manquantes journal</div><div class="val" style="color:${res.counts.missingInJournal > 0 ? 'var(--danger)' : 'var(--ok)'}">${res.counts.missingInJournal}</div></div>
    <div class="rec-stat"><div class="lbl">Écarts montant</div><div class="val" style="color:${res.counts.mismatches > 0 ? 'var(--warning)' : 'var(--ok)'}">${res.counts.mismatches}</div></div>
    <div class="rec-stat"><div class="lbl">Absentes opérateur (UV)</div><div class="val" style="color:${res.counts.missingInOperator > 0 ? 'var(--warning)' : 'var(--ok)'}">${res.counts.missingInOperator}</div></div>`;

  const tabCounts = { missing_journal: res.counts.missingInJournal, mismatches: res.counts.mismatches, missing_operator: res.counts.missingInOperator, matched: res.counts.matched };
  document.querySelectorAll('#reconcileTabs [data-rec-tab]').forEach((b) => {
    b.textContent = b.textContent.replace(/\s*\(\d+\)$/, '') + ` (${tabCounts[b.dataset.recTab] ?? 0})`;
  });
  renderReconcileTable();
}

function renderReconcileTable() {
  const res = state.res;
  if (!res) return;
  const thead = $('reconcileHead');
  const tbody = $('reconcileBody');
  const empty = (n, msg) => `<tr><td colspan="${n}" class="empty-cell">${msg}</td></tr>`;

  if (state.tab === 'missing_journal') {
    thead.innerHTML = '<tr><th>Heure</th><th>PDV (opérateur)</th><th class="num">Montant</th><th>Réf.</th><th>Libellé</th><th style="text-align:right">Action</th></tr>';
    tbody.innerHTML = res.missingInJournal.length === 0 ? empty(6, 'Aucune opération opérateur manquante dans le journal.') :
      res.missingInJournal.map((r) => {
        const type = r.suggestedTypeOp || 'achat_uv';
        const add = link(C.saisieUrl, { type_op: type, reglement: REGLEMENT_FOR[type] || 'especes', pdv: digits8(r.pdv), montant: r.montant, heure: r.heure, ref: r.reference, commentaire: r.typeText ? `Rapprochement : ${r.typeText}` : '' });
        const claim = link(C.reclamationUrl, { pdv: digits8(r.pdv), categorie: 'autre', operateur: r.montant, ref: r.reference, description: `Opération opérateur (${r.heure || '—'}) absente du journal : ${r.typeText || formatF(r.montant)}` });
        return `<tr>
          <td>${esc(r.heure || '—')}</td>
          <td><strong>${esc(r.pdv || '—')}</strong></td>
          <td class="num"><strong>${formatF(r.montant)}</strong></td>
          <td><code>${esc(r.reference || '—')}</code></td>
          <td>${esc(r.typeText || '—')}</td>
          <td class="cell-actions"><a class="btn btn-sm btn-primary" href="${esc(add)}">Ajouter</a> <a class="btn btn-sm" href="${esc(claim)}">Réclamer</a></td>
        </tr>`;
      }).join('');
    return;
  }

  if (state.tab === 'mismatches') {
    const all = [...res.amountMismatches.map((m) => ({ kind: 'amount', ...m })), ...(res.nearPdvMatches || []).map((m) => ({ kind: 'near_pdv', ...m }))];
    thead.innerHTML = '<tr><th>Anomalie / Réf.</th><th>PDV</th><th class="num">Opérateur</th><th class="num">Journal</th><th class="num">Écart</th><th style="text-align:right">Action</th></tr>';
    tbody.innerHTML = all.length === 0 ? empty(6, 'Aucun écart ni anomalie détecté.') :
      all.map((m) => {
        const claim = link(C.reclamationUrl, { operation_id: m.journal.id, pdv: digits8(m.operator.pdv || m.journal.pdv_numero), categorie: m.kind === 'near_pdv' ? 'erreur_numero_pdv' : 'ecart_montant', declare: m.journal.montant, operateur: m.operator.montant, ref: m.operator.reference || m.journal.reference_op, description: m.note || `Écart constaté entre journal (${formatF(m.journal.montant)}) et opérateur (${formatF(m.operator.montant)})` });
        return `<tr>
          <td><span class="badge ${m.kind === 'near_pdv' ? 'badge-warn' : 'badge-danger'}">${esc(m.note || 'Écart')}</span><span class="cell-sub"><code>${esc(m.operator.reference || '—')}</code></span></td>
          <td><strong>${esc(m.operator.pdv || m.journal.pdv_numero || '—')}</strong>${m.kind === 'near_pdv' ? `<span class="cell-sub">Journal : ${esc(m.journal.pdv_numero)}</span>` : ''}</td>
          <td class="num">${formatF(m.operator.montant)}</td>
          <td class="num">${formatF(m.journal.montant)}</td>
          <td class="num"><strong style="color:var(--danger)">${m.kind === 'near_pdv' ? 'N° PDV' : formatF(m.diff, { signed: true })}</strong></td>
          <td class="cell-actions"><a class="btn btn-sm" href="${esc(claim)}">Réclamer</a></td>
        </tr>`;
      }).join('');
    return;
  }

  if (state.tab === 'missing_operator') {
    thead.innerHTML = '<tr><th>Heure</th><th>Opération</th><th>PDV / compte</th><th class="num">Montant</th><th>Réf.</th><th style="text-align:right">Action</th></tr>';
    tbody.innerHTML = res.missingInOperator.length === 0 ? empty(6, 'Toutes les opérations UV du journal figurent dans le fichier opérateur.') :
      res.missingInOperator.map((j) => {
        const claim = link(C.reclamationUrl, { operation_id: j.id, pdv: j.pdv_numero, categorie: 'retour_non_confirme', declare: j.montant, operateur: 0, ref: j.reference_op, description: `${LABELS[j.type_op] || j.type_op} de ${formatF(j.montant)} non confirmé dans le relevé opérateur (${j.heure || '—'}).` });
        return `<tr>
          <td>${esc(j.heure || '—')}</td>
          <td>${esc(LABELS[j.type_op] || j.label || j.type_op)}</td>
          <td><strong>${esc(j.pdv_numero ? j.pdv_numero.replace(/(\d{2})(?=\d)/g, '$1 ') : j.compte_libelle || '—')}</strong></td>
          <td class="num">${formatF(j.montant)}</td>
          <td><code>${esc(j.reference_op || '—')}</code></td>
          <td class="cell-actions"><a class="btn btn-sm btn-primary" href="${esc(claim)}">Réclamer</a></td>
        </tr>`;
      }).join('');
    return;
  }

  thead.innerHTML = '<tr><th>Heure</th><th>PDV</th><th class="num">Montant</th><th>Réf.</th><th>Correspondance</th></tr>';
  tbody.innerHTML = res.matched.length === 0 ? empty(5, 'Aucune correspondance trouvée.') :
    res.matched.map((m) => `<tr>
      <td>${esc(m.journal.heure || m.operator.heure || '—')}</td>
      <td><strong>${esc(m.journal.pdv_numero || m.operator.pdv || '—')}</strong></td>
      <td class="num">${formatF(m.operator.montant)}</td>
      <td><code>${esc(m.operator.reference || m.journal.reference_op || '—')}</code></td>
      <td><span class="badge badge-ok">${esc(m.matchBy)}</span></td>
    </tr>`).join('');
}

/* ---------- Événements ---------- */
const dropzone = $('reconcileDropzone');
const fileInput = $('operatorFileInput');
$('pickOperatorFileBtn').addEventListener('click', () => fileInput.click());
fileInput.addEventListener('change', () => { if (fileInput.files[0]) handleOperatorFile(fileInput.files[0]); });
dropzone.addEventListener('dragover', (e) => { e.preventDefault(); dropzone.classList.add('dragover'); });
dropzone.addEventListener('dragleave', () => dropzone.classList.remove('dragover'));
dropzone.addEventListener('drop', (e) => { e.preventDefault(); dropzone.classList.remove('dragover'); if (e.dataTransfer.files[0]) handleOperatorFile(e.dataTransfer.files[0]); });
$('sheetSelect').addEventListener('change', (e) => { state.sheetIdx = Number(e.target.value) || 0; prepareSheetAndReconcile(); });
[['colRefSelect', 'ref'], ['colPdvSelect', 'pdv'], ['colMontantSelect', 'montant']].forEach(([id, k]) =>
  $(id).addEventListener('change', () => { if (!state.structure) return; state.structure.mapping[k] = Number($(id).value); runCurrentReconciliation(); }));
document.querySelectorAll('#reconcileTabs [data-rec-tab]').forEach((btn) => btn.addEventListener('click', () => {
  state.tab = btn.dataset.recTab;
  document.querySelectorAll('#reconcileTabs [data-rec-tab]').forEach((b) => b.classList.toggle('active', b === btn));
  renderReconcileTable();
}));
$('clearReconcileBtn').addEventListener('click', () => {
  state.wb = null; state.res = null; fileInput.value = '';
  $('reconcileWorkspace').classList.add('hidden');
});
