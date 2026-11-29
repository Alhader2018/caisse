/* Import de l'annuaire PDV : lecture locale du fichier, envoi des seules lignes valides. */
import { readSpreadsheetFile } from './lib/xlsx-reader.js';

const input = document.getElementById('pdvImport');
const out = document.getElementById('pdvImportResult');
const token = document.querySelector('meta[name="csrf-token"]')?.content || '';

input?.addEventListener('change', async () => {
  const file = input.files[0];
  if (!file) return;
  out.textContent = 'Lecture du fichier…';
  try {
    const wb = await readSpreadsheetFile(file);
    const rows = wb.sheets?.[0]?.rows || [];
    if (rows.length === 0) throw new Error('Fichier vide.');
    const first = rows[0].map((c) => String(c || '').toLowerCase());
    const hasHeader = first.some((c) => /pdv|num|resp|nom|tel/.test(c));
    let colNum = first.findIndex((c) => c.includes('pdv') || c.includes('num'));
    let colResp = first.findIndex((c) => c.includes('resp') || c.includes('nom') || c.includes('gerant'));
    let colTel = first.findIndex((c) => c.includes('tel') || c.includes('phone') || c.includes('contact'));
    if (colNum < 0) colNum = 0;
    if (colResp < 0) colResp = 1;
    if (colTel < 0) colTel = 2;

    const items = [];
    let skipped = 0;
    for (let i = hasHeader ? 1 : 0; i < rows.length; i++) {
      const r = rows[i] || [];
      const d = String(r[colNum] || '').replace(/\D/g, '');
      if (!d) continue;
      if (d.length !== 8) { skipped++; continue; }
      items.push({ numero: d, responsable: String(r[colResp] || '').trim(), telephone: String(r[colTel] || '').trim() });
    }
    if (items.length === 0) throw new Error('Aucun numéro PDV valide (8 chiffres) trouvé.');

    out.textContent = `Envoi de ${items.length} PDV…`;
    const res = await fetch(window.PDV_IMPORT_URL, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
      body: JSON.stringify({ items }),
    });
    const j = await res.json().catch(() => ({}));
    if (!res.ok || !j.ok) throw new Error(j.error || `Erreur serveur (${res.status}).`);
    const ign = skipped + (j.skipped || 0);
    out.textContent = `${j.imported} PDV importé(s)` + (ign ? `, ${ign} ligne(s) ignorée(s) (8 chiffres requis).` : '.') + ' Rechargement…';
    setTimeout(() => window.location.reload(), 1200);
  } catch (e) {
    out.textContent = `Import impossible : ${e.message}`;
  } finally {
    input.value = '';
  }
});
