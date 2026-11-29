/**
 * Rapprochement local entre l'extraction opérateur (.xlsx / .csv) et le Journal du jour
 */

function normText(s) {
  return String(s || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .trim();
}

function normRef(s) {
  return String(s || '')
    .toUpperCase()
    .replace(/[^A-Z0-9]/g, '');
}

function normPdv(s) {
  return String(s || '')
    .replace(/\s+/g, '')
    .replace(/^(\+225|\+221|\+237|\+228|\+229|\+226|\+223|00)/, '')
    .replace(/[^\dA-Za-z]/g, '')
    .toUpperCase();
}

function parseExcelAmount(raw) {
  if (raw === null || raw === undefined || raw === '') return 0;
  const cleaned = String(raw)
    .replace(/\u00A0|\u202F|\s/g, '')
    .replace(/fcfa|xof|xaf|f$/i, '')
    .replace(/,/g, '.');
  const n = parseFloat(cleaned);
  return Number.isNaN(n) ? 0 : Math.round(n);
}

function parseExcelTime(raw) {
  if (!raw) return '';
  const s = String(raw).trim();
  const m = /(\d{1,2}):(\d{2})/.exec(s);
  if (m) return `${m[1].padStart(2, '0')}:${m[2]}`;
  // Nombre décimal Excel (fraction de jour ou date+heure)
  const num = parseFloat(s);
  if (!Number.isNaN(num) && num > 0) {
    const frac = num - Math.floor(num);
    if (frac > 0) {
      const mins = Math.round(frac * 24 * 60);
      const hh = Math.floor(mins / 60) % 24;
      const mm = mins % 60;
      return `${String(hh).padStart(2, '0')}:${String(mm).padStart(2, '0')}`;
    }
  }
  return '';
}

/**
 * Trouve l'onglet correspondant le mieux à la tête de pont active.
 */
export function pickBestSheetIndex(sheets, tdp) {
  if (!sheets || sheets.length === 0) return -1;
  if (!tdp) return 0;

  const targets = [tdp.sheet_name, tdp.code, tdp.nom]
    .filter(Boolean)
    .map(normText);

  for (let i = 0; i < sheets.length; i++) {
    const sn = normText(sheets[i].name);
    if (targets.includes(sn)) return i;
  }
  for (let i = 0; i < sheets.length; i++) {
    const sn = normText(sheets[i].name);
    if (targets.some((t) => t && (sn.includes(t) || t.includes(sn)))) return i;
  }
  return 0;
}

const HEADER_HINTS = {
  ref: ['ref', 'reference', 'id trans', 'transaction', 'txid', 'code op', 'n° op', 'num op'],
  pdv: ['pdv', 'destinataire', 'beneficiaire', 'compte', 'msisdn', 'numero', 'agent', 'client', 'contrepartie', 'expediteur'],
  montant: ['montant', 'amount', 'valeur', 'somme', 'uv'],
  debit: ['debit', 'sortie', 'envoi', 'envoye'],
  credit: ['credit', 'entree', 'recu', 'retour'],
  heure: ['heure', 'date', 'time', 'horodatage'],
  type: ['type', 'operation', 'libelle', 'service', 'nature', 'sens'],
  statut: ['statut', 'status', 'etat'],
};

function scoreHeaderRow(row) {
  let score = 0;
  for (const cell of row) {
    const c = normText(cell);
    if (!c) continue;
    for (const keywords of Object.values(HEADER_HINTS)) {
      if (keywords.some((k) => c.includes(k))) {
        score++;
        break;
      }
    }
  }
  return score;
}

export function detectSheetStructure(rows) {
  let headerIdx = 0;
  let bestScore = -1;
  const maxScan = Math.min(rows.length, 15);
  for (let i = 0; i < maxScan; i++) {
    const sc = scoreHeaderRow(rows[i]);
    if (sc > bestScore) {
      bestScore = sc;
      headerIdx = i;
    }
  }

  const headers = (rows[headerIdx] || []).map((h, idx) => h || `Col ${idx + 1}`);
  const mapping = {
    ref: -1,
    pdv: -1,
    montant: -1,
    debit: -1,
    credit: -1,
    heure: -1,
    type: -1,
    statut: -1,
  };

  headers.forEach((h, idx) => {
    const nh = normText(h);
    for (const [key, keywords] of Object.entries(HEADER_HINTS)) {
      if (mapping[key] === -1 && keywords.some((k) => nh.includes(k))) {
        mapping[key] = idx;
      }
    }
  });

  return { headerIdx, headers, mapping };
}

export function extractOperatorRows(rows, headerIdx, mapping) {
  const out = [];
  for (let i = headerIdx + 1; i < rows.length; i++) {
    const r = rows[i];
    if (!r || r.every((c) => !c)) continue;

    // Ignore les lignes de total
    const firstNonEmpty = normText(r.find((c) => c) || '');
    if (firstNonEmpty.startsWith('total') || firstNonEmpty.startsWith('sous-total')) continue;

    // Ignore les lignes échouées / annulées si colonne statut présente
    const statut = mapping.statut >= 0 ? normText(r[mapping.statut]) : '';
    if (statut && (statut.includes('echou') || statut.includes('fail') || statut.includes('rejet'))) {
      continue;
    }

    let montant = 0;
    let inferredDirection = 'achat_uv'; // sortie UV par défaut
    if (mapping.montant >= 0) {
      montant = Math.abs(parseExcelAmount(r[mapping.montant]));
      const signed = parseExcelAmount(r[mapping.montant]);
      if (signed > 0 && normText(r[mapping.type] || '').includes('retour')) {
        inferredDirection = 'retour_uv';
      }
    } else {
      const deb = mapping.debit >= 0 ? Math.abs(parseExcelAmount(r[mapping.debit])) : 0;
      const cred = mapping.credit >= 0 ? Math.abs(parseExcelAmount(r[mapping.credit])) : 0;
      if (deb > 0) {
        montant = deb;
        inferredDirection = 'achat_uv';
      } else if (cred > 0) {
        montant = cred;
        inferredDirection = 'retour_uv';
      }
    }

    if (montant <= 0) continue;

    const typeText = mapping.type >= 0 ? String(r[mapping.type] || '') : '';
    const nt = normText(typeText);
    if (nt.includes('retour') || nt.includes('appro') || nt.includes('retrait') || nt.includes('credit') || nt.includes('recu')) {
      inferredDirection = nt.includes('appro') ? 'appro_uv' : 'retour_uv';
    } else if (nt.includes('annul') || nt.includes('doublon') || nt.includes('revers')) {
      inferredDirection = 'annulation_uv';
    }

    out.push({
      rowNumber: i + 1,
      reference: mapping.ref >= 0 ? String(r[mapping.ref] || '').trim() : '',
      pdv: mapping.pdv >= 0 ? String(r[mapping.pdv] || '').trim() : '',
      montant,
      heure: mapping.heure >= 0 ? parseExcelTime(r[mapping.heure]) : '',
      typeText,
      suggestedTypeOp: inferredDirection,
    });
  }
  return out;
}

const UV_OP_TYPES = new Set(['achat_uv', 'retour_uv', 'annulation_uv', 'appro_uv', 'envoi_uv']);

function hammingDistance8(a, b) {
  const da = String(a || '').replace(/\D/g, '');
  const db = String(b || '').replace(/\D/g, '');
  if (da.length !== 8 || db.length !== 8) return 99;
  let diff = 0;
  for (let i = 0; i < 8; i++) {
    if (da[i] !== db[i]) diff++;
  }
  return diff;
}

/**
 * Compare les opérations opérateur aux opérations UV validées du journal du jour.
 * Détecte : correspondances exactes, oublis ×1000, erreurs de 1 chiffre sur n° PDV, et cumuls.
 */
export function reconcileOperations(operatorRows, journalOps) {
  const activeJournal = journalOps.filter(
    (op) => !op.deleted_at && (op.statut || 'validee') === 'validee'
  );
  const uvJournal = activeJournal.filter((op) => UV_OP_TYPES.has(op.type_op));
  const cashOnlyJournal = activeJournal.filter((op) => !UV_OP_TYPES.has(op.type_op));

  const usedJournalIds = new Set();
  const usedOperatorIdx = new Set();

  const matched = [];
  const amountMismatches = [];
  const nearPdvMatches = [];

  // Passe 1 : correspondance exacte sur la référence opérateur
  operatorRows.forEach((opRow, idx) => {
    const rOp = normRef(opRow.reference);
    if (!rOp) return;

    const jMatch = uvJournal.find(
      (j) => !usedJournalIds.has(j.id) && normRef(j.reference_op) === rOp
    );
    if (jMatch) {
      usedJournalIds.add(jMatch.id);
      usedOperatorIdx.add(idx);
      if (Number(jMatch.montant) === opRow.montant) {
        matched.push({ operator: opRow, journal: jMatch, matchBy: 'Référence' });
      } else {
        const isThousandsError = Number(jMatch.montant) * 1000 === opRow.montant;
        amountMismatches.push({
          operator: opRow,
          journal: jMatch,
          diff: opRow.montant - Number(jMatch.montant),
          note: isThousandsError ? 'Oubli × 1 000 probable' : 'Écart de montant',
        });
      }
    }
  });

  // Passe 2 : correspondance sur (PDV + Montant)
  operatorRows.forEach((opRow, idx) => {
    if (usedOperatorIdx.has(idx)) return;
    const pOp = normPdv(opRow.pdv);
    if (!pOp) return;

    const jMatch = uvJournal.find(
      (j) =>
        !usedJournalIds.has(j.id) &&
        normPdv(j.pdv_numero) === pOp &&
        Number(j.montant) === opRow.montant
    );
    if (jMatch) {
      usedJournalIds.add(jMatch.id);
      usedOperatorIdx.add(idx);
      matched.push({ operator: opRow, journal: jMatch, matchBy: 'PDV + Montant' });
    }
  });

  // Passe 2b : détecte oubli ×1000 sur même PDV (ex: 1 300 saisi vs 1 300 000 opérateur)
  operatorRows.forEach((opRow, idx) => {
    if (usedOperatorIdx.has(idx)) return;
    const pOp = normPdv(opRow.pdv);
    if (!pOp) return;

    const jMatch = uvJournal.find(
      (j) =>
        !usedJournalIds.has(j.id) &&
        normPdv(j.pdv_numero) === pOp &&
        Number(j.montant) * 1000 === opRow.montant
    );
    if (jMatch) {
      usedJournalIds.add(jMatch.id);
      usedOperatorIdx.add(idx);
      amountMismatches.push({
        operator: opRow,
        journal: jMatch,
        diff: opRow.montant - Number(jMatch.montant),
        note: 'Oubli × 1 000 probable',
      });
    }
  });

  // Passe 3 : erreur probable d'un seul chiffre sur le n° PDV (ex: 78955442 vs 78955443) avec même montant
  operatorRows.forEach((opRow, idx) => {
    if (usedOperatorIdx.has(idx)) return;
    const jMatch = uvJournal.find(
      (j) =>
        !usedJournalIds.has(j.id) &&
        Number(j.montant) === opRow.montant &&
        hammingDistance8(j.pdv_numero, opRow.pdv) === 1
    );
    if (jMatch) {
      usedJournalIds.add(jMatch.id);
      usedOperatorIdx.add(idx);
      nearPdvMatches.push({
        operator: opRow,
        journal: jMatch,
        note: `1 chiffre d'écart : journal ${jMatch.pdv_numero} vs opérateur ${opRow.pdv}`,
      });
    }
  });

  // Passe 4 : cumul de 2 opérations opérateur pour un même PDV (ex: 180 000 + 1 620 000 = 1 800 000)
  for (const j of uvJournal) {
    if (usedJournalIds.has(j.id)) continue;
    const pJ = normPdv(j.pdv_numero);
    if (!pJ) continue;
    const candidates = operatorRows
      .map((r, idx) => ({ r, idx }))
      .filter(({ r, idx }) => !usedOperatorIdx.has(idx) && normPdv(r.pdv) === pJ);

    let foundPair = null;
    for (let a = 0; a < candidates.length && !foundPair; a++) {
      for (let b = a + 1; b < candidates.length; b++) {
        if (candidates[a].r.montant + candidates[b].r.montant === Number(j.montant)) {
          foundPair = [candidates[a], candidates[b]];
          break;
        }
      }
    }
    if (foundPair) {
      usedJournalIds.add(j.id);
      usedOperatorIdx.add(foundPair[0].idx);
      usedOperatorIdx.add(foundPair[1].idx);
      matched.push({
        operator: {
          ...foundPair[0].r,
          montant: Number(j.montant),
          reference: `${foundPair[0].r.reference || '?'} + ${foundPair[1].r.reference || '?'}`,
        },
        journal: j,
        matchBy: `Cumul (${foundPair[0].r.montant} + ${foundPair[1].r.montant})`,
      });
    }
  }

  // Passe 5 : correspondance de secours sur montant exact si aucun PDV côté opérateur
  operatorRows.forEach((opRow, idx) => {
    if (usedOperatorIdx.has(idx)) return;
    if (normPdv(opRow.pdv)) return;
    const jMatch = uvJournal.find(
      (j) => !usedJournalIds.has(j.id) && Number(j.montant) === opRow.montant
    );
    if (jMatch) {
      usedJournalIds.add(jMatch.id);
      usedOperatorIdx.add(idx);
      matched.push({ operator: opRow, journal: jMatch, matchBy: 'Montant' });
    }
  });

  const missingInJournal = operatorRows.filter((_, idx) => !usedOperatorIdx.has(idx));
  const missingInOperator = uvJournal.filter((j) => !usedJournalIds.has(j.id));

  const totalOperator = operatorRows.reduce((s, r) => s + r.montant, 0);
  const totalJournalUv = uvJournal.reduce((s, j) => s + Number(j.montant || 0), 0);

  return {
    matched,
    amountMismatches,
    nearPdvMatches,
    missingInJournal,
    missingInOperator,
    cashOnlyJournal,
    counts: {
      operatorTotal: operatorRows.length,
      journalUvTotal: uvJournal.length,
      matched: matched.length,
      mismatches: amountMismatches.length + nearPdvMatches.length,
      missingInJournal: missingInJournal.length,
      missingInOperator: missingInOperator.length,
    },
    totals: {
      operator: totalOperator,
      journalUv: totalJournalUv,
      ecart: totalOperator - totalJournalUv,
    },
  };
}
