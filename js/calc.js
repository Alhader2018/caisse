/**
 * Calculs comptables purs — Caisse UV de la tête de pont
 */

export const QUICK_AMOUNTS = [
  { label: '100 000', value: 100000 },
  { label: '200 000', value: 200000 },
  { label: '250 000', value: 250000 },
  { label: '300 000', value: 300000 },
  { label: '500 000', value: 500000 },
  { label: '700 000', value: 700000 },
  { label: '1 M', value: 1000000 },
  { label: '1,5 M', value: 1500000 },
  { label: '2 M', value: 2000000 },
  { label: '3 M', value: 3000000 },
  { label: '5 M', value: 5000000 },
  { label: '10 M', value: 10000000 },
];

/**
 * Les 10 tuiles d'opérations (2 rangées de 5) correspondant exactement à l'écran de saisie.
 */
export const OP_TILES = [
  // Rangée 1 (principales, avec titre + sous-titre)
  {
    key: 'achat_uv:especes',
    row: 1,
    title: 'Achat',
    subtitle: 'payé en espèces',
    accent: 'green',
    type_op: 'achat_uv',
    reglement: 'especes',
    needsPdv: true,
    defaultCompte: '',
    description: 'Le PDV achète des UV et paie immédiatement en espèces.',
    impacts: [
      { label: 'Caisse +', tone: 'up' },
      { label: 'Stock UV −', tone: 'down' },
      { label: 'Dette PDV : inchangée', tone: 'neutral' },
    ],
  },
  {
    key: 'achat_uv:credit',
    row: 1,
    title: 'Achat',
    subtitle: 'à crédit',
    accent: 'green',
    type_op: 'achat_uv',
    reglement: 'credit',
    needsPdv: true,
    defaultCompte: '',
    description: 'Le PDV reçoit des UV sans payer immédiatement (crédit accordé).',
    impacts: [
      { label: 'Caisse : inchangée', tone: 'neutral' },
      { label: 'Stock UV −', tone: 'down' },
      { label: 'Dette PDV +', tone: 'warn' },
    ],
  },
  {
    key: 'retour_uv:especes',
    row: 1,
    title: 'Retour',
    subtitle: 'remboursé en espèces',
    accent: 'red',
    type_op: 'retour_uv',
    reglement: 'especes',
    needsPdv: true,
    defaultCompte: '',
    description: "Le PDV renvoie des UV à la tête de pont qui lui verse l'équivalent en espèces.",
    impacts: [
      { label: 'Caisse −', tone: 'down' },
      { label: 'Stock UV +', tone: 'up' },
      { label: 'Dette PDV : inchangée', tone: 'neutral' },
    ],
  },
  {
    key: 'retour_uv:reglement_dette',
    row: 1,
    title: 'Retour',
    subtitle: 'paiement en UV',
    accent: 'none',
    type_op: 'retour_uv',
    reglement: 'reglement_dette',
    needsPdv: true,
    defaultCompte: '',
    description: 'Le PDV renvoie des UV pour rembourser une dette précédente.',
    impacts: [
      { label: 'Caisse : inchangée', tone: 'neutral' },
      { label: 'Stock UV +', tone: 'up' },
      { label: 'Dette PDV −', tone: 'up' },
    ],
  },
  {
    key: 'annulation_uv:aucun',
    row: 1,
    title: 'Retour',
    subtitle: 'annule un doublon',
    accent: 'none',
    type_op: 'annulation_uv',
    reglement: 'aucun',
    needsPdv: true,
    defaultCompte: '',
    description: "Annule un envoi d'UV parti en double ou renversé par l'opérateur.",
    impacts: [
      { label: 'Caisse : inchangée', tone: 'neutral' },
      { label: 'Stock UV +', tone: 'up' },
      { label: 'Dette PDV −', tone: 'up' },
    ],
  },

  // Rangée 2 (secondaires, une ligne)
  {
    key: 'reglement_especes:especes',
    row: 2,
    title: 'Dette encaissée',
    subtitle: '',
    accent: 'none',
    type_op: 'reglement_especes',
    reglement: 'especes',
    needsPdv: true,
    defaultCompte: '',
    description: 'Le PDV paie en espèces pour solder tout ou partie de sa dette.',
    impacts: [
      { label: 'Caisse +', tone: 'up' },
      { label: 'Stock UV : inchangé', tone: 'neutral' },
      { label: 'Dette PDV −', tone: 'up' },
    ],
  },
  {
    key: 'appro_uv:banque',
    row: 2,
    title: "Réception d'UV",
    subtitle: '',
    accent: 'none',
    type_op: 'appro_uv',
    reglement: 'banque',
    needsPdv: false,
    defaultCompte: 'Opérateur / Autre TDP',
    compteLabel: 'Origine / compte',
    comptePlaceholder: 'Ex. Opérateur, TDP-02…',
    description: "Approvisionnement du stock d'UV reçu de l'opérateur, la banque ou une autre tête de pont.",
    impacts: [
      { label: 'Caisse : inchangée', tone: 'neutral' },
      { label: 'Stock UV +', tone: 'up' },
    ],
  },
  {
    key: 'envoi_uv:banque',
    row: 2,
    title: "Envoi d'UV",
    subtitle: '',
    accent: 'none',
    type_op: 'envoi_uv',
    reglement: 'banque',
    needsPdv: false,
    defaultCompte: 'Autre TDP / Opérateur',
    compteLabel: 'Destination / compte',
    comptePlaceholder: 'Ex. TDP-02, Opérateur…',
    description: "Transfert d'UV sortant vers une autre tête de pont ou l'opérateur (hors vente PDV).",
    impacts: [
      { label: 'Caisse : inchangée', tone: 'neutral' },
      { label: 'Stock UV −', tone: 'down' },
    ],
  },
  {
    key: 'depot_caisse:especes',
    row: 2,
    title: 'Sortie de caisse',
    subtitle: '',
    accent: 'none',
    type_op: 'depot_caisse',
    reglement: 'especes',
    needsPdv: false,
    defaultCompte: 'Banque / Versement',
    compteLabel: 'Compte / motif',
    comptePlaceholder: 'Ex. Versement banque, frais…',
    description: 'Espèces sorties du tiroir (versement banque, remise caisse centrale, frais).',
    impacts: [
      { label: 'Caisse −', tone: 'down' },
      { label: 'Stock UV : inchangé', tone: 'neutral' },
    ],
  },
  {
    key: 'apport_caisse:especes',
    row: 2,
    title: 'Entrée de caisse',
    subtitle: '',
    accent: 'none',
    type_op: 'apport_caisse',
    reglement: 'especes',
    needsPdv: false,
    defaultCompte: 'Banque / Apport',
    compteLabel: 'Origine / compte',
    comptePlaceholder: 'Ex. Retrait banque, caisse centrale…',
    description: 'Espèces ajoutées dans la caisse en cours de journée (retrait banque, apport).',
    impacts: [
      { label: 'Caisse +', tone: 'up' },
      { label: 'Stock UV : inchangé', tone: 'neutral' },
    ],
  },
];

