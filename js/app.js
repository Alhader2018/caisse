/**
 * Contrôleur principal — Caisse UV de la tête de pont (PWA Offline-First)
 */

import { api } from './api.js';
import {
  OP_TILES,
  QUICK_AMOUNTS,
  computeBilan,
  computeDaySummary,
  computePdvAccountsLocal,
  computeSessionSummary,
  daysBetweenInclusive,
  findClosePdvMatch,
  findPotentialDuplicate,
  findTdpByNumber,
  findTileByOp,
  formatF,
  formatNumberSpaced,
  formatPdvNumber,
  getAllowedTabsForRole,
  getDefaultTabForRole,
  getOpMeta,
  getOpStatutMeta,
  getOperationDeltas,
  getRecCategoryLabel,
  getRecStatutMeta,
  getReglementLabel,
  getRoleLabel,
  computeReportGap,
  isOpLocked,
  isRejectedOp,
  isSuspiciousThousandsAmount,
  isValidPdvNumber,
  isValidatedOp,
  normalizePdvNumber,
  nowTimeHHMM,
  parseMontant,
  todayIso,
  validateOperationFunds,
} from './calc.js';
import {
  clearAuthMeta,
  clearSyncedStores,
  deleteOperationLocal,
  discardRejectedItem,
  ensureDefaultTdpIfEmpty,
  getRejectedItems,
  pruneResolvedRejections,
  getAllOperations,
  getAllPdvs,
  getAllReclamations,
  getAllTetesDePont,
  getCloture,
  getMeta,
  getOperationsForDay,
  getPendingCount,
  getSessionsForDay,
  getSessionsForTdp,
  saveClotureLocal,
  saveOperationLocal,
  saveReclamationLocal,
  saveSessionLocal,
  setMeta,
} from './db.js';
import {
  detectSheetStructure,
  extractOperatorRows,
  pickBestSheetIndex,
  reconcileOperations,
} from './reconcile.js';
import { initSettingsModal } from './settings.js';
import {
  onSyncStatus,
  refreshPendingBadge,
  scheduleSync,
  startAutoSync,
  stopAutoSync,
  syncNow,
} from './sync.js';
import { readSpreadsheetFile } from './xlsx-reader.js';

function esc(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

/* ==================== État de l'application ==================== */

const state = {
  user: null,
  offlineMode: false,
  activeTab: 'saisie',
  valFilter: 'en_attente',
  journalStatusFilter: 'all',
  journalRangeOps: null,
  lastJournalRows: [],
  selectedTileKey: OP_TILES[0].key,
  journee: todayIso(),
  teteDePontId: '',
  tetesDePont: [],
  pdvs: [],
  pdvMap: new Map(),
  dayOperations: [],
  cloture: null,
  daySessions: [],
  tdpSessions: [],
  activeSession: null,
  reclamations: [],
  recFilter: 'active',
  bilanScope: 'global',
  bilanMode: 'synthese',
  bilanPeriod: 'day',
  lastBilanData: null,
  pdvScope: 'all',
  pdvFilter: 'debtors',
  pdvDebtIndex: new Map(),
  pdvGlobalTotals: null,
  activePdvStatement: null,
  lastPdvReport: null,
  workbook: null,
  sheetIdx: 0,
  sheetStructure: null,
  reconcileResult: null,
  reconcileTab: 'missing_journal',
};

let settingsModal = null;
let toastTimer = null;

function showToast(msg, type = 'info') {
  const el = document.getElementById('toast');
  el.textContent = msg;
  el.className = `toast show ${type === 'error' ? 'error' : ''}`;
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => {
    el.className = 'toast';
  }, 3200);
}

/* ==================== Service Worker ==================== */

if ('serviceWorker' in navigator) {
  let swRefreshing = false;
  navigator.serviceWorker.addEventListener('controllerchange', () => {
    if (swRefreshing) return;
    swRefreshing = true;
    window.location.reload();
  });
  window.addEventListener('load', () => {
    navigator.serviceWorker.register('./sw.js').then((reg) => reg.update()).catch((err) => {
      console.warn('Service Worker non enregistré:', err);
    });
  });
}

/* ==================== Initialisation ==================== */

function isAgentSaisie() {
  return !state.offlineMode && state.user?.role === 'agent_saisie';
}

function isConsulter() {
  return !state.offlineMode && state.user?.role === 'consulter';
}

function isScopedToSingleTdp() {
  if (state.offlineMode) return false;
  const role = state.user?.role;
  if (role === 'admin') return false;
  if (role === 'consulter') return Boolean(state.user?.tete_de_pont_id);
  return true; // tete_de_pont, caissier, agent_saisie
}

function getEffectiveRole() {
  return state.offlineMode ? 'admin' : state.user?.role || 'admin';
}

function canValidate() {
  return state.offlineMode || ['admin', 'tete_de_pont', 'caissier'].includes(state.user?.role);
}

async function bootstrap() {
  initMainTabs();
  initOperationFormControls();
  initValidationControls();
  initSessionsControls();
  initPdvAccountsControls();
  initReconcileControls();
  initReclamationsControls();
  initBilanControls();
  initHeaderAndAuthControls();

  settingsModal = initSettingsModal({
    getCurrentUser: () => state.user,
    onUpdated: async () => {
      await loadReferenceData();
      await refreshCurrentDay();
    },
    showToast,
  });

  onSyncStatus((s) => {
    const pill = document.getElementById('syncPill');
    const txt = document.getElementById('syncText');
    pill.dataset.status = s.status;
    txt.textContent = s.status === 'synced'
      ? (s.pending > 0 ? `Synchro (${s.pending})` : 'Synchronisé')
      : s.status === 'offline'
      ? (s.pending > 0 ? `Hors ligne (${s.pending})` : 'Hors ligne')
      : s.status === 'syncing'
      ? 'Synchro…'
      : s.message;
    const detail = document.getElementById('dashSyncDetail');
    if (detail) detail.textContent = `État synchronisation : ${s.message}`;
  });

  window.addEventListener('caisse:synced', async () => {
    await loadReferenceData();
    await refreshCurrentDay();
  });

  window.addEventListener('caisse:auth-expired', () => {
    showToast('Session expirée : reconnectez-vous pour synchroniser.', 'error');
  });

  const savedToken = await getMeta('auth_token', null);
  const savedUser = await getMeta('auth_user', null);
  const offlineFlag = await getMeta('offline_local_mode', false);

  if (savedToken && savedUser) {
    state.user = savedUser;
    state.offlineMode = false;
    await enterApp();
  } else if (offlineFlag) {
    state.user = { id: 0, username: 'local', nom: 'Mode local (hors ligne)', role: 'admin' };
    state.offlineMode = true;
    await enterApp();
  } else {
    showAuthScreen();
  }
}

/* ==================== Onglets principaux ==================== */

function initMainTabs() {
  document.querySelectorAll('[data-main-tab]').forEach((btn) => {
    btn.addEventListener('click', () => switchMainTab(btn.dataset.mainTab));
  });
}

function switchMainTab(tabName) {
  const allowed = getAllowedTabsForRole(getEffectiveRole());
  if (!allowed.includes(tabName)) {
    tabName = getDefaultTabForRole(getEffectiveRole());
  }
  state.activeTab = tabName;
  document.querySelectorAll('[data-main-tab]').forEach((btn) => {
    const active = btn.dataset.mainTab === tabName;
    btn.classList.toggle('active', active);
    btn.setAttribute('aria-selected', active ? 'true' : 'false');
  });
  document.querySelectorAll('[data-tab-panel]').forEach((panel) => {
    panel.classList.toggle('hidden', panel.dataset.tabPanel !== tabName);
  });
  if (tabName === 'bilan') {
    renderBilanTab();
  }
  if (tabName === 'pdv') {
    computeAndRenderPdvAccounts();
  }
}

function applyRoleUI() {
  const role = getEffectiveRole();
  const allowedTabs = getAllowedTabsForRole(role);
  const agentOnly = isAgentSaisie();
  const readOnly = isConsulter();

  document.querySelectorAll('[data-main-tab]').forEach((btn) => {
    const tab = btn.dataset.mainTab;
    btn.classList.toggle('hidden', !allowedTabs.includes(tab));
  });

  document.getElementById('topSessionBadge').classList.toggle('hidden', agentOnly || readOnly);
  const settingsBtn = document.getElementById('openSettingsBtn');
  settingsBtn.classList.toggle('hidden', agentOnly);
  settingsBtn.textContent = readOnly ? 'Mot de passe' : 'Paramètres';
  document.getElementById('printBtn').classList.toggle('hidden', agentOnly);

  const dashSettingsBtn = document.getElementById('dashSettingsBtn');
  if (dashSettingsBtn) dashSettingsBtn.classList.toggle('hidden', readOnly || agentOnly);

  const recFormCard = document.getElementById('recFormCard');
  if (recFormCard) recFormCard.classList.toggle('hidden', readOnly);

  const exportJournalBtn = document.getElementById('exportJournalCsvBtn');
  if (exportJournalBtn) exportJournalBtn.classList.toggle('hidden', agentOnly);

  switchMainTab(getDefaultTabForRole(role));
}

function showAuthScreen(errorMsg = '') {
  stopAutoSync();
  document.getElementById('appShell').classList.add('hidden');
  document.getElementById('authScreen').classList.remove('hidden');
  const errEl = document.getElementById('authError');
  if (errorMsg) {
    errEl.textContent = errorMsg;
    errEl.classList.remove('hidden');
  } else {
    errEl.classList.add('hidden');
  }
}

async function enterApp() {
  document.getElementById('authScreen').classList.add('hidden');
  document.getElementById('appShell').classList.remove('hidden');

  const roleTxt = state.offlineMode ? 'Local' : getRoleLabel(state.user.role);
  document.getElementById('userPill').textContent = `${state.user.nom} (${roleTxt})`;
  applyRoleUI();

  const savedDate = await getMeta('selected_date', todayIso());
  state.journee = savedDate || todayIso();
  document.getElementById('journeeInput').value = state.journee;

  const toD = todayIso();
  const fromObj = new Date();
  fromObj.setDate(fromObj.getDate() - 29);
  const fromD = `${fromObj.getFullYear()}-${String(fromObj.getMonth() + 1).padStart(2, '0')}-${String(
    fromObj.getDate()
  ).padStart(2, '0')}`;
  document.getElementById('pdvFromInput').value = fromD;
  document.getElementById('pdvToInput').value = toD;
  document.getElementById('bilanFromInput').value = fromD;
  document.getElementById('bilanToInput').value = toD;

  await ensureDefaultTdpIfEmpty();
  await loadReferenceData();
  await refreshCurrentDay();

  if (!state.offlineMode) {
    startAutoSync();
    await syncNow({ silent: false });
    await loadReferenceData();
    await refreshCurrentDay();
  } else {
    const pill = document.getElementById('syncPill');
    pill.dataset.status = 'offline';
    document.getElementById('syncText').textContent = 'Mode local hors ligne (non connecté au serveur)';
  }
}

/* ==================== Auth & Header ==================== */

function initHeaderAndAuthControls() {
  const loginForm = document.getElementById('loginForm');
  const loginBtn = document.getElementById('loginSubmitBtn');
  const errEl = document.getElementById('authError');

  loginForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    errEl.classList.add('hidden');
    const username = loginForm.elements.username.value.trim();
    const password = loginForm.elements.password.value;
    if (!username || !password) return;

    loginBtn.disabled = true;
    loginBtn.textContent = 'Connexion…';
    try {
      const res = await api.login(username, password);
      const prevUser = await getMeta('auth_user', null);
      const pending = await getPendingCount();
      if (pending === 0 && (!prevUser || prevUser.id !== res.user.id)) {
        await clearSyncedStores();
      }
      await setMeta('auth_token', res.token);
      await setMeta('auth_user', res.user);
      await setMeta('auth_expires_at', res.expires_at);
      await setMeta('offline_local_mode', false);
      state.user = res.user;
      state.offlineMode = false;
      loginForm.reset();
      await enterApp();
    } catch (err) {
      errEl.textContent = err.message || 'Connexion impossible.';
      errEl.classList.remove('hidden');
    } finally {
      loginBtn.disabled = false;
      loginBtn.textContent = 'Se connecter au registre partagé';
    }
  });

  document.getElementById('offlineDemoBtn').addEventListener('click', async () => {
    await setMeta('offline_local_mode', true);
    state.user = { id: 0, username: 'local', nom: 'Mode local', role: 'admin' };
    state.offlineMode = true;
    await enterApp();
  });

  document.getElementById('journeeInput').addEventListener('change', async (e) => {
    state.journee = e.target.value || todayIso();
    await setMeta('selected_date', state.journee);
    await refreshCurrentDay();
  });

  document.getElementById('tdpSelect').addEventListener('change', async (e) => {
    state.teteDePontId = e.target.value;
    await setMeta('selected_tdp_id', state.teteDePontId);
    if (typeof window.__refreshCompteTdpOptions === 'function') {
      window.__refreshCompteTdpOptions();
    }
    await refreshCurrentDay();
    if (state.workbook) {
      autoPickAndRunReconcile();
    }
  });

  document.getElementById('syncNowBtn').addEventListener('click', async () => {
    if (state.offlineMode) {
      showAuthScreen('Connectez-vous à votre serveur cPanel pour synchroniser vos données locales.');
      return;
    }
    const r = await syncNow({ silent: false });
    if (r.ok) showToast('Synchronisation terminée.');
    else if (r.offline) showToast('Toujours hors ligne : les données restent en sécurité localement.');
    else if (r.error) showToast(r.error, 'error');
  });

  // Bouton masquer / afficher la barre utilitaire du haut
  const slimTopbar = document.getElementById('slimTopbar');
  const toggleTopbarBtn = document.getElementById('toggleTopbarBtn');
  const applyTopbarVisibility = (hidden) => {
    slimTopbar?.classList.toggle('hidden', hidden);
    if (toggleTopbarBtn) {
      toggleTopbarBtn.classList.toggle('collapsed', hidden);
      toggleTopbarBtn.setAttribute('aria-expanded', hidden ? 'false' : 'true');
      toggleTopbarBtn.textContent = hidden ? '▼ Barre' : '▲ Masquer';
    }
  };
  applyTopbarVisibility(localStorage.getItem('caisse_hide_topbar') === '1');
  toggleTopbarBtn?.addEventListener('click', () => {
    const nextHidden = !slimTopbar.classList.contains('hidden');
    localStorage.setItem('caisse_hide_topbar', nextHidden ? '1' : '0');
    applyTopbarVisibility(nextHidden);
  });

  document.getElementById('openSettingsBtn').addEventListener('click', () => {
    settingsModal.open(isConsulter() ? 'account' : state.user?.role === 'admin' ? 'tdp' : 'pdvs');
  });

  document.getElementById('dashSyncBtn').addEventListener('click', () => {
    document.getElementById('syncNowBtn').click();
  });
  document.getElementById('dashSettingsBtn').addEventListener('click', () => {
    settingsModal.open('tdp');
  });
  document.getElementById('dashPrintBtn').addEventListener('click', () => {
    document.getElementById('printBtn').click();
  });

  document.getElementById('printBtn').addEventListener('click', () => {
    const tdp = state.tetesDePont.find((t) => t.id === state.teteDePontId);
    document.getElementById('printMeta').textContent =
      `Journée : ${state.journee}  ·  Tête de pont : ${tdp ? `${tdp.nom} (${tdp.code})` : state.teteDePontId}` +
      `  ·  Imprimé le ${new Date().toLocaleString('fr-FR')}`;
    window.print();
  });

  document.getElementById('logoutBtn').addEventListener('click', async () => {
    const pending = await getPendingCount();
    if (pending > 0 && !state.offlineMode) {
      const ok = confirm(
        `Attention : ${pending} modification(s) ne sont pas encore synchronisées sur le serveur.\n` +
          `Elles resteront stockées dans ce navigateur, mais ne seront envoyées qu'après reconnexion.\n\nSe déconnecter ?`
      );
      if (!ok) return;
    }
    if (!state.offlineMode && navigator.onLine) {
      try {
        await api.logout();
      } catch {
        // ignore
      }
    }
    await clearAuthMeta();
    if (pending === 0) {
      await clearSyncedStores();
    }
    await setMeta('offline_local_mode', false);
    state.user = null;
    state.offlineMode = false;
    showAuthScreen();
  });
}

/* ==================== Chargement des données ==================== */

async function loadReferenceData() {
  state.tetesDePont = (await getAllTetesDePont()).filter((t) => t.actif !== false);
  if (state.tetesDePont.length === 0) {
    state.tetesDePont = await ensureDefaultTdpIfEmpty();
  }

  state.pdvs = await getAllPdvs();
  state.pdvMap = new Map(state.pdvs.map((p) => [p.numero, p]));

  const select = document.getElementById('tdpSelect');
  const assignedTdpId = state.user?.tete_de_pont_id || null;

  if (isScopedToSingleTdp()) {
    const ownTdp = state.tetesDePont.find((t) => t.id === assignedTdpId);
    if (ownTdp) {
      select.innerHTML = `<option value="${esc(ownTdp.id)}">${esc(ownTdp.nom)} (${esc(ownTdp.code)})</option>`;
      state.teteDePontId = ownTdp.id;
      select.value = ownTdp.id;
    } else {
      select.innerHTML = '<option value="">Aucune tête de pont affectée</option>';
      state.teteDePontId = '';
    }
    select.disabled = true;
    select.title = 'Tête de pont affectée à votre compte';
  } else {
    select.disabled = false;
    select.title = 'Tête de pont';
    const savedTdp = state.teteDePontId || assignedTdpId || (await getMeta('selected_tdp_id', ''));
    select.innerHTML = state.tetesDePont
      .map((t) => `<option value="${esc(t.id)}">${esc(t.nom)} (${esc(t.code)})</option>`)
      .join('');

    if (savedTdp && state.tetesDePont.some((t) => t.id === savedTdp)) {
      state.teteDePontId = savedTdp;
    } else {
      state.teteDePontId = state.tetesDePont[0].id;
    }
    select.value = state.teteDePontId;
  }

  const datalist = document.getElementById('pdvDatalist');
  datalist.innerHTML = state.pdvs
    .map((p) => `<option value="${esc(formatPdvNumber(p.numero))}">${esc(p.responsable || '')}</option>`)
    .join('');

  if (typeof window.__refreshCompteTdpOptions === 'function') {
    window.__refreshCompteTdpOptions();
  }
}

/* ==================== Modifications refusées par le serveur ==================== */

function describeRejectedItem(item) {
  // Pour une modification annulée, on décrit ce que l'utilisateur avait tenté (payload).
  const r = { ...(item.record || {}), ...(item.action === 'delete' ? {} : item.payload || {}) };
  const action = item.action === 'delete' ? 'Suppression de ' : '';
  switch (item.entity) {
    case 'operation': {
      const target = r.pdv_numero ? `PDV ${formatPdvNumber(r.pdv_numero)}` : r.compte_libelle || '—';
      return `${action}${getOpMeta(r.type_op).shortLabel} · ${target} · ${formatF(r.montant)} · ${r.journee}${r.heure ? ` ${r.heure}` : ''}`;
    }
    case 'session':
      return `${r.libelle || 'Session'} (${r.journee}) — ${r.statut === 'fermee' ? 'fermeture' : 'ouverture'}`;
    case 'cloture':
      return `Arrêté de caisse du ${r.journee}`;
    case 'reclamation':
      return `Réclamation ${r.numero_dossier || ''}`;
    case 'pdv':
      return `Fiche PDV ${formatPdvNumber(r.numero)}`;
    case 'tete_de_pont':
      return `Tête de pont ${r.nom || r.code || ''}`;
    default:
      return item.entity;
  }
}

async function renderRejectedBanner() {
  const banner = document.getElementById('rejectedBanner');
  const list = document.getElementById('rejectedBannerList');
  const title = document.getElementById('rejectedBannerTitle');
  if (!banner || !list) return;

  await pruneResolvedRejections();
  const items = await getRejectedItems();
  state.rejectedItems = items;
  if (items.length === 0) {
    banner.classList.add('hidden');
    list.innerHTML = '';
    return;
  }

  title.textContent = `${items.length} modification${items.length > 1 ? 's' : ''} refusée${items.length > 1 ? 's' : ''} par le serveur`;
  list.innerHTML = items
    .map((item, idx) => {
      const r = item.record;
      const canFix =
        item.entity === 'operation' &&
        item.stillRejected &&
        r &&
        !r.deleted_at &&
        !isConsulter() &&
        r.journee === state.journee &&
        r.tete_de_pont_id === state.teteDePontId &&
        !isOpLocked(r, getSessionsById());
      const outcome = item.restored
        ? 'Non enregistrée : la version officielle du serveur a été rétablie sur cet appareil.'
        : 'Non enregistrée : cette saisie n’existe pas dans le registre et n’est pas comptée.';
      return `
        <li>
          <span class="rej-text">
            <strong>${esc(describeRejectedItem(item))}</strong>
            <span class="rej-reason">Motif : ${esc(item.error || 'Refusé par le serveur')}</span>
            <span class="rej-reason">${esc(outcome)}</span>
          </span>
          <span class="rej-actions">
            ${canFix ? `<button type="button" class="btn btn-sm" data-rej-fix="${idx}">Corriger</button>` : ''}
            <button type="button" class="btn btn-sm ${item.stillRejected ? 'btn-danger' : ''}" data-rej-discard="${idx}">
              ${item.stillRejected ? 'Abandonner' : 'Compris'}
            </button>
          </span>
        </li>`;
    })
    .join('');

  list.querySelectorAll('[data-rej-fix]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const item = state.rejectedItems[Number(btn.dataset.rejFix)];
      if (item && item.record) window.__fillOpForm(item.record, true);
    });
  });

  list.querySelectorAll('[data-rej-discard]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const item = state.rejectedItems[Number(btn.dataset.rejDiscard)];
      if (!item) return;
      if (
        item.stillRejected &&
        !confirm(
          `Abandonner cette saisie refusée ?\n\n${describeRejectedItem(item)}\n\n` +
            'Elle sera effacée de cet appareil et les données officielles du serveur seront rechargées.'
        )
      ) {
        return;
      }
      await discardRejectedItem(item.uid);
      if (item.stillRejected && !state.offlineMode) await syncNow({ silent: false });
      await loadReferenceData();
      await refreshCurrentDay();
      showToast(item.stillRejected ? 'Saisie abandonnée. Données rechargées depuis le serveur.' : 'Refus pris en compte.');
    });
  });

  banner.classList.remove('hidden');
}

