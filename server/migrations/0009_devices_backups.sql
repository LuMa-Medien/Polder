-- Geräte (PCs/Server mit polder-agent) und Geräte-Backups mit restic (docs/KONZEPT-DATEIEN-BACKUP.md, Abschnitt 5)

-- Rechner/Server mit Agent. Der Agent meldet sich mit einer normalen Sitzung (sessions, Token „lmc_“) an;
-- wird sie widerrufen, ist das Gerät gesperrt (keine API, kein restic).
CREATE TABLE devices (
    id                  uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id             bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    session_id          uuid        REFERENCES sessions (id) ON DELETE SET NULL,
    name                text        NOT NULL,
    platform            text        NOT NULL CHECK (platform IN ('windows', 'macos', 'linux')),
    kind                text        NOT NULL CHECK (kind IN ('desktop', 'server')),
    hostname            text,
    os_version          text,
    agent_version       text,
    installation_id     uuid,
    settings            jsonb       NOT NULL,
    settings_version    integer     NOT NULL DEFAULT 1,
    last_seen_at        timestamptz,
    status              jsonb       NOT NULL DEFAULT '{"state": "idle", "progress": null, "message": null}',
    overdue_notified_at timestamptz,
    created_at          timestamptz NOT NULL DEFAULT now(),
    updated_at          timestamptz NOT NULL DEFAULT now(),
    revoked_at          timestamptz
);
CREATE UNIQUE INDEX devices_session_idx ON devices (session_id) WHERE session_id IS NOT NULL;
CREATE INDEX devices_user_idx ON devices (user_id);
CREATE INDEX devices_installation_idx ON devices (user_id, installation_id) WHERE revoked_at IS NULL;

