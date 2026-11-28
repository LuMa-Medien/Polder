-- Dateien (wie Google Drive), Versionen, Deduplizierung, Freigaben (docs/KONZEPT-DATEIEN-BACKUP.md Abschnitt 3)

-- Suche im Namen („enthält“) über Trigramm-Index, falls pg_trgm verfügbar ist (seit PostgreSQL 13 eine
-- „trusted“ Erweiterung: der Datenbank-Eigentümer darf sie anlegen). Sonst bleibt ein Präfix-Index.
DO $$
BEGIN
    CREATE EXTENSION IF NOT EXISTS pg_trgm;
EXCEPTION WHEN OTHERS THEN
    RAISE NOTICE 'pg_trgm nicht verfügbar (%), Suche ohne Trigramm-Index', SQLERRM;
END $$;

-- Blobs für Dateien (LMC1 wie Originale, Metadatenblock mit Dateiname/MIME/SHA-256/Herkunft)
ALTER TABLE blobs DROP CONSTRAINT blobs_kind_check;
ALTER TABLE blobs ADD CONSTRAINT blobs_kind_check CHECK (kind IN ('original', 'pack', 'file'));

-- Änderungsprotokoll: Dateien
ALTER TABLE changes DROP CONSTRAINT changes_entity_check;
ALTER TABLE changes ADD CONSTRAINT changes_entity_check CHECK (entity IN ('media', 'album', 'person', 'file'));

-- Uploads: Medien (wie bisher) oder Datei mit Ziel (Ordner, Name, Konfliktregel …). Offene Datei-Uploads
-- sind je Nutzer + Hash + Ziel eindeutig (target->>'key' = Eigentümer, Ordner, Name in Kleinbuchstaben):
-- dieselbe Datei kann parallel in verschiedene Ordner hochgeladen werden, ein erneuter Aufruf für dasselbe
-- Ziel setzt den offenen Upload fort.
ALTER TABLE uploads ADD COLUMN kind text NOT NULL DEFAULT 'media' CHECK (kind IN ('media', 'file'));
ALTER TABLE uploads ADD COLUMN target jsonb;
ALTER TABLE uploads ADD CONSTRAINT uploads_target_check CHECK ((kind = 'file') = (target IS NOT NULL));
DROP INDEX uploads_open_idx;
CREATE UNIQUE INDEX uploads_open_idx ON uploads (user_id, sha256) WHERE state = 'open' AND kind = 'media';
CREATE UNIQUE INDEX uploads_open_file_idx ON uploads (user_id, sha256, (target->>'key')) WHERE state = 'open' AND kind = 'file';

-- Ordner und Dateien. Speicher gehört immer dem Eigentümer (auch bei Uploads von Mitbearbeitern).
CREATE TABLE file_nodes (
    id                 uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    owner_id           bigint      NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    parent_id          uuid        REFERENCES file_nodes (id) ON DELETE CASCADE,   -- NULL = Wurzel des Eigentümers
    name               text        NOT NULL,
    kind               text        NOT NULL CHECK (kind IN ('folder', 'file')),
    current_version_id uuid,
    size               bigint      NOT NULL DEFAULT 0,
    mime               text,
    modified_at        timestamptz NOT NULL DEFAULT now(),   -- Änderungszeit der Datei beim Client
    origin             text        NOT NULL DEFAULT 'upload'
                       CHECK (origin IN ('upload', 'web', 'android_backup', 'sync', 'google_drive', 'google_takeout')),
    trashed_at         timestamptz,
    trashed_root       boolean     NOT NULL DEFAULT false,   -- dieser Knoten wurde gelöscht (Kinder erben trashed_at)
    created_by         bigint      REFERENCES users (id) ON DELETE SET NULL,
    created_at         timestamptz NOT NULL DEFAULT now(),
    updated_at         timestamptz NOT NULL DEFAULT now(),
    -- Verbotene Namen: leer, „.“, „..“, „/“, „\“, Steuerzeichen, mehr als 255 Byte UTF-8 (NFC prüft die API)
    CONSTRAINT file_nodes_name_check CHECK (
        name <> '' AND name NOT IN ('.', '..') AND octet_length(name) <= 255 AND name !~ '[/\\[:cntrl:]]'
    ),
    CONSTRAINT file_nodes_version_check CHECK (kind = 'file' OR current_version_id IS NULL),
    CONSTRAINT file_nodes_trash_check CHECK (trashed_at IS NOT NULL OR NOT trashed_root),
    CONSTRAINT file_nodes_parent_check CHECK (parent_id IS DISTINCT FROM id)
);
-- Name je Ordner eindeutig, ohne Groß-/Kleinschreibung (nur außerhalb des Papierkorbs)
CREATE UNIQUE INDEX file_nodes_name_idx ON file_nodes
    (owner_id, coalesce(parent_id, '00000000-0000-0000-0000-000000000000'::uuid), lower(name))
    WHERE trashed_at IS NULL;