export function findTileByOp(typeOp, reglement) {
  return (
    OP_TILES.find((t) => t.type_op === typeOp && t.reglement === reglement) ||
    OP_TILES.find((t) => t.type_op === typeOp) ||
    OP_TILES[0]
  );
}

export const OPERATION_TYPES = [
  { value: 'achat_uv', label: "Achat d'UV", shortLabel: 'Achat', needsPdv: true },
  { value: 'retour_uv', label: "Retour d'UV", shortLabel: 'Retour', needsPdv: true },
  { value: 'annulation_uv', label: 'Retour (annule un doublon)', shortLabel: 'Retour doublon', needsPdv: true },
  { value: 'reglement_especes', label: 'Dette encaissée', shortLabel: 'Dette encaissée', needsPdv: true },
  { value: 'appro_uv', label: "Réception d'UV", shortLabel: "Réception d'UV", needsPdv: false },
  { value: 'envoi_uv', label: "Envoi d'UV", shortLabel: "Envoi d'UV", needsPdv: false },
  { value: 'depot_caisse', label: 'Sortie de caisse', shortLabel: 'Sortie de caisse', needsPdv: false },
  { value: 'apport_caisse', label: 'Entrée de caisse', shortLabel: 'Entrée de caisse', needsPdv: false },
];

const OP_MAP = new Map(OPERATION_TYPES.map((o) => [o.value, o]));

export function getOpMeta(typeOp) {
  return OP_MAP.get(typeOp) || OPERATION_TYPES[0];
}

export function getReglementLabel(typeOp, reglement) {
  if (typeOp === 'achat_uv' && reglement === 'especes') return 'Payé en espèces';
  if (typeOp === 'achat_uv' && reglement === 'credit') return 'À crédit';
  if (typeOp === 'retour_uv' && reglement === 'especes') return 'Remboursé en espèces';
  if (typeOp === 'retour_uv' && reglement === 'reglement_dette') return 'Paiement en UV';
  if (typeOp === 'annulation_uv') return 'Annule un doublon';
  if (typeOp === 'reglement_especes') return 'Espèces';
  if (typeOp === 'appro_uv' || typeOp === 'envoi_uv') return reglement === 'especes' ? 'Espèces' : 'UV / Transfert';
  if (typeOp === 'depot_caisse' || typeOp === 'apport_caisse') return 'Espèces';
  return reglement || '—';
}

/**
 * Une opération refusée par le serveur n'existe pas dans le registre officiel :
 * elle ne doit jamais être comptée dans la caisse, le stock UV ou les dettes.
 */
export function isRejectedOp(op) {
  return Boolean(op) && op._sync_status === 'rejected';
}

export function isValidatedOp(op) {
  return Boolean(op) && !op.deleted_at && !isRejectedOp(op) && (op.statut || 'validee') === 'validee';
}

/**
 * Une opération est verrouillée si elle appartient à une session fermée.
 * `sessionsById` : Map id → session.
 */
export function isOpLocked(op, sessionsById) {
  if (!op || !op.session_id || !sessionsById) return false;
  const ses = sessionsById.get(op.session_id);
  return Boolean(ses) && ses.statut === 'fermee';
}

/**
 * Écart de report : solde d'ouverture saisi − solde de fermeture compté de la session précédente.
 * Retourne null pour chaque valeur quand il n'y a pas de référence.
 */
