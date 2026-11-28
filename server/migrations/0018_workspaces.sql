-- Workspaces: öffentliche Links zu einem eigenen Ordner in „Dateien“ (docs/API.md „Workspaces“).
--
-- Ein Workspace gehört einem Konto und zeigt auf einen Zielordner (folder_id; NULL, wenn der Ordner endgültig
-- gelöscht wurde – die Links sind dann ungültig). Links tragen die Rechte (Hochladen und/oder Ansehen), optional
-- ein Passwort (Argon2id) und ein Ablaufdatum. In der DB steht SHA-256(Token) für die Suche und das Token
-- verschlüsselt (wie das Backup-Passwort: Datenschlüssel mit dem Hauptschlüssel verschlüsselt), damit die
-- Verwaltung den Link jederzeit wieder anzeigen kann.

-- Herkunft „workspace“ für Dateien, die über einen Link hochgeladen wurden
ALTER TABLE file_nodes DROP CONSTRAINT file_nodes_origin_check;
ALTER TABLE file_nodes ADD CONSTRAINT file_nodes_origin_check
    CHECK (origin IN ('upload', 'web', 'android_backup', 'sync', 'google_drive', 'google_takeout', 'workspace'));

CREATE TABLE workspaces (
    id             uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    owner_id       bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    name           text        NOT NULL CHECK (char_length(name) BETWEEN 1 AND 100),
    folder_id      uuid        REFERENCES file_nodes (id) ON DELETE SET NULL,
    created_at     timestamptz NOT NULL DEFAULT now(),
    updated_at     timestamptz NOT NULL DEFAULT now(),
    -- Push an den Eigentümer: noch nicht gemeldete Link-Uploads und Zeitpunkt der letzten Meldung
    notify_pending integer     NOT NULL DEFAULT 0,
    notified_at    timestamptz
);
CREATE INDEX workspaces_owner_idx ON workspaces (owner_id, created_at DESC, id DESC);
CREATE INDEX workspaces_folder_idx ON workspaces (folder_id) WHERE folder_id IS NOT NULL;

CREATE TABLE workspace_links (
    id               uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    workspace_id     uuid        NOT NULL REFERENCES workspaces (id) ON DELETE CASCADE,
    token_hash       bytea       NOT NULL UNIQUE,
    token_sealed     bytea       NOT NULL,
    kek_version      integer     NOT NULL,
    label            text        NOT NULL CHECK (char_length(label) BETWEEN 1 AND 100),
    can_upload       boolean     NOT NULL,
    can_view         boolean     NOT NULL,
    password_hash    text,
    -- Stand des Passworts: jede Änderung zählt hoch und macht Sitzungen und signierte Download-URLs ungültig
    password_version integer     NOT NULL DEFAULT 0,
    expires_at       timestamptz,
    max_file_bytes   bigint      NOT NULL DEFAULT 5368709120 CHECK (max_file_bytes BETWEEN 1048576 AND 53687091200),
    created_at       timestamptz NOT NULL DEFAULT now(),
    updated_at       timestamptz NOT NULL DEFAULT now(),
    revoked_at       timestamptz,
    -- höchstens minütlich geschrieben
    last_used_at     timestamptz,
    upload_count     bigint      NOT NULL DEFAULT 0,
    upload_bytes     bigint      NOT NULL DEFAULT 0,
    CONSTRAINT workspace_links_rights_check CHECK (can_upload OR can_view)
);
CREATE INDEX workspace_links_workspace_idx ON workspace_links (workspace_id, created_at DESC);

-- Entsperrte Link-Sitzungen (Passwortschutz): nur SHA-256 des Sitzungs-Tokens, 12 h gültig
CREATE TABLE workspace_sessions (
    id               uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    link_id          uuid        NOT NULL REFERENCES workspace_links (id) ON DELETE CASCADE,
    token_hash       bytea       NOT NULL UNIQUE,
    password_version integer     NOT NULL,
    created_at       timestamptz NOT NULL DEFAULT now(),
    expires_at       timestamptz NOT NULL
);
CREATE INDEX workspace_sessions_link_idx ON workspace_sessions (link_id);
CREATE INDEX workspace_sessions_expires_idx ON workspace_sessions (expires_at);

-- Fehlversuche beim Entsperren je Link und IP (nur HMAC der IP, kurz aufbewahrt; nicht in der Aktivität)
CREATE TABLE workspace_unlock_failures (
    link_id uuid        NOT NULL REFERENCES workspace_links (id) ON DELETE CASCADE,
    ip_key  bytea       NOT NULL,
    at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX workspace_unlock_failures_idx ON workspace_unlock_failures (link_id, ip_key, at);
CREATE INDEX workspace_unlock_failures_at_idx ON workspace_unlock_failures (at);

-- Aktivität (ohne IP-Adressen), 90 Tage aufbewahrt (maintenance.cleanup)
CREATE TABLE workspace_activity (
    id            bigint      GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    workspace_id  uuid        NOT NULL REFERENCES workspaces (id) ON DELETE CASCADE,
    link_id       uuid        REFERENCES workspace_links (id) ON DELETE SET NULL,
    at            timestamptz NOT NULL DEFAULT now(),
    action        text        NOT NULL CHECK (action IN ('upload', 'download', 'zip', 'unlock_failed')),
    name          text,
    size          bigint,
    uploader_name text
);
CREATE INDEX workspace_activity_workspace_idx ON workspace_activity (workspace_id, at DESC, id DESC);
-- Tagesgrenzen je Link (Uploads der letzten 24 h)
CREATE INDEX workspace_activity_link_idx ON workspace_activity (link_id, at) WHERE action = 'upload';
CREATE INDEX workspace_activity_at_idx ON workspace_activity (at);

-- Uploads über einen Link: eigene Art „workspace“, an den Link gebunden (Widerruf bzw. Löschen des Workspace
-- verwirft sie). Offene Uploads sind je Link + Hash + Ziel eindeutig (Fortsetzen über denselben Link).
ALTER TABLE uploads DROP CONSTRAINT uploads_kind_check;
ALTER TABLE uploads ADD CONSTRAINT uploads_kind_check CHECK (kind IN ('media', 'file', 'workspace'));
ALTER TABLE uploads DROP CONSTRAINT uploads_target_check;
ALTER TABLE uploads ADD CONSTRAINT uploads_target_check CHECK ((kind IN ('file', 'workspace')) = (target IS NOT NULL));
ALTER TABLE uploads ADD COLUMN workspace_link_id uuid REFERENCES workspace_links (id) ON DELETE CASCADE;
ALTER TABLE uploads ADD CONSTRAINT uploads_workspace_check CHECK ((kind = 'workspace') = (workspace_link_id IS NOT NULL));
CREATE UNIQUE INDEX uploads_open_workspace_idx ON uploads (workspace_link_id, sha256, (target->>'key'))
    WHERE state = 'open' AND kind = 'workspace';
CREATE INDEX uploads_workspace_link_idx ON uploads (workspace_link_id) WHERE workspace_link_id IS NOT NULL;
