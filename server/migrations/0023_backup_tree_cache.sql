-- Ordnerbaum-Zwischenspeicher für „Backups durchsuchen“ (docs/API.md „Schnelles Durchsuchen“, Polder\Backup\SnapshotTreeCache).
--
-- Je Snapshot eine Zeile. Die Struktur selbst liegt verschlüsselt in CACHE_DIR/backup-trees/<file_name>; der Dateiname
-- ist ein Hash der Bindung (Nutzer, Repository, Snapshot, Passwort- und Schlüsselversion), nie ein Pfad oder Name.
-- Ausgeliefert wird nur, was eine Zeile hier hat: Zeilen verschwinden mit dem Snapshot (forget/prune → backup.refresh),
-- dem Repository und dem Konto (ON DELETE CASCADE); Dateien ohne Zeile räumt SnapshotTreeCache::sweep() weg.
--
-- state: queued (Aufbau eingeplant) | building (läuft) | ready (Datei vorhanden) | too_large (mehr Einträge als die
--        Grenze, kein Zwischenspeicher) | failed (Aufbau fehlgeschlagen, frühestens nach einer Stunde erneut)

CREATE TABLE backup_tree_cache (
    repo_id           uuid        NOT NULL,
    snapshot_id       text        NOT NULL,
    user_id           bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    -- backup_repos.password_version beim Aufbau (Teil der Bindung)
    password_version  integer     NOT NULL DEFAULT 0,
    state             text        NOT NULL DEFAULT 'queued' CHECK (state IN ('queued', 'building', 'ready', 'too_large', 'failed')),
    file_name         text        CHECK (file_name ~ '^[0-9a-f]{64}$'),
    size_bytes        bigint      NOT NULL DEFAULT 0,
    entries           integer     NOT NULL DEFAULT 0,
    created_at        timestamptz NOT NULL DEFAULT now(),
    updated_at        timestamptz NOT NULL DEFAULT now(),
    last_used_at      timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (repo_id, snapshot_id),
    FOREIGN KEY (repo_id, snapshot_id) REFERENCES backup_snapshots (repo_id, snapshot_id) ON DELETE CASCADE
);
CREATE UNIQUE INDEX backup_tree_cache_file_idx ON backup_tree_cache (file_name) WHERE file_name IS NOT NULL;
CREATE INDEX backup_tree_cache_user_idx ON backup_tree_cache (user_id);
CREATE INDEX backup_tree_cache_used_idx ON backup_tree_cache (last_used_at);
