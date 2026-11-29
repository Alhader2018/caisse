/**
 * Moteur de synchronisation bidirectionnelle Hors-ligne <-> PostgreSQL
 */

import { api } from './api.js';
import {
  applySyncResponse,
  getMeta,
  getPendingCount,
  getPendingQueue,
  setMeta,
} from './db.js';

const listeners = new Set();
let syncing = false;
let debounceTimer = null;
let pollTimer = null;

const state = {
  status: 'connecting', // connecting | synced | syncing | offline | auth_expired | error
  pending: 0,
  lastSyncAt: null,
  message: 'Connexion au registre partagé…',
  rejected: [],
};

function notify() {
  const snapshot = { ...state };
  for (const fn of listeners) {
    try {
      fn(snapshot);
    } catch (e) {
      console.error('Sync listener error:', e);
    }
  }
}

export function onSyncStatus(fn) {
  listeners.add(fn);
  fn({ ...state });
  return () => listeners.delete(fn);
}

export function getSyncState() {
  return { ...state };
}

export async function refreshPendingBadge() {
  state.pending = await getPendingCount();
  if (!navigator.onLine) {
    state.status = 'offline';
    state.message =
      state.pending > 0
        ? `Hors ligne — ${state.pending} modification${state.pending > 1 ? 's' : ''} en attente`
        : 'Hors ligne — enregistrement local actif';
  }
  notify();
}

export function scheduleSync(delayMs = 700) {
  refreshPendingBadge();
  if (debounceTimer) clearTimeout(debounceTimer);
  debounceTimer = setTimeout(() => {
    syncNow({ silent: true });
  }, delayMs);
}

export async function syncNow({ silent = false, onDataChanged = null } = {}) {
  if (syncing) return { ok: false, busy: true };

  const token = await getMeta('auth_token', null);
  const pending = await getPendingQueue();
  state.pending = pending.length;

  if (!token) {
    state.status = 'offline';
    state.message = 'Non connecté au registre partagé';
    notify();
    return { ok: false, unauthenticated: true };
  }

  if (!navigator.onLine) {
    state.status = 'offline';
    state.message =
      pending.length > 0
        ? `Hors ligne — ${pending.length} modification${pending.length > 1 ? 's' : ''} en attente`
        : 'Hors ligne — données locales à jour';
    notify();
    return { ok: false, offline: true };
  }

  syncing = true;
  if (!silent || pending.length > 0) {
    state.status = 'syncing';
    state.message =
      pending.length > 0
        ? `Synchronisation (${pending.length} en attente)…`
        : 'Synchronisation avec le registre partagé…';
    notify();
  }

  try {
    const lastSyncAt = await getMeta('last_sync_at', null);
    const res = await api.sync(lastSyncAt, pending);

    await applySyncResponse({
      appliedSeqs: res.applied_seqs || [],
      rejected: res.rejected || [],
      changes: res.changes || {},
      serverTime: res.server_time || null,
    });

    if (res.user) {
      await setMeta('auth_user', res.user);
    }

    const remaining = await getPendingCount();
    state.pending = remaining;
    state.lastSyncAt = res.server_time || new Date().toISOString();
    state.rejected = res.rejected || [];
    state.status = 'synced';
    const timeStr = new Date().toLocaleTimeString('fr-FR', { hour: '2-digit', minute: '2-digit' });
    state.message =
      remaining > 0
        ? `Synchronisé à ${timeStr} (${remaining} en attente)`
        : `Registre partagé synchronisé · ${timeStr}`;
    if (state.rejected.length > 0) {
      state.message += ` · ${state.rejected.length} modification${state.rejected.length > 1 ? 's' : ''} refusée${state.rejected.length > 1 ? 's' : ''} par le serveur`;
    }

    syncing = false;
    notify();

    if (typeof onDataChanged === 'function') {
      onDataChanged(res.changes || {});
    }
    window.dispatchEvent(new CustomEvent('caisse:synced', { detail: res }));
    return { ok: true, res };
  } catch (err) {
    syncing = false;
    state.pending = await getPendingCount();

    if (err.status === 401) {
      state.status = 'auth_expired';
      state.message = 'Session expirée — reconnectez-vous pour synchroniser';
      notify();
      window.dispatchEvent(new CustomEvent('caisse:auth-expired'));
      return { ok: false, authExpired: true };
    }

    if (err.isOffline || !navigator.onLine) {
      state.status = 'offline';
      state.message =
        state.pending > 0
          ? `Hors ligne — ${state.pending} modification${state.pending > 1 ? 's' : ''} en attente`
          : 'Hors ligne — enregistrement local actif';
      notify();
      return { ok: false, offline: true };
    }

    state.status = 'error';
    state.message = err.message || 'Erreur de synchronisation';
    notify();
    return { ok: false, error: err.message };
  }
}

export function startAutoSync() {
  stopAutoSync();

  window.addEventListener('online', handleOnline);
  window.addEventListener('offline', handleOffline);
  document.addEventListener('visibilitychange', handleVisibility);

  pollTimer = setInterval(() => {
    if (navigator.onLine && document.visibilityState === 'visible') {
      syncNow({ silent: true });
    }
  }, 10000);
}

export function stopAutoSync() {
  window.removeEventListener('online', handleOnline);
  window.removeEventListener('offline', handleOffline);
  document.removeEventListener('visibilitychange', handleVisibility);
  if (pollTimer) {
    clearInterval(pollTimer);
    pollTimer = null;
  }
}

function handleOnline() {
  syncNow({ silent: false });
}

function handleOffline() {
  refreshPendingBadge();
}

function handleVisibility() {
  if (document.visibilityState === 'visible' && navigator.onLine) {
    syncNow({ silent: true });
  }
}