async function refreshCurrentDay() {
  if (!state.teteDePontId) return;
  state.dayOperations = await getOperationsForDay(state.journee, state.teteDePontId);
  state.cloture = await getCloture(state.journee, state.teteDePontId);
  state.daySessions = await getSessionsForDay(state.journee, state.teteDePontId);
  state.tdpSessions = await getSessionsForTdp(state.teteDePontId);
  state.activeSession = state.daySessions.find((s) => s.statut === 'ouverte') || null;
  state.reclamations = await getAllReclamations();

  renderSummaryAndCloture();
  await renderRejectedBanner();
  renderValidationTab();
  renderSessionsUI();
  renderReclamationsTab();
  await refreshGlobalPdvDebtIndex();
  await renderBilanTab();
  renderJournal();
  updatePdvLookupHint();
  if (state.workbook) {
    runCurrentReconciliation();
  }
}

/* ==================== Rendu KPI & Clôture ==================== */

function renderSummaryAndCloture() {
  const s = computeDaySummary(state.dayOperations, state.cloture);

  const kpiCaisse = document.getElementById('kpiCaisse');
  kpiCaisse.textContent = formatF(s.caisseTheorique);
  kpiCaisse.classList.toggle('negative', s.caisseTheorique < 0);
  document.getElementById('kpiCaisseMeta').textContent =
    `Fond ${formatF(s.fondCaisse)} · +${formatF(s.entreesEspeces)} · −${formatF(s.sortiesEspeces)}`;

  const kpiUv = document.getElementById('kpiUv');
  kpiUv.textContent = formatF(s.stockUvTheorique);
  kpiUv.classList.toggle('negative', s.stockUvTheorique < 0);
  document.getElementById('kpiUvMeta').textContent =
    `Matin ${formatF(s.stockUvDebut)} · +${formatF(s.uvEntrees)} · −${formatF(s.uvSorties)}`;

  document.getElementById('kpiCredit').textContent = formatF(s.creditAccorde);

  // Tableau de bord détaillé
  document.getElementById('dashFondCaisse').textContent = formatF(s.fondCaisse);
  document.getElementById('dashEntreesEsp').textContent = `+${formatF(s.entreesEspeces)}`;
  document.getElementById('dashSortiesEsp').textContent = `−${formatF(s.sortiesEspeces)}`;
  document.getElementById('dashEspFermeture').textContent =
    s.especesFermeture !== null ? formatF(s.especesFermeture) : '—';
  renderEcart('dashEcartEsp', s.ecartEspeces);

  document.getElementById('dashUvMatin').textContent = formatF(s.stockUvDebut);
  document.getElementById('dashEntreesUv').textContent = `+${formatF(s.uvEntrees)}`;
  document.getElementById('dashSortiesUv').textContent = `−${formatF(s.uvSorties)}`;
  document.getElementById('dashUvFermeture').textContent =
    s.uvFermeture !== null ? formatF(s.uvFermeture) : '—';
  renderEcart('dashEcartUv', s.ecartUv);

  const count = state.dayOperations.filter(isValidatedOp).length;
  const pendingCount = state.dayOperations.filter((op) => (op.statut || 'validee') === 'en_attente').length;
  document.getElementById('dashOpsCount').textContent =
    `${count} validée${count > 1 ? 's' : ''}${pendingCount > 0 ? ` · ${pendingCount} en attente` : ''} sur la journée`;

  updateFundsBannerAndHint();
}

function updateFundsBannerAndHint() {
  const banner = document.getElementById('fundsAlertBanner');
  const titleEl = document.getElementById('fundsAlertTitle');
  const detail = document.getElementById('fundsAlertDetail');
  const actionBtn = document.getElementById('goArreteBtn');
  const submitBtn = document.getElementById('opSubmitBtn');
  const topBadge = document.getElementById('topSessionBadge');
  if (!banner) return;

  if (topBadge) {
    if (state.activeSession) {
      topBadge.textContent = `${state.activeSession.libelle} · Ouverte`;
      topBadge.className = 'slim-session-pill open';
    } else if (state.daySessions.length > 0) {
      topBadge.textContent = 'Session fermée';
      topBadge.className = 'slim-session-pill closed';
    } else {
      topBadge.textContent = 'Aucune session';
      topBadge.className = 'slim-session-pill closed';
    }
  }

  const hasFond =
    state.cloture !== null &&
    state.cloture !== undefined &&
    state.cloture.fond_caisse !== null &&
    state.cloture.fond_caisse !== undefined;
  const hasUv =
    state.cloture !== null &&
    state.cloture !== undefined &&
    state.cloture.stock_uv_debut !== null &&
    state.cloture.stock_uv_debut !== undefined;

  if (isAgentSaisie()) {
    actionBtn.textContent = 'Actualiser';
    actionBtn.classList.remove('hidden');
    if (!state.teteDePontId) {
      titleEl.textContent = 'Aucune tête de pont affectée';
      detail.textContent = "Votre compte agent n'est affecté à aucune tête de pont. Demandez à l'administrateur.";
      banner.classList.remove('hidden');
      if (submitBtn) submitBtn.disabled = true;
    } else if (state.activeSession) {
      banner.classList.add('hidden');
      if (submitBtn) submitBtn.disabled = false;
    } else if (state.daySessions.length > 0) {
      titleEl.textContent = 'Session fermée sur votre tête de pont';
      detail.textContent = 'Journée clôturée : la session du jour est fermée. Aucune saisie possible jusqu’au lendemain.';
      banner.classList.remove('hidden');
      if (submitBtn) submitBtn.disabled = true;
    } else if (!hasFond || !hasUv) {
      titleEl.textContent = "Aucun solde sur votre tête de pont";
      detail.textContent = "Votre tête de pont n'a pas encore ouvert de session (solde espèces et UV). Saisie bloquée jusqu'à ouverture.";
      banner.classList.remove('hidden');
      if (submitBtn) submitBtn.disabled = true;
    } else {
      banner.classList.add('hidden');
      if (submitBtn) submitBtn.disabled = false;
    }
    updateMontantPreview();
    return;
  }

  actionBtn.textContent = 'Ouvrir une session →';
  actionBtn.classList.toggle('hidden', !state.activeSession && state.daySessions.length > 0);
  if (submitBtn) submitBtn.disabled = false;

  if (state.activeSession) {
    banner.classList.add('hidden');
  } else if (state.daySessions.length > 0) {
    titleEl.textContent = 'Journée clôturée';
    detail.textContent = 'Journée clôturée : la session du jour est fermée (une seule session par jour). Les corrections se font sur la session du lendemain.';
    banner.classList.remove('hidden');
  } else if (!hasFond || !hasUv) {
    titleEl.textContent = 'Aucune session ouverte';
    detail.textContent = "Ouvrez une session avec les soldes d'ouverture espèces et UV avant de saisir une opération.";
    banner.classList.remove('hidden');
  } else {
    banner.classList.add('hidden');
  }

  updateMontantPreview();
}

function renderEcart(id, ecart) {
  const el = document.getElementById(id);
  if (!el) return;
  if (ecart === null) {
    el.textContent = '—';
    el.className = 'ecart-val';
    return;
  }
  el.textContent = ecart === 0 ? '0 F (OK)' : formatF(ecart, { signed: true });
  el.className = `ecart-val ${ecart === 0 ? 'ok' : 'diff'}`;
}

/* ==================== Formulaire Saisie (Tuiles + Montants rapides) ==================== */

function initOperationFormControls() {
  const form = document.getElementById('opForm');
  const row1 = document.getElementById('opTilesRow1');
  const row2 = document.getElementById('opTilesRow2');
  const quickGrid = document.getElementById('quickAmountsGrid');
  const typeInput = document.getElementById('typeOpInput');
  const regInput = document.getElementById('reglementInput');
  const pdvWrap = document.getElementById('pdvFieldWrap');
  const compteWrap = document.getElementById('compteFieldWrap');
  const compteLabel = document.getElementById('compteLabel');
  const compteTdpSelect = document.getElementById('compteTdpSelect');
  const autoReceiveWrap = document.getElementById('autoReceiveTdpWrap');
  const autoReceiveCheck = document.getElementById('autoReceiveTdpCheck');
  const autoReceiveLabel = document.getElementById('autoReceiveTdpLabel');
  const compteHelper = document.getElementById('compteHelper');
  const pdvInput = document.getElementById('pdvInput');
  const compteInput = document.getElementById('compteInput');
  const montantInput = document.getElementById('montantInput');

  const formatTdpOptionLabel = (t) =>
    `${t.nom} (${t.code}${t.numero ? ` · ${formatPdvNumber(t.numero)}` : ''})`;

  const isTdpTransferTile = (tile) =>
    tile && (tile.type_op === 'envoi_uv' || tile.type_op === 'appro_uv');

  function syncCompteTdpSelection() {
    const tile = OP_TILES.find((t) => t.key === state.selectedTileKey) || OP_TILES[0];
    if (!isTdpTransferTile(tile)) {
      compteTdpSelect.classList.add('hidden');
      compteInput.classList.remove('hidden');
      autoReceiveWrap.classList.add('hidden');
      autoReceiveCheck.checked = false;
      compteHelper.textContent = 'Opération hors PDV';
      return;
    }

    const val = compteTdpSelect.value;
    const isEditing = Boolean(form.elements.id.value.trim());

    if (val === 'autre') {
      compteInput.classList.remove('hidden');
      autoReceiveWrap.classList.add('hidden');
      autoReceiveCheck.checked = false;
      compteHelper.textContent = 'Saisissez librement le compte / destinataire';
      return;
    }

    compteInput.classList.add('hidden');
    const selectedOpt = compteTdpSelect.selectedOptions[0];
    compteInput.value = selectedOpt ? selectedOpt.textContent.trim() : '';

    if (val.startsWith('tdp:')) {
      const targetId = val.slice(4);
      const targetTdp = state.tetesDePont.find((t) => t.id === targetId);
      const canMirror = tile.type_op === 'envoi_uv' && !isAgentSaisie() && !isEditing && Boolean(targetTdp);
      autoReceiveWrap.classList.toggle('hidden', !canMirror);
      if (canMirror && targetTdp) {
        autoReceiveLabel.textContent = `Créer aussi la Réception d'UV chez ${targetTdp.nom}`;
      } else {
        autoReceiveCheck.checked = false;
      }
      compteHelper.textContent =
        tile.type_op === 'envoi_uv'
          ? 'Transfert d’UV sortant vers cette tête de pont'
          : 'Approvisionnement d’UV reçu de cette tête de pont';
    } else {
      autoReceiveWrap.classList.add('hidden');
      autoReceiveCheck.checked = false;
      compteHelper.textContent =
        tile.type_op === 'envoi_uv'
          ? 'Transfert d’UV sortant hors vente PDV'
          : 'Approvisionnement du stock d’UV';
    }
  }

  function populateCompteTdpSelect({ preferredValue = '', matchText = '' } = {}) {
    const otherTdps = (state.tetesDePont || []).filter((t) => t.id !== state.teteDePontId);
    const tdpOptsHtml = otherTdps
      .map((t) => `<option value="tdp:${esc(t.id)}">${esc(formatTdpOptionLabel(t))}</option>`)
      .join('');

    compteTdpSelect.innerHTML =
      (tdpOptsHtml ? `<optgroup label="Autres têtes de pont">${tdpOptsHtml}</optgroup>` : '') +
      `<optgroup label="Opérateur / Autre">` +
      `<option value="operateur">Opérateur</option>` +
      `<option value="banque">Banque / Caisse centrale</option>` +
      `<option value="autre">Autre (saisie libre)…</option>` +
      `</optgroup>`;

    if (preferredValue && [...compteTdpSelect.options].some((o) => o.value === preferredValue)) {
      compteTdpSelect.value = preferredValue;
    } else if (matchText) {
      const norm = matchText.trim().toLowerCase();
      const foundOpt = [...compteTdpSelect.options].find(
        (o) => o.value !== 'autre' && o.textContent.trim().toLowerCase() === norm
      );
      if (foundOpt) {
        compteTdpSelect.value = foundOpt.value;
      } else {
        compteTdpSelect.value = 'autre';
        compteInput.value = matchText;
      }
    } else {
      const tile = OP_TILES.find((t) => t.key === state.selectedTileKey) || OP_TILES[0];
      if (tile.type_op === 'envoi_uv' && otherTdps.length > 0) {
        compteTdpSelect.value = `tdp:${otherTdps[0].id}`;
      } else {
        compteTdpSelect.value = 'operateur';
      }
    }

    syncCompteTdpSelection();
  }

  compteTdpSelect.addEventListener('change', () => {
    if (compteTdpSelect.value === 'autre') {
      compteInput.value = '';
    }
    syncCompteTdpSelection();
    if (compteTdpSelect.value === 'autre') {
      compteInput.focus();
    }
  });

  window.__refreshCompteTdpOptions = (opts) => {
    const tile = OP_TILES.find((t) => t.key === state.selectedTileKey) || OP_TILES[0];
    if (isTdpTransferTile(tile)) {
      populateCompteTdpSelect(opts || { preferredValue: compteTdpSelect.value });
    }
  };

  const renderTileBtn = (tile) => `
    <button type="button"
            class="op-tile ${tile.row === 1 ? 'op-tile-row1' : 'op-tile-row2'}"
            data-tile-key="${esc(tile.key)}"
            data-accent="${esc(tile.accent)}"
            title="${esc(tile.description || '')}">
      <span class="op-tile-title">${esc(tile.title)}</span>
      ${tile.subtitle ? `<span class="op-tile-sub">${esc(tile.subtitle)}</span>` : ''}
    </button>
  `;

  row1.innerHTML = OP_TILES.filter((t) => t.row === 1).map(renderTileBtn).join('');
  row2.innerHTML = OP_TILES.filter((t) => t.row === 2).map(renderTileBtn).join('');

  quickGrid.innerHTML = QUICK_AMOUNTS.map(
    (q) =>
      `<button type="button" class="quick-amt-btn" data-quick-amt="${q.value}">${esc(q.label)}</button>`
  ).join('');

  function selectTile(tileKey, { keepCompte = false } = {}) {
    const tile = OP_TILES.find((t) => t.key === tileKey) || OP_TILES[0];
    state.selectedTileKey = tile.key;
    typeInput.value = tile.type_op;
    regInput.value = tile.reglement;

    document.querySelectorAll('[data-tile-key]').forEach((btn) => {
      btn.classList.toggle('active', btn.dataset.tileKey === tile.key);
    });

    const explainText = document.getElementById('opExplainText');
    const explainImpacts = document.getElementById('opExplainImpacts');
    if (explainText) {
      explainText.textContent = tile.description || '';
    }
    if (explainImpacts) {
      explainImpacts.innerHTML = (tile.impacts || [])
        .map((imp) => `<span class="impact-chip impact-${esc(imp.tone)}">${esc(imp.label)}</span>`)
        .join('');
    }

    pdvWrap.classList.toggle('hidden', !tile.needsPdv);
    compteWrap.classList.toggle('hidden', tile.needsPdv);
    pdvInput.required = tile.needsPdv;

    if (!tile.needsPdv) {
      compteLabel.textContent = tile.compteLabel || 'Compte / libellé';
      compteInput.placeholder = tile.comptePlaceholder || tile.defaultCompte || 'Compte';
      if (isTdpTransferTile(tile)) {
        compteTdpSelect.classList.remove('hidden');
        compteLabel.setAttribute('for', 'compteTdpSelect');
        populateCompteTdpSelect(keepCompte ? { matchText: compteInput.value } : {});
      } else {
        compteTdpSelect.classList.add('hidden');
        compteInput.classList.remove('hidden');
        autoReceiveWrap.classList.add('hidden');
        autoReceiveCheck.checked = false;
        compteHelper.textContent = 'Opération hors PDV';
        compteLabel.setAttribute('for', 'compteInput');
        if (!keepCompte && !compteInput.value.trim()) {
          compteInput.value = tile.defaultCompte || '';
        }
      }
    }

    updateMontantPreview();
  }

  document.getElementById('goArreteBtn').addEventListener('click', async () => {
    if (isAgentSaisie()) {
      await syncNow({ silent: false });
      await loadReferenceData();
      await refreshCurrentDay();
      return;
    }
    switchMainTab('sessions');
    openNewSessionModal();
  });

  document.getElementById('topSessionBadge').addEventListener('click', () => {
    switchMainTab('sessions');
  });

  document.querySelectorAll('[data-tile-key]').forEach((btn) => {
    btn.addEventListener('click', () => selectTile(btn.dataset.tileKey));
  });

  quickGrid.querySelectorAll('[data-quick-amt]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const val = Number(btn.dataset.quickAmt) || 0;
      montantInput.value = formatNumberSpaced(val);
      updateMontantPreview();
    });
  });

  selectTile(OP_TILES[0].key);

  pdvInput.addEventListener('input', () => {
    pdvInput.value = formatPdvNumber(pdvInput.value);
    pdvInput.classList.remove('input-invalid');
    updatePdvLookupHint();
  });

  montantInput.addEventListener('input', () => {
    const rawDigits = montantInput.value.replace(/[^\d]/g, '');
    if (rawDigits === '') {
      montantInput.value = '';
    } else {
      montantInput.value = formatNumberSpaced(parseInt(rawDigits, 10));
    }
    updateMontantPreview();
  });

  document.getElementById('opClearBtn').addEventListener('click', () => {
    resetOperationForm();
    pdvInput.focus();
  });
  document.getElementById('opCancelEditBtn').addEventListener('click', resetOperationForm);

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const tile = OP_TILES.find((t) => t.key === state.selectedTileKey) || OP_TILES[0];

    const pdvNum = tile.needsPdv ? normalizePdvNumber(pdvInput.value) : '';
    if (tile.needsPdv && !isValidPdvNumber(pdvNum)) {
      pdvInput.classList.add('input-invalid');
      const hint = document.getElementById('pdvLookupHint');
      hint.textContent = `Le numéro du PDV doit contenir exactement 8 chiffres (${pdvNum.length}/8).`;
      hint.className = 'field-helper error';
      showToast('Numéro PDV invalide : 8 chiffres obligatoires.', 'error');
      pdvInput.focus();
      return;
    }

    // Garde-fou : empêcher de saisir un numéro de Tête de pont comme un PDV
    if (tile.needsPdv) {
      const tdpMatch = findTdpByNumber(pdvNum, state.tetesDePont);
      if (tdpMatch) {
        pdvInput.classList.add('input-invalid');
        showToast(
          `${formatPdvNumber(pdvNum)} est la Tête de pont « ${tdpMatch.nom} », pas un PDV. Utilisez « Réception d'UV » ou « Envoi d'UV ».`,
          'error'
        );
        pdvInput.focus();
        return;
      }
    }

    const montant = parseMontant(montantInput.value);
    if (montant === null || montant <= 0) {
      showToast('Veuillez saisir un montant valide supérieur à 0.', 'error');
      montantInput.focus();
      return;
    }

    // Garde-fou milliers (ex: 1300 au lieu de 1 300 000 F)
    if (isSuspiciousThousandsAmount(montant)) {
      const keepSmall = confirm(
        `Attention : vous avez saisi ${formatF(montant)}.\n\n` +
          `Vouliez-vous saisir ${formatF(montant * 1000)} ?\n` +
          `• Cliquez sur ANNULER pour corriger (bouton « × 1 000 »).\n` +
          `• Cliquez sur OK uniquement si le montant réel est bien ${formatF(montant)}.`
      );
      if (!keepSmall) {
        montantInput.focus();
        return;
      }
    }

    // Garde-fou dette PDV existante lors d'un nouvel Achat à crédit
    if (tile.type_op === 'achat_uv' && tile.reglement === 'credit' && pdvNum) {
      const debtInfo = state.pdvDebtIndex.get(pdvNum);
      if (debtInfo && debtInfo.reste_du > 0) {
        const confirmCredit = confirm(
          `Alerte impayé sur le PDV ${formatPdvNumber(pdvNum)}${debtInfo.responsable ? ` (${debtInfo.responsable})` : ''} !\n\n` +
            `• Dette actuelle non soldée : ${formatF(debtInfo.reste_du)}\n` +
            `• Statut : ${debtInfo.never_returned ? 'Aucun retour / paiement depuis le dernier crédit' : `Dernier retour le ${debtInfo.last_retour_date}`}\n` +
            `• Retard : ${debtInfo.days_overdue} jour(s)\n\n` +
            `Voulez-vous quand même accorder un nouveau crédit de ${formatF(montant)} ?`
        );
        if (!confirmCredit) return;
      }
    }

    // Garde-fou doublon potentiel sur la même journée
    const dup = findPotentialDuplicate(
      {
        id: form.elements.id.value.trim() || undefined,
        type_op: tile.type_op,
        reglement: tile.reglement,
        pdv_numero: pdvNum,
        montant,
      },
      state.dayOperations
    );
    if (dup) {
      const confirmDup = confirm(
        `Doublon potentiel détecté !\n` +
          `Une opération identique (${formatF(montant)}${pdvNum ? ` · PDV ${formatPdvNumber(pdvNum)}` : ''}) existe déjà aujourd'hui à ${dup.heure || '—'}.\n\n` +
          `Voulez-vous quand même l'enregistrer ?`
      );
      if (!confirmDup) return;
    }

    const agentMode = isAgentSaisie();
    const isEdit = Boolean(form.elements.id.value.trim());
    const existingOp = isEdit ? state.dayOperations.find((x) => x.id === form.elements.id.value.trim()) : null;
    if (existingOp && !ensureOpEditable(existingOp)) return;
    const targetStatut = agentMode ? 'en_attente' : (existingOp ? existingOp.statut || 'validee' : 'validee');

    if (agentMode && !state.teteDePontId) {
      showToast("Votre compte agent n'est affecté à aucune tête de pont.", 'error');
      return;
    }

    if (agentMode || targetStatut === 'validee') {
      const candidateOp = {
        id: form.elements.id.value.trim() || undefined,
        type_op: tile.type_op,
        reglement: tile.reglement,
        montant,
      };
      const fundsCheck = validateOperationFunds(state.dayOperations, state.cloture, candidateOp, {
        activeSession: state.activeSession,
        daySessions: state.daySessions,
        includePending: agentMode,
      });
      if (!fundsCheck.ok) {
        montantInput.classList.toggle(
          'input-invalid',
          fundsCheck.code !== 'OPENING_FUNDS_MISSING' && fundsCheck.code !== 'SESSION_CLOSED'
        );
        showToast(fundsCheck.message, 'error');
        if (fundsCheck.code === 'OPENING_FUNDS_MISSING' || fundsCheck.code === 'SESSION_CLOSED') {
          document.getElementById('fundsAlertBanner').scrollIntoView({ behavior: 'smooth', block: 'center' });
        } else {
          montantInput.focus();
        }
        return;
      }
    }
    montantInput.classList.remove('input-invalid');

    const heure = form.elements.heure.value.trim() || nowTimeHHMM();
    const nowIso = new Date().toISOString();
    const actorName = state.user?.nom || state.user?.username || '';

    await saveOperationLocal({
      id: form.elements.id.value.trim() || undefined,
      journee: state.journee,
      tete_de_pont_id: state.teteDePontId,
      session_id: agentMode ? null : (existingOp ? existingOp.session_id : state.activeSession?.id || null),
      heure,
      type_op: tile.type_op,
      reglement: tile.reglement,
      pdv_numero: pdvNum,
      compte_libelle: tile.needsPdv ? '' : compteInput.value.trim() || tile.defaultCompte || '',
      montant,
      reference_op: form.elements.reference_op.value.trim(),
      commentaire: form.elements.commentaire.value.trim(),
      statut: targetStatut,
      created_by_name: existingOp ? existingOp.created_by_name : actorName,
      validated_by_name: targetStatut === 'validee' ? actorName : '',
      validated_at: targetStatut === 'validee' ? nowIso : null,
      created_at: existingOp ? existingOp.created_at : nowIso,
    });

    // Option : créer aussi la Réception d'UV correspondante sur la tête de pont destinataire
    let mirroredTdpName = '';
    if (
      tile.type_op === 'envoi_uv' &&
      !isEdit &&
      !agentMode &&
      autoReceiveCheck.checked &&
      compteTdpSelect.value.startsWith('tdp:')
    ) {
      const targetTdpId = compteTdpSelect.value.slice(4);
      const targetTdp = state.tetesDePont.find((t) => t.id === targetTdpId);
      const sourceTdp = state.tetesDePont.find((t) => t.id === state.teteDePontId);
      if (targetTdp) {
        const targetSessions = await getSessionsForDay(state.journee, targetTdpId);
        const targetOpenSes = targetSessions.find((s) => s.statut === 'ouverte') || null;
        const sourceLabel = sourceTdp ? formatTdpOptionLabel(sourceTdp) : state.teteDePontId;
        await saveOperationLocal({
          journee: state.journee,
          tete_de_pont_id: targetTdpId,
          session_id: targetOpenSes ? targetOpenSes.id : null,
          heure,
          type_op: 'appro_uv',
          reglement: 'banque',
          pdv_numero: '',
          compte_libelle: sourceLabel,
          montant,
          reference_op: form.elements.reference_op.value.trim(),
          commentaire: form.elements.commentaire.value.trim() || `Transfert reçu de ${sourceLabel}`,
          statut: 'validee',
          created_by_name: actorName,
          validated_by_name: actorName,
          validated_at: nowIso,
          created_at: nowIso,
        });
        mirroredTdpName = targetTdp.nom;
      }
    }

    resetOperationForm();
    await loadReferenceData();
    await refreshCurrentDay();
    if (!state.offlineMode) scheduleSync(250);
    else refreshPendingBadge();

    showToast(
      mirroredTdpName
        ? `Envoi d'UV enregistré + Réception créditée chez ${mirroredTdpName}.`
        : agentMode
        ? (isEdit ? 'Opération modifiée (en attente).' : 'Opération enregistrée — en attente de validation.')
        : (isEdit ? 'Opération modifiée.' : 'Opération enregistrée.')
    );
    if (tile.needsPdv) pdvInput.focus();
    else montantInput.focus();
  });

  window.__fillOpForm = (op, isEditing = false) => {
    switchMainTab('saisie');
    const tile = findTileByOp(op.type_op, op.reglement);
    form.elements.id.value = isEditing ? op.id || '' : '';
    compteInput.value = op.compte_libelle || '';
    selectTile(tile.key, { keepCompte: true });
    pdvInput.value = op.pdv_numero ? formatPdvNumber(op.pdv_numero) : '';
    pdvInput.classList.remove('input-invalid');
    montantInput.value = op.montant ? formatNumberSpaced(op.montant) : '';
    form.elements.heure.value = op.heure || '';
    form.elements.reference_op.value = op.reference_op || '';
    form.elements.commentaire.value = op.commentaire || '';
    updatePdvLookupHint();
    updateMontantPreview();

    if (op.heure || op.reference_op || op.commentaire) {
      document.getElementById('extraDetails').open = true;
    }

    document.getElementById('opSubmitBtn').textContent = isEditing ? 'Mettre à jour' : 'Enregistrer';
    document.getElementById('editingBanner').classList.toggle('hidden', !isEditing);
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
  };
}

