-- 360°-Abspielversionen (docs/API.md „360°-Abspielversionen (LRV, vom PC erzeugt) und Darstellungen“).
-- Der Server rechnet nichts um: Abgespielt wird (1) die LRV der Kamera, (2) eine vom PC (polder-agent, kind desktop)
-- erzeugte Abspielversion, (3) das Original.
--
-- 1) LRV-Zuordnung in „Dateien“: LRV_<Datum>_<Zeit>_<NN>_<Nr>.lrv gehört zu VID_<Datum>_<Zeit>_<NN>_<Nr>.insv im selben
--    Ordner (NN darf abweichen, Groß-/Kleinschreibung egal). Die Zuordnung steht im Original (file_nodes.lrv_node_id)
--    und wird per Trigger bei jedem Anlegen/Umbenennen/Verschieben/Papierkorb/Löschen einer der beiden Seiten neu
--    ermittelt; den Bestand zieht FileLrvBackfill gedrosselt nach (Lesezeiger über einen Teilindex).
-- 2) Erzeugte Abspielversionen (playback_versions): eigener Blob-Typ „playback“ (LMC1 wie Originale: Spool → Storage
--    Box → Zurücklesen → verified), verknüpft mit der Original-Version (Datei) bzw. dem Medium. Neue Version des
--    Originals bzw. endgültiges Löschen → Abspielversion samt Blob gelöscht (Trigger).
-- 3) Proxy-Jobs (proxy_jobs): Vergabe an Desktop-Geräte mit Sperre (Lease), Fehlschläge zählen.

-- ---------------------------------------------------------------------------------------------
-- 1) LRV-Zuordnung

-- Rolle eines Dateinamens: 'lrv' (LRV_…​.lrv), 'original' (VID_…​.insv) oder NULL. „PRO_“-Präfix (Pro-Modus) erlaubt.
CREATE FUNCTION file_lrv_role(name text) RETURNS text LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$
    SELECT CASE
        WHEN lower(name) ~ '^(pro_)?lrv_[0-9]{8}_[0-9]{6}_[0-9]{2}_[0-9]{3}\.lrv$' THEN 'lrv'
        WHEN lower(name) ~ '^(pro_)?vid_[0-9]{8}_[0-9]{6}_[0-9]{2}_[0-9]{3}\.insv$' THEN 'original'
    END
$$;

-- Aufnahme-Schlüssel ohne Linsen-/Spurkennung NN: „[pro_]<Datum>_<Zeit>_<Nr>“ (klein), NULL ohne passende Rolle.
-- Bewusst ohne Aufruf von file_lrv_role: Die Funktion steht in Index-Ausdrücken, und PostgreSQL 17 wertet diese bei
-- CREATE INDEX/REINDEX/ANALYZE mit search_path = pg_catalog aus – eigene Funktionen wären dort nicht auffindbar.
CREATE FUNCTION file_lrv_key(name text) RETURNS text LANGUAGE sql IMMUTABLE PARALLEL SAFE AS $$
    SELECT CASE WHEN lower(name) ~ '^(pro_)?(lrv_[0-9]{8}_[0-9]{6}_[0-9]{2}_[0-9]{3}\.lrv|vid_[0-9]{8}_[0-9]{6}_[0-9]{2}_[0-9]{3}\.insv)$' THEN
        regexp_replace(lower(name), '^(pro_)?(vid|lrv)_([0-9]{8}_[0-9]{6})_[0-9]{2}_([0-9]{3})\.[a-z]+$', '\1\3_\4')
    END
$$;

-- Zugeordnete LRV eines Originals (gleicher Eigentümer und Ordner). Ohne Fremdschlüssel: die Zuordnung wird bei
-- jeder Änderung beider Seiten neu ermittelt, Leser prüfen zusätzlich Ordner und Papierkorb-Zustand.
ALTER TABLE file_nodes ADD COLUMN lrv_node_id uuid;
CREATE INDEX file_nodes_lrv_idx ON file_nodes
    (owner_id, coalesce(parent_id, '00000000-0000-0000-0000-000000000000'::uuid), file_lrv_key(name))
    WHERE file_lrv_key(name) IS NOT NULL;
-- Nachziehen des Bestands: nur Knoten mit Kamera-Namen, nach ID
CREATE INDEX file_nodes_lrv_walk_idx ON file_nodes (id) WHERE file_lrv_key(name) IS NOT NULL;
CREATE INDEX file_nodes_lrv_target_idx ON file_nodes (lrv_node_id) WHERE lrv_node_id IS NOT NULL;

