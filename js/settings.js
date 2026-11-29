/**
 * Modale Paramètres : Gestion des Têtes de pont, Annuaire PDV (avec import CSV/XLSX) et Utilisateurs
 */

import { api } from './api.js';
import { formatPdvNumber, getRoleLabel, isValidPdvNumber, normalizePdvNumber } from './calc.js';
import {
  getAllPdvs,
  getAllTetesDePont,
  savePdvLocal,
  saveTeteDePontLocal,
} from './db.js';
import { scheduleSync, syncNow } from './sync.js';
import { readSpreadsheetFile } from './xlsx-reader.js';

function esc(str) {
  return String(str ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

export function initSettingsModal({ getCurrentUser, onUpdated, showToast }) {
  const dialog = document.getElementById('settingsModal');
  const closeBtn = document.getElementById('closeSettingsBtn');
  const tabBtns = dialog.querySelectorAll('[data-settings-tab]');
  const panels = dialog.querySelectorAll('[data-settings-panel]');

  // Forms & containers
  const tdpForm = document.getElementById('tdpForm');
  const tdpList = document.getElementById('tdpList');
  const tdpAdminNotice = document.getElementById('tdpAdminNotice');

  const pdvForm = document.getElementById('pdvForm');
  const pdvList = document.getElementById('pdvList');
  const pdvSearch = document.getElementById('pdvSearch');
  const pdvImportInput = document.getElementById('pdvImportInput');
  const pdvImportResult = document.getElementById('pdvImportResult');

  const usersTabBtn = document.getElementById('usersTabBtn');
  const auditTabBtn = document.getElementById('auditTabBtn');
  const userForm = document.getElementById('userForm');
  const userTdpSelect = document.getElementById('userTdpSelect');
  const userSubmitBtn = document.getElementById('userSubmitBtn');
  const usersList = document.getElementById('usersList');
  const auditCategorySelect = document.getElementById('auditCategorySelect');
  const auditSearchInput = document.getElementById('auditSearchInput');
  const auditLogsList = document.getElementById('auditLogsList');
  const passwordForm = document.getElementById('passwordForm');
  const settingsAlert = document.getElementById('settingsAlert');

  let activeTab = 'tdp';
  let cachedPdvs = [];
  let cachedAuditLogs = [];

  function showModalAlert(msg, type = 'ok') {
    if (!settingsAlert) return;
    if (!msg) {
      settingsAlert.className = 'settings-alert hidden';
      settingsAlert.textContent = '';
      return;
    }
    settingsAlert.textContent = msg;
    settingsAlert.className = `settings-alert ${type === 'error' ? 'error' : 'ok'}`;
    settingsAlert.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function switchTab(name) {
    activeTab = name;
    showModalAlert('');
    tabBtns.forEach((b) => b.classList.toggle('active', b.dataset.settingsTab === name));
    panels.forEach((p) => p.classList.toggle('hidden', p.dataset.settingsPanel !== name));
    if (name === 'tdp') renderTdps();
    if (name === 'pdvs') renderPdvs();
    if (name === 'users') renderUsers();
    if (name === 'audit') renderAuditLogs();
  }

  tabBtns.forEach((b) => b.addEventListener('click', () => switchTab(b.dataset.settingsTab)));
  closeBtn.addEventListener('click', () => dialog.close());
  dialog.addEventListener('click', (e) => {
    if (e.target === dialog) dialog.close();
  });

  async function renderTdps() {
    const user = getCurrentUser();
    const isAdmin = user && user.role === 'admin';
    tdpForm.classList.toggle('hidden', !isAdmin);
    tdpAdminNotice.classList.toggle('hidden', isAdmin);

    const tdps = await getAllTetesDePont();
    if (tdps.length === 0) {
      tdpList.innerHTML = '<tr><td colspan="4" class="empty-cell">Aucune tête de pont configurée.</td></tr>';
      return;
    }

    tdpList.innerHTML = tdps
      .map(
        (t) => `
      <tr>
        <td><strong>${esc(t.code)}</strong></td>
        <td>${esc(t.nom)}${t.numero ? `<span class="cell-sub">N° ${esc(formatPdvNumber(t.numero))}</span>` : ''}</td>
        <td><code>${esc(t.sheet_name || t.code)}</code></td>
        <td class="cell-actions">
          <span class="badge ${t.actif !== false ? 'badge-ok' : 'badge-muted'}">${t.actif !== false ? 'Active' : 'Inactive'}</span>
          ${
            isAdmin
              ? `<button type="button" class="btn-link" data-edit-tdp="${esc(t.id)}">Modifier</button>`
              : ''
          }
        </td>
      </tr>`
      )
      .join('');

    tdpList.querySelectorAll('[data-edit-tdp]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const found = tdps.find((x) => x.id === btn.dataset.editTdp);
        if (!found) return;
        tdpForm.elements.id.value = found.id;
        tdpForm.elements.code.value = found.code;
        tdpForm.elements.nom.value = found.nom;
        tdpForm.elements.numero.value = found.numero ? formatPdvNumber(found.numero) : '';
        tdpForm.elements.sheet_name.value = found.sheet_name || '';
        tdpForm.elements.actif.checked = found.actif !== false;
        tdpForm.elements.code.focus();
      });
    });
  }

  tdpForm.elements.numero.addEventListener('input', () => {
    tdpForm.elements.numero.value = formatPdvNumber(tdpForm.elements.numero.value);
  });

  tdpForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const code = tdpForm.elements.code.value.trim();
    const nom = tdpForm.elements.nom.value.trim();
    const numRaw = tdpForm.elements.numero.value.trim();
    const numero = normalizePdvNumber(numRaw);
    if (!code || !nom) return;
    if (numRaw && !isValidPdvNumber(numero)) {
      showToast('Le numéro de la tête de pont doit contenir 8 chiffres (ou rester vide).', 'error');
      return;
    }

    await saveTeteDePontLocal({
      id: tdpForm.elements.id.value.trim() || undefined,
      code,
      nom,
      numero,
      sheet_name: tdpForm.elements.sheet_name.value.trim() || code,
      actif: tdpForm.elements.actif.checked,
    });
    tdpForm.reset();
    tdpForm.elements.id.value = '';
    tdpForm.elements.actif.checked = true;
    await renderTdps();
    await onUpdated();
    scheduleSync(300);
    showToast('Tête de pont enregistrée.');
  });

  document.getElementById('tdpResetBtn').addEventListener('click', () => {
    tdpForm.reset();
    tdpForm.elements.id.value = '';
    tdpForm.elements.actif.checked = true;
  });

  async function renderPdvs() {
    cachedPdvs = await getAllPdvs();
    drawPdvTable();
  }

  function drawPdvTable() {
    const q = (pdvSearch.value || '').trim().toLowerCase();
    const filtered = cachedPdvs.filter(
      (p) =>
        !q ||
        (p.numero || '').toLowerCase().includes(q) ||
        (p.responsable || '').toLowerCase().includes(q) ||
        (p.telephone || '').toLowerCase().includes(q)
    );

    if (filtered.length === 0) {
      pdvList.innerHTML = '<tr><td colspan="4" class="empty-cell">Aucun PDV trouvé.</td></tr>';
      return;
    }

    pdvList.innerHTML = filtered
      .slice(0, 200)
      .map(
        (p) => `
      <tr>
        <td><strong>${esc(formatPdvNumber(p.numero))}</strong></td>
        <td>${esc(p.responsable || '—')}</td>
        <td>${esc(p.telephone || '—')}</td>
        <td class="cell-actions">
          <button type="button" class="btn-link" data-edit-pdv="${esc(p.numero)}">Modifier</button>
        </td>
      </tr>`
      )
      .join('');

    pdvList.querySelectorAll('[data-edit-pdv]').forEach((btn) => {
      btn.addEventListener('click', () => {
        const found = cachedPdvs.find((x) => x.numero === btn.dataset.editPdv);
        if (!found) return;
        pdvForm.elements.numero.value = formatPdvNumber(found.numero);
        pdvForm.elements.responsable.value = found.responsable || '';
        pdvForm.elements.telephone.value = found.telephone || '';
        pdvForm.elements.notes.value = found.notes || '';
        pdvForm.elements.responsable.focus();
      });
    });
  }

  pdvSearch.addEventListener('input', drawPdvTable);

  pdvForm.elements.numero.addEventListener('input', () => {
    pdvForm.elements.numero.value = formatPdvNumber(pdvForm.elements.numero.value);
  });

  pdvForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const numero = normalizePdvNumber(pdvForm.elements.numero.value);
    if (!isValidPdvNumber(numero)) {
      showToast('Le numéro du PDV doit contenir exactement 8 chiffres.', 'error');
      pdvForm.elements.numero.focus();
      return;
    }
    await savePdvLocal({
      numero,
      responsable: pdvForm.elements.responsable.value.trim(),
      telephone: pdvForm.elements.telephone.value.trim(),
      notes: pdvForm.elements.notes.value.trim(),
      actif: true,
    });
    pdvForm.reset();
    await renderPdvs();
    await onUpdated();
    scheduleSync(300);
    showToast(`PDV ${formatPdvNumber(numero)} enregistré.`);
  });

  pdvImportInput.addEventListener('change', async () => {
    const file = pdvImportInput.files[0];
    if (!file) return;
    pdvImportResult.textContent = 'Lecture du fichier…';

    try {
      const wb = await readSpreadsheetFile(file);
      const sheet = wb.sheets[0];
      if (!sheet || sheet.rows.length === 0) {
        throw new Error('Fichier vide.');
      }

      const rows = sheet.rows;
      const first = rows[0].map((c) => c.toLowerCase());
      const hasHeader = first.some(
        (c) => c.includes('pdv') || c.includes('num') || c.includes('resp') || c.includes('nom')
      );
      let colNum = first.findIndex((c) => c.includes('pdv') || c.includes('num'));
      let colResp = first.findIndex((c) => c.includes('resp') || c.includes('nom') || c.includes('gerant'));
      let colTel = first.findIndex((c) => c.includes('tel') || c.includes('phone') || c.includes('contact'));

      if (colNum < 0) colNum = 0;
      if (colResp < 0) colResp = 1;
      if (colTel < 0) colTel = 2;

      const items = [];
      let skipped = 0;
      for (let i = hasHeader ? 1 : 0; i < rows.length; i++) {
        const r = rows[i];
        const rawNum = (r[colNum] || '').trim();
        if (!rawNum) continue;
        const numero = normalizePdvNumber(rawNum);
        if (!isValidPdvNumber(rawNum)) {
          skipped++;
          continue;
        }
        items.push({
          numero,
          responsable: (r[colResp] || '').trim(),
          telephone: (r[colTel] || '').trim(),
        });
      }

      if (items.length === 0) {
        throw new Error('Aucun numéro PDV valide (8 chiffres) détecté.');
      }

      if (navigator.onLine) {
        try {
          await api.pdvsBulkImport(items);
          await syncNow({ silent: false });
        } catch {
          for (const it of items) {
            await savePdvLocal(it);
          }
          scheduleSync(400);
        }
      } else {
        for (const it of items) {
          await savePdvLocal(it);
        }
      }

      pdvImportResult.textContent =
        skipped > 0
          ? `${items.length} PDV importé(s) (${skipped} ligne(s) ignorée(s) : 8 chiffres requis).`
          : `${items.length} PDV importé(s) avec succès.`;
      await renderPdvs();
      await onUpdated();
    } catch (err) {
      pdvImportResult.textContent = `Erreur : ${err.message}`;
    } finally {
      pdvImportInput.value = '';
    }
  });

  async function renderUsers() {
    const user = getCurrentUser();
    if (!user || user.role !== 'admin') {
      usersList.innerHTML = '<tr><td colspan="4" class="empty-cell">Accès réservé aux administrateurs.</td></tr>';
      return;
    }

    if (user.id === 0 || user.username === 'local') {
      showModalAlert(
        'Vous êtes en mode local hors ligne. Connectez-vous avec votre compte Administrateur (ex. admin) pour créer des utilisateurs.',
        'error'
      );
      usersList.innerHTML =
        '<tr><td colspan="4" class="empty-cell">Connectez-vous au serveur avec un compte Administrateur.</td></tr>';
      return;
    }

    if (!navigator.onLine) {
      usersList.innerHTML =
        '<tr><td colspan="4" class="empty-cell">La gestion des comptes nécessite une connexion internet.</td></tr>';
      return;
    }

    const tdps = await getAllTetesDePont();
    const tdpMap = new Map(tdps.map((t) => [t.id, t]));
    if (userTdpSelect) {
      const prevVal = userTdpSelect.value;
      userTdpSelect.innerHTML =
        '<option value="">— Toutes (Admin / Consultation) —</option>' +
        tdps.map((t) => `<option value="${esc(t.id)}">${esc(t.nom)} (${esc(t.code)})</option>`).join('');
      userTdpSelect.value = prevVal;
    }

    usersList.innerHTML = '<tr><td colspan="4" class="empty-cell">Chargement…</td></tr>';
    try {
      const res = await api.usersList();
      const users = res.users || [];
      usersList.innerHTML = users
        .map(
          (u) => {
            const assigned = u.tete_de_pont_id ? tdpMap.get(u.tete_de_pont_id) : null;
            const assignedLabel = assigned
              ? `${assigned.nom} (${assigned.code})`
              : u.role === 'admin' || u.role === 'consulter'
              ? 'Toutes'
              : 'Non affectée';
            const roleBadge =
              u.role === 'admin'
                ? 'badge-info'
                : u.role === 'agent_saisie'
                ? 'badge-warn'
                : u.role === 'consulter'
                ? 'badge-muted'
                : 'badge-ok';
            return `
        <tr>
          <td><strong>${esc(u.username)}</strong></td>
          <td>${esc(u.nom)}</td>
          <td>
            <span class="badge ${roleBadge}">${esc(getRoleLabel(u.role))}</span>
            <span class="cell-sub">${esc(assignedLabel)}</span>
          </td>
          <td class="cell-actions">
            <span class="badge ${u.actif ? 'badge-ok' : 'badge-danger'}">${u.actif ? 'Actif' : 'Désactivé'}</span>
            <button type="button" class="btn-link" data-edit-user="${u.id}">Modifier</button>
          </td>
        </tr>`;
          }
        )
        .join('');

      usersList.querySelectorAll('[data-edit-user]').forEach((btn) => {
        btn.addEventListener('click', () => {
          const found = users.find((x) => String(x.id) === btn.dataset.editUser);
          if (!found) return;
          userForm.elements.id.value = found.id;
          userForm.elements.username.value = found.username;
          userForm.elements.nom.value = found.nom;
          userForm.elements.role.value = found.role;
          if (userTdpSelect) userTdpSelect.value = found.tete_de_pont_id || '';
          userForm.elements.actif.checked = found.actif;
          userForm.elements.password.value = '';
          userForm.elements.password.placeholder = 'Laisser vide pour ne pas changer';
        });
      });
    } catch (err) {
      usersList.innerHTML = `<tr><td colspan="4" class="empty-cell">${esc(err.message)}</td></tr>`;
    }
  }

  userForm.elements.username.addEventListener('blur', () => {
    const clean = userForm.elements.username.value
      .trim()
      .toLowerCase()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/\s+/g, '.')
      .replace(/[^a-z0-9._-]/g, '');
    userForm.elements.username.value = clean;
  });

  userForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    showModalAlert('');

    const idVal = userForm.elements.id.value.trim();
    const username = userForm.elements.username.value
      .trim()
      .toLowerCase()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .replace(/\s+/g, '.')
      .replace(/[^a-z0-9._-]/g, '');
    userForm.elements.username.value = username;

    const nom = userForm.elements.nom.value.trim();
    const role = userForm.elements.role.value;
    const teteDePontId = userTdpSelect ? userTdpSelect.value.trim() : '';
    const password = userForm.elements.password.value;

    if (username.length < 2) {
      showModalAlert('Identifiant invalide (au moins 2 caractères : lettres, chiffres, point ou tiret).', 'error');
      userForm.elements.username.focus();
      return;
    }
    if (!nom) {
      showModalAlert('Veuillez saisir le nom complet.', 'error');
      userForm.elements.nom.focus();
      return;
    }
    if ((role === 'agent_saisie' || role === 'tete_de_pont') && !teteDePontId) {
      showModalAlert('Un agent de saisie ou une tête de pont doit obligatoirement être affecté à une tête de pont.', 'error');
      userTdpSelect?.focus();
      return;
    }
    if (!idVal && password.length < 6) {
      showModalAlert('Le mot de passe est obligatoire (6 caractères minimum) pour un nouvel utilisateur.', 'error');
      userForm.elements.password.focus();
      return;
    }
    if (idVal && password !== '' && password.length < 6) {
      showModalAlert('Le nouveau mot de passe doit contenir au moins 6 caractères.', 'error');
      userForm.elements.password.focus();
      return;
    }

    if (userSubmitBtn) {
      userSubmitBtn.disabled = true;
      userSubmitBtn.textContent = 'Enregistrement…';
    }

    try {
      await api.usersSave({
        id: idVal || undefined,
        username,
        nom,
        role,
        tete_de_pont_id: teteDePontId || null,
        actif: userForm.elements.actif.checked,
        password,
      });
      userForm.reset();
      userForm.elements.id.value = '';
      userForm.elements.actif.checked = true;
      userForm.elements.password.placeholder = '6 caractères minimum';
      showModalAlert(`Utilisateur « ${username} » enregistré avec succès.`, 'ok');
      showToast(`Utilisateur « ${username} » enregistré.`);
      await renderUsers();
    } catch (err) {
      showModalAlert(err.message || 'Impossible d’enregistrer cet utilisateur.', 'error');
      showToast(err.message, 'error');
    } finally {
      if (userSubmitBtn) {
        userSubmitBtn.disabled = false;
        userSubmitBtn.textContent = 'Enregistrer';
      }
    }
  });

  document.getElementById('userResetBtn').addEventListener('click', () => {
    userForm.reset();
    userForm.elements.id.value = '';
    userForm.elements.actif.checked = true;
    userForm.elements.password.placeholder = '6 caractères minimum';
    showModalAlert('');
  });

  passwordForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    showModalAlert('');
    try {
      await api.changePassword(
        passwordForm.elements.current_password.value,
        passwordForm.elements.new_password.value
      );
      passwordForm.reset();
      showModalAlert('Mot de passe mis à jour.', 'ok');
      showToast('Mot de passe mis à jour.');
    } catch (err) {
      showModalAlert(err.message || 'Erreur lors du changement de mot de passe.', 'error');
      showToast(err.message, 'error');
    }
  });

  const AUDIT_ACTION_LABELS = {
    'auth.login_ok': { label: 'Connexion', cls: 'badge-ok' },
    'auth.login_fail': { label: 'Échec connexion', cls: 'badge-danger' },
    'auth.logout': { label: 'Déconnexion', cls: 'badge-muted' },
    'auth.password_change': { label: 'Mot de passe', cls: 'badge-info' },
    'user.create': { label: 'Création user', cls: 'badge-info' },
    'user.update': { label: 'Modif. user', cls: 'badge-info' },
    'operation.create': { label: 'Saisie op.', cls: 'badge-warn' },
    'operation.update': { label: 'Modif. op.', cls: 'badge-info' },
    'operation.validate': { label: 'Validation op.', cls: 'badge-ok' },
    'operation.cancel': { label: 'Annulation op.', cls: 'badge-danger' },
    'operation.delete': { label: 'Suppression op.', cls: 'badge-danger' },
    'session.open': { label: 'Ouv. session', cls: 'badge-ok' },
    'session.close': { label: 'Ferm. session', cls: 'badge-muted' },
    'reclamation.create': { label: 'Réclamation', cls: 'badge-warn' },
    'reclamation.resolve': { label: 'Résol. récl.', cls: 'badge-ok' },
    'reclamation.update': { label: 'Modif. récl.', cls: 'badge-info' },
    'pdv.save': { label: 'PDV', cls: 'badge-muted' },
    'pdv.import': { label: 'Import PDV', cls: 'badge-info' },
    'tdp.save': { label: 'Tête de pont', cls: 'badge-info' },
    'cloture.save': { label: 'Clôture', cls: 'badge-muted' },
  };

  async function renderAuditLogs() {
    const user = getCurrentUser();
    if (!user || user.role !== 'admin') {
      auditLogsList.innerHTML = '<tr><td colspan="5" class="empty-cell">Accès réservé aux administrateurs.</td></tr>';
      return;
    }
    if (user.id === 0 || user.username === 'local') {
      auditLogsList.innerHTML = '<tr><td colspan="5" class="empty-cell">Connectez-vous au serveur avec un compte Administrateur pour consulter les traces.</td></tr>';
      return;
    }
    if (!navigator.onLine) {
      auditLogsList.innerHTML = '<tr><td colspan="5" class="empty-cell">Consultation des traces disponible en ligne uniquement.</td></tr>';
      return;
    }

    auditLogsList.innerHTML = '<tr><td colspan="5" class="empty-cell">Chargement des traces…</td></tr>';
    try {
      const res = await api.auditLogs({
        category: auditCategorySelect?.value || 'all',
        q: (auditSearchInput?.value || '').trim(),
        limit: 250,
      });
      cachedAuditLogs = res.logs || [];
      if (cachedAuditLogs.length === 0) {
        auditLogsList.innerHTML = '<tr><td colspan="5" class="empty-cell">Aucune trace trouvée pour ce filtre.</td></tr>';
        return;
      }

      auditLogsList.innerHTML = cachedAuditLogs
        .map((log) => {
          const meta = AUDIT_ACTION_LABELS[log.action] || { label: log.action, cls: 'badge-muted' };
          const dt = new Date(log.created_at);
          const dateStr = Number.isNaN(dt.getTime())
            ? String(log.created_at || '').slice(0, 19).replace('T', ' ')
            : dt.toLocaleString('fr-FR', {
                day: '2-digit',
                month: '2-digit',
                year: 'numeric',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
              });
          return `
            <tr>
              <td style="white-space:nowrap;font-size:12.5px">${esc(dateStr)}</td>
              <td>
                <strong>${esc(log.username || '—')}</strong>
                ${log.user_nom ? `<span class="cell-sub">${esc(log.user_nom)} (${esc(getRoleLabel(log.user_role))})</span>` : ''}
              </td>
              <td><span class="badge ${meta.cls}">${esc(meta.label)}</span></td>
              <td style="font-size:13px">${esc(log.summary || '—')}</td>
              <td style="font-size:12px;color:var(--text-muted)"><code>${esc(log.ip_address || '—')}</code></td>
            </tr>`;
        })
        .join('');
    } catch (err) {
      auditLogsList.innerHTML = `<tr><td colspan="5" class="empty-cell">${esc(err.message)}</td></tr>`;
    }
  }

  document.getElementById('auditRefreshBtn')?.addEventListener('click', renderAuditLogs);
  auditCategorySelect?.addEventListener('change', renderAuditLogs);
  auditSearchInput?.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') {
      e.preventDefault();
      renderAuditLogs();
    }
  });

  document.getElementById('auditExportCsvBtn')?.addEventListener('click', () => {
    if (!cachedAuditLogs.length) {
      showModalAlert('Aucune trace à exporter.', 'error');
      return;
    }
    const lines = [
      ['Date UTC', 'Identifiant', 'Nom', 'Role', 'Action', 'Type', 'Resume', 'IP'].join(';'),
      ...cachedAuditLogs.map((l) =>
        [
          l.created_at,
          l.username,
          `"${String(l.user_nom || '').replace(/"/g, '""')}"`,
          l.user_role,
          l.action,
          l.entity_type,
          `"${String(l.summary || '').replace(/"/g, '""')}"`,
          l.ip_address,
        ].join(';')
      ),
    ];
    const blob = new Blob(['\uFEFF' + lines.join('\r\n')], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `traces-audit_${new Date().toISOString().slice(0, 10)}.csv`;
    a.click();
    URL.revokeObjectURL(url);
  });

  return {
    open(tab = 'tdp') {
      const user = getCurrentUser();
      const isAdmin = user && user.role === 'admin';
      const isConsulter = user && user.role === 'consulter';
      tabBtns.forEach((b) => {
        const t = b.dataset.settingsTab;
        if (isConsulter) {
          b.classList.toggle('hidden', t !== 'account');
        } else if (!isAdmin) {
          // Une tête de pont ne voit pas la liste des autres têtes de pont, ni utilisateurs, ni audit
          b.classList.toggle('hidden', t === 'tdp' || t === 'users' || t === 'audit');
        } else {
          b.classList.remove('hidden');
        }
      });
      dialog.showModal();
      const targetTab = isConsulter
        ? 'account'
        : !isAdmin && (tab === 'tdp' || tab === 'users' || tab === 'audit')
        ? 'pdvs'
        : tab;
      switchTab(targetTab);
    },
  };
}