function updateMontantPreview() {
  const inputEl = document.getElementById('montantInput');
  const previewEl = document.getElementById('montantPreview');
  const guardEl = document.getElementById('thousandsGuard');
  if (!inputEl || !previewEl) return;

  const val = parseMontant(inputEl.value);
  const tile = OP_TILES.find((t) => t.key === state.selectedTileKey) || OP_TILES[0];
  const editingId = document.getElementById('opForm')?.elements.id.value.trim() || undefined;

  // Garde-fou milliers (100 à 25 000 F)
  if (guardEl) {
    if (val !== null && isSuspiciousThousandsAmount(val)) {
      guardEl.className = 'inline-guard';
      guardEl.innerHTML =
        `<span>Montant en milliers ? <strong>${formatF(val)}</strong> semble petit.</span>` +
        `<button type="button" id="applyThousandsBtn">× 1 000 → ${formatF(val * 1000)}</button>`;
      document.getElementById('applyThousandsBtn').addEventListener('click', () => {
        inputEl.value = formatNumberSpaced(val * 1000);
        updateMontantPreview();
      });
    } else {
      guardEl.className = 'inline-guard hidden';
      guardEl.innerHTML = '';
    }
  }

  const agentMode = isAgentSaisie();
  const hasFond = state.cloture?.fond_caisse !== null && state.cloture?.fond_caisse !== undefined;
  const hasUv = state.cloture?.stock_uv_debut !== null && state.cloture?.stock_uv_debut !== undefined;
  const hasActive = Boolean(state.activeSession);

  if (!hasActive && (state.daySessions.length > 0 || !hasFond || !hasUv)) {
    inputEl.classList.remove('input-invalid');
    previewEl.textContent = agentMode
      ? 'Saisie bloquée : aucun solde ouvert sur votre tête de pont'
      : val !== null && val > 0 ? formatF(val) : '';
    previewEl.className = `field-helper ${agentMode ? 'error' : 'muted'}`;
    return;
  }

  const probeCheck = validateOperationFunds(
    state.dayOperations,
    state.cloture,
    {
      id: editingId,
      type_op: tile.type_op,
      reglement: tile.reglement,
      montant: val !== null && val > 0 ? val : 0,
    },
    { activeSession: state.activeSession, daySessions: state.daySessions, includePending: agentMode }
  );

  if (val !== null && val > 0 && !probeCheck.ok) {
    inputEl.classList.add('input-invalid');
    previewEl.textContent = probeCheck.message;
    previewEl.className = 'field-helper error';
    return;
  }

  const { deltaCaisse, deltaUv } = getOperationDeltas({
    type_op: tile.type_op,
    reglement: tile.reglement,
    montant: val && val > 0 ? val : 1,
  });

  inputEl.classList.remove('input-invalid');
  if (deltaUv < 0 && probeCheck.availableUv !== undefined) {
    previewEl.textContent = `Disponible UV : ${formatF(probeCheck.availableUv)}${agentMode ? ' · En attente' : ''}`;
    previewEl.className = 'field-helper muted';
  } else if (deltaCaisse < 0 && probeCheck.availableCaisse !== undefined) {
    previewEl.textContent = `Disponible caisse : ${formatF(probeCheck.availableCaisse)}${agentMode ? ' · En attente' : ''}`;
    previewEl.className = 'field-helper muted';
  } else {
    previewEl.textContent = val !== null && val > 0 ? `${formatF(val)}${agentMode ? ' · En attente' : ''}` : '';
    previewEl.className = 'field-helper muted';
  }
}

function updatePdvLookupHint() {
  const pdvEl = document.getElementById('pdvInput');
  const digits = normalizePdvNumber(pdvEl.value);
  const hint = document.getElementById('pdvLookupHint');
  const guardEl = document.getElementById('pdvGuardBar');
  const debtAlertEl = document.getElementById('pdvDebtAlert');

  if (guardEl) {
    guardEl.className = 'inline-guard hidden';
    guardEl.innerHTML = '';
  }
  if (debtAlertEl) {
    debtAlertEl.className = 'inline-guard hidden';
    debtAlertEl.innerHTML = '';
  }

  if (!digits) {
    hint.textContent = '';
    hint.className = 'field-helper';
    return;
  }
  if (digits.length < 8) {
    hint.textContent = `${digits.length} / 8 chiffres requis`;
    hint.className = 'field-helper error';
    return;
  }

  // Affiche immédiatement la dette impayée du PDV s'il y en a une
  const showPdvDebtBanner = () => {
    if (!debtAlertEl) return;
    const debt = state.pdvDebtIndex.get(digits);
    if (!debt || debt.reste_du <= 0) return;
    const isUrgent = debt.never_returned || debt.days_overdue >= 3;
    debtAlertEl.className = `inline-guard ${isUrgent ? 'guard-danger' : ''}`;
    const statusParts = [
      `Dette en cours : <strong>${formatF(debt.reste_du)}</strong>`,
      debt.days_overdue > 0 ? `Retard ${debt.days_overdue} j` : 'Depuis aujourd’hui',
      debt.never_returned ? 'Non retourné' : debt.last_retour_date ? `Dernier retour ${debt.last_retour_date}` : '',
    ].filter(Boolean);
    debtAlertEl.innerHTML =
      `<span>⚠ ${statusParts.join(' · ')}</span>` +
      (!isAgentSaisie() ? `<button type="button" id="openPdvDebtStmtBtn">Relevé</button>` : '');
    const stmtBtn = document.getElementById('openPdvDebtStmtBtn');
    if (stmtBtn) {
      stmtBtn.addEventListener('click', () => openPdvStatementModal(debt));
    }
  };

  // 1. Vérifie si c'est le numéro d'une Tête de pont
  const tdpMatch = findTdpByNumber(digits, state.tetesDePont);
  if (tdpMatch) {
    hint.textContent = `Numéro de Tête de pont (${tdpMatch.nom}), pas un PDV !`;
    hint.className = 'field-helper error';
    if (guardEl) {
      guardEl.className = 'inline-guard guard-danger';
      guardEl.innerHTML =
        `<span><strong>${esc(formatPdvNumber(digits))}</strong> est une Tête de pont.</span>` +
        `<button type="button" id="switchToTdpTransferBtn">Passer en Réception d'UV</button>`;
      document.getElementById('switchToTdpTransferBtn').addEventListener('click', () => {
        document.querySelector('[data-tile-key="appro_uv:banque"]')?.click();
        if (typeof window.__refreshCompteTdpOptions === 'function') {
          window.__refreshCompteTdpOptions({ preferredValue: `tdp:${tdpMatch.id}` });
        }
      });
    }
    return;
  }

  // 2. Recherche exacte dans l'annuaire PDV
  const found = state.pdvMap.get(digits);
  if (found && found.responsable) {
    hint.textContent = `Responsable : ${found.responsable}${found.telephone ? ` · ${found.telephone}` : ''}`;
    hint.className = 'field-helper';
    showPdvDebtBanner();
    return;
  }
  if (found) {
    hint.textContent = 'PDV connu (8 chiffres)';
    hint.className = 'field-helper';
    showPdvDebtBanner();
    return;
  }

  // 3. Détection typo 1 chiffre sur un PDV connu (ex: 78955442 vs 78955443)
  hint.textContent = 'Numéro valide (8 chiffres) — nouveau PDV';
  hint.className = 'field-helper muted';
  showPdvDebtBanner();
  const closePdv = findClosePdvMatch(digits, state.pdvs);
  if (closePdv && guardEl) {
    guardEl.className = 'inline-guard';
    guardEl.innerHTML =
      `<span>PDV inconnu. Vouliez-vous dire <strong>${esc(formatPdvNumber(closePdv.numero))}</strong>` +
      `${closePdv.responsable ? ` (${esc(closePdv.responsable)})` : ''} ?</span>` +
      `<button type="button" id="fixClosePdvBtn">Corriger</button>`;
    document.getElementById('fixClosePdvBtn').addEventListener('click', () => {
      pdvEl.value = formatPdvNumber(closePdv.numero);
      updatePdvLookupHint();
    });
  }
}

function resetOperationForm() {
  const form = document.getElementById('opForm');
  form.elements.id.value = '';
  const pdvEl = document.getElementById('pdvInput');
  pdvEl.value = '';
  pdvEl.classList.remove('input-invalid');
  document.getElementById('montantInput').classList.remove('input-invalid');
  const pdvGuard = document.getElementById('pdvGuardBar');
  if (pdvGuard) { pdvGuard.className = 'inline-guard hidden'; pdvGuard.innerHTML = ''; }
  const pdvDebt = document.getElementById('pdvDebtAlert');
  if (pdvDebt) { pdvDebt.className = 'inline-guard hidden'; pdvDebt.innerHTML = ''; }
  const thGuard = document.getElementById('thousandsGuard');
  if (thGuard) { thGuard.className = 'inline-guard hidden'; thGuard.innerHTML = ''; }
  document.getElementById('compteInput').value = '';
  const autoRecChk = document.getElementById('autoReceiveTdpCheck');
  if (autoRecChk) autoRecChk.checked = false;
  if (typeof window.__refreshCompteTdpOptions === 'function') {
    window.__refreshCompteTdpOptions();
  }
  document.getElementById('montantInput').value = '';
  form.elements.heure.value = '';
  form.elements.reference_op.value = '';
  form.elements.commentaire.value = '';
  document.getElementById('pdvLookupHint').textContent = '';
  document.getElementById('montantPreview').textContent = '';
  document.getElementById('extraDetails').open = false;
  document.getElementById('opSubmitBtn').textContent = 'Enregistrer';
  document.getElementById('editingBanner').classList.add('hidden');
}

/* ==================== Journal du jour ==================== */

function getJournalDateRange() {
  const from = document.getElementById('journalDateFrom')?.value || '';
  const to = document.getElementById('journalDateTo')?.value || '';
  if (!from && !to) return null;
  const f = from || to;
  const t = to || from;
  if (f === state.journee && t === state.journee) return null;
  return f <= t ? { from: f, to: t } : { from: t, to: f };
}

function renderJournal() {
  const range = getJournalDateRange();
  const hint = document.getElementById('journalRangeHint');
  if (!range) {
    state.journalRangeOps = null;
    if (hint) hint.textContent = `Journée du ${state.journee}`;
    renderJournalRows();
    return;
  }
  if (hint) hint.textContent = range.from === range.to ? `Journée du ${range.from}` : `Période du ${range.from} au ${range.to}`;
  getAllOperations().then((all) => {
    state.journalRangeOps = all
      .filter(
        (op) =>
          !op.deleted_at &&
          op.tete_de_pont_id === state.teteDePontId &&
          op.journee >= range.from &&
          op.journee <= range.to
      )
      .sort(
        (a, b) =>
          (a.journee || '').localeCompare(b.journee || '') ||
          (a.heure || '99:99').localeCompare(b.heure || '99:99')
      );
    renderJournalRows();
  });
}

function getJournalSourceOps() {
  return state.journalRangeOps || state.dayOperations || [];
}

function getSessionsById() {
  const map = new Map();
  for (const s of state.tdpSessions || []) map.set(s.id, s);
  for (const s of state.daySessions || []) map.set(s.id, s);
  return map;
}

/**
 * Bloque toute modification / suppression / annulation d'une opération
 * appartenant à une session fermée (le serveur applique la même règle).
 */
function ensureOpEditable(op) {
  if (!isOpLocked(op, getSessionsById())) return true;
  const ses = getSessionsById().get(op.session_id);
  showToast(
    `Opération verrouillée : ${ses ? ses.libelle : 'la session'} est fermée. ` +
      'Saisissez une opération de correction dans la session ouverte.',
    'error'
  );
  return false;
}