export function computeReportGap(previousClosedSession, ouvEsp, ouvUv) {
  if (!previousClosedSession) return { esp: null, uv: null, refEsp: null, refUv: null };
  const refEsp =
    previousClosedSession.solde_ferm_especes !== null && previousClosedSession.solde_ferm_especes !== undefined
      ? Number(previousClosedSession.solde_ferm_especes)
      : null;
  const refUv =
    previousClosedSession.solde_ferm_uv !== null && previousClosedSession.solde_ferm_uv !== undefined
      ? Number(previousClosedSession.solde_ferm_uv)
      : null;
  return {
    refEsp,
    refUv,
    esp: refEsp !== null && ouvEsp !== null && ouvEsp !== undefined ? Number(ouvEsp) - refEsp : null,
    uv: refUv !== null && ouvUv !== null && ouvUv !== undefined ? Number(ouvUv) - refUv : null,
  };
}

export function getRoleLabel(role) {
  if (role === 'admin') return 'Administrateur';
  if (role === 'agent_saisie') return 'Agent de saisie';
  if (role === 'consulter') return 'Consultation';
  if (role === 'tete_de_pont' || role === 'caissier') return 'Tête de pont';
  return role || 'Utilisateur';
}

/**
 * Liste des onglets principaux autorisés selon le profil utilisateur.
 */
export function getAllowedTabsForRole(role) {
  if (role === 'agent_saisie') {
    return ['saisie', 'journal'];
  }
  if (role === 'consulter') {
    return ['bilan', 'dashboard', 'journal', 'pdv', 'sessions', 'reclamations'];
  }
  if (role === 'tete_de_pont' || role === 'caissier') {
    return ['validation', 'sessions', 'saisie', 'journal', 'pdv', 'reclamations', 'bilan'];
  }
  return ['saisie', 'journal', 'validation', 'sessions', 'pdv', 'reconcile', 'reclamations', 'bilan', 'dashboard'];
}

export function getDefaultTabForRole(role) {
  if (role === 'agent_saisie') return 'saisie';
  if (role === 'consulter') return 'bilan';
  if (role === 'tete_de_pont' || role === 'caissier') return 'validation';
  return 'saisie';
}

export function getOpStatutMeta(statut) {
  const s = statut || 'validee';
  if (s === 'en_attente') return { label: 'En attente', badgeClass: 'badge-warn' };
  if (s === 'annulee') return { label: 'Annulée', badgeClass: 'badge-danger' };
  return { label: 'Validée', badgeClass: 'badge-ok' };
}

export const RECLAMATION_CATEGORIES = [
  { value: 'retour_non_confirme', label: "Retour non confirmé chez l'opérateur" },
  { value: 'ecart_montant', label: 'Écart de montant (milliers / saisie / opérateur)' },
  { value: 'erreur_numero_pdv', label: 'Erreur de numéro PDV (1 chiffre / mauvais compte)' },
  { value: 'doublon', label: 'Doublon / envoi en double' },
  { value: 'transfert_tdp', label: 'Transfert tête de pont classé en PDV' },
  { value: 'autre', label: 'Autre réclamation' },
];

export const RECLAMATION_STATUTS = [
  { value: 'ouverte', label: 'Ouverte', badgeClass: 'badge-danger' },
  { value: 'en_cours', label: 'En cours', badgeClass: 'badge-warn' },
  { value: 'resolue', label: 'Résolue', badgeClass: 'badge-ok' },
  { value: 'rejetee', label: 'Rejetée', badgeClass: 'badge-muted' },
];

export function getRecCategoryLabel(value) {
  return RECLAMATION_CATEGORIES.find((c) => c.value === value)?.label || value || 'Réclamation';
}

export function getRecStatutMeta(value) {
  return RECLAMATION_STATUTS.find((s) => s.value === value) || RECLAMATION_STATUTS[0];
}

/**
 * Détecte un montant probablement saisi en milliers (ex: 1300 au lieu de 1 300 000 F).
 */
export function isSuspiciousThousandsAmount(amount) {
  const n = Number(amount);
  return Number.isFinite(n) && n >= 100 && n <= 25000;
}

/**
 * Vérifie si un numéro 8 chiffres appartient à une Tête de pont (et non à un PDV).
 */
export function findTdpByNumber(digits, tetesDePont) {
  if (!digits || digits.length !== 8) return null;
  return (tetesDePont || []).find((t) => String(t.numero || '').replace(/\D/g, '') === digits) || null;
}

/**
 * Détecte un PDV connu à exactement 1 chiffre de distance (typo type 78955442 vs 78955443).
 */
export function findClosePdvMatch(digits, pdvs) {
  if (!digits || digits.length !== 8) return null;
  for (const p of pdvs || []) {
    const pDigits = String(p.numero || '').replace(/\D/g, '');
    if (pDigits.length !== 8 || pDigits === digits) continue;
    let diff = 0;
    for (let i = 0; i < 8; i++) {
      if (pDigits[i] !== digits[i]) diff++;
      if (diff > 1) break;
    }
    if (diff === 1) return p;
  }
  return null;
}

/**
 * Détecte un doublon potentiel sur la même journée (même PDV, même type, même montant).
 */
