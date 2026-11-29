/**
 * Base locale IndexedDB (Offline-First) + File d'attente de synchronisation
 */

const DB_NAME = 'caisse_uv_offline_db';
const DB_VERSION = 3;

let dbPromise = null;

export function openLocalDb() {
  if (dbPromise) return dbPromise;
  dbPromise = new Promise((resolve, reject) => {
    const req = indexedDB.open(DB_NAME, DB_VERSION);
    req.onupgradeneeded = (ev) => {
      const db = ev.target.result;

      if (!db.objectStoreNames.contains('tetes_de_pont')) {
        db.createObjectStore('tetes_de_pont', { keyPath: 'id' });
      }
      if (!db.objectStoreNames.contains('pdvs')) {
        db.createObjectStore('pdvs', { keyPath: 'numero' });
      }
      if (!db.objectStoreNames.contains('operations')) {
        const store = db.createObjectStore('operations', { keyPath: 'id' });
        store.createIndex('by_journee_tdp', ['journee', 'tete_de_pont_id'], { unique: false });
        store.createIndex('by_journee', 'journee', { unique: false });
      }
      if (!db.objectStoreNames.contains('clotures')) {
        db.createObjectStore('clotures', { keyPath: 'id' });
      }
      if (!db.objectStoreNames.contains('sessions')) {
        const sStore = db.createObjectStore('sessions', { keyPath: 'id' });
        sStore.createIndex('by_journee_tdp', ['journee', 'tete_de_pont_id'], { unique: false });
        sStore.createIndex('by_tdp', 'tete_de_pont_id', { unique: false });
      }
      if (!db.objectStoreNames.contains('reclamations')) {
        const rStore = db.createObjectStore('reclamations', { keyPath: 'id' });
        rStore.createIndex('by_tdp', 'tete_de_pont_id', { unique: false });
      }
      if (!db.objectStoreNames.contains('sync_queue')) {
        db.createObjectStore('sync_queue', { keyPath: 'seq', autoIncrement: true });
      }
      if (!db.objectStoreNames.contains('meta')) {
        db.createObjectStore('meta', { keyPath: 'key' });
      }
    };
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
  });
  return dbPromise;
}

function txRun(storeNames, mode, fn) {
  return openLocalDb().then(
    (db) =>
      new Promise((resolve, reject) => {
        const tx = db.transaction(storeNames, mode);
        let result;
        tx.oncomplete = () => resolve(result);
        tx.onerror = () => reject(tx.error);
        tx.onabort = () => reject(tx.error || new Error('Transaction IndexedDB annulée'));
        const stores = Array.isArray(storeNames)
          ? storeNames.map((n) => tx.objectStore(n))
          : tx.objectStore(storeNames);
        try {
          const maybePromise = fn(stores, tx);
          if (maybePromise && typeof maybePromise.then === 'function') {
            maybePromise.then((v) => {
              result = v;
            }, reject);
          } else {
            result = maybePromise;
          }
        } catch (err) {
          reject(err);
        }
      })
  );
}

function reqToPromise(req) {
  return new Promise((resolve, reject) => {
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
  });
}

export function generateUuid() {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return 'op-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 10);
}

/* ==================== Meta / Session ==================== */

export async function getMeta(key, fallback = null) {
  const db = await openLocalDb();
  const tx = db.transaction('meta', 'readonly');
  const row = await reqToPromise(tx.objectStore('meta').get(key));
  return row ? row.value : fallback;
}

export async function setMeta(key, value) {
  await txRun('meta', 'readwrite', (store) => {
    store.put({ key, value });
  });
}

export async function clearAuthMeta() {
  await txRun('meta', 'readwrite', (store) => {
    store.delete('auth_token');
    store.delete('auth_user');
    store.delete('auth_expires_at');
  });
}

/* ==================== Lectures locales ==================== */

export async function getAllTetesDePont() {
  const db = await openLocalDb();
  const rows = await reqToPromise(db.transaction('tetes_de_pont', 'readonly').objectStore('tetes_de_pont').getAll());
  return rows.sort((a, b) => (a.nom || '').localeCompare(b.nom || ''));
}