-- Kinderliste, Teilbäume, ON DELETE CASCADE
CREATE INDEX file_nodes_parent_idx ON file_nodes (parent_id, kind, lower(name));
CREATE INDEX file_nodes_root_idx ON file_nodes (owner_id, kind, lower(name)) WHERE parent_id IS NULL;
-- Papierkorb (Liste je Eigentümer, Frist)
CREATE INDEX file_nodes_trash_idx ON file_nodes (owner_id, trashed_at DESC, id DESC) WHERE trashed_root;
CREATE INDEX file_nodes_trash_purge_idx ON file_nodes (trashed_at) WHERE trashed_root;
CREATE INDEX file_nodes_created_by_idx ON file_nodes (created_by) WHERE created_by IS NOT NULL;
-- Suche im Namen
DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_extension WHERE extname = 'pg_trgm') THEN
        EXECUTE 'CREATE INDEX file_nodes_search_idx ON file_nodes USING gin (lower(name) gin_trgm_ops) WHERE trashed_at IS NULL';
    ELSE
        EXECUTE 'CREATE INDEX file_nodes_search_idx ON file_nodes (lower(name) text_pattern_ops) WHERE trashed_at IS NULL';
    END IF;
END $$;

-- Fassungen einer Datei; die aktuelle steht in file_nodes.current_version_id
CREATE TABLE file_versions (
    id           uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    node_id      uuid        NOT NULL REFERENCES file_nodes (id) ON DELETE CASCADE,
    blob_id      uuid        NOT NULL REFERENCES blobs (id),
    sha256       bytea       NOT NULL,
    size         bigint      NOT NULL,
    modified_at  timestamptz NOT NULL,
    created_at   timestamptz NOT NULL DEFAULT now(),
    created_by   bigint      REFERENCES users (id) ON DELETE SET NULL,
    session_id   uuid        REFERENCES sessions (id) ON DELETE SET NULL,
    device_name  text
);
CREATE INDEX file_versions_node_idx ON file_versions (node_id, created_at DESC, id DESC);
CREATE INDEX file_versions_blob_idx ON file_versions (blob_id);
CREATE INDEX file_versions_created_idx ON file_versions (created_at);
CREATE INDEX file_versions_session_idx ON file_versions (session_id) WHERE session_id IS NOT NULL;
CREATE INDEX file_versions_created_by_idx ON file_versions (created_by) WHERE created_by IS NOT NULL;
ALTER TABLE file_nodes ADD CONSTRAINT file_nodes_current_version_fk
    FOREIGN KEY (current_version_id) REFERENCES file_versions (id) DEFERRABLE INITIALLY DEFERRED;
CREATE INDEX file_nodes_current_version_idx ON file_nodes (current_version_id) WHERE current_version_id IS NOT NULL;

-- Deduplizierung je Eigentümer: gleicher Inhalt = ein Blob, egal wie oft und wo
CREATE TABLE file_contents (
    owner_id    bigint      NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    sha256      bytea       NOT NULL,
    blob_id     uuid        NOT NULL UNIQUE REFERENCES blobs (id),
    size        bigint      NOT NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (owner_id, sha256)
);