-- Zuordnung aller Originale mit diesem Schlüssel in diesem Ordner neu ermitteln: die neueste LRV mit gleichem
-- Papierkorb-Zustand (beide sichtbar bzw. beide im Papierkorb).
CREATE FUNCTION file_lrv_relink(p_owner bigint, p_parent uuid, p_key text) RETURNS void LANGUAGE sql AS $$
    UPDATE file_nodes o SET lrv_node_id = x.lrv
    FROM (
        SELECT c.id, (
            SELECT l.id FROM file_nodes l
            WHERE l.owner_id = p_owner
              AND coalesce(l.parent_id, '00000000-0000-0000-0000-000000000000'::uuid)
                  = coalesce(p_parent, '00000000-0000-0000-0000-000000000000'::uuid)
              AND file_lrv_key(l.name) = p_key AND file_lrv_role(l.name) = 'lrv' AND l.kind = 'file'
              AND (l.trashed_at IS NULL) = (c.trashed_at IS NULL)
            ORDER BY l.modified_at DESC, l.id LIMIT 1
        ) AS lrv
        FROM file_nodes c
        WHERE c.owner_id = p_owner
          AND coalesce(c.parent_id, '00000000-0000-0000-0000-000000000000'::uuid)
              = coalesce(p_parent, '00000000-0000-0000-0000-000000000000'::uuid)
          AND file_lrv_key(c.name) = p_key AND file_lrv_role(c.name) = 'original' AND c.kind = 'file'
    ) x
    WHERE o.id = x.id AND o.lrv_node_id IS DISTINCT FROM x.lrv
$$;

-- Trigger: alte und neue Lage (Ordner, Schlüssel) neu zuordnen; ein Knoten, der kein Original mehr ist, verliert
-- seine Zuordnung. Setzt nur lrv_node_id (löst also sich selbst nicht erneut aus); die Änderung des Originals
-- erscheint über file_nodes_changes_upd in /files/changes.
CREATE FUNCTION file_lrv_changed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP IN ('UPDATE', 'DELETE') AND file_lrv_key(OLD.name) IS NOT NULL THEN
        PERFORM file_lrv_relink(OLD.owner_id, OLD.parent_id, file_lrv_key(OLD.name));
    END IF;
    IF TG_OP IN ('INSERT', 'UPDATE') THEN
        IF file_lrv_key(NEW.name) IS NOT NULL THEN
            PERFORM file_lrv_relink(NEW.owner_id, NEW.parent_id, file_lrv_key(NEW.name));
        END IF;
        IF file_lrv_role(NEW.name) IS DISTINCT FROM 'original' OR NEW.kind <> 'file' THEN
            UPDATE file_nodes SET lrv_node_id = NULL WHERE id = NEW.id AND lrv_node_id IS NOT NULL;
        END IF;
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER file_nodes_lrv_ins AFTER INSERT ON file_nodes FOR EACH ROW
    WHEN (file_lrv_key(NEW.name) IS NOT NULL) EXECUTE FUNCTION file_lrv_changed();
CREATE TRIGGER file_nodes_lrv_upd AFTER UPDATE OF name, parent_id, trashed_at ON file_nodes FOR EACH ROW
    WHEN ((file_lrv_key(OLD.name) IS NOT NULL OR file_lrv_key(NEW.name) IS NOT NULL)
          AND (OLD.name, OLD.parent_id, OLD.trashed_at IS NULL) IS DISTINCT FROM (NEW.name, NEW.parent_id, NEW.trashed_at IS NULL))
    EXECUTE FUNCTION file_lrv_changed();
CREATE TRIGGER file_nodes_lrv_del AFTER DELETE ON file_nodes FOR EACH ROW
    WHEN (file_lrv_key(OLD.name) IS NOT NULL) EXECUTE FUNCTION file_lrv_changed();

-- Neue Version/Größe einer zugeordneten LRV ändert preview.playback ihrer Originale
CREATE FUNCTION file_lrv_target_changed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO changes (user_id, entity, entity_id, op)
        SELECT x.u, 'file', o.id, 'upsert' FROM file_nodes o
        CROSS JOIN LATERAL (SELECT o.owner_id AS u UNION SELECT file_share_users(o.id)) x
        WHERE o.lrv_node_id = NEW.id;
    RETURN NULL;
END $$;
CREATE TRIGGER file_nodes_lrv_target_changes AFTER UPDATE OF current_version_id, size ON file_nodes FOR EACH ROW
    WHEN (file_lrv_role(NEW.name) = 'lrv' AND (OLD.current_version_id, OLD.size) IS DISTINCT FROM (NEW.current_version_id, NEW.size))
    EXECUTE FUNCTION file_lrv_target_changed();

