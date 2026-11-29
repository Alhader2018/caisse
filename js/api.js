/**
 * Client HTTP léger pour l'API PHP / PostgreSQL
 */

import { getMeta } from './db.js';

export class ApiError extends Error {
  constructor(message, { status = 0, code = 'NETWORK_ERROR', isOffline = false } = {}) {
    super(message);
    this.status = status;
    this.code = code;
    this.isOffline = isOffline;
  }
}

export async function apiFetch(endpoint, { method = 'GET', body = null, timeoutMs = 15000 } = {}) {
  const token = await getMeta('auth_token', null);
  const headers = {
    Accept: 'application/json',
  };
  if (body !== null) {
    headers['Content-Type'] = 'application/json';
  }
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);

  let response;
  try {
    response = await fetch(`api/${endpoint.replace(/^\//, '')}`, {
      method,
      headers,
      body: body !== null ? JSON.stringify(body) : undefined,
      signal: controller.signal,
    });
  } catch (err) {
    clearTimeout(timer);
    throw new ApiError('Serveur inaccessible (mode hors ligne).', {
      status: 0,
      code: 'OFFLINE',
      isOffline: true,
    });
  }
  clearTimeout(timer);

  let data = null;
  try {
    data = await response.json();
  } catch {
    data = null;
  }

  if (!response.ok) {
    throw new ApiError(
      (data && data.error) || `Erreur HTTP ${response.status}`,
      {
        status: response.status,
        code: (data && data.code) || 'HTTP_ERROR',
        isOffline: response.status === 502 || response.status === 503 || response.status === 504,
      }
    );
  }

  return data;
}

export const api = {
  health: () => apiFetch('health', { timeoutMs: 6000 }),
  login: (username, password) =>
    apiFetch('auth/login', {
      method: 'POST',
      body: {
        username,
        password,
        device: navigator.userAgent.slice(0, 110),
      },
    }),
  logout: () => apiFetch('auth/logout', { method: 'POST' }),
  me: () => apiFetch('auth/me'),
  changePassword: (currentPassword, newPassword) =>
    apiFetch('auth/password', {
      method: 'POST',
      body: { current_password: currentPassword, new_password: newPassword },
    }),
  sync: (lastSyncAt, mutations) =>
    apiFetch('sync', {
      method: 'POST',
      body: { last_sync_at: lastSyncAt, mutations },
      timeoutMs: 25000,
    }),
  pdvAccounts: (from, to, { all = false } = {}) =>
    all
      ? apiFetch('pdv-accounts?all=1')
      : apiFetch(`pdv-accounts?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}`),
  usersList: () => apiFetch('users'),
  usersSave: (payload) => apiFetch('users', { method: 'POST', body: payload }),
  pdvsBulkImport: (items) => apiFetch('pdvs/import', { method: 'POST', body: { items } }),
  auditLogs: ({ category = 'all', q = '', from = '', to = '', limit = 200 } = {}) => {
    const qs = new URLSearchParams();
    if (category && category !== 'all') qs.set('category', category);
    if (q) qs.set('q', q);
    if (from) qs.set('from', from);
    if (to) qs.set('to', to);
    if (limit) qs.set('limit', String(limit));
    return apiFetch(`audit-logs?${qs.toString()}`);
  },
};