export async function getAllPdvs() {
  const db = await openLocalDb();
  const rows = await reqToPromise(db.transaction('pdvs', 'readonly').objectStore('pdvs').getAll());
  return rows.sort((a, b) => (a.numero || '').localeCompare(b.numero || ''));
}

export async function getOperationsForDay(journee, teteDePontId) {
  const db = await openLocalDb();
  const store = db.transaction('operations', 'readonly').objectStore('operations');
  const index = store.index('by_journee_tdp');
  const rows = await reqToPromise(index.getAll([journee, teteDePontId]));
  return rows
    .filter((op) => !op.deleted_at)
    .sort((a, b) => {
      const ca = a.created_at || a.updated_at || '';
      const cb = b.created_at || b.updated_at || '';
      const ha = a.heure || '99:99';
      const hb = b.heure || '99:99';
      if (ha !== hb) return ha.localeCompare(hb);
      return ca.localeCompare(cb);
    });
}

export async function getAllOperations() {
  const db = await openLocalDb();
  return reqToPromise(db.transaction('operations', 'readonly').objectStore('operations').getAll());
}

export async function getCloture(journee, teteDePontId) {
  const db = await openLocalDb();
  const id = `${journee}__${teteDePontId}`;
  return reqToPromise(db.transaction('clotures', 'readonly').objectStore('clotures').get(id));
}

export async function getSessionsForDay(journee, teteDePontId) {
  const db = await openLocalDb();
  const store = db.transaction('sessions', 'readonly').objectStore('sessions');
  const rows = await reqToPromise(store.index('by_journee_tdp').getAll([journee, teteDePontId]));
  return rows.sort((a, b) => (b.numero || 0) - (a.numero || 0) || (b.opened_at || '').localeCompare(a.opened_at || ''));
}

export async function getSessionsForTdp(teteDePontId) {
  const db = await openLocalDb();
  const store = db.transaction('sessions', 'readonly').objectStore('sessions');
  const rows = await reqToPromise(store.index('by_tdp').getAll(teteDePontId));
  return rows.sort(
    (a, b) =>
      (b.journee || '').localeCompare(a.journee || '') ||
      (b.numero || 0) - (a.numero || 0) ||
      (b.opened_at || '').localeCompare(a.opened_at || '')
  );
}

function numOrNull(v) {
  return v !== null && v !== undefined && v !== '' && Number.isFinite(Number(v)) ? Number(v) : null;
}