-- Kopplungscodes (15 min). Der Agent fragt mit pairingId + pollToken nach; in der DB steht nur der Hash.
-- Das Sitzungs-Token entsteht erst beim ersten Nachfragen nach der Bestätigung (einmalig, nie gespeichert).
CREATE TABLE device_pairings (
    id                  uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    code                text        NOT NULL UNIQUE CHECK (code ~ '^[ABCDEFGHJKLMNPQRSTUVWXYZ23456789]{8}$'),
    poll_token_hash     bytea       NOT NULL,
    name                text        NOT NULL,
    platform            text        NOT NULL CHECK (platform IN ('windows', 'macos', 'linux')),
    kind                text        NOT NULL CHECK (kind IN ('desktop', 'server')),
    hostname            text,
    os_version          text,
    agent_version       text,
    installation_id     uuid,
    user_id             bigint      REFERENCES users (id) ON DELETE CASCADE,
    device_id           uuid        REFERENCES devices (id) ON DELETE CASCADE,
    approved_at         timestamptz,
    delivered_at        timestamptz,
    expires_at          timestamptz NOT NULL,
    created_at          timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX device_pairings_expires_idx ON device_pairings (expires_at);

-- Befehle aus dem Web an den Agent (abgeholt per Heartbeat)
CREATE TABLE device_commands (
    id           uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    device_id    uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    type         text        NOT NULL CHECK (type IN ('backup_now', 'sync_now', 'cancel')),
    created_by   bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at   timestamptz NOT NULL DEFAULT now(),
    delivered_at timestamptz,
    done_at      timestamptz
);
CREATE INDEX device_commands_open_idx ON device_commands (device_id, created_at) WHERE done_at IS NULL;

-- restic-Repository je Gerät: <resticDir der Box>/<id>. box_id verweist auf storage_boxes (Speicherpool).
CREATE TABLE backup_repos (
    id                uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id           bigint      NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    device_id         uuid        REFERENCES devices (id) ON DELETE SET NULL,
    box_id            smallint    NOT NULL REFERENCES storage_boxes (id),
    initialized_at    timestamptz,
    size_bytes        bigint      NOT NULL DEFAULT 0,
    snapshot_count    integer     NOT NULL DEFAULT 0,
    last_snapshot_at  timestamptz,
    last_refresh_at   timestamptz,
    last_prune_at     timestamptz,
    last_check_at     timestamptz,
    last_error        text,
    -- Version des Backup-Passworts (user_backup_secrets.version), deren Schlüssel nachweislich im Repository ist
    -- (während eines Passwortwechsels: Agents bekommen das neue Passwort, sobald ihr Repository umgestellt ist)
    password_version  integer,
    state             text        NOT NULL DEFAULT 'active' CHECK (state IN ('active', 'deleting', 'deleted')),
    delete_after      timestamptz,
    created_at        timestamptz NOT NULL DEFAULT now(),
    updated_at        timestamptz NOT NULL DEFAULT now(),
    CHECK (state <> 'deleting' OR delete_after IS NOT NULL)
);
-- Ein Repository je Gerät (gelöschte zählen nicht)
CREATE UNIQUE INDEX backup_repos_device_idx ON backup_repos (device_id) WHERE device_id IS NOT NULL AND state <> 'deleted';
CREATE INDEX backup_repos_user_idx ON backup_repos (user_id) WHERE state = 'active';

-- Läufe laut Agent
CREATE TABLE backup_runs (
    id           uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    device_id    uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    repo_id      uuid        REFERENCES backup_repos (id) ON DELETE SET NULL,
    kind         text        NOT NULL DEFAULT 'backup' CHECK (kind IN ('backup')),
    started_at   timestamptz NOT NULL DEFAULT now(),
    finished_at  timestamptz,
    status       text        NOT NULL DEFAULT 'running'
                 CHECK (status IN ('running', 'success', 'warning', 'error', 'cancelled')),
    snapshot_id  text,
    summary      jsonb,
    error        text,
    CHECK (status = 'running' OR finished_at IS NOT NULL)
);
CREATE INDEX backup_runs_device_idx ON backup_runs (device_id, started_at DESC);
CREATE INDEX backup_runs_success_idx ON backup_runs (device_id, finished_at DESC) WHERE status IN ('success', 'warning');

-- Zwischenspeicher aus „restic snapshots --json“ (Anzeige ohne restic-Aufruf)
CREATE TABLE backup_snapshots (
    repo_id      uuid        NOT NULL REFERENCES backup_repos (id) ON DELETE CASCADE,
    snapshot_id  text        NOT NULL CHECK (snapshot_id ~ '^[0-9a-f]{64}$'),
    time         timestamptz NOT NULL,
    hostname     text,
    paths        jsonb       NOT NULL DEFAULT '[]',
    tags         jsonb       NOT NULL DEFAULT '[]',
    summary      jsonb,
    PRIMARY KEY (repo_id, snapshot_id)
);
CREATE INDEX backup_snapshots_time_idx ON backup_snapshots (repo_id, time DESC);

-- Backup-Passwort je Konto (für alle Geräte): Envelope wie LMC1 – zufälliger Datenschlüssel, mit dem
-- Hauptschlüssel (KEK, kek_version) verschlüsselt; Aufbau siehe Polder\Backup\BackupSecrets.
-- pending_*: neues Passwort während eines Wechsels (bis alle Repositories umgestellt sind; bis dahin gilt sealed).
-- version zählt die Passwörter (Agents laden ihre Konfiguration neu, wenn sich secretVersion ändert).
CREATE TABLE user_backup_secrets (
    user_id              bigint      PRIMARY KEY REFERENCES users (id) ON DELETE CASCADE,
    sealed               bytea       NOT NULL,
    kek_version          integer     NOT NULL,
    version              integer     NOT NULL DEFAULT 1,
    pending_sealed       bytea,
    pending_kek_version  integer,
    pending_since        timestamptz,
    created_at           timestamptz NOT NULL DEFAULT now(),
    updated_at           timestamptz NOT NULL DEFAULT now(),
    CHECK ((pending_sealed IS NULL) = (pending_kek_version IS NULL))
);

-- Freischaltung „Backups durchsuchen“ nach Eingabe des Backup-Passworts (Token „lbu_“, nur der Hash),
-- an die Sitzung gebunden, 15 min gültig und bei Nutzung verlängert.
CREATE TABLE backup_unlocks (
    id          uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id     bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    session_id  uuid        NOT NULL REFERENCES sessions (id) ON DELETE CASCADE,
    token_hash  bytea       NOT NULL UNIQUE,
    created_at  timestamptz NOT NULL DEFAULT now(),
    expires_at  timestamptz NOT NULL
);
CREATE INDEX backup_unlocks_expires_idx ON backup_unlocks (expires_at);
CREATE INDEX backup_unlocks_user_idx ON backup_unlocks (user_id);