-- Freigabe eines Ordners
CREATE TABLE shares (
    id          uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    node_id     uuid        NOT NULL UNIQUE REFERENCES file_nodes (id) ON DELETE CASCADE,
    owner_id    bigint      NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    created_at  timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX shares_owner_idx ON shares (owner_id);

CREATE TABLE share_members (
    id               uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    share_id         uuid        NOT NULL REFERENCES shares (id) ON DELETE CASCADE,
    email            text        NOT NULL,
    user_id          bigint      REFERENCES users (id) ON DELETE CASCADE,     -- sobald angenommen
    role             text        NOT NULL CHECK (role IN ('viewer', 'editor')),
    state            text        NOT NULL DEFAULT 'invited' CHECK (state IN ('invited', 'accepted', 'declined', 'revoked')),
    token_hash       bytea       UNIQUE,                                      -- SHA-256 des Einladungs-Tokens (einmalig)
    token_expires_at timestamptz,
    message          text,
    invited_by       bigint      REFERENCES users (id) ON DELETE SET NULL,
    invited_at       timestamptz NOT NULL DEFAULT now(),
    accepted_at      timestamptz,
    declined_at      timestamptz,
    revoked_at       timestamptz,
    updated_at       timestamptz NOT NULL DEFAULT now(),
    CHECK (state <> 'accepted' OR user_id IS NOT NULL)
);
-- je Freigabe höchstens eine offene/angenommene Mitgliedschaft je E-Mail bzw. Konto
CREATE UNIQUE INDEX share_members_email_idx ON share_members (share_id, lower(email)) WHERE state IN ('invited', 'accepted');
CREATE UNIQUE INDEX share_members_user_idx ON share_members (share_id, user_id) WHERE state = 'accepted';
CREATE INDEX share_members_accepted_idx ON share_members (user_id) WHERE state = 'accepted';
CREATE INDEX share_members_invited_idx ON share_members (lower(email)) WHERE state = 'invited';
CREATE INDEX share_members_invited_by_idx ON share_members (invited_by) WHERE invited_by IS NOT NULL;

-- ---------------------------------------------------------------------------------------------
-- Zugriff: Vorfahren eines Knotens (inkl. ihm selbst, depth 0) über einen rekursiven CTE
CREATE FUNCTION file_ancestors(p_node uuid) RETURNS TABLE (node_id uuid, depth integer)
LANGUAGE sql STABLE AS $$
    WITH RECURSIVE a AS (
        SELECT n.id, n.parent_id, 0 AS depth FROM file_nodes n WHERE n.id = p_node
        UNION ALL
        SELECT p.id, p.parent_id, a.depth + 1 FROM file_nodes p JOIN a ON p.id = a.parent_id WHERE a.depth < 10000
    )
    SELECT id, depth FROM a
$$;

-- Teilbaum eines Knotens (inkl. ihm selbst, auch Papierkorb-Inhalte)
CREATE FUNCTION file_subtree(p_root uuid) RETURNS TABLE (node_id uuid)
LANGUAGE sql STABLE AS $$
    WITH RECURSIVE t AS (
        SELECT n.id, 0 AS depth FROM file_nodes n WHERE n.id = p_root
        UNION ALL
        SELECT c.id, t.depth + 1 FROM file_nodes c JOIN t ON c.parent_id = t.id WHERE t.depth < 10000
    )
    SELECT id FROM t
$$;

-- Aktive Freigabe (mindestens ein eingeladenes oder angenommenes Mitglied), in der ein Knoten liegt:
-- nächster Vorfahre (oder er selbst) mit einer solchen Freigabe. NULL = keine.
CREATE FUNCTION file_share_of(p_node uuid) RETURNS uuid
LANGUAGE sql STABLE AS $$
    SELECT s.id FROM file_ancestors(p_node) a JOIN shares s ON s.node_id = a.node_id
    WHERE EXISTS (SELECT 1 FROM share_members m WHERE m.share_id = s.id AND m.state IN ('invited', 'accepted'))
    ORDER BY a.depth LIMIT 1
$$;

-- Rolle eines Nutzers für einen Knoten: owner | editor | viewer | NULL (kein Zugriff → 404).
-- Einzige Stelle, an der Zugriff entschieden wird (Polder\Files\FileAccess nutzt sie für jede Abfrage).
CREATE FUNCTION file_role(p_user bigint, p_node uuid) RETURNS text
LANGUAGE sql STABLE AS $$
    SELECT CASE WHEN n.owner_id = p_user THEN 'owner' ELSE (
        SELECT m.role FROM share_members m
        WHERE m.share_id = file_share_of(p_node) AND m.user_id = p_user AND m.state = 'accepted'
        LIMIT 1
    ) END
    FROM file_nodes n WHERE n.id = p_node
$$;

-- Angenommene Mitglieder der Freigabe, in der ein Knoten liegt (NULL-Knoten = Wurzel → keine)
CREATE FUNCTION file_share_users(p_node uuid) RETURNS SETOF bigint
LANGUAGE sql STABLE AS $$
    SELECT m.user_id FROM share_members m
    WHERE m.share_id = file_share_of(p_node) AND m.state = 'accepted' AND m.user_id IS NOT NULL
$$;

-- ---------------------------------------------------------------------------------------------
-- Änderungsprotokoll: jede Änderung eines Knotens für den Eigentümer und alle angenommenen Mitglieder
-- der umgebenden Freigabe. Der Feed liefert immer den aktuellen Zustand: was ein Nutzer nicht (mehr)
-- sehen darf (z. B. Papierkorb für Mitglieder), steht dort als gelöscht – unabhängig von „op“.
CREATE FUNCTION file_node_touch() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    NEW.updated_at := now();
    RETURN NEW;
END $$;
CREATE TRIGGER file_nodes_touch BEFORE UPDATE ON file_nodes FOR EACH ROW
    WHEN (OLD.* IS DISTINCT FROM NEW.*) EXECUTE FUNCTION file_node_touch();

CREATE FUNCTION file_node_changed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        INSERT INTO changes (user_id, entity, entity_id, op)
            SELECT x.u, 'file', OLD.id, 'delete'
            FROM (SELECT OLD.owner_id AS u UNION SELECT file_share_users(OLD.parent_id)) x;
        RETURN NULL;
    END IF;
    INSERT INTO changes (user_id, entity, entity_id, op)
        SELECT x.u, 'file', NEW.id, 'upsert'
        FROM (SELECT NEW.owner_id AS u UNION SELECT file_share_users(NEW.id)) x;
    IF TG_OP = 'UPDATE' AND OLD.parent_id IS DISTINCT FROM NEW.parent_id THEN
        -- Verschoben: Wer dadurch Zugriff verliert bzw. gewinnt, erfährt es für den ganzen Teilbaum
        INSERT INTO changes (user_id, entity, entity_id, op)
            SELECT x.u, 'file', t.node_id, 'delete'
            FROM (SELECT file_share_users(OLD.parent_id) AS u EXCEPT SELECT file_share_users(NEW.parent_id)) x
            CROSS JOIN file_subtree(NEW.id) t;
        INSERT INTO changes (user_id, entity, entity_id, op)
            SELECT x.u, 'file', t.node_id, 'upsert'
            FROM (SELECT file_share_users(NEW.parent_id) AS u EXCEPT SELECT file_share_users(OLD.parent_id)) x
            CROSS JOIN file_subtree(NEW.id) t;
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER file_nodes_changes_ins AFTER INSERT ON file_nodes FOR EACH ROW EXECUTE FUNCTION file_node_changed();
CREATE TRIGGER file_nodes_changes_upd AFTER UPDATE ON file_nodes FOR EACH ROW
    WHEN (OLD.* IS DISTINCT FROM NEW.*) EXECUTE FUNCTION file_node_changed();
CREATE TRIGGER file_nodes_changes_del AFTER DELETE ON file_nodes FOR EACH ROW EXECUTE FUNCTION file_node_changed();

-- Annahme bzw. Entzug/Verlassen einer Freigabe: alle Knoten der Freigabe für das Mitglied als upsert bzw.
-- delete melden. Für den Eigentümer ändert sich „shared“ des Ordners.
CREATE FUNCTION share_member_changed() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    v_node  uuid;
    v_owner bigint;
    v_was   bigint;
    v_now   bigint;
BEGIN
    IF TG_OP = 'DELETE' THEN
        SELECT s.node_id, s.owner_id INTO v_node, v_owner FROM shares s WHERE s.id = OLD.share_id;
    ELSE
        SELECT s.node_id, s.owner_id INTO v_node, v_owner FROM shares s WHERE s.id = NEW.share_id;
    END IF;
    IF v_node IS NULL THEN
        RETURN NULL;  -- Freigabe samt Ordner endgültig gelöscht
    END IF;
    IF TG_OP <> 'INSERT' AND OLD.state = 'accepted' THEN
        v_was := OLD.user_id;
    END IF;
    IF TG_OP <> 'DELETE' AND NEW.state = 'accepted' THEN
        v_now := NEW.user_id;
    END IF;
    IF v_was IS NOT NULL AND v_was IS DISTINCT FROM v_now THEN
        INSERT INTO changes (user_id, entity, entity_id, op)
            SELECT v_was, 'file', t.node_id, 'delete' FROM file_subtree(v_node) t;
    END IF;
    IF v_now IS NOT NULL AND v_now IS DISTINCT FROM v_was THEN
        INSERT INTO changes (user_id, entity, entity_id, op)
            SELECT v_now, 'file', t.node_id, 'upsert' FROM file_subtree(v_node) t;
    END IF;
    IF TG_OP <> 'UPDATE' OR OLD.state IS DISTINCT FROM NEW.state THEN
        PERFORM log_change(v_owner, 'file', v_node, 'upsert');
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER share_members_changes AFTER INSERT OR DELETE ON share_members
    FOR EACH ROW EXECUTE FUNCTION share_member_changed();
CREATE TRIGGER share_members_changes_upd AFTER UPDATE OF state, user_id ON share_members
    FOR EACH ROW EXECUTE FUNCTION share_member_changed();

-- Sicherungsstatus (backupState) einer Datei folgt dem Blob ihrer aktuellen Version
CREATE FUNCTION file_blob_state_changed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO changes (user_id, entity, entity_id, op)
        SELECT x.u, 'file', n.id, 'upsert'
        FROM file_versions v JOIN file_nodes n ON n.current_version_id = v.id
        CROSS JOIN LATERAL (SELECT n.owner_id AS u UNION SELECT file_share_users(n.id)) x
        WHERE v.blob_id = NEW.id;
    RETURN NULL;
END $$;
CREATE TRIGGER blobs_file_state_changes AFTER UPDATE OF state ON blobs FOR EACH ROW
    WHEN (NEW.kind = 'file' AND OLD.state IS DISTINCT FROM NEW.state)
    EXECUTE FUNCTION file_blob_state_changed();