export async function saveSessionLocal(sessionInput) {
  const now = new Date().toISOString();
  const session = {
    id: sessionInput.id || 'ses-' + generateUuid(),
    journee: sessionInput.journee,
    tete_de_pont_id: sessionInput.tete_de_pont_id,
    numero: Math.max(1, Number(sessionInput.numero) || 1),
    libelle: String(sessionInput.libelle || `Session #${sessionInput.numero || 1}`).trim(),
    statut: sessionInput.statut === 'fermee' ? 'fermee' : 'ouverte',
    opened_at: sessionInput.opened_at || now,
    closed_at: sessionInput.closed_at || null,
    opened_by_name: String(sessionInput.opened_by_name || '').trim(),
    closed_by_name: String(sessionInput.closed_by_name || '').trim(),
    solde_ouv_especes: Math.max(0, Number(sessionInput.solde_ouv_especes) || 0),
    solde_ouv_uv: Math.max(0, Number(sessionInput.solde_ouv_uv) || 0),
    solde_ferm_especes:
      sessionInput.solde_ferm_especes !== null && sessionInput.solde_ferm_especes !== undefined
        ? Number(sessionInput.solde_ferm_especes)
        : null,
    solde_ferm_uv:
      sessionInput.solde_ferm_uv !== null && sessionInput.solde_ferm_uv !== undefined
        ? Number(sessionInput.solde_ferm_uv)
        : null,
    theorique_especes:
      sessionInput.theorique_especes !== null && sessionInput.theorique_especes !== undefined
        ? Number(sessionInput.theorique_especes)
        : null,
    theorique_uv:
      sessionInput.theorique_uv !== null && sessionInput.theorique_uv !== undefined
        ? Number(sessionInput.theorique_uv)
        : null,
    ecart_especes:
      sessionInput.ecart_especes !== null && sessionInput.ecart_especes !== undefined
        ? Number(sessionInput.ecart_especes)
        : null,
    ecart_uv:
      sessionInput.ecart_uv !== null && sessionInput.ecart_uv !== undefined
        ? Number(sessionInput.ecart_uv)
        : null,
    note: String(sessionInput.note || '').trim(),
    previous_session_id: sessionInput.previous_session_id || null,
    report_ref_especes: numOrNull(sessionInput.report_ref_especes),
    report_ref_uv: numOrNull(sessionInput.report_ref_uv),
    ecart_report_especes: numOrNull(sessionInput.ecart_report_especes),
    ecart_report_uv: numOrNull(sessionInput.ecart_report_uv),
    motif_report: String(sessionInput.motif_report || '').trim(),
    updated_at: now,
    _sync_status: 'pending',
  };

  await txRun(['sessions', 'sync_queue'], 'readwrite', ([sesStore, qStore]) => {
    sesStore.put(session);
    qStore.add({
      entity: 'session',
      action: 'upsert',
      entity_id: session.id,
      payload: session,
      created_at: now,
      retries: 0,
      last_error: null,
    });
  });

  return session;
}

export async function getAllReclamations() {
  const db = await openLocalDb();
  const rows = await reqToPromise(db.transaction('reclamations', 'readonly').objectStore('reclamations').getAll());
  return rows.sort(
    (a, b) =>
      (b.journee || '').localeCompare(a.journee || '') ||
      (b.created_at || '').localeCompare(a.created_at || '')
  );
}

export async function saveReclamationLocal(recInput) {
  const now = new Date().toISOString();
  const dateCompact = String(recInput.journee || now.slice(0, 10)).replace(/-/g, '');
  const randCode = Math.random().toString(36).slice(2, 6).toUpperCase();
  const montantDeclare = Math.max(0, Number(recInput.montant_declare) || 0);
  const montantOp = Math.max(0, Number(recInput.montant_operateur) || 0);

  const rec = {
    id: recInput.id || 'rec-' + generateUuid(),
    numero_dossier: recInput.numero_dossier || `REC-${dateCompact}-${randCode}`,
    journee: recInput.journee,
    tete_de_pont_id: recInput.tete_de_pont_id,
    operation_id: recInput.operation_id || null,
    pdv_numero: String(recInput.pdv_numero || '').replace(/\D/g, ''),
    contact_nom: String(recInput.contact_nom || '').trim(),
    categorie: recInput.categorie || 'retour_non_confirme',
    montant_declare: montantDeclare,
    montant_operateur: montantOp,
    ecart:
      recInput.ecart !== undefined && recInput.ecart !== null
        ? Number(recInput.ecart)
        : montantDeclare - montantOp,
    reference_op: String(recInput.reference_op || '').trim(),
    description: String(recInput.description || '').trim(),
    statut: recInput.statut || 'ouverte',
    resolution_note: String(recInput.resolution_note || '').trim(),
    created_by_name: String(recInput.created_by_name || '').trim(),
    resolved_by_name: String(recInput.resolved_by_name || '').trim(),
    resolved_at: recInput.resolved_at || null,
    created_at: recInput.created_at || now,
    updated_at: now,
    _sync_status: 'pending',
  };

  await txRun(['reclamations', 'sync_queue'], 'readwrite', ([recStore, qStore]) => {
    recStore.put(rec);
    qStore.add({
      entity: 'reclamation',
      action: 'upsert',
      entity_id: rec.id,
      payload: rec,
      created_at: now,
      retries: 0,
      last_error: null,
    });
  });

  return rec;
}