function renderJournalRows() {
  const filter = (document.getElementById('journalFilter').value || '').trim().toLowerCase();
  const timeFrom = document.getElementById('journalTimeFrom')?.value || '';
  const timeTo = document.getElementById('journalTimeTo')?.value || '';
  const multiDay = Boolean(state.journalRangeOps);
  const tbody = document.getElementById('journalBody');

  const allOps = getJournalSourceOps().filter((op) => {
    const h = (op.heure || '').slice(0, 5);
    if (timeFrom && (!h || h < timeFrom)) return false;
    if (timeTo && (!h || h > timeTo)) return false;
    return true;
  });
  const cPending = allOps.filter((op) => (op.statut || 'validee') === 'en_attente').length;
  const cValidated = allOps.filter((op) => (op.statut || 'validee') === 'validee').length;
  const cCancelled = allOps.filter((op) => (op.statut || 'validee') === 'annulee').length;

  const setTxt = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = String(val); };
  setTxt('jCountAll', allOps.length);
  setTxt('jCountPending', cPending);
  setTxt('jCountValidated', cValidated);
  setTxt('jCountCancelled', cCancelled);

  const rows = allOps.filter((op) => {
    const st = op.statut || 'validee';
    if (state.journalStatusFilter !== 'all' && st !== state.journalStatusFilter) return false;
    if (!filter) return true;
    const pdvInfo = op.pdv_numero ? state.pdvMap.get(op.pdv_numero) : null;
    const hay = [
      op.heure,
      getOpMeta(op.type_op).label,
      getReglementLabel(op.type_op, op.reglement),
      op.pdv_numero,
      pdvInfo ? pdvInfo.responsable : '',
      op.compte_libelle,
      op.reference_op,
      op.commentaire,
      String(op.montant),
    ]
      .join(' ')
      .toLowerCase();
    return hay.includes(filter);
  });

  document.getElementById('journalCount').textContent = String(rows.length);
  const jBadge = document.getElementById('journalNavBadge');
  if (jBadge) {
    jBadge.textContent = String(state.dayOperations.length);
    jBadge.classList.toggle('hidden', state.dayOperations.length === 0);
  }

  state.lastJournalRows = rows;

  if (rows.length === 0) {
    tbody.innerHTML =
      '<tr><td colspan="8" class="empty-cell">Aucune opération pour ces critères (date / heure / état).</td></tr>';
    return;
  }

  const sessionById = new Map((state.tdpSessions.length ? state.tdpSessions : state.daySessions).map((s) => [s.id, s]));

  tbody.innerHTML = rows
    .map((op) => {
      const meta = getOpMeta(op.type_op);
      const statutMeta = getOpStatutMeta(op.statut);
      const pdvInfo = op.pdv_numero ? state.pdvMap.get(op.pdv_numero) : null;
      const ses = op.session_id ? sessionById.get(op.session_id) : null;
      const sesLabel = ses ? `S${ses.numero}` : '—';
      const targetMain = op.pdv_numero ? formatPdvNumber(op.pdv_numero) : op.compte_libelle || '—';
      const targetSub = pdvInfo && pdvInfo.responsable ? pdvInfo.responsable : op.commentaire || '';
      const locked = isOpLocked(op, sessionById);
      const rejected = isRejectedOp(op);
      const canModifyRow =
        !isConsulter() && !locked && (!isAgentSaisie() || (op.statut || 'validee') === 'en_attente');
      const regBadgeClass =
        op.reglement === 'credit'
          ? 'badge-warn'
          : op.type_op === 'annulation_uv'
          ? 'badge-danger'
          : op.reglement === 'reglement_dette'
          ? 'badge-info'
          : 'badge-ok';

      const pendingDot =
        op._sync_status === 'pending'
          ? '<span class="pending-mark" title="En attente de synchronisation"></span>'
          : '';

      return `
        <tr>
          <td>${pendingDot}${multiDay ? `<strong>${esc(op.journee)}</strong><span class="cell-sub">${esc(op.heure || '—')}</span>` : esc(op.heure || '—')}</td>
          <td>
            ${
              rejected
                ? `<span class="badge badge-danger" title="${esc(op._sync_error || '')}">Refusée serveur</span>
                   <span class="cell-sub" style="color:var(--danger)">${esc(op._sync_error || '')}</span>`
                : `<span class="badge ${statutMeta.badgeClass}">${esc(statutMeta.label)}</span>`
            }
            ${ses ? `<span class="cell-sub">${esc(sesLabel)}${locked ? ' · fermée' : ''}</span>` : ''}
            ${op.validated_by_name && (op.statut || 'validee') !== 'en_attente' ? `<span class="cell-sub">${esc(op.validated_by_name)}</span>` : ''}
          </td>
          <td>
            <strong>${esc(meta.shortLabel)}</strong>
            ${op.commentaire && pdvInfo?.responsable ? `<span class="cell-sub">${esc(op.commentaire)}</span>` : ''}
          </td>
          <td>
            <strong>${esc(targetMain)}</strong>
            ${targetSub ? `<span class="cell-sub">${esc(targetSub)}</span>` : ''}
          </td>
          <td class="num"><strong>${formatF(op.montant)}</strong></td>
          <td><span class="badge ${regBadgeClass}">${esc(getReglementLabel(op.type_op, op.reglement))}</span></td>
          <td><code>${esc(op.reference_op || '—')}</code></td>
          <td class="cell-actions no-print">
            ${
              canModifyRow
                ? `<button type="button" class="btn-link" data-edit-op="${esc(op.id)}">Modifier</button>
                   <button type="button" class="btn-link danger" data-del-op="${esc(op.id)}">Suppr.</button>`
                : isConsulter()
                ? '<span class="cell-sub">Lecture</span>'
                : locked
                ? '<span class="cell-sub" title="Session fermée : corrigez par une nouvelle opération dans la session ouverte">Verrouillée (session fermée)</span>'
                : '<span class="cell-sub">Verrouillée</span>'
            }
            ${
              canValidate()
                ? `<button type="button" class="btn-link" data-claim-op="${esc(op.id)}">Réclamer</button>`
                : ''
            }
          </td>
        </tr>`;
    })
    .join('');

  tbody.querySelectorAll('[data-edit-op]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const op = getJournalSourceOps().find((x) => x.id === btn.dataset.editOp);
      if (op && ensureOpEditable(op)) window.__fillOpForm(op, true);
    });
  });

  tbody.querySelectorAll('[data-del-op]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const op = getJournalSourceOps().find((x) => x.id === btn.dataset.delOp);
      if (!op || !ensureOpEditable(op)) return;
      if (!confirm(`Supprimer cette opération de ${formatF(op.montant)} ?`)) return;
      await deleteOperationLocal(op.id);
      await refreshCurrentDay();
      if (!state.offlineMode) scheduleSync(300);
      else refreshPendingBadge();
      showToast('Opération supprimée.');
    });
  });

  tbody.querySelectorAll('[data-claim-op]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const op = getJournalSourceOps().find((x) => x.id === btn.dataset.claimOp);
      if (!op) return;
      const pdvInfo = op.pdv_numero ? state.pdvMap.get(op.pdv_numero) : null;
      openReclamationPrefilled({
        operation_id: op.id,
        pdv_numero: op.pdv_numero || '',
        contact_nom: pdvInfo?.responsable || op.created_by_name || '',
        categorie: 'retour_non_confirme',
        montant_declare: op.montant,
        montant_operateur: 0,
        reference_op: op.reference_op || '',
        description: `${getOpMeta(op.type_op).shortLabel} (${op.heure || '—'}) · ${op.commentaire || 'À vérifier'}`,
      });
    });
  });
}

document.getElementById('journalFilter').addEventListener('input', renderJournalRows);
['journalTimeFrom', 'journalTimeTo'].forEach((id) =>
  document.getElementById(id).addEventListener('change', renderJournalRows)
);
['journalDateFrom', 'journalDateTo'].forEach((id) =>
  document.getElementById(id).addEventListener('change', renderJournal)
);
document.getElementById('journalResetDtBtn').addEventListener('click', () => {
  ['journalDateFrom', 'journalDateTo', 'journalTimeFrom', 'journalTimeTo'].forEach((id) => {
    document.getElementById(id).value = '';
  });
  renderJournal();
});
document.getElementById('exportJournalCsvBtn').addEventListener('click', exportJournalCsv);
document.getElementById('journalRefreshBtn').addEventListener('click', async () => {
  if (!state.offlineMode) await syncNow({ silent: false });
  await refreshCurrentDay();
  showToast('Journal actualisé.');
});
document.getElementById('journalStatusTabs').querySelectorAll('[data-journal-status]').forEach((btn) => {
  btn.addEventListener('click', () => {
    state.journalStatusFilter = btn.dataset.journalStatus;
    document
      .getElementById('journalStatusTabs')
      .querySelectorAll('[data-journal-status]')
      .forEach((b) => b.classList.toggle('active', b === btn));
    renderJournal();
  });
});

function exportJournalCsv() {
  const rows = state.lastJournalRows || state.dayOperations || [];
  if (rows.length === 0) {
    showToast('Aucune opération dans le journal à exporter.', 'error');
    return;
  }
  const lines = [
    ['Journee', 'Heure', 'Statut', 'Operation', 'Reglement', 'PDV / Compte', 'Montant', 'Reference', 'Commentaire'].join(';'),
    ...rows.map((op) => {
      const target = op.pdv_numero ? formatPdvNumber(op.pdv_numero) : op.compte_libelle || '';
      return [
        op.journee,
        op.heure || '',
        op.statut || 'validee',
        `"${getOpMeta(op.type_op).shortLabel.replace(/"/g, '""')}"`,
        `"${getReglementLabel(op.type_op, op.reglement).replace(/"/g, '""')}"`,
        `"${String(target).replace(/"/g, '""')}"`,
        op.montant,
        `"${String(op.reference_op || '').replace(/"/g, '""')}"`,
        `"${String(op.commentaire || '').replace(/"/g, '""')}"`,
      ].join(';');
    }),
  ];
  const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `journal_${state.journee}.csv`;
  a.click();
  URL.revokeObjectURL(url);
}

/* ==================== Sessions (Ouverture, Fermeture, Écarts & Impression) ==================== */

function formatIsoTimeShort(iso) {
  if (!iso) return '—';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return String(iso).slice(11, 16) || '—';
  return d.toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
}

function openNewSessionModal() {
  if (isConsulter() || isAgentSaisie()) return;
  if (state.activeSession) {
    showToast('La session du jour est déjà ouverte.', 'error');
    return;
  }
  if (state.daySessions.length > 0) {
    showToast(
      `Une seule session par jour : la journée du ${state.journee} est déjà clôturée. Rendez-vous au jour suivant.`,
      'error'
    );
    return;
  }

  const dialog = document.getElementById('openSessionModal');
  const form = document.getElementById('openSessionForm');
  const errEl = document.getElementById('openSessionModalErr');
  const libInput = document.getElementById('openSessionLibelle');
  const openEspEl = document.getElementById('openSessionEsp');
  const openUvEl = document.getElementById('openSessionUv');
  const prefillNote = document.getElementById('openSessionPrefillNote');

  form.reset();
  errEl.classList.add('hidden');
  errEl.textContent = '';

  const nextNum =
    state.daySessions.reduce((mx, s) => Math.max(mx, Number(s.numero) || 0), 0) + 1;
  libInput.value = nextNum === 1 ? `Session du ${state.journee}` : `Session #${nextNum}`;

  const lastClosed = findPreviousClosedSession();
  if (lastClosed) {
    if (lastClosed.solde_ferm_especes !== null) {
      openEspEl.value = formatNumberSpaced(lastClosed.solde_ferm_especes);
    }
    if (lastClosed.solde_ferm_uv !== null) {
      openUvEl.value = formatNumberSpaced(lastClosed.solde_ferm_uv);
    }
    prefillNote.textContent = `Pré-rempli depuis la fermeture de ${lastClosed.libelle} (${lastClosed.journee}).`;
  } else {
    prefillNote.textContent = '';
  }

  updateOpenSessionReportPreview();
  dialog.showModal();
  openEspEl.focus();
}

/**
 * Dernière session fermée de la tête de pont, antérieure à la nouvelle session.
 */
function findPreviousClosedSession() {
  return (
    (state.tdpSessions || []).find(
      (s) => s.statut === 'fermee' && s._sync_status !== 'rejected' && (s.journee || '') <= state.journee
    ) || null
  );
}

/**
 * Affiche l'écart de report (ouverture saisie − fermeture comptée précédente)
 * et rend le motif obligatoire dès qu'il y a un écart.
 */
function updateOpenSessionReportPreview() {
  const prev = findPreviousClosedSession();
  const box = document.getElementById('openSessionReportBox');
  const espEl = document.getElementById('openSessionReportEsp');
  const uvEl = document.getElementById('openSessionReportUv');
  const motifEl = document.getElementById('openSessionMotifReport');
  const gap = computeReportGap(
    prev,
    parseMontant(document.getElementById('openSessionEsp').value),
    parseMontant(document.getElementById('openSessionUv').value)
  );
  const hasGap = (gap.esp !== null && gap.esp !== 0) || (gap.uv !== null && gap.uv !== 0);

  const line = (label, diff, ref) =>
    diff === null
      ? ''
      : diff === 0
      ? `${label} : aucun écart`
      : `${label} : ${formatF(diff, { signed: true })} (fermeture précédente comptée : ${formatF(ref)})`;

  if (box) box.classList.toggle('hidden', !hasGap);
  if (espEl) {
    espEl.textContent = line('Espèces', gap.esp, gap.refEsp);
    espEl.className = `field-helper ${gap.esp ? 'error' : ''}`;
  }
  if (uvEl) {
    uvEl.textContent = line('UV', gap.uv, gap.refUv);
    uvEl.className = `field-helper ${gap.uv ? 'error' : ''}`;
  }
  if (motifEl) motifEl.required = hasGap;

  return { prev, gap, hasGap };
}

function countPendingOpsOfDay() {
  return state.dayOperations.filter(
    (op) => !op.deleted_at && !isRejectedOp(op) && (op.statut || 'validee') === 'en_attente'
  ).length;
}

function openCloseSessionModal() {
  if (isConsulter() || isAgentSaisie()) return;
  if (!state.activeSession) {
    showToast('Aucune session ouverte à fermer.', 'error');
    return;
  }
  if (countPendingOpsOfDay() > 0) {
    showToast(
      `Impossible de clôturer : ${countPendingOpsOfDay()} opération(s) en attente. Validez-les ou annulez-les d'abord (onglet Opérations).`,
      'error'
    );
    return;
  }

  const dialog = document.getElementById('closeSessionModal');
  const form = document.getElementById('closeSessionForm');
  const errEl = document.getElementById('closeSessionModalErr');

  form.reset();
  errEl.classList.add('hidden');
  errEl.textContent = '';

  const sum = computeSessionSummary(state.activeSession, state.dayOperations);
  document.getElementById('closeModalSessionTitle').textContent = state.activeSession.libelle;
  document.getElementById('closeModalTheoEsp').textContent = formatF(sum.caisseTheorique);
  document.getElementById('closeModalTheoUv').textContent = formatF(sum.stockUvTheorique);
  document.getElementById('closeModalOpsCount').textContent = String(sum.opsCount);
  updateCloseSessionEcartPreview();

  dialog.showModal();
  document.getElementById('closeSessionEsp').focus();
}

function initSessionsControls() {
  const openDialog = document.getElementById('openSessionModal');
  const closeDialog = document.getElementById('closeSessionModal');
  const openForm = document.getElementById('openSessionForm');
  const closeForm = document.getElementById('closeSessionForm');
  const openEsp = document.getElementById('openSessionEsp');
  const openUv = document.getElementById('openSessionUv');
  const closeEsp = document.getElementById('closeSessionEsp');
  const closeUv = document.getElementById('closeSessionUv');
  const openErr = document.getElementById('openSessionModalErr');
  const closeErr = document.getElementById('closeSessionModalErr');

  document.getElementById('openNewSessionModalBtn').addEventListener('click', openNewSessionModal);
  document.getElementById('openCloseSessionModalBtn').addEventListener('click', openCloseSessionModal);
  document.getElementById('bannerCloseSessionBtn').addEventListener('click', openCloseSessionModal);

  const hideOpenDialog = () => openDialog.close();
  const hideCloseDialog = () => closeDialog.close();
  document.getElementById('closeOpenSessionModalBtn').addEventListener('click', hideOpenDialog);
  document.getElementById('cancelOpenSessionModalBtn').addEventListener('click', hideOpenDialog);
  openDialog.addEventListener('click', (e) => {
    if (e.target === openDialog) hideOpenDialog();
  });

  document.getElementById('closeCloseSessionModalBtn').addEventListener('click', hideCloseDialog);
  document.getElementById('cancelCloseSessionModalBtn').addEventListener('click', hideCloseDialog);
  closeDialog.addEventListener('click', (e) => {
    if (e.target === closeDialog) hideCloseDialog();
  });

  const formatNumericInput = (el) => {
    const digits = el.value.replace(/[^\d]/g, '');
    el.value = digits === '' ? '' : formatNumberSpaced(parseInt(digits, 10));
  };

  [openEsp, openUv].forEach((el) =>
    el.addEventListener('input', () => {
      formatNumericInput(el);
      openErr.classList.add('hidden');
      updateOpenSessionReportPreview();
    })
  );
  [closeEsp, closeUv].forEach((el) =>
    el.addEventListener('input', () => {
      formatNumericInput(el);
      closeErr.classList.add('hidden');
      updateCloseSessionEcartPreview();
    })
  );

  document.getElementById('sessionsScopeSelect').addEventListener('change', renderSessionsTable);

  document.getElementById('printSessionsTableBtn').addEventListener('click', () => {
    const tdp = state.tetesDePont.find((t) => t.id === state.teteDePontId);
    const scope = document.getElementById('sessionsScopeSelect').value;
    document.getElementById('printMeta').textContent =
      `Registre des sessions · Tête de pont : ${tdp ? `${tdp.nom} (${tdp.code})` : state.teteDePontId}` +
      (scope === 'day' ? ` · Journée : ${state.journee}` : ' · Historique complet') +
      ` · Imprimé le ${new Date().toLocaleString('fr-FR')}`;
    document.body.classList.add('printing-sessions-table');
    window.print();
  });

  document.getElementById('printActiveSessionBtn').addEventListener('click', () => {
    if (state.activeSession) {
      printSingleSession(state.activeSession);
    }
  });

  window.addEventListener('afterprint', () => {
    document.body.classList.remove('printing-session-sheet', 'printing-sessions-table', 'printing-bilan');
  });

  openForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    openErr.classList.add('hidden');
    if (state.activeSession) {
      openErr.textContent = 'La session du jour est déjà ouverte.';
      openErr.classList.remove('hidden');
      return;
    }
    if (state.daySessions.length > 0) {
      openErr.textContent = 'Une seule session par jour : cette journée a déjà une session.';
      openErr.classList.remove('hidden');
      return;
    }

    const ouvEsp = parseMontant(openEsp.value);
    const ouvUv = parseMontant(openUv.value);
    if (ouvEsp === null || ouvEsp < 0 || ouvUv === null || ouvUv < 0) {
      openErr.textContent = "Veuillez saisir des soldes d'ouverture valides (0 ou plus).";
      openErr.classList.remove('hidden');
      return;
    }

    const report = updateOpenSessionReportPreview();
    const motifReport = (openForm.elements.motif_report?.value || '').trim();
    if (report.hasGap && motifReport.length < 3) {
      openErr.textContent =
        "Le solde d'ouverture ne correspond pas à la fermeture précédente. Indiquez le motif de l'écart de report.";
      openErr.classList.remove('hidden');
      document.getElementById('openSessionMotifReport')?.focus();
      return;
    }

    const nextNum =
      state.daySessions.reduce((mx, s) => Math.max(mx, Number(s.numero) || 0), 0) + 1;
    const libelle =
      openForm.elements.libelle.value.trim() || `Session du ${state.journee}`;

    await saveSessionLocal({
      previous_session_id: report.prev ? report.prev.id : null,
      report_ref_especes: report.gap.refEsp,
      report_ref_uv: report.gap.refUv,
      ecart_report_especes: report.gap.esp,
      ecart_report_uv: report.gap.uv,
      motif_report: report.hasGap ? motifReport : '',
      journee: state.journee,
      tete_de_pont_id: state.teteDePontId,
      numero: nextNum,
      libelle,
      statut: 'ouverte',
      opened_at: new Date().toISOString(),
      opened_by_name: state.user?.nom || state.user?.username || '',
      solde_ouv_especes: ouvEsp,
      solde_ouv_uv: ouvUv,
    });

    // Synchronise aussi les soldes d'ouverture dans l'arrêté de caisse s'ils sont vides
    const needFond = state.cloture?.fond_caisse === null || state.cloture?.fond_caisse === undefined;
    const needUv = state.cloture?.stock_uv_debut === null || state.cloture?.stock_uv_debut === undefined;
    if (needFond || needUv) {
      await saveClotureLocal(state.journee, state.teteDePontId, {
        ...(needFond ? { fond_caisse: ouvEsp } : {}),
        ...(needUv ? { stock_uv_debut: ouvUv } : {}),
      });
    }

    openForm.reset();
    openDialog.close();
    await refreshCurrentDay();
    if (!state.offlineMode) scheduleSync(300);
    else refreshPendingBadge();

    showToast(`${libelle} ouverte. Vous pouvez saisir vos opérations.`);
  });

  closeForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    closeErr.classList.add('hidden');
    if (!state.activeSession) return;

    const fermEsp = parseMontant(closeEsp.value);
    const fermUv = parseMontant(closeUv.value);
    if (fermEsp === null || fermEsp < 0 || fermUv === null || fermUv < 0) {
      closeErr.textContent = 'Veuillez saisir les soldes de fermeture espèces et UV.';
      closeErr.classList.remove('hidden');
      return;
    }

    if (countPendingOpsOfDay() > 0) {
      closeErr.textContent = `${countPendingOpsOfDay()} opération(s) encore en attente : validez-les ou annulez-les avant de clôturer.`;
      closeErr.classList.remove('hidden');
      return;
    }

    const sum = computeSessionSummary(state.activeSession, state.dayOperations);
    const ecartEsp = fermEsp - sum.caisseTheorique;
    const ecartUv = fermUv - sum.stockUvTheorique;

    if (
      !confirm(
        `Clôturer définitivement la journée du ${state.activeSession.journee} ?\n\n` +
          `• Espèces comptées : ${formatF(fermEsp)} (écart ${formatF(ecartEsp, { signed: true })})\n` +
          `• UV : ${formatF(fermUv)} (écart ${formatF(ecartUv, { signed: true })})\n\n` +
          'Une seule session par jour : aucune saisie ni correction ne sera plus possible sur cette journée.'
      )
    ) {
      return;
    }

    const closed = await saveSessionLocal({
      ...state.activeSession,
      statut: 'fermee',
      closed_at: new Date().toISOString(),
      closed_by_name: state.user?.nom || state.user?.username || '',
      solde_ferm_especes: fermEsp,
      solde_ferm_uv: fermUv,
      theorique_especes: sum.caisseTheorique,
      theorique_uv: sum.stockUvTheorique,
      ecart_especes: ecartEsp,
      ecart_uv: ecartUv,
      note: closeForm.elements.note.value.trim(),
    });

    // Met à jour les soldes de fermeture de la journée dans Arrêté de caisse
    await saveClotureLocal(state.journee, state.teteDePontId, {
      especes_fermeture: fermEsp,
      uv_fermeture: fermUv,
    });

    closeForm.reset();
    closeDialog.close();
    await refreshCurrentDay();
    if (!state.offlineMode) scheduleSync(300);
    else refreshPendingBadge();

    showToast(`${closed.libelle} fermée avec succès.`);
  });
}

function updateCloseSessionEcartPreview() {
  if (!state.activeSession) return;
  const sum = computeSessionSummary(state.activeSession, state.dayOperations);
  const fermEsp = parseMontant(document.getElementById('closeSessionEsp').value);
  const fermUv = parseMontant(document.getElementById('closeSessionUv').value);

  const elEsp = document.getElementById('closeSessionEcartEsp');
  const elUv = document.getElementById('closeSessionEcartUv');

  if (fermEsp !== null) {
    const diff = fermEsp - sum.caisseTheorique;
    elEsp.textContent = diff === 0 ? 'Écart : 0 F (OK)' : `Écart : ${formatF(diff, { signed: true })}`;
    elEsp.className = `field-helper ${diff === 0 ? '' : 'error'}`;
  } else {
    elEsp.textContent = `Théorique : ${formatF(sum.caisseTheorique)}`;
    elEsp.className = 'field-helper muted';
  }

  if (fermUv !== null) {
    const diff = fermUv - sum.stockUvTheorique;
    elUv.textContent = diff === 0 ? 'Écart : 0 F (OK)' : `Écart : ${formatF(diff, { signed: true })}`;
    elUv.className = `field-helper ${diff === 0 ? '' : 'error'}`;
  } else {
    elUv.textContent = `Théorique : ${formatF(sum.stockUvTheorique)}`;
    elUv.className = 'field-helper muted';
  }
}

