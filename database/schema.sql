-- ============================================================================
-- Caisse UV de la tête de pont — Schéma PostgreSQL (compatible PG 12+)
-- À importer via phpPgAdmin ou psql dans votre base PostgreSQL cPanel
-- ============================================================================

CREATE TABLE IF NOT EXISTS users (
    id              BIGSERIAL PRIMARY KEY,
    username        VARCHAR(64) NOT NULL UNIQUE,
    nom             VARCHAR(120) NOT NULL,
    password_hash   VARCHAR(255) NOT NULL,
    role            VARCHAR(20) NOT NULL DEFAULT 'tete_de_pont' CHECK (role IN ('admin', 'tete_de_pont', 'agent_saisie', 'consulter', 'caissier')),
    tete_de_pont_id VARCHAR(64) NULL,
    actif           BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Mise à jour douce de la contrainte de rôle et affectation TDP sur une base PostgreSQL existante
ALTER TABLE users DROP CONSTRAINT IF EXISTS users_role_check;
ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (role IN ('admin', 'tete_de_pont', 'agent_saisie', 'consulter', 'caissier'));
ALTER TABLE users ADD COLUMN IF NOT EXISTS tete_de_pont_id VARCHAR(64) NULL;

CREATE TABLE IF NOT EXISTS tetes_de_pont (
    id              VARCHAR(64) PRIMARY KEY,
    code            VARCHAR(40) NOT NULL UNIQUE,
    nom             VARCHAR(120) NOT NULL,
    numero          VARCHAR(16) NOT NULL DEFAULT '',
    sheet_name      VARCHAR(120) NOT NULL DEFAULT '',
    actif           BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    server_updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

ALTER TABLE tetes_de_pont ADD COLUMN IF NOT EXISTS numero VARCHAR(16) NOT NULL DEFAULT '';

CREATE TABLE IF NOT EXISTS pdvs (
    numero          VARCHAR(40) PRIMARY KEY,
    responsable     VARCHAR(160) NOT NULL DEFAULT '',
    telephone       VARCHAR(40) NOT NULL DEFAULT '',
    notes           TEXT NOT NULL DEFAULT '',
    actif           BOOLEAN NOT NULL DEFAULT TRUE,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    server_updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS sessions (
    id                  VARCHAR(64) PRIMARY KEY,
    journee             DATE NOT NULL,
    tete_de_pont_id     VARCHAR(64) NOT NULL REFERENCES tetes_de_pont(id) ON UPDATE CASCADE,
    numero              INTEGER NOT NULL DEFAULT 1,
    libelle             VARCHAR(120) NOT NULL DEFAULT '',
    statut              VARCHAR(16) NOT NULL DEFAULT 'ouverte' CHECK (statut IN ('ouverte', 'fermee')),
    opened_at           TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    closed_at           TIMESTAMPTZ NULL,
    opened_by           BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    opened_by_name      VARCHAR(120) NOT NULL DEFAULT '',
    closed_by           BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    closed_by_name      VARCHAR(120) NOT NULL DEFAULT '',
    solde_ouv_especes   BIGINT NOT NULL DEFAULT 0,
    solde_ouv_uv        BIGINT NOT NULL DEFAULT 0,
    solde_ferm_especes  BIGINT NULL,
    solde_ferm_uv       BIGINT NULL,
    theorique_especes   BIGINT NULL,
    theorique_uv        BIGINT NULL,
    ecart_especes       BIGINT NULL,
    ecart_uv            BIGINT NULL,
    note                TEXT NOT NULL DEFAULT '',
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    server_updated_at   TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_sessions_journee_tdp
    ON sessions (journee DESC, tete_de_pont_id);

CREATE INDEX IF NOT EXISTS idx_sessions_server_updated
    ON sessions (server_updated_at);

-- Écart de report : différence entre le solde d'ouverture d'une session
-- et le solde de fermeture compté de la session précédente (même tête de pont).
-- Calculé par le serveur à la création de la session.
ALTER TABLE sessions ADD COLUMN IF NOT EXISTS previous_session_id VARCHAR(64) NULL;
ALTER TABLE sessions ADD COLUMN IF NOT EXISTS report_ref_especes BIGINT NULL;
ALTER TABLE sessions ADD COLUMN IF NOT EXISTS report_ref_uv BIGINT NULL;
ALTER TABLE sessions ADD COLUMN IF NOT EXISTS ecart_report_especes BIGINT NULL;
ALTER TABLE sessions ADD COLUMN IF NOT EXISTS ecart_report_uv BIGINT NULL;
ALTER TABLE sessions ADD COLUMN IF NOT EXISTS motif_report TEXT NOT NULL DEFAULT '';

-- Une seule session par jour et par tête de pont (garantie base de données).
-- L'index n'est créé que si l'historique ne contient pas déjà plusieurs sessions
-- le même jour ; sinon un avis est affiché et la règle reste appliquée par l'API.
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM sessions GROUP BY journee, tete_de_pont_id HAVING COUNT(*) > 1
    ) THEN
        CREATE UNIQUE INDEX IF NOT EXISTS uq_sessions_one_per_day ON sessions (journee, tete_de_pont_id);
    ELSE
        RAISE NOTICE 'Plusieurs sessions le même jour dans l''historique : index unique non créé (règle appliquée par l''API).';
    END IF;
END $$;

CREATE TABLE IF NOT EXISTS operations (
    id                  VARCHAR(64) PRIMARY KEY,
    journee             DATE NOT NULL,
    tete_de_pont_id     VARCHAR(64) NOT NULL REFERENCES tetes_de_pont(id) ON UPDATE CASCADE,
    session_id          VARCHAR(64) NULL REFERENCES sessions(id) ON DELETE SET NULL,
    heure               VARCHAR(8) NOT NULL DEFAULT '',
    type_op             VARCHAR(32) NOT NULL CHECK (
                            type_op IN (
                                'achat_uv',
                                'retour_uv',
                                'reglement_especes',
                                'annulation_uv',
                                'appro_uv',
                                'envoi_uv',
                                'depot_caisse',
                                'apport_caisse'
                            )
                        ),
    reglement           VARCHAR(32) NOT NULL DEFAULT 'especes' CHECK (
                            reglement IN ('especes', 'credit', 'reglement_dette', 'banque', 'aucun')
                        ),
    pdv_numero          VARCHAR(40) NULL,
    compte_libelle      VARCHAR(160) NOT NULL DEFAULT '',
    montant             BIGINT NOT NULL CHECK (montant >= 0),
    reference_op        VARCHAR(120) NOT NULL DEFAULT '',
    commentaire         TEXT NOT NULL DEFAULT '',
    statut              VARCHAR(20) NOT NULL DEFAULT 'validee' CHECK (statut IN ('en_attente', 'validee', 'annulee')),
    created_by          BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    created_by_name     VARCHAR(120) NOT NULL DEFAULT '',
    updated_by          BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    validated_by        BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    validated_by_name   VARCHAR(120) NOT NULL DEFAULT '',
    validated_at        TIMESTAMPTZ NULL,
    deleted_at          TIMESTAMPTZ NULL,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    server_updated_at   TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_operations_journee_tdp
    ON operations (journee, tete_de_pont_id)
    WHERE deleted_at IS NULL;

CREATE INDEX IF NOT EXISTS idx_operations_pdv_journee
    ON operations (pdv_numero, journee)
    WHERE deleted_at IS NULL AND pdv_numero IS NOT NULL;

CREATE INDEX IF NOT EXISTS idx_operations_server_updated
    ON operations (server_updated_at);

-- Migration douce si la table operations existait avant l'ajout des sessions / validation
ALTER TABLE operations ADD COLUMN IF NOT EXISTS session_id VARCHAR(64) NULL REFERENCES sessions(id) ON DELETE SET NULL;
ALTER TABLE operations ADD COLUMN IF NOT EXISTS statut VARCHAR(20) NOT NULL DEFAULT 'validee';
ALTER TABLE operations ADD COLUMN IF NOT EXISTS created_by_name VARCHAR(120) NOT NULL DEFAULT '';
ALTER TABLE operations ADD COLUMN IF NOT EXISTS validated_by BIGINT NULL REFERENCES users(id) ON DELETE SET NULL;
ALTER TABLE operations ADD COLUMN IF NOT EXISTS validated_by_name VARCHAR(120) NOT NULL DEFAULT '';
ALTER TABLE operations ADD COLUMN IF NOT EXISTS validated_at TIMESTAMPTZ NULL;

CREATE TABLE IF NOT EXISTS clotures (
    id                  VARCHAR(96) PRIMARY KEY,
    journee             DATE NOT NULL,
    tete_de_pont_id     VARCHAR(64) NOT NULL REFERENCES tetes_de_pont(id) ON UPDATE CASCADE,
    fond_caisse         BIGINT NULL,
    especes_fermeture   BIGINT NULL,
    stock_uv_debut      BIGINT NULL,
    uv_fermeture        BIGINT NULL,
    updated_by          BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    server_updated_at   TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (journee, tete_de_pont_id)
);

CREATE INDEX IF NOT EXISTS idx_clotures_server_updated
    ON clotures (server_updated_at);

CREATE TABLE IF NOT EXISTS reclamations (
    id                  VARCHAR(64) PRIMARY KEY,
    numero_dossier      VARCHAR(40) NOT NULL DEFAULT '',
    journee             DATE NOT NULL,
    tete_de_pont_id     VARCHAR(64) NOT NULL REFERENCES tetes_de_pont(id) ON UPDATE CASCADE,
    operation_id        VARCHAR(64) NULL REFERENCES operations(id) ON DELETE SET NULL,
    pdv_numero          VARCHAR(40) NOT NULL DEFAULT '',
    contact_nom         VARCHAR(160) NOT NULL DEFAULT '',
    categorie           VARCHAR(40) NOT NULL DEFAULT 'retour_non_confirme' CHECK (
                            categorie IN (
                                'retour_non_confirme',
                                'ecart_montant',
                                'erreur_numero_pdv',
                                'doublon',
                                'transfert_tdp',
                                'autre'
                            )
                        ),
    montant_declare     BIGINT NOT NULL DEFAULT 0,
    montant_operateur   BIGINT NOT NULL DEFAULT 0,
    ecart               BIGINT NOT NULL DEFAULT 0,
    reference_op        VARCHAR(120) NOT NULL DEFAULT '',
    description         TEXT NOT NULL DEFAULT '',
    statut              VARCHAR(20) NOT NULL DEFAULT 'ouverte' CHECK (
                            statut IN ('ouverte', 'en_cours', 'resolue', 'rejetee')
                        ),
    resolution_note     TEXT NOT NULL DEFAULT '',
    created_by          BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    created_by_name     VARCHAR(120) NOT NULL DEFAULT '',
    resolved_by         BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    resolved_by_name    VARCHAR(120) NOT NULL DEFAULT '',
    resolved_at         TIMESTAMPTZ NULL,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at          TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    server_updated_at   TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_reclamations_tdp_statut
    ON reclamations (tete_de_pont_id, statut, journee DESC);

CREATE INDEX IF NOT EXISTS idx_reclamations_server_updated
    ON reclamations (server_updated_at);

CREATE TABLE IF NOT EXISTS user_tokens (
    token_hash      CHAR(64) PRIMARY KEY,
    user_id         BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    device_label    VARCHAR(120) NOT NULL DEFAULT '',
    expires_at      TIMESTAMPTZ NOT NULL,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    last_used_at    TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_user_tokens_user ON user_tokens (user_id);
CREATE INDEX IF NOT EXISTS idx_user_tokens_expires ON user_tokens (expires_at);

CREATE TABLE IF NOT EXISTS audit_logs (
    id              BIGSERIAL PRIMARY KEY,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    user_id         BIGINT NULL REFERENCES users(id) ON DELETE SET NULL,
    username        VARCHAR(64) NOT NULL DEFAULT '',
    user_nom        VARCHAR(120) NOT NULL DEFAULT '',
    user_role       VARCHAR(24) NOT NULL DEFAULT '',
    action          VARCHAR(64) NOT NULL,
    entity_type     VARCHAR(32) NOT NULL DEFAULT '',
    entity_id       VARCHAR(64) NOT NULL DEFAULT '',
    tete_de_pont_id VARCHAR(64) NULL,
    summary         TEXT NOT NULL DEFAULT '',
    details_json    TEXT NOT NULL DEFAULT '{}',
    ip_address      VARCHAR(64) NOT NULL DEFAULT '',
    user_agent      VARCHAR(200) NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS idx_audit_logs_created ON audit_logs (created_at DESC);
CREATE INDEX IF NOT EXISTS idx_audit_logs_user ON audit_logs (username, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_audit_logs_entity ON audit_logs (entity_type, created_at DESC);

-- Données d'exemple initiales (modifiables dans l'onglet Paramètres)
INSERT INTO tetes_de_pont (id, code, nom, sheet_name, actif)
VALUES
    ('tdp-principale', 'TDP-01', 'Tête de pont Principale', 'TDP-01', TRUE)
ON CONFLICT (id) DO NOTHING;