export async function getPendingQueue() {
  const db = await openLocalDb();
  const rows = await reqToPromise(db.transaction('sync_queue', 'readonly').objectStore('sync_queue').getAll());
  return rows.sort((a, b) => a.seq - b.seq);
}

export async function getPendingCount() {
  const db = await openLocalDb();
  return reqToPromise(db.transaction('sync_queue', 'readonly').objectStore('sync_queue').count());
}

/* ==================== Écritures locales + File de synchro ==================== */

export async function saveOperationLocal(opInput) {
  const now = new Date().toISOString();
  const op = {
    id: opInput.id || generateUuid(),
    journee: opInput.journee,
    tete_de_pont_id: opInput.tete_de_pont_id,
    session_id: opInput.session_id || null,
    heure: opInput.heure || '',
    type_op: opInput.type_op,
    reglement: opInput.reglement || 'especes',
    pdv_numero: opInput.pdv_numero ? String(opInput.pdv_numero).trim() : '',
    compte_libelle: opInput.compte_libelle ? String(opInput.compte_libelle).trim() : '',
    montant: Math.max(0, Number(opInput.montant) || 0),
    reference_op: opInput.reference_op ? String(opInput.reference_op).trim() : '',
    commentaire: opInput.commentaire ? String(opInput.commentaire).trim() : '',
    statut: opInput.statut || 'validee',
    created_by_name: opInput.created_by_name ? String(opInput.created_by_name).trim() : '',
    validated_by_name: opInput.validated_by_name ? String(opInput.validated_by_name).trim() : '',
    validated_at: opInput.validated_at || null,
    deleted_at: null,
    created_at: opInput.created_at || now,
    updated_at: now,
    _sync_status: 'pending',
  };

  await txRun(['operations', 'pdvs', 'sync_queue'], 'readwrite', ([opStore, pdvStore, qStore]) => {
    opStore.put(op);
    if (op.pdv_numero) {
      const getReq = pdvStore.get(op.pdv_numero);
      getReq.onsuccess = () => {
        if (!getReq.result) {
          pdvStore.put({
            numero: op.pdv_numero,
            responsable: '',
            telephone: '',
            notes: '',
            actif: true,
            updated_at: now,
          });
        }
      };
    }
    qStore.add({
      entity: 'operation',
      action: 'upsert',
      entity_id: op.id,
      payload: op,
      created_at: now,
      retries: 0,
      last_error: null,
    });
  });

  return op;
}

export async function deleteOperationLocal(id) {
  const now = new Date().toISOString();
  const db = await openLocalDb();
  const existing = await reqToPromise(db.transaction('operations', 'readonly').objectStore('operations').get(id));
  if (!existing) return;

  const updated = {
    ...existing,
    deleted_at: now,
    updated_at: now,
    _sync_status: 'pending',
  };

  await txRun(['operations', 'sync_queue'], 'readwrite', ([opStore, qStore]) => {
    opStore.put(updated);
    qStore.add({
      entity: 'operation',
      action: 'delete',
      entity_id: id,
      payload: { id, deleted_at: now, updated_at: now },
      created_at: now,
      retries: 0,
      last_error: null,
    });
  });
}

export async function saveClotureLocal(journee, teteDePontId, patch) {
  const now = new Date().toISOString();
  const id = `${journee}__${teteDePontId}`;
  const existing = (await getCloture(journee, teteDePontId)) || {
    id,
    journee,
    tete_de_pont_id: teteDePontId,
    fond_caisse: null,
    especes_fermeture: null,
    stock_uv_debut: null,
    uv_fermeture: null,
  };

  const next = {
    ...existing,
    ...patch,
    id,
    journee,
    tete_de_pont_id: teteDePontId,
    updated_at: now,
    _sync_status: 'pending',
  };

  await txRun(['clotures', 'sync_queue'], 'readwrite', ([cloStore, qStore]) => {
    cloStore.put(next);
    qStore.add({
      entity: 'cloture',
      action: 'upsert',
      entity_id: id,
      payload: next,
      created_at: now,
      retries: 0,
      last_error: null,
    });
  });

  return next;
}