function renderSessionsUI() {
  const banner = document.getElementById('activeSessionBanner');
  const newBtn = document.getElementById('openNewSessionModalBtn');
  const closeHeaderBtn = document.getElementById('openCloseSessionModalBtn');
  const bannerCloseBtn = document.getElementById('bannerCloseSessionBtn');
  if (!banner) return;

  const readOnly = isConsulter() || isAgentSaisie();
  const hasActive = Boolean(state.activeSession);

  // Une seule session par jour : le bouton disparaît dès qu'une session existe pour la journée.
  if (newBtn) newBtn.classList.toggle('hidden', readOnly || hasActive || state.daySessions.length > 0);
  if (closeHeaderBtn) closeHeaderBtn.classList.toggle('hidden', readOnly || !hasActive);
  if (bannerCloseBtn) bannerCloseBtn.classList.toggle('hidden', readOnly);

  if (hasActive) {
    banner.classList.remove('hidden');
    const sum = computeSessionSummary(state.activeSession, state.dayOperations);
    document.getElementById('activeSessionTitle').textContent = state.activeSession.libelle;
    document.getElementById('activeSessionMeta').textContent =
      `Ouverte à ${formatIsoTimeShort(state.activeSession.opened_at)}` +
      (state.activeSession.opened_by_name ? ` par ${state.activeSession.opened_by_name}` : '');
    document.getElementById('activeSessionTheoEsp').textContent = formatF(sum.caisseTheorique);
    document.getElementById('activeSessionTheoUv').textContent = formatF(sum.stockUvTheorique);
    document.getElementById('activeSessionOpsCount').textContent = String(sum.opsCount);
    updateCloseSessionEcartPreview();
  } else {
    banner.classList.add('hidden');
  }

  renderSessionsTable();
}

async function renderSessionsTable() {
  const tbody = document.getElementById('sessionsTableBody');
  const scope = document.getElementById('sessionsScopeSelect').value;
  const list = scope === 'all' ? state.tdpSessions : state.daySessions;

  if (list.length === 0) {
    tbody.innerHTML =
      '<tr><td colspan="8" class="empty-cell">Aucune session enregistrée pour cette sélection.</td></tr>';
    return;
  }

  const allOps = scope === 'all' ? await getAllOperations() : state.dayOperations;

  tbody.innerHTML = list
    .map((s) => {
      const isOpen = s.statut === 'ouverte';
      const sum = computeSessionSummary(s, allOps);
      const theoEsp = isOpen ? sum.caisseTheorique : s.theorique_especes ?? sum.caisseTheorique;
      const theoUv = isOpen ? sum.stockUvTheorique : s.theorique_uv ?? sum.stockUvTheorique;
      const ecartEsp = isOpen ? null : s.ecart_especes ?? (s.solde_ferm_especes !== null ? s.solde_ferm_especes - theoEsp : null);
      const ecartUv = isOpen ? null : s.ecart_uv ?? (s.solde_ferm_uv !== null ? s.solde_ferm_uv - theoUv : null);

      const fmtEcart = (val) => {
        if (val === null || val === undefined) return '<span class="cell-sub">—</span>';
        const color = val === 0 ? 'var(--ok)' : 'var(--danger)';
        const text = val === 0 ? '0 F' : formatF(val, { signed: true });
        return `<strong style="color:${color}">${text}</strong>`;
      };

      const fmtReport = (val, motif) => {
        if (val === null || val === undefined || Number(val) === 0) return '';
        return `<span class="cell-sub" style="color:var(--danger)" title="${esc(motif || 'Sans motif')}">Report ${formatF(val, { signed: true })}${motif ? '' : ' · sans motif'}</span>`;
      };

      const horaire = `${formatIsoTimeShort(s.opened_at)} → ${isOpen ? 'en cours' : formatIsoTimeShort(s.closed_at)}`;
      const pendingDot =
        s._sync_status === 'pending'
          ? '<span class="pending-mark" title="En attente de synchronisation"></span>'
          : '';

      return `
        <tr>
          <td>
            ${pendingDot}<strong>${esc(s.libelle)}</strong>
            <span class="badge ${isOpen ? 'badge-ok' : 'badge-muted'}" style="margin-left:5px">${isOpen ? 'Ouverte' : 'Fermée'}</span>
            <span class="cell-sub">${esc(s.journee)} · ${esc(horaire)}${s.opened_by_name ? ` · ${esc(s.opened_by_name)}` : ''}</span>
          </td>
          <td class="num">${formatF(s.solde_ouv_especes)}${fmtReport(s.ecart_report_especes, s.motif_report)}</td>
          <td class="num">${formatF(s.solde_ouv_uv)}${fmtReport(s.ecart_report_uv, s.motif_report)}</td>
          <td class="num">
            ${s.solde_ferm_especes !== null ? `<strong>${formatF(s.solde_ferm_especes)}</strong>` : '—'}
            <span class="cell-sub">Théo. ${formatF(theoEsp)}</span>
          </td>
          <td class="num">
            ${s.solde_ferm_uv !== null ? `<strong>${formatF(s.solde_ferm_uv)}</strong>` : '—'}
            <span class="cell-sub">Théo. ${formatF(theoUv)}</span>
          </td>
          <td class="num">${fmtEcart(ecartEsp)}</td>
          <td class="num">${fmtEcart(ecartUv)}</td>
          <td class="cell-actions no-print">
            ${
              isOpen && !isConsulter() && !isAgentSaisie()
                ? `<button type="button" class="btn btn-sm btn-danger" data-close-session="${esc(s.id)}">Fermer</button>`
                : ''
            }
            <button type="button" class="btn-link" data-print-session="${esc(s.id)}">Imprimer</button>
          </td>
        </tr>`;
    })
    .join('');

  tbody.querySelectorAll('[data-close-session]').forEach((btn) => {
    btn.addEventListener('click', () => {
      openCloseSessionModal();
    });
  });

  tbody.querySelectorAll('[data-print-session]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const ses = list.find((x) => x.id === btn.dataset.printSession);
      if (ses) printSingleSession(ses);
    });
  });
}

async function printSingleSession(session) {
  const allOps = await getAllOperations();
  const sum = computeSessionSummary(session, allOps);
  const tdp = state.tetesDePont.find((t) => t.id === session.tete_de_pont_id);
  const isOpen = session.statut === 'ouverte';
  const theoEsp = isOpen ? sum.caisseTheorique : session.theorique_especes ?? sum.caisseTheorique;
  const theoUv = isOpen ? sum.stockUvTheorique : session.theorique_uv ?? sum.stockUvTheorique;
  const ecartEsp = isOpen
    ? null
    : session.ecart_especes ?? (session.solde_ferm_especes !== null ? session.solde_ferm_especes - theoEsp : null);
  const ecartUv = isOpen
    ? null
    : session.ecart_uv ?? (session.solde_ferm_uv !== null ? session.solde_ferm_uv - theoUv : null);

  const opsRowsHtml =
    sum.ops.length === 0
      ? '<tr><td colspan="6" style="text-align:center;color:#666;padding:12px">Aucune opération dans cette session.</td></tr>'
      : sum.ops
          .map((op) => {
            const pdvInfo = op.pdv_numero ? state.pdvMap.get(op.pdv_numero) : null;
            const target = op.pdv_numero
              ? `${formatPdvNumber(op.pdv_numero)}${pdvInfo?.responsable ? ` (${pdvInfo.responsable})` : ''}`
              : op.compte_libelle || '—';
            return `
              <tr>
                <td>${esc(op.heure || '—')}</td>
                <td>${esc(getOpMeta(op.type_op).shortLabel)}</td>
                <td>${esc(target)}</td>
                <td class="num">${formatF(op.montant)}</td>
                <td>${esc(getReglementLabel(op.type_op, op.reglement))}</td>
                <td>${esc(op.reference_op || '—')}</td>
              </tr>`;
          })
          .join('');

  const sheet = document.getElementById('sessionPrintSheet');
  sheet.innerHTML = `
    <div class="sps-header">
      <div>
        <h1>Fiche de session de caisse — ${esc(session.libelle)}</h1>
        <div class="sps-meta">
          Tête de pont : <strong>${esc(tdp ? `${tdp.nom} (${tdp.code})` : session.tete_de_pont_id)}</strong>
          · Journée : <strong>${esc(session.journee)}</strong>
          · Statut : <strong>${isOpen ? 'OUVERTE (état provisoire)' : 'FERMÉE'}</strong>
        </div>
        <div class="sps-meta">
          Ouverture : ${esc(formatIsoTimeShort(session.opened_at))}${session.opened_by_name ? ` (${esc(session.opened_by_name)})` : ''}
          · Fermeture : ${isOpen ? 'En cours' : esc(formatIsoTimeShort(session.closed_at))}${!isOpen && session.closed_by_name ? ` (${esc(session.closed_by_name)})` : ''}
        </div>
      </div>
      <div class="sps-meta" style="text-align:right">
        Imprimé le<br>${esc(new Date().toLocaleString('fr-FR'))}
      </div>
    </div>

    <div class="sps-grid">
      <div class="sps-box">
        <h3>Caisse Espèces</h3>
        <div class="sps-row"><span>Solde d'ouverture espèces</span><span>${formatF(session.solde_ouv_especes)}</span></div>
        <div class="sps-row"><span>Entrées espèces</span><span>+${formatF(sum.entreesEspeces)}</span></div>
        <div class="sps-row"><span>Sorties espèces</span><span>−${formatF(sum.sortiesEspeces)}</span></div>
        <div class="sps-row"><span>Solde théorique</span><span>${formatF(theoEsp)}</span></div>
        <div class="sps-row"><span>Solde de fermeture compté</span><span>${session.solde_ferm_especes !== null ? formatF(session.solde_ferm_especes) : '—'}</span></div>
        <div class="sps-row"><span>Écart espèces</span><span>${ecartEsp !== null ? (ecartEsp === 0 ? '0 F (OK)' : formatF(ecartEsp, { signed: true })) : '—'}</span></div>
      </div>

      <div class="sps-box">
        <h3>Stock UV</h3>
        <div class="sps-row"><span>Solde d'ouverture UV</span><span>${formatF(session.solde_ouv_uv)}</span></div>
        <div class="sps-row"><span>Entrées UV</span><span>+${formatF(sum.uvEntrees)}</span></div>
        <div class="sps-row"><span>Sorties UV</span><span>−${formatF(sum.uvSorties)}</span></div>
        <div class="sps-row"><span>Solde UV théorique</span><span>${formatF(theoUv)}</span></div>
        <div class="sps-row"><span>Solde UV fermeture (opérateur)</span><span>${session.solde_ferm_uv !== null ? formatF(session.solde_ferm_uv) : '—'}</span></div>
        <div class="sps-row"><span>Écart UV</span><span>${ecartUv !== null ? (ecartUv === 0 ? '0 F (OK)' : formatF(ecartUv, { signed: true })) : '—'}</span></div>
      </div>
    </div>

    ${
      (session.ecart_report_especes || session.ecart_report_uv)
        ? `<p style="font-size:12px;margin:0 0 12px"><strong>Écart de report à l'ouverture :</strong>
             Espèces ${formatF(session.ecart_report_especes || 0, { signed: true })}
             (fermeture précédente ${formatF(session.report_ref_especes || 0)})
             · UV ${formatF(session.ecart_report_uv || 0, { signed: true })}
             (fermeture précédente ${formatF(session.report_ref_uv || 0)})
             — Motif : ${esc(session.motif_report || 'NON RENSEIGNÉ')}</p>`
        : ''
    }
    ${session.note ? `<p style="font-size:12px;margin:0 0 12px"><strong>Observation :</strong> ${esc(session.note)}</p>` : ''}

    <h3 style="font-size:13px;margin:10px 0 6px">Opérations de la session (${sum.opsCount})</h3>
    <table style="border:1px solid #cbd5e1">
      <thead>
        <tr>
          <th>Heure</th>
          <th>Opération</th>
          <th>PDV / compte</th>
          <th class="num">Montant</th>
          <th>Règlement</th>
          <th>Réf.</th>
        </tr>
      </thead>
      <tbody>${opsRowsHtml}</tbody>
    </table>

    <div class="sps-signatures">
      <div class="sps-sig-box">Signature Caissier (${esc(session.closed_by_name || session.opened_by_name || '')})</div>
      <div class="sps-sig-box">Visa Superviseur / Contrôle</div>
    </div>
  `;

  document.body.classList.add('printing-session-sheet');
  window.print();
}

/* ==================== Validation (Tête de pont — Optimisé Tablette) ==================== */

function initValidationControls() {
  document.getElementById('valRefreshBtn').addEventListener('click', async () => {
    if (!state.offlineMode) {
      await syncNow({ silent: false });
    }
    await refreshCurrentDay();
    showToast('Liste actualisée.');
  });

  document.getElementById('valGoSessionsBtn').addEventListener('click', () => {
    switchMainTab('sessions');
    openNewSessionModal();
  });

  document.getElementById('valFilterTabs').querySelectorAll('[data-val-filter]').forEach((btn) => {
    btn.addEventListener('click', () => {
      state.valFilter = btn.dataset.valFilter;
      document
        .getElementById('valFilterTabs')
        .querySelectorAll('[data-val-filter]')
        .forEach((b) => b.classList.toggle('active', b === btn));
      renderValidationTab();
    });
  });

  // Modale de motif d'annulation
  const cancelDialog = document.getElementById('cancelOpModal');
  const cancelForm = document.getElementById('cancelOpForm');
  const motifInput = document.getElementById('cancelMotifInput');
  const motifErr = document.getElementById('cancelModalError');
  const presetBtns = document.querySelectorAll('#cancelMotifPresets [data-motif]');

  const closeCancelModal = () => {
    cancelDialog.close();
    cancelForm.reset();
    motifErr.classList.add('hidden');
    presetBtns.forEach((b) => b.classList.remove('active'));
  };

  document.getElementById('closeCancelModalBtn').addEventListener('click', closeCancelModal);
  document.getElementById('cancelModalBackBtn').addEventListener('click', closeCancelModal);
  cancelDialog.addEventListener('click', (e) => {
    if (e.target === cancelDialog) closeCancelModal();
  });

  presetBtns.forEach((btn) => {
    btn.addEventListener('click', () => {
      motifInput.value = btn.dataset.motif || '';
      motifErr.classList.add('hidden');
      presetBtns.forEach((b) => b.classList.toggle('active', b === btn));
      motifInput.focus();
    });
  });

  motifInput.addEventListener('input', () => {
    motifErr.classList.add('hidden');
    const cur = motifInput.value.trim();
    presetBtns.forEach((b) => b.classList.toggle('active', b.dataset.motif === cur));
  });

  cancelForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const opId = cancelForm.elements.op_id.value.trim();
    const motif = motifInput.value.trim();
    if (!motif) {
      motifErr.textContent = "Veuillez choisir ou saisir un motif d'annulation.";
      motifErr.classList.remove('hidden');
      motifInput.focus();
      return;
    }
    closeCancelModal();
    await applyValidationDecision(opId, 'annulee', motif);
  });
}

function openCancelMotifModal(op) {
  const cancelDialog = document.getElementById('cancelOpModal');
  const cancelForm = document.getElementById('cancelOpForm');
  const summaryEl = document.getElementById('cancelOpSummary');
  const motifInput = document.getElementById('cancelMotifInput');
  const motifErr = document.getElementById('cancelModalError');

  cancelForm.elements.op_id.value = op.id;
  motifInput.value = '';
  motifErr.classList.add('hidden');
  document.querySelectorAll('#cancelMotifPresets [data-motif]').forEach((b) => b.classList.remove('active'));

  const target = op.pdv_numero ? `PDV ${formatPdvNumber(op.pdv_numero)}` : op.compte_libelle || '—';
  summaryEl.textContent = `${getOpMeta(op.type_op).shortLabel} · ${target} · ${formatF(op.montant)}`;
  cancelDialog.showModal();
  motifInput.focus();
}

function renderValidationTab() {
  const pendingOps = state.dayOperations.filter((op) => (op.statut || 'validee') === 'en_attente');
  const validatedOps = state.dayOperations.filter((op) => (op.statut || 'validee') === 'validee');
  const cancelledOps = state.dayOperations.filter((op) => (op.statut || 'validee') === 'annulee');

  const navBadge = document.getElementById('pendingNavBadge');
  if (navBadge) {
    navBadge.textContent = String(pendingOps.length);
    navBadge.classList.toggle('hidden', pendingOps.length === 0);
  }

  document.getElementById('valCountPending').textContent = String(pendingOps.length);
  document.getElementById('valCountValidated').textContent = String(validatedOps.length);
  document.getElementById('valCountCancelled').textContent = String(cancelledOps.length);

  const pendingSum = pendingOps.reduce((acc, op) => acc + (Number(op.montant) || 0), 0);
  document.getElementById('valPendingTotal').innerHTML =
    `Total en attente : <strong>${formatF(pendingSum)}</strong>`;

  // Soldes disponibles en direct
  const availEspEl = document.getElementById('valAvailEsp');
  const availUvEl = document.getElementById('valAvailUv');
  const noSesBanner = document.getElementById('valNoSessionBanner');

  if (state.activeSession) {
    const sesSum = computeSessionSummary(state.activeSession, state.dayOperations);
    availEspEl.textContent = formatF(sesSum.caisseTheorique);
    availUvEl.textContent = formatF(sesSum.stockUvTheorique);
    noSesBanner.classList.add('hidden');
  } else if (state.cloture?.fond_caisse != null && state.cloture?.stock_uv_debut != null && state.daySessions.length === 0) {
    const daySum = computeDaySummary(state.dayOperations, state.cloture);
    availEspEl.textContent = formatF(daySum.caisseTheorique);
    availUvEl.textContent = formatF(daySum.stockUvTheorique);
    noSesBanner.classList.add('hidden');
  } else {
    const dayClosed = state.daySessions.length > 0;
    availEspEl.textContent = dayClosed ? 'Journée clôturée' : 'Session fermée';
    availUvEl.textContent = dayClosed ? 'Journée clôturée' : 'Session fermée';
    const titleEl = noSesBanner.querySelector('strong');
    const subEl = noSesBanner.querySelector('.funds-alert-sub');
    if (titleEl) titleEl.textContent = dayClosed ? 'Journée clôturée' : 'Session non ouverte';
    if (subEl) {
      subEl.textContent = dayClosed
        ? 'La session du jour est fermée (une seule session par jour). Plus aucune validation possible sur cette journée.'
        : "Ouvrez d'abord une session dans « Sessions » pour pouvoir valider les opérations.";
    }
    document.getElementById('valGoSessionsBtn')?.classList.toggle('hidden', dayClosed);
    noSesBanner.classList.remove('hidden');
  }

  let list = pendingOps;
  if (state.valFilter === 'validee') list = validatedOps;
  else if (state.valFilter === 'annulee') list = cancelledOps;
  else if (state.valFilter === 'all') list = state.dayOperations;

  const tbody = document.getElementById('validationTableBody');
  if (list.length === 0) {
    const emptyMsg =
      state.valFilter === 'en_attente'
        ? 'Aucune opération en attente de validation.'
        : 'Aucune opération dans cette catégorie.';
    tbody.innerHTML = `<tr><td colspan="4" class="empty-cell">${emptyMsg}</td></tr>`;
    return;
  }

  tbody.innerHTML = list
    .map((op, idx) => {
      const statut = op.statut || 'validee';
      const statutMeta = getOpStatutMeta(statut);
      const meta = getOpMeta(op.type_op);
      const pdvInfo = op.pdv_numero ? state.pdvMap.get(op.pdv_numero) : null;
      const numDisplay = op.pdv_numero ? formatPdvNumber(op.pdv_numero) : op.compte_libelle || '—';
      const subParts = [op.heure || '—'];
      if (pdvInfo?.responsable) subParts.push(pdvInfo.responsable);
      if (op.created_by_name) subParts.push(`Saisi par ${op.created_by_name}`);

      const regLabel = getReglementLabel(op.type_op, op.reglement);
      const regBadgeClass =
        op.reglement === 'credit'
          ? 'badge-warn'
          : op.type_op === 'annulation_uv'
          ? 'badge-danger'
          : op.reglement === 'reglement_dette'
          ? 'badge-info'
          : 'badge-ok';

      const actionCell =
        statut === 'en_attente'
          ? `<div class="val-actions">
               <button type="button" class="btn-val-ok" data-val-approve="${esc(op.id)}">Validé</button>
               <button type="button" class="btn-val-cancel" data-val-reject="${esc(op.id)}">Annuler</button>
             </div>`
          : `<div style="text-align:right">
               <span class="badge ${statutMeta.badgeClass}">${esc(statutMeta.label)}</span>
               ${op.validated_by_name ? `<span class="cell-sub">${esc(op.validated_by_name)}</span>` : ''}
             </div>`;

      return `
        <tr class="${statut === 'en_attente' ? 'val-row-pending' : ''}">
          <td>
            <span class="val-order-num">#${idx + 1}</span>
            <span class="val-pdv-number">${esc(numDisplay)}</span>
            <span class="cell-sub">${esc(subParts.join(' · '))}</span>
          </td>
          <td class="num"><span class="val-amount">${formatF(op.montant)}</span></td>
          <td>
            <div class="val-op-title">${esc(meta.shortLabel)}</div>
            <span class="badge ${regBadgeClass}" style="margin-top:3px">${esc(regLabel)}</span>
            ${op.commentaire ? `<span class="cell-sub">${esc(op.commentaire)}</span>` : ''}
          </td>
          <td class="no-print">${actionCell}</td>
        </tr>`;
    })
    .join('');

  tbody.querySelectorAll('[data-val-approve]').forEach((btn) => {
    btn.addEventListener('click', () => handleValidationDecision(btn.dataset.valApprove, 'validee'));
  });
  tbody.querySelectorAll('[data-val-reject]').forEach((btn) => {
    btn.addEventListener('click', () => handleValidationDecision(btn.dataset.valReject, 'annulee'));
  });
}