export function findPotentialDuplicate(candidate, dayOperations) {
  if (!candidate || !candidate.montant) return null;
  return (dayOperations || []).find(
    (op) =>
      !op.deleted_at &&
      !isRejectedOp(op) &&
      (op.statut || 'validee') !== 'annulee' &&
      (!candidate.id || op.id !== candidate.id) &&
      op.type_op === candidate.type_op &&
      op.reglement === candidate.reglement &&
      Number(op.montant) === Number(candidate.montant) &&
      (op.pdv_numero || '') === (candidate.pdv_numero || '')
  ) || null;
}

export function normalizePdvNumber(raw) {
  return String(raw ?? '').replace(/\D/g, '').slice(0, 8);
}

export function isValidPdvNumber(raw) {
  return /^\d{8}$/.test(String(raw ?? '').replace(/\D/g, ''));
}

export function formatPdvNumber(raw) {
  const digits = normalizePdvNumber(raw);
  return digits.replace(/(\d{2})(?=\d)/g, '$1 ');
}

export function formatNumberSpaced(value) {
  const num = Number(value);
  if (!Number.isFinite(num)) return '';
  return Math.round(num)
    .toString()
    .replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
}

export function formatF(value, { signed = false } = {}) {
  const num = Number(value) || 0;
  const abs = Math.round(Math.abs(num))
    .toString()
    .replace(/\B(?=(\d{3})+(?!\d))/g, '\u202F');
  if (num < 0) return `−${abs} F`;
  if (signed && num > 0) return `+${abs} F`;
  return `${abs} F`;
}

export function parseMontant(raw) {
  if (raw === null || raw === undefined || raw === '') return null;
  const cleaned = String(raw).replace(/[^\d-]/g, '');
  if (cleaned === '' || cleaned === '-') return null;
  const n = parseInt(cleaned, 10);
  return Number.isNaN(n) ? null : n;
}