export async function savePdvLocal(pdvInput) {
  const now = new Date().toISOString();
  const pdv = {
    numero: String(pdvInput.numero || '').trim(),
    responsable: String(pdvInput.responsable || '').trim(),
    telephone: String(pdvInput.telephone || '').trim(),
    notes: String(pdvInput.notes || '').trim(),
    actif: pdvInput.actif !== false,
    updated_at: now,
    _sync_status: 'pending',
  };

  await txRun(['pdvs', 'sync_queue'], 'readwrite', ([pdvStore, qStore]) => {
    pdvStore.put(pdv);
    qStore.add({
      entity: 'pdv',
      action: 'upsert',
      entity_id: pdv.numero,
      payload: pdv,
      created_at: now,
      retries: 0,
      last_error: null,
    });
  });

  return pdv;
}

export async function saveTeteDePontLocal(tdpInput) {
  const now = new Date().toISOString();
  const code = String(tdpInput.code || '').trim();
  const id =
    tdpInput.id ||
    'tdp-' +
      code
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-|-$/g, '') +
      '-' +
      Math.random().toString(36).slice(2, 6);

  const tdp = {
    id,
    code,
    nom: String(tdpInput.nom || '').trim(),
    numero: String(tdpInput.numero || '').replace(/\D/g, '').slice(0, 8),
    sheet_name: String(tdpInput.sheet_name || code).trim(),
    actif: tdpInput.actif !== false,
    updated_at: now,
    _sync_status: 'pending',
  };

  await txRun(['tetes_de_pont', 'sync_queue'], 'readwrite', ([tdpStore, qStore]) => {
    tdpStore.put(tdp);
    qStore.add({
      entity: 'tete_de_pont',
      action: 'upsert',
      entity_id: tdp.id,
      payload: tdp,
      created_at: now,
      retries: 0,
      last_error: null,
    });
  });

  return tdp;
}

const ENTITY_STORES = {
  operation: 'operations',
  session: 'sessions',
  cloture: 'clotures',
  reclamation: 'reclamations',
  pdv: 'pdvs',
  tete_de_pont: 'tetes_de_pont',
};

const REJECTIONS_META_KEY = 'sync_rejections';

/**
 * Applique les retours d'une synchronisation serveur sans écraser les éléments
 * encore en attente dans sync_queue.
 *
 * Mutations refusées (`rejected`) :
 *  - retirées de la file (sinon renvoyées indéfiniment) ;
 *  - si le serveur renvoie sa version officielle (`server_version`), elle est rétablie localement ;
 *  - sinon (élément jamais accepté), la version locale est marquée « rejected » et exclue des calculs ;
 *  - chaque refus est journalisé dans meta.sync_rejections pour être affiché à l'utilisateur.
 */