async function handleValidationDecision(opId, decision) {
  const op = state.dayOperations.find((x) => x.id === opId);
  if (!op) return;

  if (decision === 'annulee') {
    openCancelMotifModal(op);
    return;
  }

  await applyValidationDecision(opId, 'validee', '');
}

async function applyValidationDecision(opId, decision, cancelMotif = '') {
  const op = state.dayOperations.find((x) => x.id === opId);
  if (!op || !ensureOpEditable(op)) return;

  if (decision === 'validee') {
    const check = validateOperationFunds(
      state.dayOperations,
      state.cloture,
      {
        id: op.id,
        type_op: op.type_op,
        reglement: op.reglement,
        montant: op.montant,
      },
      { activeSession: state.activeSession, daySessions: state.daySessions }
    );
    if (!check.ok) {
      showToast(check.message, 'error');
      return;
    }
  }

  const nowIso = new Date().toISOString();
  const actorName = state.user?.nom || state.user?.username || '';
  const updatedComment =
    decision === 'annulee' && cancelMotif
      ? (op.commentaire ? `${op.commentaire} · Motif annulation : ${cancelMotif}` : `Motif annulation : ${cancelMotif}`)
      : op.commentaire || '';

  await saveOperationLocal({
    ...op,
    session_id: decision === 'validee' ? (state.activeSession?.id || op.session_id || null) : op.session_id || null,
    commentaire: updatedComment,
    statut: decision,
    validated_by_name: actorName,
    validated_at: nowIso,
  });

  await refreshCurrentDay();
  if (!state.offlineMode) scheduleSync(150);
  else refreshPendingBadge();

  showToast(decision === 'validee' ? 'Opération validée !' : `Opération annulée (${cancelMotif}).`);
}

/* ==================== Comptes des PDV ==================== */

async function refreshGlobalPdvDebtIndex() {
  const allOps = await getAllOperations();
  const full = computePdvAccountsLocal(allOps, state.pdvMap, null, null, {
    tetesDePont: state.tetesDePont,
  });
  state.pdvDebtIndex = new Map(full.rows.map((r) => [r.pdv, r]));
  state.pdvGlobalTotals = full.totals;

  const t = full.totals;
  const hasDebt = t && t.debtors_count > 0;
  const msg = hasDebt
    ? `${formatF(t.total_debt)} dus par ${t.debtors_count} PDV · ${t.unreturned_count} non retourné(s) (${formatF(t.unreturned_amount)})${t.overdue_count > 0 ? ` · ${t.overdue_count} en retard ≥ 3j` : ''}`
    : '';

  [
    ['bilanDebtAlertBar', 'bilanDebtAlertText'],
    ['dashDebtAlertBar', 'dashDebtAlertText'],
  ].forEach(([barId, txtId]) => {
    const bar = document.getElementById(barId);
    const txt = document.getElementById(txtId);
    if (!bar || !txt) return;
    bar.classList.toggle('hidden', !hasDebt);
    if (hasDebt) txt.textContent = msg;
  });
}

function jumpToUnpaidPdvs() {
  const targetFilter = (state.pdvGlobalTotals?.unreturned_count || 0) > 0 ? 'unreturned' : 'debtors';
  state.pdvFilter = targetFilter;
  state.pdvScope = 'all';
  const scopeSel = document.getElementById('pdvScopeSelect');
  if (scopeSel) scopeSel.value = 'all';
  document.getElementById('pdvDateInputsWrap')?.classList.add('hidden');
  document.querySelectorAll('#pdvFilterTabs [data-pdv-filter]').forEach((b) => {
    b.classList.toggle('active', b.dataset.pdvFilter === targetFilter);
  });
  switchMainTab('pdv');
}

function initPdvAccountsControls() {
  const scopeSelect = document.getElementById('pdvScopeSelect');
  const dateWrap = document.getElementById('pdvDateInputsWrap');
  const filterTabs = document.getElementById('pdvFilterTabs');
  const searchInput = document.getElementById('pdvSearchInput');

  scopeSelect.addEventListener('change', () => {
    state.pdvScope = scopeSelect.value;
    dateWrap.classList.toggle('hidden', state.pdvScope !== 'range');
    computeAndRenderPdvAccounts();
  });

  document.getElementById('calcPdvBtn').addEventListener('click', computeAndRenderPdvAccounts);
  document.getElementById('exportPdvCsvBtn').addEventListener('click', () => exportPdvReportCsv({ unpaidOnly: false }));
  document.getElementById('exportUnpaidCsvBtn').addEventListener('click', () => exportPdvReportCsv({ unpaidOnly: true }));

  document.getElementById('bilanGoUnpaidBtn')?.addEventListener('click', jumpToUnpaidPdvs);
  document.getElementById('dashGoUnpaidBtn')?.addEventListener('click', jumpToUnpaidPdvs);

  filterTabs.querySelectorAll('[data-pdv-filter]').forEach((btn) => {
    btn.addEventListener('click', () => {
      state.pdvFilter = btn.dataset.pdvFilter;
      filterTabs.querySelectorAll('[data-pdv-filter]').forEach((b) => b.classList.toggle('active', b === btn));
      renderPdvAccountsTable();
    });
  });

  searchInput.addEventListener('input', renderPdvAccountsTable);

  // Modale Relevé individuel PDV
  const stmtDialog = document.getElementById('pdvStatementModal');
  document.getElementById('closePdvStmtBtn').addEventListener('click', () => stmtDialog.close());
  stmtDialog.addEventListener('click', (e) => {
    if (e.target === stmtDialog) stmtDialog.close();
  });
  document.getElementById('printPdvStmtBtn').addEventListener('click', printPdvStatement);
}

async function computeAndRenderPdvAccounts() {
  const allMode = state.pdvScope === 'all';
  const from = document.getElementById('pdvFromInput').value;
  const to = document.getElementById('pdvToInput').value;
  const tbody = document.getElementById('pdvAccountsBody');
  const tfoot = document.getElementById('pdvAccountsFoot');
  const sourceBadge = document.getElementById('pdvSourceBadge');

  let days = 0;
  if (!allMode) {
    if (!from || !to) {
      showToast('Choisissez les dates « Du » et « Au ».', 'error');
      return;
    }
    days = daysBetweenInclusive(from, to);
    if (Number.isNaN(days) || days < 1) {
      showToast('La date de début doit précéder la date de fin.', 'error');
      return;
    }
    if (days > 62) {
      showToast('La période ne peut pas dépasser 62 jours (choisissez « Tout l’historique »).', 'error');
      return;
    }
  }

  tbody.innerHTML = '<tr><td colspan="8" class="empty-cell">Calcul en cours…</td></tr>';
  tfoot.classList.add('hidden');

  let report = null;
  let sourceLabel = 'Base locale hors ligne';

  if (!state.offlineMode && navigator.onLine) {
    try {
      await syncNow({ silent: true });
      const res = await api.pdvAccounts(from, to, { all: allMode });
      report = { rows: res.rows || [], totals: res.totals };
      sourceLabel = 'Registre partagé';
    } catch {
      // Fallback silencieux sur IndexedDB
    }
  }

  if (!report) {
    const allOps = await getAllOperations();
    report = computePdvAccountsLocal(
      allOps,
      state.pdvMap,
      allMode ? null : from,
      allMode ? null : to,
      { tetesDePont: state.tetesDePont }
    );
    sourceLabel = 'Base locale hors ligne';
  }

  state.lastPdvReport = {
    all: allMode,
    from: allMode ? 'historique' : from,
    to: allMode ? todayIso() : to,
    ...report,
  };
  sourceBadge.textContent = allMode ? `${sourceLabel} · Tout l'historique` : `${sourceLabel} · ${days} j`;
  sourceBadge.classList.remove('hidden');

  renderPdvAccountsTable();
}

function getFilteredPdvRows() {
  const rows = state.lastPdvReport?.rows || [];
  const q = (document.getElementById('pdvSearchInput')?.value || '').trim().toLowerCase();
  return rows.filter((r) => {
    if (state.pdvFilter === 'debtors' && !(r.reste_du > 0)) return false;
    if (state.pdvFilter === 'unreturned' && !r.never_returned) return false;
    if (state.pdvFilter === 'overdue' && !(r.reste_du > 0 && r.days_overdue >= 3)) return false;
    if (!q) return true;
    const hay = [r.pdv, formatPdvNumber(r.pdv), r.responsable, r.telephone, r.tdp_names]
      .join(' ')
      .toLowerCase();
    return hay.includes(q);
  });
}

function renderPdvAccountsTable() {
  const tbody = document.getElementById('pdvAccountsBody');
  const tfoot = document.getElementById('pdvAccountsFoot');
  const exportAllBtn = document.getElementById('exportPdvCsvBtn');
  const exportUnpaidBtn = document.getElementById('exportUnpaidCsvBtn');
  const report = state.lastPdvReport;
  if (!report) return;

  const allRows = report.rows || [];
  const t = report.totals || {};

  const debtorsCount = allRows.filter((r) => r.reste_du > 0).length;
  const unreturnedRows = allRows.filter((r) => r.never_returned);
  const overdueCount = allRows.filter((r) => r.reste_du > 0 && r.days_overdue >= 3).length;
  const totalDebt = t.total_debt ?? allRows.reduce((s, r) => s + (r.reste_du > 0 ? r.reste_du : 0), 0);
  const unreturnedAmt = t.unreturned_amount ?? unreturnedRows.reduce((s, r) => s + r.reste_du, 0);

  document.getElementById('pdvKpiDebt').textContent = formatF(totalDebt);
  document.getElementById('pdvKpiDebtMeta').textContent = `${debtorsCount} PDV débiteur${debtorsCount > 1 ? 's' : ''}`;
  document.getElementById('pdvKpiUnreturned').textContent = String(unreturnedRows.length);
  document.getElementById('pdvKpiUnreturnedMeta').textContent = `Montant : ${formatF(unreturnedAmt)}`;
  document.getElementById('pdvKpiOverdue').textContent = String(overdueCount);
  document.getElementById('pdvKpiOverdueMeta').textContent = overdueCount > 0 ? 'À relancer en priorité' : 'Aucun retard ≥ 3 jours';

  document.getElementById('pdvCountDebtors').textContent = String(debtorsCount);
  document.getElementById('pdvCountUnreturned').textContent = String(unreturnedRows.length);
  document.getElementById('pdvCountOverdue').textContent = String(overdueCount);
  document.getElementById('pdvCountAll').textContent = String(allRows.length);

  exportAllBtn.classList.toggle('hidden', allRows.length === 0);
  exportUnpaidBtn.classList.toggle('hidden', debtorsCount === 0);

  const filtered = getFilteredPdvRows();
  if (filtered.length === 0) {
    tbody.innerHTML =
      '<tr><td colspan="8" class="empty-cell">Aucun PDV dans cette sélection.</td></tr>';
    tfoot.classList.add('hidden');
    return;
  }

  const readOnly = isConsulter();
  tbody.innerHTML = filtered
    .map((r) => {
      const totalPaye = (r.paye_especes || 0) + (r.paye_uv || 0);
      const agingBadge =
        r.reste_du > 0
          ? r.days_overdue >= 7
            ? `<span class="badge badge-danger">J+${r.days_overdue}</span>`
            : r.days_overdue >= 2
            ? `<span class="badge badge-warn">J+${r.days_overdue}</span>`
            : `<span class="badge badge-muted">${r.days_overdue === 0 ? "Aujourd'hui" : `J+${r.days_overdue}`}</span>`
          : '<span class="badge badge-ok">Soldé</span>';

      const retourCell = r.never_returned
        ? `<span class="badge badge-danger">${r.last_retour_date ? 'Non retourné depuis crédit' : 'Jamais retourné'}</span>` +
          (r.last_retour_date ? `<span class="cell-sub">Ancien : ${esc(r.last_retour_date)}</span>` : '')
        : r.last_retour_date
        ? `<strong>${esc(r.last_retour_date)}</strong>`
        : '<span class="cell-sub">—</span>';

      const subInfo = [r.responsable, r.telephone, r.tdp_names].filter(Boolean).join(' · ');

      return `
      <tr class="${r.never_returned ? 'pdv-row-unreturned' : ''}">
        <td>
          <strong>${esc(formatPdvNumber(r.pdv))}</strong>
          ${subInfo ? `<span class="cell-sub">${esc(subInfo)}</span>` : ''}
        </td>
        <td>
          ${r.last_credit_date ? `<strong>${esc(r.last_credit_date)}</strong>` : '<span class="cell-sub">—</span>'}
          <div style="margin-top:3px">${agingBadge}</div>
        </td>
        <td>${retourCell}</td>
        <td class="num">${formatF(r.uv_recues)}</td>
        <td class="num">
          <strong>${formatF(totalPaye)}</strong>
          <span class="cell-sub">Esp. ${formatF(r.paye_especes)} · UV ${formatF(r.paye_uv)}</span>
        </td>
        <td class="num">${formatF(r.annule)}</td>
        <td class="num">
          <strong style="color:${r.reste_du > 0 ? 'var(--danger)' : r.reste_du < 0 ? 'var(--info)' : 'var(--ok)'}">
            ${formatF(r.reste_du)}
          </strong>
        </td>
        <td class="cell-actions no-print">
          <button type="button" class="btn-link" data-pdv-stmt="${esc(r.pdv)}">Relevé</button>
          ${
            !readOnly && r.reste_du > 0
              ? `<button type="button" class="btn-link danger" data-pdv-claim="${esc(r.pdv)}">Réclamer</button>`
              : ''
          }
        </td>
      </tr>`;
    })
    .join('');

  tbody.querySelectorAll('[data-pdv-stmt]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const row = allRows.find((x) => x.pdv === btn.dataset.pdvStmt);
      if (row) openPdvStatementModal(row);
    });
  });

  tbody.querySelectorAll('[data-pdv-claim]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const row = allRows.find((x) => x.pdv === btn.dataset.pdvClaim);
      if (!row) return;
      openReclamationPrefilled({
        pdv_numero: row.pdv,
        contact_nom: row.responsable || '',
        categorie: 'retour_non_confirme',
        montant_declare: row.reste_du,
        montant_operateur: 0,
        description:
          `Dette PDV non retournée de ${formatF(row.reste_du)}` +
          (row.last_credit_date ? ` (dernier crédit le ${row.last_credit_date}, retard ${row.days_overdue} j)` : ''),
      });
    });
  });

  const sumUv = filtered.reduce((s, r) => s + r.uv_recues, 0);
  const sumEsp = filtered.reduce((s, r) => s + r.paye_especes, 0);
  const sumPuv = filtered.reduce((s, r) => s + r.paye_uv, 0);
  const sumAnn = filtered.reduce((s, r) => s + r.annule, 0);
  const sumReste = filtered.reduce((s, r) => s + r.reste_du, 0);

  tfoot.innerHTML = `
    <tr>
      <td colspan="3"><strong>Total (${filtered.length} PDV affichés)</strong></td>
      <td class="num"><strong>${formatF(sumUv)}</strong></td>
      <td class="num"><strong>${formatF(sumEsp + sumPuv)}</strong></td>
      <td class="num"><strong>${formatF(sumAnn)}</strong></td>
      <td class="num"><strong style="color:${sumReste > 0 ? 'var(--danger)' : 'var(--ok)'}">${formatF(sumReste)}</strong></td>
      <td class="no-print"></td>
    </tr>`;
  tfoot.classList.remove('hidden');
}

async function openPdvStatementModal(pdvRow) {
  const dialog = document.getElementById('pdvStatementModal');
  const titleEl = document.getElementById('pdvStmtTitle');
  const summaryEl = document.getElementById('pdvStmtSummary');
  const bodyEl = document.getElementById('pdvStmtBody');

  const allOps = await getAllOperations();
  const tdpNameMap = new Map(state.tetesDePont.map((t) => [t.id, t.nom || t.code]));
  const pdvOps = allOps
    .filter((op) => isValidatedOp(op) && normalizePdvNumber(op.pdv_numero) === normalizePdvNumber(pdvRow.pdv))
    .sort(
      (a, b) =>
        (b.journee || '').localeCompare(a.journee || '') ||
        (b.heure || '').localeCompare(a.heure || '')
    );

  state.activePdvStatement = { row: pdvRow, ops: pdvOps };

  titleEl.textContent = `Relevé PDV ${formatPdvNumber(pdvRow.pdv)}${pdvRow.responsable ? ` — ${pdvRow.responsable}` : ''}`;
  summaryEl.innerHTML = `
    <div class="pdv-stmt-kv"><span>Responsable / Tél.</span><strong>${esc(pdvRow.responsable || '—')}${pdvRow.telephone ? ` · ${esc(pdvRow.telephone)}` : ''}</strong></div>
    <div class="pdv-stmt-kv"><span>Tête(s) de pont</span><strong>${esc(pdvRow.tdp_names || '—')}</strong></div>
    <div class="pdv-stmt-kv"><span>UV reçues</span><strong>${formatF(pdvRow.uv_recues)}</strong></div>
    <div class="pdv-stmt-kv"><span>Payé (Esp. + UV)</span><strong>${formatF((pdvRow.paye_especes || 0) + (pdvRow.paye_uv || 0))}</strong></div>
    <div class="pdv-stmt-kv"><span>Reste dû</span><strong style="color:${pdvRow.reste_du > 0 ? 'var(--danger)' : 'var(--ok)'}">${formatF(pdvRow.reste_du)}</strong></div>
    <div class="pdv-stmt-kv"><span>Statut retour</span><strong>${pdvRow.never_returned ? `Non retourné (J+${pdvRow.days_overdue})` : pdvRow.reste_du > 0 ? `Retard J+${pdvRow.days_overdue}` : 'Soldé'}</strong></div>
  `;

  if (pdvOps.length === 0) {
    bodyEl.innerHTML = '<tr><td colspan="6" class="empty-cell">Aucune opération validée trouvée localement pour ce PDV.</td></tr>';
  } else {
    bodyEl.innerHTML = pdvOps
      .map((op) => {
        const meta = getOpMeta(op.type_op);
        const tdpNom = tdpNameMap.get(op.tete_de_pont_id) || op.tete_de_pont_id || '—';
        return `
        <tr>
          <td><strong>${esc(op.journee)}</strong> <span class="cell-sub">${esc(op.heure || '—')}</span></td>
          <td>${esc(tdpNom)}</td>
          <td><strong>${esc(meta.shortLabel)}</strong></td>
          <td>${esc(getReglementLabel(op.type_op, op.reglement))}</td>
          <td class="num"><strong>${formatF(op.montant)}</strong></td>
          <td><code>${esc(op.reference_op || '—')}</code>${op.commentaire ? `<span class="cell-sub">${esc(op.commentaire)}</span>` : ''}</td>
        </tr>`;
      })
      .join('');
  }

  dialog.showModal();
}

function printPdvStatement() {
  const data = state.activePdvStatement;
  if (!data) return;
  const { row, ops } = data;
  const tdpNameMap = new Map(state.tetesDePont.map((t) => [t.id, t.nom || t.code]));
  const sheet = document.getElementById('sessionPrintSheet');

  const rowsHtml =
    ops.length === 0
      ? '<tr><td colspan="6" style="text-align:center;color:#666;padding:10px">Aucune opération.</td></tr>'
      : ops
          .map(
            (op) => `
          <tr>
            <td>${esc(op.journee)} ${esc(op.heure || '')}</td>
            <td>${esc(tdpNameMap.get(op.tete_de_pont_id) || op.tete_de_pont_id || '—')}</td>
            <td>${esc(getOpMeta(op.type_op).shortLabel)}</td>
            <td>${esc(getReglementLabel(op.type_op, op.reglement))}</td>
            <td class="num">${formatF(op.montant)}</td>
            <td>${esc(op.reference_op || op.commentaire || '—')}</td>
          </tr>`
          )
          .join('');

  sheet.innerHTML = `
    <div class="sps-head">
      <div>
        <h2>Relevé de compte PDV — ${esc(formatPdvNumber(row.pdv))}</h2>
        <div class="sps-meta">Responsable : ${esc(row.responsable || '—')}${row.telephone ? ` · Tél. ${esc(row.telephone)}` : ''} · Imprimé le ${new Date().toLocaleString('fr-FR')}</div>
      </div>
      <div><strong>Reste dû : ${formatF(row.reste_du)}</strong></div>
    </div>
    <div class="sps-grid">
      <div class="sps-box">
        <h3>Synthèse compte PDV</h3>
        <div class="sps-row"><span>UV reçues</span><span>${formatF(row.uv_recues)}</span></div>
        <div class="sps-row"><span>Payé en espèces</span><span>${formatF(row.paye_especes)}</span></div>
        <div class="sps-row"><span>Payé en UV (retour dette)</span><span>${formatF(row.paye_uv)}</span></div>
        <div class="sps-row"><span>Envois annulés (doublons)</span><span>${formatF(row.annule)}</span></div>
        <div class="sps-row"><span><strong>Reste dû</strong></span><span><strong>${formatF(row.reste_du)}</strong></span></div>
      </div>
      <div class="sps-box">
        <h3>Suivi des retours</h3>
        <div class="sps-row"><span>Tête(s) de pont</span><span>${esc(row.tdp_names || '—')}</span></div>
        <div class="sps-row"><span>Dernier crédit</span><span>${esc(row.last_credit_date || '—')}</span></div>
        <div class="sps-row"><span>Dernier retour / paiement</span><span>${esc(row.last_retour_date || 'Jamais')}</span></div>
        <div class="sps-row"><span>Retard</span><span>${row.reste_du > 0 ? `${row.days_overdue} jour(s)` : 'Soldé'}</span></div>
      </div>
    </div>
    <h3 style="font-size:13px;margin:10px 0 6px">Historique des opérations (${ops.length})</h3>
    <table style="border:1px solid #cbd5e1">
      <thead><tr><th>Date / Heure</th><th>Tête de pont</th><th>Opération</th><th>Règlement</th><th class="num">Montant</th><th>Réf. / Note</th></tr></thead>
      <tbody>${rowsHtml}</tbody>
    </table>
    <div class="sps-signatures">
      <div class="sps-sig-box">Visa Responsable Tête de pont</div>
      <div class="sps-sig-box">Signature PDV (${esc(row.responsable || formatPdvNumber(row.pdv))})</div>
    </div>
  `;

  document.getElementById('pdvStatementModal')?.close();
  document.body.classList.add('printing-session-sheet');
  window.print();
}