export function todayIso() {
  const now = new Date();
  const y = now.getFullYear();
  const m = String(now.getMonth() + 1).padStart(2, '0');
  const d = String(now.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

export function nowTimeHHMM() {
  const now = new Date();
  return `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`;
}

export function daysBetweenInclusive(fromIso, toIso) {
  const a = new Date(`${fromIso}T00:00:00Z`);
  const b = new Date(`${toIso}T00:00:00Z`);
  if (Number.isNaN(a.getTime()) || Number.isNaN(b.getTime())) return NaN;
  return Math.round((b.getTime() - a.getTime()) / 86400000) + 1;
}

/**
 * Calcule l'impact d'une opération sur la caisse (espèces) et le stock d'UV.
 */
export function getOperationDeltas(op) {
  const m = Math.max(0, Number(op.montant) || 0);
  let deltaCaisse = 0;
  let deltaUv = 0;
  let creditJour = 0;

  switch (op.type_op) {
    case 'achat_uv':
      deltaUv = -m;
      if (op.reglement === 'especes') {
        deltaCaisse = +m;
      } else if (op.reglement === 'credit') {
        creditJour = +m;
      }
      break;
    case 'retour_uv':
      deltaUv = +m;
      if (op.reglement === 'especes') {
        deltaCaisse = -m;
      }
      break;
    case 'reglement_especes':
      deltaCaisse = +m;
      break;
    case 'annulation_uv':
      deltaUv = +m;
      break;
    case 'appro_uv':
      deltaUv = +m;
      if (op.reglement === 'especes') {
        deltaCaisse = -m;
      }
      break;
    case 'envoi_uv':
      deltaUv = -m;
      break;
    case 'depot_caisse':
      deltaCaisse = -m;
      break;
    case 'apport_caisse':
      deltaCaisse = +m;
      break;
    default:
      break;
  }

  return { deltaCaisse, deltaUv, creditJour };
}

/**
 * Résumé complet d'une journée pour une tête de pont.
 */
export function computeDaySummary(operations, cloture) {
  const fondCaisse =
    cloture && cloture.fond_caisse !== null && cloture.fond_caisse !== undefined
      ? Number(cloture.fond_caisse)
      : 0;
  const stockUvDebut =
    cloture && cloture.stock_uv_debut !== null && cloture.stock_uv_debut !== undefined
      ? Number(cloture.stock_uv_debut)
      : 0;

  let caisseTheorique = fondCaisse;
  let stockUvTheorique = stockUvDebut;
  let creditAccorde = 0;
  let entreesEspeces = 0;
  let sortiesEspeces = 0;
  let uvSorties = 0;
  let uvEntrees = 0;

  for (const op of operations) {
    if (!isValidatedOp(op)) continue;
    const { deltaCaisse, deltaUv, creditJour } = getOperationDeltas(op);
    caisseTheorique += deltaCaisse;
    stockUvTheorique += deltaUv;
    creditAccorde += creditJour;
    if (deltaCaisse > 0) entreesEspeces += deltaCaisse;
    if (deltaCaisse < 0) sortiesEspeces += -deltaCaisse;
    if (deltaUv > 0) uvEntrees += deltaUv;
    if (deltaUv < 0) uvSorties += -deltaUv;
  }

  const especesFermeture =
    cloture && cloture.especes_fermeture !== null && cloture.especes_fermeture !== undefined
      ? Number(cloture.especes_fermeture)
      : null;
  const uvFermeture =
    cloture && cloture.uv_fermeture !== null && cloture.uv_fermeture !== undefined
      ? Number(cloture.uv_fermeture)
      : null;

  return {
    fondCaisse,
    stockUvDebut,
    caisseTheorique,
    stockUvTheorique,
    creditAccorde,
    entreesEspeces,
    sortiesEspeces,
    uvSorties,
    uvEntrees,
    especesFermeture,
    uvFermeture,
    ecartEspeces: especesFermeture !== null ? especesFermeture - caisseTheorique : null,
    ecartUv: uvFermeture !== null ? uvFermeture - stockUvTheorique : null,
  };
}

/**
 * Calcule le résumé comptable d'une session spécifique (ouverte ou fermée).
 */
export function computeSessionSummary(session, allOperations) {
  const sesOps = (allOperations || []).filter(
    (op) => isValidatedOp(op) && op.session_id === session.id
  );
  const pseudoCloture = {
    fond_caisse: session.solde_ouv_especes,
    stock_uv_debut: session.solde_ouv_uv,
    especes_fermeture: session.solde_ferm_especes,
    uv_fermeture: session.solde_ferm_uv,
  };
  const base = computeDaySummary(sesOps, pseudoCloture);
  return {
    ...base,
    opsCount: sesOps.length,
    ops: sesOps,
  };
}

/**
 * Vérifie que la session (ou les soldes d'ouverture) est ouverte et que les soldes
 * disponibles (espèces / UV) sont suffisants avant d'accepter une opération.
 */
export function validateOperationFunds(
  operations,
  cloture,
  candidateOp,
  { activeSession = null, daySessions = [], includePending = false } = {}
) {
  const isCountedOp = (op) => {
    if (!op || op.deleted_at || isRejectedOp(op)) return false;
    const st = op.statut || 'validee';
    return includePending ? st === 'validee' || st === 'en_attente' : st === 'validee';
  };

  let caisseBase = 0;
  let uvBase = 0;
  let relevantOps = [];

  if (activeSession && activeSession.statut === 'ouverte') {
    caisseBase = Number(activeSession.solde_ouv_especes) || 0;
    uvBase = Number(activeSession.solde_ouv_uv) || 0;
    relevantOps = operations.filter(
      (op) =>
        isCountedOp(op) &&
        (op.session_id === activeSession.id || !op.session_id) &&
        (!candidateOp.id || op.id !== candidateOp.id)
    );
  } else if (daySessions.length > 0) {
    return {
      ok: false,
      code: 'SESSION_CLOSED',
      message: 'Aucune session ouverte sur cette tête de pont. La tête de pont doit ouvrir une nouvelle session.',
    };
  } else {
    const hasFondCaisse =
      cloture !== null &&
      cloture !== undefined &&
      cloture.fond_caisse !== null &&
      cloture.fond_caisse !== undefined;
    const hasStockUvDebut =
      cloture !== null &&
      cloture !== undefined &&
      cloture.stock_uv_debut !== null &&
      cloture.stock_uv_debut !== undefined;

    if (!hasFondCaisse || !hasStockUvDebut) {
      return {
        ok: false,
        code: 'OPENING_FUNDS_MISSING',
        message: "La tête de pont n'a pas encore ouvert de session (soldes d'ouverture espèces et UV manquants).",
        missingFond: !hasFondCaisse,
        missingUv: !hasStockUvDebut,
      };
    }

    caisseBase = Number(cloture.fond_caisse) || 0;
    uvBase = Number(cloture.stock_uv_debut) || 0;
    relevantOps = operations.filter(
      (op) => isCountedOp(op) && (!candidateOp.id || op.id !== candidateOp.id)
    );
  }

  let availCaisse = caisseBase;
  let availUv = uvBase;
  for (const op of relevantOps) {
    const { deltaCaisse, deltaUv } = getOperationDeltas(op);
    availCaisse += deltaCaisse;
    availUv += deltaUv;
  }

  const { deltaCaisse, deltaUv } = getOperationDeltas(candidateOp);

  if (deltaUv < 0 && availUv + deltaUv < 0) {
    return {
      ok: false,
      code: 'INSUFFICIENT_UV',
      message: `Stock d'UV insuffisant sur la tête de pont : disponible ${formatF(availUv)}, demandé ${formatF(-deltaUv)}.`,
      availableCaisse: availCaisse,
      availableUv: availUv,
    };
  }

  if (deltaCaisse < 0 && availCaisse + deltaCaisse < 0) {
    return {
      ok: false,
      code: 'INSUFFICIENT_CASH',
      message: `Solde caisse (espèces) insuffisant sur la tête de pont : disponible ${formatF(availCaisse)}, demandé ${formatF(-deltaCaisse)}.`,
      availableCaisse: availCaisse,
      availableUv: availUv,
    };
  }

  return {
    ok: true,
    code: 'OK',
    message: '',
    availableCaisse: availCaisse,
    availableUv: availUv,
    projectedCaisse: availCaisse + deltaCaisse,
    projectedUv: availUv + deltaUv,
  };
}

/**
 * Calcule les comptes des PDV localement (utilisé en mode hors-ligne, en alerte saisie,
 * et pour les indicateurs globaux d'impayés).
 * Dette = UV reçues − envois annulés (doublons) − payé en espèces − payé en UV.
 * Si fromIso / toIso sont null, calcule sur tout l'historique.
 */
export function computePdvAccountsLocal(
  allOperations,
  pdvMap,
  fromIso = null,
  toIso = null,
  { tetesDePont = [] } = {}
) {
  const byPdv = new Map();
  const tdpNameMap = new Map((tetesDePont || []).map((t) => [t.id, t.nom || t.code || t.id]));
  const today = todayIso();

  for (const op of allOperations || []) {
    if (!isValidatedOp(op)) continue;
    if (!op.pdv_numero) continue;
    if (fromIso && op.journee < fromIso) continue;
    if (toIso && op.journee > toIso) continue;

    const num = String(op.pdv_numero).trim();
    if (!num) continue;

    if (!byPdv.has(num)) {
      const info = pdvMap ? pdvMap.get(num) : null;
      byPdv.set(num, {
        pdv: num,
        responsable: info ? info.responsable || '' : '',
        telephone: info ? info.telephone || '' : '',
        tdpSet: new Set(),
        uv_recues: 0,
        paye_especes: 0,
        paye_uv: 0,
        rembourse_dette: 0,
        annule: 0,
        reste_du: 0,
        last_credit_date: null,
        last_achat_date: null,
        last_retour_date: null,
      });
    }

    const row = byPdv.get(num);
    const m = Math.max(0, Number(op.montant) || 0);
    if (op.tete_de_pont_id) {
      row.tdpSet.add(tdpNameMap.get(op.tete_de_pont_id) || op.tete_de_pont_id);
    }

    if (op.type_op === 'achat_uv') {
      row.uv_recues += m;
      if (!row.last_achat_date || op.journee > row.last_achat_date) {
        row.last_achat_date = op.journee;
      }
      if (op.reglement === 'especes') {
        row.paye_especes += m;
      } else if (op.reglement === 'credit') {
        if (!row.last_credit_date || op.journee > row.last_credit_date) {
          row.last_credit_date = op.journee;
        }
      }
    } else if (op.type_op === 'reglement_especes') {
      row.paye_especes += m;
      row.rembourse_dette += m;
      if (!row.last_retour_date || op.journee > row.last_retour_date) {
        row.last_retour_date = op.journee;
      }
    } else if (op.type_op === 'retour_uv' && op.reglement === 'reglement_dette') {
      row.paye_uv += m;
      row.rembourse_dette += m;
      if (!row.last_retour_date || op.journee > row.last_retour_date) {
        row.last_retour_date = op.journee;
      }
    } else if (op.type_op === 'annulation_uv') {
      row.annule += m;
    }
  }

  const rows = [];
  const totals = {
    uv_recues: 0,
    paye_especes: 0,
    paye_uv: 0,
    annule: 0,
    reste_du: 0,
    debtors_count: 0,
    total_debt: 0,
    unreturned_count: 0,
    unreturned_amount: 0,
    overdue_count: 0,
  };

  for (const r of byPdv.values()) {
    const reste = r.uv_recues - r.annule - r.paye_especes - r.paye_uv;
    const refCreditDate = r.last_credit_date || r.last_achat_date || null;
    let neverReturned = false;
    let daysOverdue = 0;
    if (reste > 0) {
      neverReturned =
        r.rembourse_dette === 0 ||
        (refCreditDate !== null && (!r.last_retour_date || r.last_retour_date < refCreditDate));
      let agingRef = refCreditDate;
      if (r.last_retour_date && (!agingRef || r.last_retour_date >= agingRef)) {
        agingRef = r.last_retour_date;
      }
      if (agingRef) {
        const d = daysBetweenInclusive(agingRef, today) - 1;
        daysOverdue = Number.isFinite(d) && d > 0 ? d : 0;
      }
    }

    const item = {
      pdv: r.pdv,
      responsable: r.responsable,
      telephone: r.telephone,
      tdp_names: [...r.tdpSet].join(', '),
      uv_recues: r.uv_recues,
      paye_especes: r.paye_especes,
      paye_uv: r.paye_uv,
      annule: r.annule,
      reste_du: reste,
      last_credit_date: refCreditDate,
      last_retour_date: r.last_retour_date,
      never_returned: neverReturned,
      days_overdue: daysOverdue,
    };

    rows.push(item);
    totals.uv_recues += item.uv_recues;
    totals.paye_especes += item.paye_especes;
    totals.paye_uv += item.paye_uv;
    totals.annule += item.annule;
    totals.reste_du += item.reste_du;
    if (reste > 0) {
      totals.debtors_count += 1;
      totals.total_debt += reste;
      if (neverReturned) {
        totals.unreturned_count += 1;
        totals.unreturned_amount += reste;
      }
      if (daysOverdue >= 3) {
        totals.overdue_count += 1;
      }
    }
  }

  rows.sort((a, b) => b.reste_du - a.reste_du || b.days_overdue - a.days_overdue || a.pdv.localeCompare(b.pdv));
  return { rows, totals };
}

/**
 * Calcule le tableau de Bilan (colonnes Libellé, Crédit, Débit)
 * pour la caisse espèces, le stock UV ou une vue globale.
 * Garantit que le mode 'synthese' et le mode 'detail' produisent exactement
 * les mêmes totaux Crédit / Débit et le même Solde.
 */
export function computeBilan(
  operations,
  {
    scope = 'global',
    mode = 'synthese',
    openingCash = 0,
    openingUv = 0,
    includeOpening = true,
    pdvMap = null,
    multiDay = false,
  } = {}
) {
  const validOps = (operations || []).filter((op) => isValidatedOp(op));
  const rows = [];

  const openCashVal = includeOpening ? Math.max(0, Number(openingCash) || 0) : 0;
  const openUvVal = includeOpening ? Math.max(0, Number(openingUv) || 0) : 0;

  // Synthèse dédiée Espèces & UV (toujours calculée quel que soit l'onglet/filtre)
  let cashEntrees = 0;
  let cashSorties = 0;
  let uvEntrees = 0;
  let uvSorties = 0;
  let creditAccorde = 0;
  for (const op of validOps) {
    const { deltaCaisse, deltaUv, creditJour } = getOperationDeltas(op);
    if (deltaCaisse > 0) cashEntrees += deltaCaisse;
    if (deltaCaisse < 0) cashSorties += -deltaCaisse;
    if (deltaUv > 0) uvEntrees += deltaUv;
    if (deltaUv < 0) uvSorties += -deltaUv;
    creditAccorde += creditJour;
  }

  const cashSummary = {
    opening: openCashVal,
    entrees: cashEntrees,
    sorties: cashSorties,
    creditTotal: openCashVal + cashEntrees,
    debitTotal: cashSorties,
    solde: openCashVal + cashEntrees - cashSorties,
  };

  const uvSummary = {
    opening: openUvVal,
    entrees: uvEntrees,
    sorties: uvSorties,
    creditTotal: openUvVal + uvEntrees,
    debitTotal: uvSorties,
    solde: openUvVal + uvEntrees - uvSorties,
  };

  const pushOpening = () => {
    if (!includeOpening) return;
    if ((scope === 'caisse' || scope === 'global') && openCashVal > 0) {
      rows.push({
        libelle: "Solde d'ouverture — Espèces (fond de caisse)",
        sub: 'Report espèces',
        credit: openCashVal,
        debit: 0,
        isOpening: true,
      });
    }
    if ((scope === 'uv' || scope === 'global') && openUvVal > 0) {
      rows.push({
        libelle: "Solde d'ouverture — Stock UV",
        sub: 'Report UV',
        credit: openUvVal,
        debit: 0,
        isOpening: true,
      });
    }
  };

  pushOpening();

  if (mode === 'detail') {
    const sorted = [...validOps].sort((a, b) => {
      const ja = a.journee || '';
      const jb = b.journee || '';
      if (ja !== jb) return ja.localeCompare(jb);
      const ha = a.heure || '99:99';
      const hb = b.heure || '99:99';
      if (ha !== hb) return ha.localeCompare(hb);
      return (a.created_at || '').localeCompare(b.created_at || '');
    });

    for (const op of sorted) {
      const { deltaCaisse, deltaUv } = getOperationDeltas(op);
      const tile = findTileByOp(op.type_op, op.reglement);
      const opTitle = tile.subtitle ? `${tile.title} (${tile.subtitle})` : tile.title;
      const pdvDigits = op.pdv_numero ? normalizePdvNumber(op.pdv_numero) : '';
      const pdvInfo = pdvDigits && pdvMap ? pdvMap.get(pdvDigits) : null;
      const target = pdvDigits
        ? `PDV ${formatPdvNumber(pdvDigits)}${pdvInfo?.responsable ? ` · ${pdvInfo.responsable}` : ''}`
        : op.compte_libelle || '';
      const timePrefix = multiDay
        ? `${op.journee || ''}${op.heure ? ` ${op.heure}` : ''}`
        : op.heure || '';
      const baseLabel = [opTitle, target].filter(Boolean).join(' — ');
      const baseSub = [timePrefix, op.commentaire || op.reference_op || ''].filter(Boolean).join(' · ');

      if (scope === 'caisse') {
        if (deltaCaisse !== 0) {
          rows.push({
            libelle: baseLabel,
            sub: baseSub,
            credit: deltaCaisse > 0 ? deltaCaisse : 0,
            debit: deltaCaisse < 0 ? -deltaCaisse : 0,
            isOpening: false,
          });
        }
      } else if (scope === 'uv') {
        if (deltaUv !== 0) {
          rows.push({
            libelle: baseLabel,
            sub: baseSub,
            credit: deltaUv > 0 ? deltaUv : 0,
            debit: deltaUv < 0 ? -deltaUv : 0,
            isOpening: false,
          });
        }
      } else {
        if (deltaCaisse !== 0) {
          rows.push({
            libelle: `[Espèces] ${baseLabel}`,
            sub: baseSub,
            credit: deltaCaisse > 0 ? deltaCaisse : 0,
            debit: deltaCaisse < 0 ? -deltaCaisse : 0,
            isOpening: false,
          });
        }
        if (deltaUv !== 0) {
          rows.push({
            libelle: `[UV] ${baseLabel}`,
            sub: baseSub,
            credit: deltaUv > 0 ? deltaUv : 0,
            debit: deltaUv < 0 ? -deltaUv : 0,
            isOpening: false,
          });
        }
      }
    }
  } else {
    // Mode 'synthese' : regroupement par rubrique comptable
    const buckets = new Map();
    const addBucket = (key, libelle, side, amount) => {
      if (!amount || amount <= 0) return;
      if (!buckets.has(key)) {
        buckets.set(key, { libelle, credit: 0, debit: 0, count: 0 });
      }
      const b = buckets.get(key);
      if (side === 'credit') b.credit += amount;
      else b.debit += amount;
      b.count += 1;
    };

    for (const op of validOps) {
      const { deltaCaisse, deltaUv } = getOperationDeltas(op);
      const m = Math.max(0, Number(op.montant) || 0);
      if (m <= 0) continue;

      if (scope === 'caisse' || scope === 'global') {
        const prefix = scope === 'global' ? 'Espèces — ' : '';
        if (deltaCaisse > 0) {
          if (op.type_op === 'achat_uv') {
            addBucket('c_achat_esp', `${prefix}Achats d'UV payés en espèces`, 'credit', deltaCaisse);
          } else if (op.type_op === 'reglement_especes') {
            addBucket('c_dette_esp', `${prefix}Dettes PDV encaissées`, 'credit', deltaCaisse);
          } else if (op.type_op === 'apport_caisse') {
            addBucket('c_apport', `${prefix}Entrées de caisse (apports / retraits banque)`, 'credit', deltaCaisse);
          } else {
            addBucket('c_autre_in', `${prefix}Autres entrées espèces`, 'credit', deltaCaisse);
          }
        } else if (deltaCaisse < 0) {
          const out = -deltaCaisse;
          if (op.type_op === 'retour_uv') {
            addBucket('c_retour_esp', `${prefix}Retours d'UV remboursés en espèces`, 'debit', out);
          } else if (op.type_op === 'depot_caisse') {
            addBucket('c_depot', `${prefix}Sorties de caisse (versements / frais)`, 'debit', out);
          } else if (op.type_op === 'appro_uv') {
            addBucket('c_appro_esp', `${prefix}Réceptions d'UV payées en espèces`, 'debit', out);
          } else {
            addBucket('c_autre_out', `${prefix}Autres sorties espèces`, 'debit', out);
          }
        }
      }

      if (scope === 'uv' || scope === 'global') {
        const prefix = scope === 'global' ? 'UV — ' : '';
        if (deltaUv > 0) {
          if (op.type_op === 'appro_uv') {
            addBucket('u_appro', `${prefix}Réceptions d'UV (approvisionnements)`, 'credit', deltaUv);
          } else if (op.type_op === 'retour_uv' && op.reglement === 'especes') {
            addBucket('u_retour_esp', `${prefix}Retours d'UV (remboursés en espèces)`, 'credit', deltaUv);
          } else if (op.type_op === 'retour_uv' && op.reglement === 'reglement_dette') {
            addBucket('u_retour_dette', `${prefix}Retours d'UV (paiements en UV)`, 'credit', deltaUv);
          } else if (op.type_op === 'annulation_uv') {
            addBucket('u_annul', `${prefix}Retours doublons / annulations d'UV`, 'credit', deltaUv);
          } else {
            addBucket('u_autre_in', `${prefix}Autres entrées d'UV`, 'credit', deltaUv);
          }
        } else if (deltaUv < 0) {
          const out = -deltaUv;
          if (op.type_op === 'achat_uv' && op.reglement === 'especes') {
            addBucket('u_achat_esp', `${prefix}Achats d'UV (payés en espèces)`, 'debit', out);
          } else if (op.type_op === 'achat_uv' && op.reglement === 'credit') {
            addBucket('u_achat_cred', `${prefix}Achats d'UV (à crédit)`, 'debit', out);
          } else if (op.type_op === 'envoi_uv') {
            addBucket('u_envoi', `${prefix}Envois d'UV (transferts sortants)`, 'debit', out);
          } else {
            addBucket('u_autre_out', `${prefix}Autres sorties d'UV`, 'debit', out);
          }
        }
      }
    }

    // Ordonner : Crédits d'abord, puis Débits
    const ordered = [...buckets.values()].sort((a, b) => {
      const aIsCredit = a.credit > 0 ? 0 : 1;
      const bIsCredit = b.credit > 0 ? 0 : 1;
      if (aIsCredit !== bIsCredit) return aIsCredit - bIsCredit;
      return (b.credit || b.debit) - (a.credit || a.debit);
    });

    for (const b of ordered) {
      rows.push({
        libelle: b.libelle,
        sub: `${b.count} opération${b.count > 1 ? 's' : ''}`,
        credit: b.credit,
        debit: b.debit,
        isOpening: false,
      });
    }
  }

  let totalCredit = 0;
  let totalDebit = 0;
  for (const r of rows) {
    totalCredit += Number(r.credit) || 0;
    totalDebit += Number(r.debit) || 0;
  }

  return {
    rows,
    totalCredit,
    totalDebit,
    solde: totalCredit - totalDebit,
    opsCount: validOps.length,
    cash: cashSummary,
    uv: uvSummary,
    totalPatrimoine: cashSummary.solde + uvSummary.solde,
    creditAccorde,
  };
}