export async function applySyncResponse({ appliedSeqs = [], rejected = [], changes = {}, serverTime = null }) {
  const previousRejections = (await getMeta(REJECTIONS_META_KEY, [])) || [];
  const pendingBefore = await getPendingQueue();
  const appliedSet = new Set(appliedSeqs);
  const queueBySeq = new Map(pendingBefore.map((q) => [q.seq, q]));
  const rejectedItems = (rejected || [])
    .filter((r) => r && r.seq !== null && r.seq !== undefined && queueBySeq.has(r.seq))
    .map((r) => ({ ...r, queueItem: queueBySeq.get(r.seq) }));
  const rejectedSet = new Set(rejectedItems.map((r) => r.seq));

  // Les éléments refusés restent protégés de l'écrasement serveur pendant ce tour :
  // la version locale (marquée « refusée ») est conservée pour que l'utilisateur décide.
  const remaining = pendingBefore.filter((q) => !appliedSet.has(q.seq));
  const pendingEntityKeys = new Set(remaining.map((q) => `${q.entity}:${q.entity_id}`));
  // Une entité encore en file (non refusée) ne doit pas être marquée refusée par une ancienne mutation.
  const stillQueuedKeys = new Set(
    remaining.filter((q) => !rejectedSet.has(q.seq)).map((q) => `${q.entity}:${q.entity_id}`)
  );

  await txRun(
    ['tetes_de_pont', 'pdvs', 'operations', 'clotures', 'sessions', 'reclamations', 'sync_queue', 'meta'],
    'readwrite',
    ([tdpStore, pdvStore, opStore, cloStore, sesStore, recStore, qStore, metaStore]) => {
      for (const seq of appliedSeqs) {
        qStore.delete(seq);
      }

      const storeByName = {
        operations: opStore,
        sessions: sesStore,
        clotures: cloStore,
        reclamations: recStore,
        pdvs: pdvStore,
        tetes_de_pont: tdpStore,
      };
      const nowIso = new Date().toISOString();
      const newRejections = [];
      for (const r of rejectedItems) {
        qStore.delete(r.seq);
        const q = r.queueItem;
        const errorText = String(r.error || 'Refusé par le serveur');
        const restored = Boolean(r.server_version && typeof r.server_version === 'object');
        newRejections.push({
          uid: `${q.seq}-${Date.now()}`,
          entity: q.entity,
          key: q.entity_id,
          action: q.action || 'upsert',
          error: errorText,
          at: nowIso,
          restored,
          payload: q.payload || null,
        });

        const keyStr = `${q.entity}:${q.entity_id}`;
        if (stillQueuedKeys.has(keyStr)) continue; // une modification plus récente est encore en file
        const store = storeByName[ENTITY_STORES[q.entity]];
        if (!store || q.entity_id === undefined || q.entity_id === null) continue;

        if (restored) {
          const sv = r.server_version;
          store.put({
            ...sv,
            ...(q.entity === 'operation'
              ? {
                  session_id: sv.session_id || null,
                  pdv_numero: sv.pdv_numero || '',
                  compte_libelle: sv.compte_libelle || '',
                  reference_op: sv.reference_op || '',
                  commentaire: sv.commentaire || '',
                  created_by_name: sv.created_by_name || '',
                  validated_by_name: sv.validated_by_name || '',
                }
              : {}),
            _sync_status: 'synced',
          });
        } else {
          const getReq = store.get(q.entity_id);
          getReq.onsuccess = () => {
            const current = getReq.result;
            if (!current) return;
            store.put({
              ...current,
              _sync_status: 'rejected',
              _sync_error: errorText,
              _sync_rejected_at: nowIso,
            });
          };
        }
      }
      if (newRejections.length > 0) {
        metaStore.put({
          key: REJECTIONS_META_KEY,
          value: [...newRejections, ...previousRejections].slice(0, 200),
        });
      }

      for (const tdp of changes.tetes_de_pont || []) {
        if (!pendingEntityKeys.has(`tete_de_pont:${tdp.id}`)) {
          tdpStore.put({ ...tdp, _sync_status: 'synced' });
        }
      }

      for (const pdv of changes.pdvs || []) {
        if (!pendingEntityKeys.has(`pdv:${pdv.numero}`)) {
          pdvStore.put({ ...pdv, _sync_status: 'synced' });
        }
      }

      for (const op of changes.operations || []) {
        if (!pendingEntityKeys.has(`operation:${op.id}`)) {
          opStore.put({
            ...op,
            session_id: op.session_id || null,
            statut: op.statut || 'validee',
            created_by_name: op.created_by_name || '',
            validated_by_name: op.validated_by_name || '',
            validated_at: op.validated_at || null,
            pdv_numero: op.pdv_numero || '',
            compte_libelle: op.compte_libelle || '',
            reference_op: op.reference_op || '',
            commentaire: op.commentaire || '',
            _sync_status: 'synced',
          });
        }
      }

      for (const clo of changes.clotures || []) {
        if (!pendingEntityKeys.has(`cloture:${clo.id}`)) {
          cloStore.put({ ...clo, _sync_status: 'synced' });
        }
      }

      for (const ses of changes.sessions || []) {
        if (!pendingEntityKeys.has(`session:${ses.id}`)) {
          sesStore.put({ ...ses, _sync_status: 'synced' });
        }
      }

      for (const rec of changes.reclamations || []) {
        if (!pendingEntityKeys.has(`reclamation:${rec.id}`)) {
          recStore.put({ ...rec, _sync_status: 'synced' });
        }
      }

      if (serverTime) {
        metaStore.put({ key: 'last_sync_at', value: serverTime });
      }
    }
  );
}