function exportPdvReportCsv({ unpaidOnly = false } = {}) {
  if (!state.lastPdvReport) return;
  const { from, to, rows } = state.lastPdvReport;
  let targetRows = unpaidOnly ? rows.filter((r) => r.reste_du > 0) : getFilteredPdvRows();
  if (unpaidOnly) {
    targetRows = [...targetRows].sort(
      (a, b) =>
        (b.never_returned ? 1 : 0) - (a.never_returned ? 1 : 0) ||
        b.days_overdue - a.days_overdue ||
        b.reste_du - a.reste_du
    );
  }
  if (targetRows.length === 0) {
    showToast('Aucune ligne à exporter.', 'error');
    return;
  }

  const lines = [
    [
      'PDV',
      'Responsable',
      'Telephone',
      'Tete de pont',
      'Statut retour',
      'Dernier credit',
      'Dernier retour',
      'Jours retard',
      'UV recues',
      'Paye especes',
      'Paye en UV',
      'Annule',
      'Reste du',
    ].join(';'),
    ...targetRows.map((r) =>
      [
        r.pdv,
        `"${String(r.responsable || '').replace(/"/g, '""')}"`,
        `"${String(r.telephone || '').replace(/"/g, '""')}"`,
        `"${String(r.tdp_names || '').replace(/"/g, '""')}"`,
        r.never_returned ? 'Non retourne' : r.reste_du > 0 ? 'Partiel / en cours' : 'Solde',
        r.last_credit_date || '',
        r.last_retour_date || 'Jamais',
        r.reste_du > 0 ? r.days_overdue : 0,
        r.uv_recues,
        r.paye_especes,
        r.paye_uv,
        r.annule,
        r.reste_du,
      ].join(';')
    ),
  ];
  const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `${unpaidOnly ? 'impayes-pdv' : 'comptes-pdv'}_${from}_${to}.csv`;
  a.click();
  URL.revokeObjectURL(url);
}

/* ==================== Rapprochement Opérateur (.xlsx) ==================== */

function initReconcileControls() {
  const dropzone = document.getElementById('reconcileDropzone');
  const fileInput = document.getElementById('operatorFileInput');
  const pickBtn = document.getElementById('pickOperatorFileBtn');

  pickBtn.addEventListener('click', () => fileInput.click());
  fileInput.addEventListener('change', () => {
    if (fileInput.files[0]) handleOperatorFile(fileInput.files[0]);
  });

  dropzone.addEventListener('dragover', (e) => {
    e.preventDefault();
    dropzone.classList.add('dragover');
  });
  dropzone.addEventListener('dragleave', () => dropzone.classList.remove('dragover'));
  dropzone.addEventListener('drop', (e) => {
    e.preventDefault();
    dropzone.classList.remove('dragover');
    if (e.dataTransfer.files[0]) handleOperatorFile(e.dataTransfer.files[0]);
  });

  document.getElementById('sheetSelect').addEventListener('change', (e) => {
    state.sheetIdx = Number(e.target.value) || 0;
    prepareSheetAndReconcile();
  });

  ['colRefSelect', 'colPdvSelect', 'colMontantSelect'].forEach((id) => {
    document.getElementById(id).addEventListener('change', () => {
      if (!state.sheetStructure) return;
      state.sheetStructure.mapping.ref = Number(document.getElementById('colRefSelect').value);
      state.sheetStructure.mapping.pdv = Number(document.getElementById('colPdvSelect').value);
      state.sheetStructure.mapping.montant = Number(document.getElementById('colMontantSelect').value);
      runCurrentReconciliation();
    });
  });

  document.getElementById('reconcileTabs').querySelectorAll('[data-rec-tab]').forEach((btn) => {
    btn.addEventListener('click', () => {
      state.reconcileTab = btn.dataset.recTab;
      document
        .getElementById('reconcileTabs')
        .querySelectorAll('[data-rec-tab]')
        .forEach((b) => b.classList.toggle('active', b === btn));
      renderReconcileTable();
    });
  });

  document.getElementById('clearReconcileBtn').addEventListener('click', () => {
    state.workbook = null;
    state.reconcileResult = null;
    fileInput.value = '';
    document.getElementById('reconcileWorkspace').classList.add('hidden');
  });
}

async function handleOperatorFile(file) {
  try {
    const wb = await readSpreadsheetFile(file);
    if (!wb.sheets || wb.sheets.length === 0) {
      throw new Error('Aucun onglet lisible trouvé dans ce fichier.');
    }
    state.workbook = wb;

    const sheetSelect = document.getElementById('sheetSelect');
    sheetSelect.innerHTML = wb.sheets
      .map((s, idx) => `<option value="${idx}">${esc(s.name)} (${s.rows.length} lignes)</option>`)
      .join('');

    document.getElementById('reconcileWorkspace').classList.remove('hidden');
    autoPickAndRunReconcile();
    showToast(`Fichier « ${file.name} » analysé localement.`);
  } catch (err) {
    showToast(`Erreur lecture fichier : ${err.message}`, 'error');
  }
}

function autoPickAndRunReconcile() {
  if (!state.workbook) return;
  const activeTdp = state.tetesDePont.find((t) => t.id === state.teteDePontId);
  state.sheetIdx = Math.max(0, pickBestSheetIndex(state.workbook.sheets, activeTdp));
  document.getElementById('sheetSelect').value = String(state.sheetIdx);
  prepareSheetAndReconcile();
}

function prepareSheetAndReconcile() {
  const sheet = state.workbook.sheets[state.sheetIdx];
  if (!sheet) return;
  const structure = detectSheetStructure(sheet.rows);
  state.sheetStructure = structure;

  const optionsHtml =
    '<option value="-1">— Aucune —</option>' +
    structure.headers.map((h, i) => `<option value="${i}">${esc(h)}</option>`).join('');

  ['colRefSelect', 'colPdvSelect', 'colMontantSelect'].forEach((id) => {
    document.getElementById(id).innerHTML = optionsHtml;
  });
  document.getElementById('colRefSelect').value = String(structure.mapping.ref);
  document.getElementById('colPdvSelect').value = String(structure.mapping.pdv);
  document.getElementById('colMontantSelect').value = String(structure.mapping.montant);

  runCurrentReconciliation();
}

function runCurrentReconciliation() {
  if (!state.workbook || !state.sheetStructure) return;
  const sheet = state.workbook.sheets[state.sheetIdx];
  const opRows = extractOperatorRows(sheet.rows, state.sheetStructure.headerIdx, state.sheetStructure.mapping);
  const res = reconcileOperations(opRows, state.dayOperations);
  state.reconcileResult = res;

  document.getElementById('reconcileSummary').innerHTML = `
    <div class="rec-stat">
      <div class="lbl">Rapprochées</div>
      <div class="val" style="color:var(--ok)">${res.counts.matched}</div>
    </div>
    <div class="rec-stat">
      <div class="lbl">Manquantes journal</div>
      <div class="val" style="color:${res.counts.missingInJournal > 0 ? 'var(--danger)' : 'var(--ok)'}">${res.counts.missingInJournal}</div>
    </div>
    <div class="rec-stat">
      <div class="lbl">Écarts montant</div>
      <div class="val" style="color:${res.counts.mismatches > 0 ? 'var(--warning)' : 'var(--ok)'}">${res.counts.mismatches}</div>
    </div>
    <div class="rec-stat">
      <div class="lbl">Absentes opérateur (UV)</div>
      <div class="val" style="color:${res.counts.missingInOperator > 0 ? 'var(--warning)' : 'var(--ok)'}">${res.counts.missingInOperator}</div>
    </div>
  `;

  const tabCounts = {
    missing_journal: res.counts.missingInJournal,
    mismatches: res.counts.mismatches,
    missing_operator: res.counts.missingInOperator,
    matched: res.counts.matched,
  };
  document.getElementById('reconcileTabs').querySelectorAll('[data-rec-tab]').forEach((b) => {
    const k = b.dataset.recTab;
    const base = b.textContent.replace(/\s*\(\d+\)$/, '');
    b.textContent = `${base} (${tabCounts[k] ?? 0})`;
  });

  renderReconcileTable();
}

function renderReconcileTable() {
  const res = state.reconcileResult;
  if (!res) return;
  const thead = document.getElementById('reconcileHead');
  const tbody = document.getElementById('reconcileBody');

  if (state.reconcileTab === 'missing_journal') {
    thead.innerHTML =
      '<tr><th>Heure</th><th>PDV (opérateur)</th><th class="num">Montant</th><th>Réf.</th><th>Libellé</th><th style="text-align:right">Action</th></tr>';
    if (res.missingInJournal.length === 0) {
      tbody.innerHTML = '<tr><td colspan="6" class="empty-cell">Aucune opération opérateur manquante dans le journal.</td></tr>';
      return;
    }
    tbody.innerHTML = res.missingInJournal
      .map(
        (r, idx) => `
      <tr>
        <td>${esc(r.heure || '—')}</td>
        <td><strong>${esc(r.pdv || '—')}</strong></td>
        <td class="num"><strong>${formatF(r.montant)}</strong></td>
        <td><code>${esc(r.reference || '—')}</code></td>
        <td>${esc(r.typeText || '—')}</td>
        <td class="cell-actions">
          <button type="button" class="btn btn-sm btn-primary" data-add-missing="${idx}">Ajouter</button>
          <button type="button" class="btn btn-sm" data-claim-missing="${idx}">Réclamer</button>
        </td>
      </tr>`
      )
      .join('');

    tbody.querySelectorAll('[data-add-missing]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const row = res.missingInJournal[Number(btn.dataset.addMissing)];
        if (!row) return;
        window.__fillOpForm(
          {
            type_op: row.suggestedTypeOp || 'achat_uv',
            reglement: 'especes',
            pdv_numero: row.pdv,
            montant: row.montant,
            heure: row.heure,
            reference_op: row.reference,
            commentaire: row.typeText ? `Rapprochement : ${row.typeText}` : '',
          },
          false
        );
      });
    });

    tbody.querySelectorAll('[data-claim-missing]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const row = res.missingInJournal[Number(btn.dataset.claimMissing)];
        if (!row) return;
        const pdvDigits = normalizePdvNumber(row.pdv);
        const pdvInfo = pdvDigits ? state.pdvMap.get(pdvDigits) : null;
        openReclamationPrefilled({
          pdv_numero: pdvDigits,
          contact_nom: pdvInfo?.responsable || '',
          categorie: 'autre',
          montant_declare: 0,
          montant_operateur: row.montant,
          reference_op: row.reference || '',
          description: `Opération opérateur (${row.heure || '—'}) absente du journal : ${row.typeText || formatF(row.montant)}`,
        });
      });
    });
    return;
  }

  if (state.reconcileTab === 'mismatches') {
    const allAnomalies = [
      ...res.amountMismatches.map((m) => ({ kind: 'amount', ...m })),
      ...(res.nearPdvMatches || []).map((m) => ({ kind: 'near_pdv', ...m })),
    ];
    thead.innerHTML =
      '<tr><th>Anomalie / Réf.</th><th>PDV</th><th class="num">Opérateur</th><th class="num">Journal</th><th class="num">Écart</th><th style="text-align:right">Action</th></tr>';
    if (allAnomalies.length === 0) {
      tbody.innerHTML = '<tr><td colspan="6" class="empty-cell">Aucun écart ni anomalie détecté.</td></tr>';
      return;
    }
    tbody.innerHTML = allAnomalies
      .map(
        (m, idx) => `
      <tr>
        <td>
          <span class="badge ${m.kind === 'near_pdv' ? 'badge-warn' : 'badge-danger'}">${esc(m.note || 'Écart')}</span>
          <span class="cell-sub"><code>${esc(m.operator.reference || '—')}</code></span>
        </td>
        <td>
          <strong>${esc(m.operator.pdv || m.journal.pdv_numero || '—')}</strong>
          ${m.kind === 'near_pdv' ? `<span class="cell-sub">Journal : ${esc(m.journal.pdv_numero)}</span>` : ''}
        </td>
        <td class="num">${formatF(m.operator.montant)}</td>
        <td class="num">${formatF(m.journal.montant)}</td>
        <td class="num"><strong style="color:var(--danger)">${m.kind === 'near_pdv' ? 'N° PDV' : formatF(m.diff, { signed: true })}</strong></td>
        <td class="cell-actions">
          <button type="button" class="btn btn-sm" data-claim-anom="${idx}">Réclamer</button>
        </td>
      </tr>`
      )
      .join('');

    tbody.querySelectorAll('[data-claim-anom]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const m = allAnomalies[Number(btn.dataset.claimAnom)];
        if (!m) return;
        const pdvDigits = normalizePdvNumber(m.operator.pdv || m.journal.pdv_numero);
        const pdvInfo = pdvDigits ? state.pdvMap.get(pdvDigits) : null;
        openReclamationPrefilled({
          operation_id: m.journal.id || null,
          pdv_numero: pdvDigits,
          contact_nom: pdvInfo?.responsable || m.journal.created_by_name || '',
          categorie: m.kind === 'near_pdv' ? 'erreur_numero_pdv' : 'ecart_montant',
          montant_declare: Number(m.journal.montant) || 0,
          montant_operateur: Number(m.operator.montant) || 0,
          reference_op: m.operator.reference || m.journal.reference_op || '',
          description: m.note || `Écart constaté entre journal (${formatF(m.journal.montant)}) et opérateur (${formatF(m.operator.montant)})`,
        });
      });
    });
    return;
  }

  if (state.reconcileTab === 'missing_operator') {
    thead.innerHTML =
      '<tr><th>Heure</th><th>Opération</th><th>PDV / compte</th><th class="num">Montant</th><th>Réf.</th><th style="text-align:right">Action</th></tr>';
    if (res.missingInOperator.length === 0) {
      tbody.innerHTML = '<tr><td colspan="6" class="empty-cell">Toutes les opérations UV du journal figurent dans le fichier opérateur.</td></tr>';
      return;
    }
    tbody.innerHTML = res.missingInOperator
      .map(
        (j, idx) => `
      <tr>
        <td>${esc(j.heure || '—')}</td>
        <td>${esc(getOpMeta(j.type_op).shortLabel)}</td>
        <td><strong>${esc(j.pdv_numero ? formatPdvNumber(j.pdv_numero) : j.compte_libelle || '—')}</strong></td>
        <td class="num">${formatF(j.montant)}</td>
        <td><code>${esc(j.reference_op || '—')}</code></td>
        <td class="cell-actions">
          <button type="button" class="btn btn-sm btn-primary" data-claim-unconfirmed="${idx}">Réclamer</button>
        </td>
      </tr>`
      )
      .join('');

    tbody.querySelectorAll('[data-claim-unconfirmed]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const j = res.missingInOperator[Number(btn.dataset.claimUnconfirmed)];
        if (!j) return;
        const pdvInfo = j.pdv_numero ? state.pdvMap.get(j.pdv_numero) : null;
        openReclamationPrefilled({
          operation_id: j.id,
          pdv_numero: j.pdv_numero || '',
          contact_nom: pdvInfo?.responsable || j.created_by_name || '',
          categorie: 'retour_non_confirme',
          montant_declare: j.montant,
          montant_operateur: 0,
          reference_op: j.reference_op || '',
          description: `${getOpMeta(j.type_op).shortLabel} de ${formatF(j.montant)} non confirmé dans le relevé opérateur (${j.heure || '—'}).`,
        });
      });
    });
    return;
  }

  thead.innerHTML =
    '<tr><th>Heure</th><th>PDV</th><th class="num">Montant</th><th>Réf.</th><th>Correspondance</th></tr>';
  if (res.matched.length === 0) {
    tbody.innerHTML = '<tr><td colspan="5" class="empty-cell">Aucune correspondance trouvée.</td></tr>';
    return;
  }
  tbody.innerHTML = res.matched
    .map(
      (m) => `
    <tr>
      <td>${esc(m.journal.heure || m.operator.heure || '—')}</td>
      <td><strong>${esc(m.journal.pdv_numero || m.operator.pdv || '—')}</strong></td>
      <td class="num">${formatF(m.operator.montant)}</td>
      <td><code>${esc(m.operator.reference || m.journal.reference_op || '—')}</code></td>
      <td><span class="badge badge-ok">${esc(m.matchBy)}</span></td>
    </tr>`
    )
    .join('');
}

/* ==================== Réclamations (Simplifié) ==================== */

function setRecCategoryPill(value) {
  const catInput = document.getElementById('recCategorie');
  const val = value || 'retour_non_confirme';
  if (catInput) catInput.value = val;
  document.querySelectorAll('#recCatPills [data-rec-cat]').forEach((b) => {
    b.classList.toggle('active', b.dataset.recCat === val);
  });
}

function initReclamationsControls() {
  const form = document.getElementById('reclamationForm');
  const catInput = document.getElementById('recCategorie');
  const pdvEl = document.getElementById('recPdv');
  const contactEl = document.getElementById('recContact');
  const decEl = document.getElementById('recMontantDeclare');
  const opEl = document.getElementById('recMontantOp');

  document.querySelectorAll('#recCatPills [data-rec-cat]').forEach((btn) => {
    btn.addEventListener('click', () => setRecCategoryPill(btn.dataset.recCat));
  });

  const fmtAmt = (el) => {
    const digits = el.value.replace(/[^\d]/g, '');
    el.value = digits === '' ? '' : formatNumberSpaced(parseInt(digits, 10));
    updateRecLiveEcart();
  };

  decEl.addEventListener('input', () => fmtAmt(decEl));
  opEl.addEventListener('input', () => fmtAmt(opEl));

  pdvEl.addEventListener('input', () => {
    pdvEl.value = formatPdvNumber(pdvEl.value);
    const digits = normalizePdvNumber(pdvEl.value);
    if (digits.length === 8 && !contactEl.value.trim()) {
      const info = state.pdvMap.get(digits);
      if (info?.responsable) contactEl.value = info.responsable;
    }
  });

  document.getElementById('recResetBtn').addEventListener('click', resetReclamationForm);
  document.getElementById('exportRecCsvBtn').addEventListener('click', exportReclamationsCsv);
  document.getElementById('recSearchInput').addEventListener('input', renderReclamationsTab);

  document.getElementById('recFilterTabs').querySelectorAll('[data-rec-filter]').forEach((btn) => {
    btn.addEventListener('click', () => {
      state.recFilter = btn.dataset.recFilter;
      document
        .getElementById('recFilterTabs')
        .querySelectorAll('[data-rec-filter]')
        .forEach((b) => b.classList.toggle('active', b === btn));
      renderReclamationsTab();
    });
  });

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const pdvRaw = pdvEl.value.trim();
    const pdvDigits = normalizePdvNumber(pdvRaw);
    if (pdvRaw !== '' && !isValidPdvNumber(pdvDigits)) {
      showToast('Le numéro PDV doit contenir 8 chiffres (ou rester vide).', 'error');
      pdvEl.focus();
      return;
    }

    const mDec = parseMontant(decEl.value) || 0;
    const mOp = parseMontant(opEl.value) || 0;
    const desc = form.elements.description.value.trim();
    if (!desc) {
      showToast('Veuillez saisir une courte explication.', 'error');
      return;
    }

    const statut = form.elements.statut.value || 'ouverte';
    const isClosed = statut === 'resolue' || statut === 'rejetee';
    const actor = state.user?.nom || state.user?.username || '';
    const existingId = form.elements.id.value.trim();
    const existing = existingId ? state.reclamations.find((x) => x.id === existingId) : null;

    await saveReclamationLocal({
      id: existingId || undefined,
      numero_dossier: form.elements.numero_dossier.value.trim() || undefined,
      journee: existing ? existing.journee : state.journee,
      tete_de_pont_id: existing ? existing.tete_de_pont_id : state.teteDePontId,
      operation_id: form.elements.operation_id.value.trim() || null,
      pdv_numero: pdvDigits,
      contact_nom: contactEl.value.trim() || (pdvDigits ? state.pdvMap.get(pdvDigits)?.responsable || '' : ''),
      categorie: catInput.value || 'retour_non_confirme',
      montant_declare: mDec,
      montant_operateur: mOp,
      ecart: mDec - mOp,
      reference_op: form.elements.reference_op.value.trim(),
      description: desc,
      statut,
      resolution_note: form.elements.resolution_note.value.trim(),
      created_by_name: existing ? existing.created_by_name : actor,
      resolved_by_name: isClosed ? actor : '',
      resolved_at: isClosed ? new Date().toISOString() : null,
      created_at: existing ? existing.created_at : new Date().toISOString(),
    });

    resetReclamationForm();
    await refreshCurrentDay();
    if (!state.offlineMode) scheduleSync(250);
    else refreshPendingBadge();
    showToast(existing ? 'Réclamation mise à jour.' : 'Réclamation enregistrée.');
  });
}

function updateRecLiveEcart() {
  const mDec = parseMontant(document.getElementById('recMontantDeclare').value) || 0;
  const mOp = parseMontant(document.getElementById('recMontantOp').value) || 0;
  const el = document.getElementById('recEcartLive');
  el.textContent = mOp > 0 ? `Écart : ${formatF(mDec - mOp, { signed: true })}` : '';
}