-- Vorschau (Maße, Codec, Projektion) einer LRV fertig → auch ihre Originale gelten als geändert (Migration 0021)
CREATE OR REPLACE FUNCTION file_preview_changed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO changes (user_id, entity, entity_id, op)
        SELECT x.u, 'file', n.id, 'upsert'
        FROM file_versions v JOIN file_nodes n ON n.current_version_id = v.id
        CROSS JOIN LATERAL (SELECT n.owner_id AS u UNION SELECT file_share_users(n.id)) x
        WHERE v.blob_id = NEW.blob_id;
    INSERT INTO changes (user_id, entity, entity_id, op)
        SELECT x.u, 'file', o.id, 'upsert'
        FROM file_versions v JOIN file_nodes l ON l.current_version_id = v.id
        JOIN file_nodes o ON o.lrv_node_id = l.id
        CROSS JOIN LATERAL (SELECT o.owner_id AS u UNION SELECT file_share_users(o.id)) x
        WHERE v.blob_id = NEW.blob_id;
    RETURN NULL;
END $$;

-- ---------------------------------------------------------------------------------------------
-- 2) Vom PC erzeugte Abspielversionen

ALTER TABLE blobs DROP CONSTRAINT blobs_kind_check;
ALTER TABLE blobs ADD CONSTRAINT blobs_kind_check CHECK (kind IN ('original', 'pack', 'file', 'file_preview', 'playback'));

CREATE TABLE playback_versions (
    id                uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id           bigint      NOT NULL REFERENCES users (id) ON DELETE RESTRICT,   -- Eigentümer (Speicher)
    target            text        NOT NULL CHECK (target IN ('file', 'media')),
    file_version_id   uuid        REFERENCES file_versions (id) ON DELETE CASCADE,
    media_id          uuid        REFERENCES media (id) ON DELETE CASCADE,
    blob_id           uuid        NOT NULL UNIQUE REFERENCES blobs (id),
    sha256            bytea       NOT NULL,
    size              bigint      NOT NULL CHECK (size > 0),
    mime              text        NOT NULL DEFAULT 'video/mp4',
    width             integer     NOT NULL,
    height            integer     NOT NULL,
    duration_ms       bigint,
    video_codec       text        NOT NULL,
    projection        text        NOT NULL CHECK (projection IN ('equirectangular', 'dual_fisheye')),
    projection_params jsonb       NOT NULL,
    device_id         uuid        REFERENCES devices (id) ON DELETE SET NULL,          -- erzeugt von
    created_at        timestamptz NOT NULL DEFAULT now(),
    CHECK ((target = 'file') = (file_version_id IS NOT NULL)),
    CHECK ((target = 'media') = (media_id IS NOT NULL))
);
-- höchstens eine je Original-Version bzw. Medium
CREATE UNIQUE INDEX playback_versions_file_idx ON playback_versions (file_version_id) WHERE file_version_id IS NOT NULL;
CREATE UNIQUE INDEX playback_versions_media_idx ON playback_versions (media_id) WHERE media_id IS NOT NULL;
CREATE INDEX playback_versions_user_idx ON playback_versions (user_id);
CREATE INDEX playback_versions_device_idx ON playback_versions (device_id) WHERE device_id IS NOT NULL;

-- Zeile weg (neue Version, endgültiges Löschen von Datei/Version/Medium, auch per ON DELETE CASCADE) → Blob löschen
-- (storage.delete wie JobQueue::enqueue)
CREATE FUNCTION playback_version_deleted() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE blobs SET state = 'deleting' WHERE id = OLD.blob_id AND kind = 'playback' AND state NOT IN ('deleting', 'deleted');
    IF FOUND THEN
        INSERT INTO jobs (queue, type, payload, unique_key, priority)
            VALUES ('storage', 'storage.delete', jsonb_build_object('blob_id', OLD.blob_id), 'delete:' || OLD.blob_id, 80)
            ON CONFLICT (unique_key) WHERE state IN ('queued', 'running') AND unique_key IS NOT NULL DO NOTHING;
        PERFORM pg_notify('polder_jobs_storage', 'storage');
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER playback_versions_blob_del AFTER DELETE ON playback_versions FOR EACH ROW
    EXECUTE FUNCTION playback_version_deleted();

-- Sync-Feeds: Medium bzw. Dateien mit dieser Version als aktueller Version ändern sich (playback)
CREATE FUNCTION playback_version_changed() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    v_media   uuid;
    v_version uuid;
BEGIN
    IF TG_OP = 'DELETE' THEN
        v_media := OLD.media_id; v_version := OLD.file_version_id;
    ELSE
        v_media := NEW.media_id; v_version := NEW.file_version_id;
    END IF;
    IF v_media IS NOT NULL THEN
        INSERT INTO changes (user_id, entity, entity_id, op)
            SELECT m.user_id, 'media', m.id, 'upsert' FROM media m WHERE m.id = v_media;
    END IF;
    IF TG_OP = 'UPDATE' AND OLD.file_version_id IS DISTINCT FROM NEW.file_version_id THEN
        v_version := NEW.file_version_id;
    END IF;
    IF v_version IS NOT NULL THEN
        INSERT INTO changes (user_id, entity, entity_id, op)
            SELECT x.u, 'file', n.id, 'upsert' FROM file_nodes n
            CROSS JOIN LATERAL (SELECT n.owner_id AS u UNION SELECT file_share_users(n.id)) x
            WHERE n.current_version_id = v_version;
    END IF;
    RETURN NULL;