/**
 * Refus de synchronisation non encore traités par l'utilisateur,
 * avec l'état local actuel de chaque élément (`record`).
 */
export async function getRejectedItems() {
  const list = (await getMeta(REJECTIONS_META_KEY, [])) || [];
  const db = await openLocalDb();
  const out = [];
  for (const item of list) {
    const storeName = ENTITY_STORES[item.entity];
    let record = null;
    if (storeName && item.key !== undefined && item.key !== null) {
      record =
        (await reqToPromise(db.transaction(storeName, 'readonly').objectStore(storeName).get(item.key))) || null;
    }
    out.push({ ...item, record, stillRejected: Boolean(record && record._sync_status === 'rejected') });
  }
  return out;
}

/**
 * Traite un refus : le retire de la liste. Si la version locale refusée est toujours
 * présente (élément jamais accepté par le serveur), elle est supprimée et un
 * rechargement complet depuis le serveur est forcé.
 */
export async function discardRejectedItem(uid) {
  const list = (await getMeta(REJECTIONS_META_KEY, [])) || [];
  const item = list.find((x) => x.uid === uid);
  const rest = list.filter((x) => x.uid !== uid);
  const storeName = item ? ENTITY_STORES[item.entity] : null;

  await txRun(storeName ? [storeName, 'meta'] : ['meta'], 'readwrite', (stores) => {
    const metaStore = storeName ? stores[1] : stores[0];
    metaStore.put({ key: REJECTIONS_META_KEY, value: rest });
    if (!storeName) return;
    const store = stores[0];
    const getReq = store.get(item.key);
    getReq.onsuccess = () => {
      if (getReq.result && getReq.result._sync_status === 'rejected') {
        store.delete(item.key);
        metaStore.put({ key: 'last_sync_at', value: null });
      }
    };
  });
}

/**
 * Retire de la liste des refus ceux dont l'élément a été corrigé et renvoyé.
 */
export async function pruneResolvedRejections() {
  const items = await getRejectedItems();
  const keep = items.filter((x) => x.restored || x.stillRejected);
  if (keep.length !== items.length) {
    await setMeta(
      REJECTIONS_META_KEY,
      keep.map(({ record, stillRejected, ...rest }) => rest)
    );
  }
}

export async function clearSyncedStores() {
  await txRun(
    ['tetes_de_pont', 'operations', 'clotures', 'sessions', 'reclamations', 'meta'],
    'readwrite',
    ([tdpStore, opStore, cloStore, sesStore, recStore, metaStore]) => {
      tdpStore.clear();
      opStore.clear();
      cloStore.clear();
      sesStore.clear();
      recStore.clear();
      metaStore.delete('last_sync_at');
      metaStore.delete('selected_tdp_id');
    }
  );
}

/**
 * Initialise une tête de pont par défaut si l'app démarre en mode démo hors-ligne.
 */
export async function ensureDefaultTdpIfEmpty() {
  const list = await getAllTetesDePont();
  if (list.length === 0) {
    const tdp = {
      id: 'tdp-principale',
      code: 'TDP-01',
      nom: 'Tête de pont Principale',
      sheet_name: 'TDP-01',
      actif: true,
      updated_at: new Date().toISOString(),
      _sync_status: 'synced',
    };
    await txRun('tetes_de_pont', 'readwrite', (store) => {
      store.put(tdp);
    });
    return [tdp];
  }
  return list;
}
