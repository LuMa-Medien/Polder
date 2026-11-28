-- Vorschauen für Dateien (docs/API.md „Vorschauen für Dateien“): Bilder, RAW, Videos (Standbild) und 360°.
--
-- Je Inhalt (Datei-Blob) eine Zeile: gleiche Inhalte (Deduplizierung je Eigentümer) teilen sich die Vorschau, auch
-- über Versionen und Knoten hinweg. Die Vorschaubilder selbst sind eigene kleine Blobs (kind „file_preview“, LMC1
-- wie Originale: Spool → Storage Box → Zurücklesen → verified); gelöscht werden sie mit dem Inhalt
-- (FileContentStore::collect).

ALTER TABLE blobs DROP CONSTRAINT blobs_kind_check;
ALTER TABLE blobs ADD CONSTRAINT blobs_kind_check CHECK (kind IN ('original', 'pack', 'file', 'file_preview'));

CREATE TABLE file_previews (
    blob_id           uuid        PRIMARY KEY REFERENCES blobs (id),        -- Inhalt (kind = file)
    owner_id          bigint      NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    -- pending: Erzeugung steht aus | done: erzeugt (mindestens thumb) | failed: nicht erzeugbar (nicht wiederholen)
    state             text        NOT NULL DEFAULT 'pending' CHECK (state IN ('pending', 'done', 'failed')),
    -- 0: sofort (Upload, Workspace-Link, Sync) | 1: gedrosselt (Import, Bestand; FILE_PREVIEW_BACKFILL_PER_HOUR)
    lane              smallint    NOT NULL DEFAULT 0 CHECK (lane IN (0, 1)),
    -- Reihenfolge der gedrosselten Erzeugung (neueste zuerst): Anlage der Version
    sort_at           timestamptz NOT NULL DEFAULT now(),
    -- Endung und MIME des Knotens, für den die Vorschau eingeplant wurde (Hinweis für die Decoder, 360°-Erkennung)
    file_ext          text        NOT NULL DEFAULT '',
    mime              text,
    attempts          integer     NOT NULL DEFAULT 0,
    last_error        text,
    -- Angaben wie bei Medien (Abschnitt „360°-Aufnahmen“), aus exiftool/ffprobe
    width             integer,
    height            integer,
    duration_ms       integer,
    projection        text        CHECK (projection IN ('equirectangular', 'dual_fisheye')),
    projection_params jsonb,
    video_codec       text,
    thumb_blob_id     uuid        REFERENCES blobs (id),
    large_blob_id     uuid        REFERENCES blobs (id),
    created_at        timestamptz NOT NULL DEFAULT now(),
    updated_at        timestamptz NOT NULL DEFAULT now(),
    generated_at      timestamptz,
    CHECK (state <> 'done' OR thumb_blob_id IS NOT NULL)
);
-- Nächste Kandidaten der gedrosselten Erzeugung (FilePreviewBackfill): nur offene Zeilen, neueste zuerst
CREATE INDEX file_previews_pending_idx ON file_previews (sort_at DESC) WHERE state = 'pending';
CREATE INDEX file_previews_owner_idx ON file_previews (owner_id);

-- Nachziehen des Bestands: Versionen von neu nach alt mit Lesezeiger (created_at, id) – ohne Vollscan je Lauf
CREATE INDEX file_versions_created_id_idx ON file_versions (created_at DESC, id DESC);

-- Änderung der Vorschau (erzeugt, fehlgeschlagen, Maße/Projektion) → Änderung aller Knoten, deren aktuelle Version
-- diesen Inhalt hat (für Eigentümer und Mitglieder der Freigabe; wie backupState in Migration 0008)
CREATE FUNCTION file_preview_changed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO changes (user_id, entity, entity_id, op)
        SELECT x.u, 'file', n.id, 'upsert'
        FROM file_versions v JOIN file_nodes n ON n.current_version_id = v.id
        CROSS JOIN LATERAL (SELECT n.owner_id AS u UNION SELECT file_share_users(n.id)) x
        WHERE v.blob_id = NEW.blob_id;
    RETURN NULL;
END $$;
CREATE TRIGGER file_previews_changes AFTER UPDATE ON file_previews FOR EACH ROW
    WHEN ((OLD.state, OLD.thumb_blob_id, OLD.large_blob_id, OLD.width, OLD.height, OLD.duration_ms, OLD.projection,
           OLD.projection_params, OLD.video_codec)
          IS DISTINCT FROM
          (NEW.state, NEW.thumb_blob_id, NEW.large_blob_id, NEW.width, NEW.height, NEW.duration_ms, NEW.projection,
           NEW.projection_params, NEW.video_codec))
    EXECUTE FUNCTION file_preview_changed();
CREATE TRIGGER file_previews_changes_ins AFTER INSERT ON file_previews FOR EACH ROW
    WHEN (NEW.state <> 'pending')
    EXECUTE FUNCTION file_preview_changed();