END $$;
CREATE TRIGGER playback_versions_changes AFTER INSERT OR UPDATE OR DELETE ON playback_versions
    FOR EACH ROW EXECUTE FUNCTION playback_version_changed();

-- ---------------------------------------------------------------------------------------------
-- 3) Proxy-Jobs für Desktop-Geräte (polder-agent)

CREATE TABLE proxy_jobs (
    id              uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id         bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    target          text        NOT NULL CHECK (target IN ('file', 'media')),
    file_version_id uuid        REFERENCES file_versions (id) ON DELETE CASCADE,
    media_id        uuid        REFERENCES media (id) ON DELETE CASCADE,
    -- vergeben an (NULL = frei); gültig bis lease_until
    device_id       uuid        REFERENCES devices (id) ON DELETE SET NULL,
    lease_until     timestamptz,
    failures        integer     NOT NULL DEFAULT 0,
    last_error      text,
    created_at      timestamptz NOT NULL DEFAULT now(),
    updated_at      timestamptz NOT NULL DEFAULT now(),
    CHECK ((target = 'file') = (file_version_id IS NOT NULL)),
    CHECK ((target = 'media') = (media_id IS NOT NULL))
);
CREATE UNIQUE INDEX proxy_jobs_file_idx ON proxy_jobs (file_version_id) WHERE file_version_id IS NOT NULL;
CREATE UNIQUE INDEX proxy_jobs_media_idx ON proxy_jobs (media_id) WHERE media_id IS NOT NULL;
-- ein Job je Gerät
CREATE UNIQUE INDEX proxy_jobs_device_idx ON proxy_jobs (device_id) WHERE device_id IS NOT NULL;
CREATE INDEX proxy_jobs_user_idx ON proxy_jobs (user_id);

-- Kandidaten der Vergabe: nur Inhalte mit 360°-Projektion (wenige Zeilen je Nutzer)
CREATE INDEX file_previews_projection_idx ON file_previews (owner_id) WHERE projection IS NOT NULL;
CREATE INDEX media_projection_video_idx ON media (user_id, created_at DESC) WHERE projection IS NOT NULL AND media_type = 'video';

-- Neue aktuelle Version einer Datei: Abspielversionen und Jobs älterer Versionen verfallen. Gleicher Inhalt
-- (Version wiederhergestellt) → die Abspielversion zieht zur neuen Version mit.
CREATE FUNCTION file_playback_expire() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    UPDATE playback_versions p SET file_version_id = NEW.current_version_id
    FROM file_versions ov, file_versions nv
    WHERE p.file_version_id = OLD.current_version_id AND ov.id = OLD.current_version_id AND nv.id = NEW.current_version_id
      AND ov.blob_id = nv.blob_id
      AND NOT EXISTS (SELECT 1 FROM playback_versions q WHERE q.file_version_id = NEW.current_version_id);
    DELETE FROM playback_versions p USING file_versions v
    WHERE p.file_version_id = v.id AND v.node_id = NEW.id AND v.id IS DISTINCT FROM NEW.current_version_id;
    DELETE FROM proxy_jobs j USING file_versions v
    WHERE j.file_version_id = v.id AND v.node_id = NEW.id AND v.id IS DISTINCT FROM NEW.current_version_id;
    RETURN NULL;
END $$;
CREATE TRIGGER file_nodes_playback_expire AFTER UPDATE OF current_version_id ON file_nodes FOR EACH ROW
    WHEN (OLD.current_version_id IS DISTINCT FROM NEW.current_version_id)
    EXECUTE FUNCTION file_playback_expire();

-- Upload einer Abspielversion: eigene Art „playback“ mit Ziel (Job), je Nutzer + Hash + Ziel ein offener Upload
ALTER TABLE uploads DROP CONSTRAINT uploads_kind_check;
ALTER TABLE uploads ADD CONSTRAINT uploads_kind_check CHECK (kind IN ('media', 'file', 'workspace', 'playback'));
ALTER TABLE uploads DROP CONSTRAINT uploads_target_check;
ALTER TABLE uploads ADD CONSTRAINT uploads_target_check CHECK ((kind IN ('file', 'workspace', 'playback')) = (target IS NOT NULL));
CREATE UNIQUE INDEX uploads_open_playback_idx ON uploads (user_id, sha256, (target->>'key')) WHERE state = 'open' AND kind = 'playback';
