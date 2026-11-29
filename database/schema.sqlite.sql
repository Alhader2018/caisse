-- Schéma SQLite strictement pour tests locaux sur PC (en production cPanel : utiliser database/schema.sql avec PostgreSQL)

CREATE TABLE IF NOT EXISTS users (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    username        TEXT NOT NULL UNIQUE,
    nom             TEXT NOT NULL,
    password_hash   TEXT NOT NULL,
    role            TEXT NOT NULL DEFAULT 'caissier',
    tete_de_pont_id TEXT NULL,
    actif           INTEGER NOT NULL DEFAULT 1,
    created_at      TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at      TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS tetes_de_pont (
    id                TEXT PRIMARY KEY,
    code              TEXT NOT NULL UNIQUE,
    nom               TEXT NOT NULL,
    numero            TEXT NOT NULL DEFAULT '',
    sheet_name        TEXT NOT NULL DEFAULT '',
    actif             INTEGER NOT NULL DEFAULT 1,
    created_at        TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at        TEXT NOT NULL DEFAULT (datetime('now')),
    server_updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS pdvs (
    numero            TEXT PRIMARY KEY,
    responsable       TEXT NOT NULL DEFAULT '',
    telephone         TEXT NOT NULL DEFAULT '',
    notes             TEXT NOT NULL DEFAULT '',
    actif             INTEGER NOT NULL DEFAULT 1,
    created_at        TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at        TEXT NOT NULL DEFAULT (datetime('now')),
    server_updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS sessions (
    id                 TEXT PRIMARY KEY,
    journee            TEXT NOT NULL,
    tete_de_pont_id    TEXT NOT NULL REFERENCES tetes_de_pont(id) ON UPDATE CASCADE,
    numero             INTEGER NOT NULL DEFAULT 1,
    libelle            TEXT NOT NULL DEFAULT '',
    statut             TEXT NOT NULL DEFAULT 'ouverte',
    opened_at          TEXT NOT NULL DEFAULT (datetime('now')),
    closed_at          TEXT NULL,
    opened_by          INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    opened_by_name     TEXT NOT NULL DEFAULT '',
    closed_by          INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    closed_by_name     TEXT NOT NULL DEFAULT '',
    solde_ouv_especes  INTEGER NOT NULL DEFAULT 0,
    solde_ouv_uv       INTEGER NOT NULL DEFAULT 0,
    solde_ferm_especes INTEGER NULL,
    solde_ferm_uv      INTEGER NULL,
    theorique_especes  INTEGER NULL,
    theorique_uv       INTEGER NULL,
    ecart_especes      INTEGER NULL,
    ecart_uv           INTEGER NULL,
    note               TEXT NOT NULL DEFAULT '',
    previous_session_id  TEXT NULL,
    report_ref_especes   INTEGER NULL,
    report_ref_uv        INTEGER NULL,
    ecart_report_especes INTEGER NULL,
    ecart_report_uv      INTEGER NULL,
    motif_report         TEXT NOT NULL DEFAULT '',
    updated_at         TEXT NOT NULL DEFAULT (datetime('now')),
    server_updated_at  TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_sessions_journee_tdp ON sessions (journee, tete_de_pont_id);
CREATE INDEX IF NOT EXISTS idx_sessions_server_updated ON sessions (server_updated_at);

CREATE TABLE IF NOT EXISTS operations (
    id                TEXT PRIMARY KEY,
    journee           TEXT NOT NULL,
    tete_de_pont_id   TEXT NOT NULL REFERENCES tetes_de_pont(id) ON UPDATE CASCADE,
    session_id        TEXT NULL REFERENCES sessions(id) ON DELETE SET NULL,
    heure             TEXT NOT NULL DEFAULT '',
    type_op           TEXT NOT NULL,
    reglement         TEXT NOT NULL DEFAULT 'especes',
    pdv_numero        TEXT NULL,
    compte_libelle    TEXT NOT NULL DEFAULT '',
    montant           INTEGER NOT NULL DEFAULT 0,
    reference_op      TEXT NOT NULL DEFAULT '',
    commentaire       TEXT NOT NULL DEFAULT '',
    statut            TEXT NOT NULL DEFAULT 'validee',
    created_by        INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    created_by_name   TEXT NOT NULL DEFAULT '',
    updated_by        INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    validated_by      INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    validated_by_name TEXT NOT NULL DEFAULT '',
    validated_at      TEXT NULL,
    deleted_at        TEXT NULL,
    created_at        TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at        TEXT NOT NULL DEFAULT (datetime('now')),
    server_updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_operations_journee_tdp ON operations (journee, tete_de_pont_id);
CREATE INDEX IF NOT EXISTS idx_operations_pdv_journee ON operations (pdv_numero, journee);
CREATE INDEX IF NOT EXISTS idx_operations_server_updated ON operations (server_updated_at);

CREATE TABLE IF NOT EXISTS clotures (
    id                TEXT PRIMARY KEY,
    journee           TEXT NOT NULL,
    tete_de_pont_id   TEXT NOT NULL REFERENCES tetes_de_pont(id) ON UPDATE CASCADE,
    fond_caisse       INTEGER NULL,
    especes_fermeture INTEGER NULL,
    stock_uv_debut    INTEGER NULL,
    uv_fermeture      INTEGER NULL,
    updated_by        INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    updated_at        TEXT NOT NULL DEFAULT (datetime('now')),
    server_updated_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE (journee, tete_de_pont_id)
);

CREATE INDEX IF NOT EXISTS idx_clotures_server_updated ON clotures (server_updated_at);

CREATE TABLE IF NOT EXISTS reclamations (
    id                TEXT PRIMARY KEY,
    numero_dossier    TEXT NOT NULL DEFAULT '',
    journee           TEXT NOT NULL,
    tete_de_pont_id   TEXT NOT NULL REFERENCES tetes_de_pont(id) ON UPDATE CASCADE,
    operation_id      TEXT NULL REFERENCES operations(id) ON DELETE SET NULL,
    pdv_numero        TEXT NOT NULL DEFAULT '',
    contact_nom       TEXT NOT NULL DEFAULT '',
    categorie         TEXT NOT NULL DEFAULT 'retour_non_confirme',
    montant_declare   INTEGER NOT NULL DEFAULT 0,
    montant_operateur INTEGER NOT NULL DEFAULT 0,
    ecart             INTEGER NOT NULL DEFAULT 0,
    reference_op      TEXT NOT NULL DEFAULT '',
    description       TEXT NOT NULL DEFAULT '',
    statut            TEXT NOT NULL DEFAULT 'ouverte',
    resolution_note   TEXT NOT NULL DEFAULT '',
    created_by        INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    created_by_name   TEXT NOT NULL DEFAULT '',
    resolved_by       INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    resolved_by_name  TEXT NOT NULL DEFAULT '',
    resolved_at       TEXT NULL,
    created_at        TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at        TEXT NOT NULL DEFAULT (datetime('now')),
    server_updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_reclamations_tdp_statut ON reclamations (tete_de_pont_id, statut, journee);
CREATE INDEX IF NOT EXISTS idx_reclamations_server_updated ON reclamations (server_updated_at);

CREATE TABLE IF NOT EXISTS user_tokens (
    token_hash      TEXT PRIMARY KEY,
    user_id         INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    device_label    TEXT NOT NULL DEFAULT '',
    expires_at      TEXT NOT NULL,
    created_at      TEXT NOT NULL DEFAULT (datetime('now')),
    last_used_at    TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE IF NOT EXISTS audit_logs (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    created_at      TEXT NOT NULL DEFAULT (datetime('now')),
    user_id         INTEGER NULL REFERENCES users(id) ON DELETE SET NULL,
    username        TEXT NOT NULL DEFAULT '',
    user_nom        TEXT NOT NULL DEFAULT '',
    user_role       TEXT NOT NULL DEFAULT '',
    action          TEXT NOT NULL,
    entity_type     TEXT NOT NULL DEFAULT '',
    entity_id       TEXT NOT NULL DEFAULT '',
    tete_de_pont_id TEXT NULL,
    summary         TEXT NOT NULL DEFAULT '',
    details_json    TEXT NOT NULL DEFAULT '{}',
    ip_address      TEXT NOT NULL DEFAULT '',
    user_agent      TEXT NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS idx_audit_logs_created ON audit_logs (created_at);
CREATE INDEX IF NOT EXISTS idx_audit_logs_user ON audit_logs (username);
CREATE INDEX IF NOT EXISTS idx_audit_logs_entity ON audit_logs (entity_type);