function resetReclamationForm() {
  const form = document.getElementById('reclamationForm');
  form.reset();
  form.elements.id.value = '';
  form.elements.numero_dossier.value = '';
  form.elements.operation_id.value = '';
  form.elements.statut.value = 'ouverte';
  setRecCategoryPill('retour_non_confirme');
  const extra = document.getElementById('recExtraDetails');
  if (extra) extra.open = false;
  document.getElementById('recSubmitBtn').textContent = 'Enregistrer la réclamation';
  document.getElementById('recEcartLive').textContent = '';
}

function openReclamationPrefilled(data) {
  switchMainTab('reclamations');
  const form = document.getElementById('reclamationForm');
  form.elements.id.value = data.id || '';
  form.elements.numero_dossier.value = data.numero_dossier || '';
  form.elements.operation_id.value = data.operation_id || '';
  setRecCategoryPill(data.categorie || 'retour_non_confirme');
  form.elements.pdv_numero.value = data.pdv_numero ? formatPdvNumber(data.pdv_numero) : '';
  form.elements.contact_nom.value = data.contact_nom || '';
  form.elements.montant_declare.value = data.montant_declare ? formatNumberSpaced(data.montant_declare) : '0';
  form.elements.montant_operateur.value = data.montant_operateur ? formatNumberSpaced(data.montant_operateur) : '';
  form.elements.reference_op.value = data.reference_op || '';
  form.elements.description.value = data.description || '';
  form.elements.statut.value = data.statut || 'ouverte';
  form.elements.resolution_note.value = data.resolution_note || '';
  const extra = document.getElementById('recExtraDetails');
  if (extra) {
    extra.open = Boolean(data.id || data.montant_operateur || data.reference_op || data.resolution_note);
  }
  document.getElementById('recSubmitBtn').textContent = data.id
    ? 'Mettre à jour'
    : 'Enregistrer la réclamation';
  updateRecLiveEcart();
  form.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function renderReclamationsTab() {
  const all = state.reclamations || [];
  const activeList = all.filter((r) => r.statut === 'ouverte' || r.statut === 'en_cours');
  const activeCount = activeList.length;
  const activeEcartSum = activeList.reduce((acc, r) => acc + Math.abs(Number(r.ecart) || 0), 0);

  const navBadge = document.getElementById('reclamationsNavBadge');
  if (navBadge) {
    navBadge.textContent = String(activeCount);
    navBadge.classList.toggle('hidden', activeCount === 0);
  }

  const headerSum = document.getElementById('recHeaderSummary');
  if (headerSum) {
    headerSum.textContent =
      activeCount > 0
        ? `${activeCount} ouverte${activeCount > 1 ? 's' : ''} · ${formatF(activeEcartSum)}`
        : 'Aucune ouverte';
    headerSum.className = `badge ${activeCount > 0 ? 'badge-danger' : 'badge-ok'}`;
  }

  const q = (document.getElementById('recSearchInput').value || '').trim().toLowerCase();
  const filtered = all.filter((r) => {
    if (state.recFilter === 'active' && r.statut !== 'ouverte' && r.statut !== 'en_cours') return false;
    if (state.recFilter === 'resolue' && r.statut !== 'resolue') return false;
    if (!q) return true;
    const hay = [
      r.numero_dossier,
      r.journee,
      r.pdv_numero,
      r.contact_nom,
      getRecCategoryLabel(r.categorie),
      r.reference_op,
      r.description,
      r.resolution_note,
    ]
      .join(' ')
      .toLowerCase();
    return hay.includes(q);
  });

  const tbody = document.getElementById('reclamationsTableBody');
  if (filtered.length === 0) {
    tbody.innerHTML = '<tr><td colspan="5" class="empty-cell">Aucune réclamation dans cette vue.</td></tr>';
    return;
  }

  const readOnlyRec = isConsulter();
  const recFormCard = document.getElementById('recFormCard');
  if (recFormCard) recFormCard.classList.toggle('hidden', readOnlyRec);

  tbody.innerHTML = filtered
    .map((r) => {
      const st = getRecStatutMeta(r.statut);
      const isOpen = r.statut === 'ouverte' || r.statut === 'en_cours';
      const pendingDot =
        r._sync_status === 'pending'
          ? '<span class="pending-mark" title="En attente de synchronisation"></span>'
          : '';
      return `
        <tr>
          <td>
            ${pendingDot}<strong>${esc(r.pdv_numero ? formatPdvNumber(r.pdv_numero) : '—')}</strong>
            <span class="cell-sub">${esc(r.journee)}${r.contact_nom ? ` · ${esc(r.contact_nom)}` : ''}</span>
          </td>
          <td>
            <strong>${esc(getRecCategoryLabel(r.categorie))}</strong>
            <span class="cell-sub">${esc(r.description)}</span>
            ${r.reference_op ? `<span class="cell-sub">Réf. <code>${esc(r.reference_op)}</code></span>` : ''}
            ${r.resolution_note ? `<span class="cell-sub" style="color:var(--ok)">${esc(r.resolution_note)}</span>` : ''}
          </td>
          <td class="num">
            <strong style="color:${r.ecart !== 0 ? 'var(--danger)' : 'var(--ok)'}">${formatF(r.ecart)}</strong>
            ${r.montant_operateur > 0 ? `<span class="cell-sub">Opé. ${formatF(r.montant_operateur)}</span>` : ''}
          </td>
          <td><span class="badge ${st.badgeClass}">${esc(st.label)}</span></td>
          <td class="cell-actions no-print">
            ${!readOnlyRec && isOpen ? `<button type="button" class="btn-link" data-rec-resolve="${esc(r.id)}">Résoudre</button>` : ''}
            ${!readOnlyRec ? `<button type="button" class="btn-link" data-rec-edit="${esc(r.id)}">Modifier</button>` : ''}
            <button type="button" class="btn-link" data-rec-print="${esc(r.id)}">Imprimer</button>
          </td>
        </tr>`;
    })
    .join('');

  tbody.querySelectorAll('[data-rec-edit]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const r = state.reclamations.find((x) => x.id === btn.dataset.recEdit);
      if (r) openReclamationPrefilled(r);
    });
  });

  tbody.querySelectorAll('[data-rec-resolve]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const r = state.reclamations.find((x) => x.id === btn.dataset.recResolve);
      if (!r) return;
      const note = prompt(`Note de résolution pour ${r.numero_dossier} :`, r.resolution_note || 'Vérifié et régularisé');
      if (note === null) return;
      await saveReclamationLocal({
        ...r,
        statut: 'resolue',
        resolution_note: note.trim(),
        resolved_by_name: state.user?.nom || state.user?.username || '',
        resolved_at: new Date().toISOString(),
      });
      await refreshCurrentDay();
      if (!state.offlineMode) scheduleSync(250);
      else refreshPendingBadge();
      showToast(`Réclamation ${r.numero_dossier} marquée résolue.`);
    });
  });

  tbody.querySelectorAll('[data-rec-print]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const r = state.reclamations.find((x) => x.id === btn.dataset.recPrint);
      if (r) printSingleReclamation(r);
    });
  });
}

function printSingleReclamation(r) {
  const tdp = state.tetesDePont.find((t) => t.id === r.tete_de_pont_id);
  const st = getRecStatutMeta(r.statut);
  const sheet = document.getElementById('sessionPrintSheet');
  sheet.innerHTML = `
    <div class="sps-header">
      <div>
        <h1>Fiche de réclamation — ${esc(r.numero_dossier)}</h1>
        <div class="sps-meta">
          Tête de pont : <strong>${esc(tdp ? `${tdp.nom} (${tdp.code})` : r.tete_de_pont_id)}</strong>
          ${tdp?.numero ? ` · SIM : <strong>${esc(formatPdvNumber(tdp.numero))}</strong>` : ''}
          · Journée : <strong>${esc(r.journee)}</strong>
          · Statut : <strong>${esc(st.label.toUpperCase())}</strong>
        </div>
      </div>
      <div class="sps-meta" style="text-align:right">
        Imprimé le<br>${esc(new Date().toLocaleString('fr-FR'))}
      </div>
    </div>

    <div class="sps-grid">
      <div class="sps-box">
        <h3>Identification</h3>
        <div class="sps-row"><span>N° PDV concerné</span><span>${esc(r.pdv_numero ? formatPdvNumber(r.pdv_numero) : '—')}</span></div>
        <div class="sps-row"><span>Contact / Responsable</span><span>${esc(r.contact_nom || '—')}</span></div>
        <div class="sps-row"><span>Catégorie</span><span>${esc(getRecCategoryLabel(r.categorie))}</span></div>
        <div class="sps-row"><span>Référence opérateur</span><span>${esc(r.reference_op || '—')}</span></div>
        <div class="sps-row"><span>Ouverte par</span><span>${esc(r.created_by_name || '—')}</span></div>
      </div>

      <div class="sps-box">
        <h3>Montants &amp; Écart</h3>
        <div class="sps-row"><span>Montant déclaré / saisi</span><span>${formatF(r.montant_declare)}</span></div>
        <div class="sps-row"><span>Montant constaté opérateur</span><span>${formatF(r.montant_operateur)}</span></div>
        <div class="sps-row"><span>Écart constaté</span><span>${formatF(r.ecart, { signed: true })}</span></div>
      </div>
    </div>

    <div class="sps-box" style="margin-bottom:12px">
      <h3>Description / Preuve</h3>
      <p style="margin:0;font-size:13px">${esc(r.description || '—')}</p>
    </div>

    ${
      r.resolution_note || r.resolved_by_name
        ? `<div class="sps-box">
             <h3>Résolution</h3>
             <p style="margin:0;font-size:13px">${esc(r.resolution_note || '—')}</p>
             <div class="sps-meta" style="margin-top:6px">Clôturée par : ${esc(r.resolved_by_name || '—')}</div>
           </div>`
        : ''
    }

    <div class="sps-signatures">
      <div class="sps-sig-box">Signature Responsable Tête de pont</div>
      <div class="sps-sig-box">Visa Direction / Opérateur / PDV</div>
    </div>
  `;
  document.body.classList.add('printing-session-sheet');
  window.print();
}

function exportReclamationsCsv() {
  const rows = state.reclamations || [];
  if (rows.length === 0) {
    showToast('Aucune réclamation à exporter.', 'error');
    return;
  }
  const lines = [
    ['Dossier', 'Journee', 'PDV', 'Contact', 'Categorie', 'Montant declare', 'Montant operateur', 'Ecart', 'Reference', 'Statut', 'Description', 'Resolution'].join(';'),
    ...rows.map((r) =>
      [
        r.numero_dossier,
        r.journee,
        r.pdv_numero,
        `"${String(r.contact_nom || '').replace(/"/g, '""')}"`,
        `"${getRecCategoryLabel(r.categorie).replace(/"/g, '""')}"`,
        r.montant_declare,
        r.montant_operateur,
        r.ecart,
        `"${String(r.reference_op || '').replace(/"/g, '""')}"`,
        r.statut,
        `"${String(r.description || '').replace(/"/g, '""')}"`,
        `"${String(r.resolution_note || '').replace(/"/g, '""')}"`,
      ].join(';')
    ),
  ];
  const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `reclamations_${todayIso()}.csv`;
  a.click();
  URL.revokeObjectURL(url);
}

/* ==================== Bilan (Libellé · Crédit · Débit) ==================== */

function initBilanControls() {
  const scopeTabs = document.getElementById('bilanScopeTabs');
  const modeTabs = document.getElementById('bilanModeTabs');
  const periodSelect = document.getElementById('bilanPeriodSelect');
  const periodBar = document.getElementById('bilanPeriodBar');

  scopeTabs.querySelectorAll('[data-bilan-scope]').forEach((btn) => {
    btn.addEventListener('click', () => {
      state.bilanScope = btn.dataset.bilanScope;
      scopeTabs.querySelectorAll('[data-bilan-scope]').forEach((b) => b.classList.toggle('active', b === btn));
      renderBilanTab();
    });
  });

  modeTabs.querySelectorAll('[data-bilan-mode]').forEach((btn) => {
    btn.addEventListener('click', () => {
      state.bilanMode = btn.dataset.bilanMode;
      modeTabs.querySelectorAll('[data-bilan-mode]').forEach((b) => b.classList.toggle('active', b === btn));
      renderBilanTab();
    });
  });

  periodSelect.addEventListener('change', () => {
    state.bilanPeriod = periodSelect.value;
    periodBar.classList.toggle('hidden', state.bilanPeriod !== 'period');
    renderBilanTab();
  });

  document.getElementById('bilanApplyPeriodBtn').addEventListener('click', () => {
    renderBilanTab();
  });

  document.getElementById('exportBilanCsvBtn').addEventListener('click', exportBilanCsv);

  document.getElementById('printBilanBtn').addEventListener('click', () => {
    const tdp = state.tetesDePont.find((t) => t.id === state.teteDePontId);
    const scopeLabel =
      state.bilanScope === 'caisse' ? 'Caisse (Espèces)' : state.bilanScope === 'uv' ? 'Stock UV' : 'Global (Espèces + UV)';
    const periodLabel =
      state.bilanPeriod === 'period'
        ? `Période du ${document.getElementById('bilanFromInput').value} au ${document.getElementById('bilanToInput').value}`
        : `Journée : ${state.journee}`;
    document.getElementById('printMeta').textContent =
      `Bilan (${scopeLabel}) · ${periodLabel} · Tête de pont : ${tdp ? `${tdp.nom} (${tdp.code})` : state.teteDePontId}` +
      ` · Imprimé le ${new Date().toLocaleString('fr-FR')}`;
    document.body.classList.add('printing-bilan');
    window.print();
  });
}

async function renderBilanTab() {
  const tbody = document.getElementById('bilanTableBody');
  if (!tbody) return;

  let ops = [];
  let openingCash = 0;
  let openingUv = 0;
  let includeOpening = true;
  let multiDay = false;
  let periodText = `Journée du ${state.journee}`;

  if (state.bilanPeriod === 'period') {
    const fromIso = document.getElementById('bilanFromInput').value || state.journee;
    const toIso = document.getElementById('bilanToInput').value || state.journee;
    if (fromIso > toIso) {
      tbody.innerHTML = '<tr><td colspan="3" class="empty-cell">La date de début doit être antérieure ou égale à la date de fin.</td></tr>';
      return;
    }
    const allOps = await getAllOperations();
    ops = allOps.filter(
      (op) =>
        !op.deleted_at &&
        op.tete_de_pont_id === state.teteDePontId &&
        op.journee >= fromIso &&
        op.journee <= toIso
    );
    includeOpening = false;
    multiDay = fromIso !== toIso;
    periodText = fromIso === toIso ? `Journée du ${fromIso}` : `Période du ${fromIso} au ${toIso}`;
  } else {
    ops = state.dayOperations || [];
    if (state.activeSession) {
      openingCash = Number(state.activeSession.solde_ouv_especes) || 0;
      openingUv = Number(state.activeSession.solde_ouv_uv) || 0;
    } else if (state.daySessions && state.daySessions.length > 0) {
      const firstSession = [...state.daySessions].sort((a, b) => (a.numero || 0) - (b.numero || 0))[0];
      openingCash = Number(firstSession.solde_ouv_especes) || 0;
      openingUv = Number(firstSession.solde_ouv_uv) || 0;
    } else if (state.cloture) {
      openingCash = Number(state.cloture.fond_caisse) || 0;
      openingUv = Number(state.cloture.stock_uv_debut) || 0;
    }
  }

  const bilan = computeBilan(ops, {
    scope: state.bilanScope,
    mode: state.bilanMode,
    openingCash,
    openingUv,
    includeOpening,
    pdvMap: state.pdvMap,
    multiDay,
  });

  state.lastBilanData = { ...bilan, periodText };

  const scopeTitle =
    state.bilanScope === 'caisse' ? 'Espèces (Caisse)' : state.bilanScope === 'uv' ? 'Stock UV' : 'Espèces + UV';
  const tdp = state.tetesDePont.find((t) => t.id === state.teteDePontId);

  const badge = document.getElementById('bilanSoldeBadge');
  badge.textContent = `Solde : ${formatF(bilan.solde)}`;
  badge.className = `badge ${bilan.solde > 0 ? 'badge-ok' : bilan.solde < 0 ? 'badge-danger' : 'badge-muted'}`;

  document.getElementById('bilanSubtitle').textContent = `${scopeTitle} · ${periodText}${tdp ? ` · ${tdp.nom}` : ''}`;

  // Cartes synthétiques : Solde Espèces, Solde UV et Solde Total
  document.getElementById('bilanKpiEsp').textContent = formatF(bilan.cash.solde);
  document.getElementById('bilanKpiEspMeta').textContent = includeOpening
    ? `Ouv. ${formatF(bilan.cash.opening)} · Crédit +${formatF(bilan.cash.entrees)} · Débit −${formatF(bilan.cash.sorties)}`
    : `Mouvements : Crédit +${formatF(bilan.cash.entrees)} · Débit −${formatF(bilan.cash.sorties)}`;

  document.getElementById('bilanKpiUv').textContent = formatF(bilan.uv.solde);
  document.getElementById('bilanKpiUvMeta').textContent = includeOpening
    ? `Ouv. ${formatF(bilan.uv.opening)} · Crédit +${formatF(bilan.uv.entrees)} · Débit −${formatF(bilan.uv.sorties)}`
    : `Mouvements : Crédit +${formatF(bilan.uv.entrees)} · Débit −${formatF(bilan.uv.sorties)}`;

  document.getElementById('bilanKpiTotal').textContent = formatF(bilan.totalPatrimoine);
  document.getElementById('bilanKpiTotalMeta').textContent = `Crédit PDV accordé : ${formatF(bilan.creditAccorde)}`;

  if (bilan.rows.length === 0) {
    tbody.innerHTML = '<tr><td colspan="3" class="empty-cell">Aucun mouvement validé sur cette sélection.</td></tr>';
  } else {
    tbody.innerHTML = bilan.rows
      .map(
        (r) => `
        <tr class="${r.isOpening ? 'bilan-row-opening' : ''}">
          <td>
            <strong>${esc(r.libelle)}</strong>
            ${r.sub ? `<span class="cell-sub">${esc(r.sub)}</span>` : ''}
          </td>
          <td class="num bilan-credit">${r.credit > 0 ? formatF(r.credit) : '—'}</td>
          <td class="num bilan-debit">${r.debit > 0 ? formatF(r.debit) : '—'}</td>
        </tr>`
      )
      .join('');
  }

  document.getElementById('bilanTotalCredit').textContent = formatF(bilan.totalCredit);
  document.getElementById('bilanTotalDebit').textContent = formatF(bilan.totalDebit);

  const setSoldeCells = (creditId, debitId, value) => {
    const cEl = document.getElementById(creditId);
    const dEl = document.getElementById(debitId);
    if (value >= 0) {
      cEl.textContent = formatF(value);
      dEl.textContent = '—';
    } else {
      cEl.textContent = '—';
      dEl.textContent = formatF(-value);
    }
  };

  const espRow = document.getElementById('bilanSoldeEspRow');
  const uvRow = document.getElementById('bilanSoldeUvRow');
  const mainLabel = document.getElementById('bilanSoldeLabel');

  if (state.bilanScope === 'global') {
    espRow.classList.remove('hidden');
    uvRow.classList.remove('hidden');
    setSoldeCells('bilanSoldeEspCredit', 'bilanSoldeEspDebit', bilan.cash.solde);
    setSoldeCells('bilanSoldeUvCredit', 'bilanSoldeUvDebit', bilan.uv.solde);
    mainLabel.textContent = 'Solde Total (Espèces + UV)';
    setSoldeCells('bilanSoldeCredit', 'bilanSoldeDebit', bilan.solde);
  } else {
    espRow.classList.add('hidden');
    uvRow.classList.add('hidden');
    mainLabel.textContent = state.bilanScope === 'caisse' ? 'Solde Espèces (Caisse)' : 'Solde UV (Stock)';
    setSoldeCells('bilanSoldeCredit', 'bilanSoldeDebit', bilan.solde);
  }

  document.getElementById('bilanFooterMeta').textContent =
    `${bilan.opsCount} opération(s) validée(s) · ${bilan.rows.length} ligne(s) affichée(s)`;
}

function exportBilanCsv() {
  const data = state.lastBilanData;
  if (!data || data.rows.length === 0) {
    showToast('Aucune ligne de bilan à exporter.', 'error');
    return;
  }
  const soldeRow = (label, val) => [label, val >= 0 ? val : 0, val < 0 ? -val : 0].join(';');
  const footerLines = [
    ['Total', data.totalCredit, data.totalDebit].join(';'),
    ...(state.bilanScope === 'global'
      ? [
          soldeRow('Solde Especes (Caisse)', data.cash.solde),
          soldeRow('Solde UV (Stock)', data.uv.solde),
          soldeRow('Solde Total (Especes + UV)', data.solde),
        ]
      : [
          soldeRow(
            state.bilanScope === 'caisse' ? 'Solde Especes (Caisse)' : 'Solde UV (Stock)',
            data.solde
          ),
        ]),
  ];
  const lines = [
    ['Libelle', 'Credit', 'Debit'].join(';'),
    ...data.rows.map((r) =>
      [
        `"${String(r.libelle + (r.sub ? ` (${r.sub})` : '')).replace(/"/g, '""')}"`,
        r.credit || 0,
        r.debit || 0,
      ].join(';')
    ),
    ...footerLines,
  ];
  const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = `bilan_${state.bilanScope}_${state.journee}.csv`;
  a.click();
  URL.revokeObjectURL(url);
}

bootstrap();
