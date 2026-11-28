-- Polder – Grundschema

CREATE TABLE users (
    id              bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    google_sub      text        NOT NULL UNIQUE,
    email           text        NOT NULL,
    display_name    text,
    avatar_url      text,
    status          text        NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'active', 'blocked')),
    is_admin        boolean     NOT NULL DEFAULT false,
    created_at      timestamptz NOT NULL DEFAULT now(),
    activated_at    timestamptz,
    last_login_at   timestamptz
);
CREATE INDEX users_email_idx ON users (lower(email));

-- Freischaltung erfolgt per SQL direkt in der DB: activated_at automatisch setzen
CREATE FUNCTION users_set_activated_at() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.status = 'active' AND (OLD.status IS DISTINCT FROM 'active') AND NEW.activated_at IS NULL THEN
        NEW.activated_at := now();
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER users_activated_at BEFORE UPDATE OF status ON users
    FOR EACH ROW EXECUTE FUNCTION users_set_activated_at();

CREATE TABLE sessions (
    id              uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id         bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    token_hash      bytea       NOT NULL UNIQUE,
    device_name     text,
    device_model    text,
    app_version     text,
    fcm_token       text,
    created_at      timestamptz NOT NULL DEFAULT now(),
    last_used_at    timestamptz NOT NULL DEFAULT now(),
    expires_at      timestamptz NOT NULL,
    revoked_at      timestamptz
);
CREATE INDEX sessions_user_idx ON sessions (user_id);

-- Eine verschlüsselte Datei auf der Storage Box (Original oder Vorschau-Paket)
CREATE TABLE blobs (
    id              uuid        PRIMARY KEY,
    user_id         bigint      NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    storage_key     text        NOT NULL UNIQUE,
    kind            text        NOT NULL CHECK (kind IN ('original', 'pack')),
    size_plain      bigint      NOT NULL,
    size_enc        bigint,
    kek_version     integer,
    state           text        NOT NULL DEFAULT 'spooled'
                    CHECK (state IN ('spooled', 'stored', 'verified', 'failed', 'deleting', 'deleted')),
    spool_path      text,
    attempts        integer     NOT NULL DEFAULT 0,
    last_error      text,
    created_at      timestamptz NOT NULL DEFAULT now(),
    stored_at       timestamptz,
    verified_at     timestamptz,
    last_scrubbed_at timestamptz,
    deleted_at      timestamptz
);
CREATE INDEX blobs_state_idx ON blobs (state) WHERE state NOT IN ('verified', 'deleted');
CREATE INDEX blobs_scrub_idx ON blobs (last_scrubbed_at NULLS FIRST) WHERE state = 'verified';

CREATE TABLE media (
    id                  uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id             bigint      NOT NULL REFERENCES users (id) ON DELETE RESTRICT,
    original_blob_id    uuid        NOT NULL REFERENCES blobs (id),
    sha256              bytea       NOT NULL,
    media_type          text        NOT NULL CHECK (media_type IN ('image', 'video')),
    mime                text        NOT NULL,
    is_raw              boolean     NOT NULL DEFAULT false,
    file_ext            text,
    size                bigint      NOT NULL,
    width               integer,
    height              integer,
    duration_ms         bigint,
    taken_at            timestamptz NOT NULL,
    taken_at_offset_min smallint,
    taken_at_source     text        NOT NULL DEFAULT 'upload'
                        CHECK (taken_at_source IN ('exif', 'json', 'mediastore', 'file', 'upload')),
    latitude            double precision,
    longitude           double precision,
    altitude            double precision,
    description         text,
    is_favorite         boolean     NOT NULL DEFAULT false,
    archived_at         timestamptz,
    trashed_at          timestamptz,
    metadata_extracted  boolean     NOT NULL DEFAULT false,
    created_at          timestamptz NOT NULL DEFAULT now(),
    updated_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (user_id, sha256)
);
CREATE INDEX media_timeline_idx ON media (user_id, taken_at DESC, id DESC) WHERE trashed_at IS NULL;
CREATE INDEX media_trash_idx ON media (trashed_at) WHERE trashed_at IS NOT NULL;

CREATE TABLE media_links (
    media_id         uuid NOT NULL REFERENCES media (id) ON DELETE CASCADE,
    related_media_id uuid NOT NULL REFERENCES media (id) ON DELETE CASCADE,
    kind             text NOT NULL CHECK (kind IN ('edited_from', 'raw_pair', 'motion_part')),
    PRIMARY KEY (media_id, related_media_id, kind)
);
CREATE INDEX media_links_related_idx ON media_links (related_media_id);

-- Rohdaten der Herkunft; Kategorie wird erst beim Anzeigen abgeleitet
CREATE TABLE media_sources (
    id                       uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    media_id                 uuid        NOT NULL REFERENCES media (id) ON DELETE CASCADE,
    user_id                  bigint      NOT NULL REFERENCES users (id),
    origin                   text        NOT NULL CHECK (origin IN ('device', 'google_takeout')),
    session_id               uuid        REFERENCES sessions (id) ON DELETE SET NULL,
    device_name              text,
    relative_path            text,
    bucket_display_name      text,
    owner_package_name       text,
    original_filename        text        NOT NULL,
    mediastore_id            bigint,
    mediastore_date_added    bigint,
    mediastore_date_modified bigint,
    takeout_path             text,
    takeout_album            text,
    takeout_device_folder    text,
    raw_json                 jsonb,
    is_primary               boolean     NOT NULL DEFAULT false,
    created_at               timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX media_sources_media_idx ON media_sources (media_id);
CREATE UNIQUE INDEX media_sources_primary_idx ON media_sources (media_id) WHERE is_primary;
CREATE UNIQUE INDEX media_sources_dedupe_idx ON media_sources
    (media_id, origin, coalesce(relative_path, ''), original_filename, coalesce(takeout_path, ''));

CREATE TABLE preview_packs (
    id           uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id      bigint      NOT NULL REFERENCES users (id),
    period       char(7)     NOT NULL,           -- YYYY-MM
    variant      text        NOT NULL CHECK (variant IN ('thumb', 'large')),
    segment      integer     NOT NULL,
    blob_id      uuid        NOT NULL REFERENCES blobs (id),
    entry_count  integer     NOT NULL,
    size_plain   bigint      NOT NULL,
    state        text        NOT NULL DEFAULT 'active' CHECK (state IN ('active', 'superseded')),
    created_at   timestamptz NOT NULL DEFAULT now(),
    UNIQUE (user_id, period, variant, segment)
);

CREATE TABLE previews (
    media_id    uuid        NOT NULL REFERENCES media (id) ON DELETE CASCADE,
    variant     text        NOT NULL CHECK (variant IN ('thumb', 'large')),
    user_id     bigint      NOT NULL REFERENCES users (id),
    period      char(7)     NOT NULL,
    pack_id     uuid        REFERENCES preview_packs (id),
    pack_index  integer,
    pack_offset bigint,
    pack_length integer,
    spool_path  text,
    size        integer     NOT NULL,
    width       integer,
    height      integer,
    format      text        NOT NULL DEFAULT 'webp',
    generated_by text       NOT NULL DEFAULT 'device' CHECK (generated_by IN ('device', 'server')),
    created_at  timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (media_id, variant),
    CHECK (pack_id IS NOT NULL OR spool_path IS NOT NULL)
);
CREATE INDEX previews_unpacked_idx ON previews (user_id, period, variant) WHERE pack_id IS NULL;
CREATE INDEX previews_pack_idx ON previews (pack_id);

CREATE TABLE albums (
    id           uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id      bigint      NOT NULL REFERENCES users (id),
    origin       text        NOT NULL CHECK (origin IN ('google_takeout', 'user')),
    external_ref text,
    title        text        NOT NULL,
    description  text,
    created_at   timestamptz NOT NULL DEFAULT now(),
    updated_at   timestamptz NOT NULL DEFAULT now(),
    UNIQUE (user_id, origin, external_ref)
);

CREATE TABLE album_items (
    album_id  uuid        NOT NULL REFERENCES albums (id) ON DELETE CASCADE,
    media_id  uuid        NOT NULL REFERENCES media (id) ON DELETE CASCADE,
    added_at  timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (album_id, media_id)
);
CREATE INDEX album_items_media_idx ON album_items (media_id);

CREATE TABLE people (
    id         uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id    bigint      NOT NULL REFERENCES users (id),
    name       text        NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (user_id, name)
);

CREATE TABLE media_people (
    media_id  uuid NOT NULL REFERENCES media (id) ON DELETE CASCADE,
    person_id uuid NOT NULL REFERENCES people (id) ON DELETE CASCADE,
    PRIMARY KEY (media_id, person_id)
);
CREATE INDEX media_people_person_idx ON media_people (person_id);

-- Änderungsprotokoll für die Synchronisierung (wird per Trigger befüllt)
CREATE TABLE changes (
    seq        bigint      GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id    bigint      NOT NULL,
    entity     text        NOT NULL CHECK (entity IN ('media', 'album', 'person')),
    entity_id  uuid        NOT NULL,
    op         text        NOT NULL CHECK (op IN ('upsert', 'delete')),
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX changes_user_seq_idx ON changes (user_id, seq);

CREATE FUNCTION log_change(p_user bigint, p_entity text, p_id uuid, p_op text) RETURNS void
LANGUAGE sql AS $$
    INSERT INTO changes (user_id, entity, entity_id, op) VALUES (p_user, p_entity, p_id, p_op);
$$;

CREATE FUNCTION media_changed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        PERFORM log_change(OLD.user_id, 'media', OLD.id, 'delete');
        RETURN OLD;
    END IF;
    IF TG_OP = 'UPDATE' THEN
        NEW.updated_at := now();
    END IF;
    PERFORM log_change(NEW.user_id, 'media', NEW.id, 'upsert');
    RETURN NEW;
END $$;
CREATE TRIGGER media_changes_ins AFTER INSERT ON media FOR EACH ROW EXECUTE FUNCTION media_changed();
CREATE TRIGGER media_changes_upd BEFORE UPDATE ON media FOR EACH ROW
    WHEN (OLD.* IS DISTINCT FROM NEW.*) EXECUTE FUNCTION media_changed();
CREATE TRIGGER media_changes_del AFTER DELETE ON media FOR EACH ROW EXECUTE FUNCTION media_changed();

-- Änderungen an abhängigen Tabellen markieren das Medium als geändert
CREATE FUNCTION media_child_changed() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    v_media uuid;
BEGIN
    IF TG_OP = 'DELETE' THEN v_media := OLD.media_id; ELSE v_media := NEW.media_id; END IF;
    INSERT INTO changes (user_id, entity, entity_id, op)
        SELECT m.user_id, 'media', m.id, 'upsert' FROM media m WHERE m.id = v_media;
    RETURN NULL;
END $$;
CREATE TRIGGER media_sources_changes AFTER INSERT OR UPDATE OR DELETE ON media_sources
    FOR EACH ROW EXECUTE FUNCTION media_child_changed();
CREATE TRIGGER previews_changes AFTER INSERT OR DELETE ON previews
    FOR EACH ROW EXECUTE FUNCTION media_child_changed();
CREATE TRIGGER album_items_changes AFTER INSERT OR DELETE ON album_items
    FOR EACH ROW EXECUTE FUNCTION media_child_changed();
CREATE TRIGGER media_people_changes AFTER INSERT OR DELETE ON media_people
    FOR EACH ROW EXECUTE FUNCTION media_child_changed();

CREATE FUNCTION media_links_changed() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    r record;
BEGIN
    IF TG_OP = 'DELETE' THEN r := OLD; ELSE r := NEW; END IF;
    INSERT INTO changes (user_id, entity, entity_id, op)
        SELECT m.user_id, 'media', m.id, 'upsert' FROM media m WHERE m.id IN (r.media_id, r.related_media_id);
    RETURN NULL;
END $$;
CREATE TRIGGER media_links_changes AFTER INSERT OR DELETE ON media_links
    FOR EACH ROW EXECUTE FUNCTION media_links_changed();

CREATE FUNCTION album_changed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        PERFORM log_change(OLD.user_id, 'album', OLD.id, 'delete');
        RETURN OLD;
    END IF;
    PERFORM log_change(NEW.user_id, 'album', NEW.id, 'upsert');
    RETURN NEW;
END $$;
CREATE TRIGGER albums_changes AFTER INSERT OR UPDATE OR DELETE ON albums
    FOR EACH ROW EXECUTE FUNCTION album_changed();

CREATE FUNCTION person_changed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        PERFORM log_change(OLD.user_id, 'person', OLD.id, 'delete');
        RETURN OLD;
    END IF;
    PERFORM log_change(NEW.user_id, 'person', NEW.id, 'upsert');
    RETURN NEW;
END $$;
CREATE TRIGGER people_changes AFTER INSERT OR UPDATE OR DELETE ON people
    FOR EACH ROW EXECUTE FUNCTION person_changed();

-- Fortsetzbare Uploads
CREATE TABLE uploads (
    id          uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id     bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    session_id  uuid        REFERENCES sessions (id) ON DELETE SET NULL,
    sha256      bytea       NOT NULL,
    size        bigint      NOT NULL,
    received    bigint      NOT NULL DEFAULT 0,
    spool_path  text        NOT NULL,
    metadata    jsonb       NOT NULL,
    state       text        NOT NULL DEFAULT 'open' CHECK (state IN ('open', 'complete', 'aborted')),
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    expires_at  timestamptz NOT NULL
);
CREATE UNIQUE INDEX uploads_open_idx ON uploads (user_id, sha256) WHERE state = 'open';

-- Jobqueue (SELECT … FOR UPDATE SKIP LOCKED)
CREATE TABLE jobs (
    id           bigint      GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    queue        text        NOT NULL,
    type         text        NOT NULL,
    payload      jsonb       NOT NULL DEFAULT '{}',
    unique_key   text,
    state        text        NOT NULL DEFAULT 'queued' CHECK (state IN ('queued', 'running', 'done', 'failed')),
    priority     integer     NOT NULL DEFAULT 100,
    attempts     integer     NOT NULL DEFAULT 0,
    max_attempts integer     NOT NULL DEFAULT 20,
    run_after    timestamptz NOT NULL DEFAULT now(),
    locked_by    text,
    locked_at    timestamptz,
    last_error   text,
    created_at   timestamptz NOT NULL DEFAULT now(),
    finished_at  timestamptz
);
CREATE INDEX jobs_pick_idx ON jobs (queue, priority, run_after) WHERE state = 'queued';
CREATE UNIQUE INDEX jobs_unique_idx ON jobs (unique_key) WHERE state IN ('queued', 'running') AND unique_key IS NOT NULL;

-- Takeout-Import
CREATE TABLE import_runs (
    id          uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id     bigint      NOT NULL REFERENCES users (id),
    source_dir  text        NOT NULL,
    state       text        NOT NULL DEFAULT 'indexing'
                CHECK (state IN ('indexing', 'matching', 'importing', 'linking', 'done', 'failed')),
    stats       jsonb       NOT NULL DEFAULT '{}',
    started_at  timestamptz NOT NULL DEFAULT now(),
    finished_at timestamptz
);

CREATE TABLE import_entries (
    id            bigint      GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    run_id        uuid        NOT NULL REFERENCES import_runs (id) ON DELETE CASCADE,
    zip_path      text        NOT NULL,
    entry_name    text        NOT NULL,
    folder        text        NOT NULL,
    basename      text        NOT NULL,
    size          bigint      NOT NULL,
    kind          text        NOT NULL CHECK (kind IN ('media', 'json', 'album_meta', 'other')),
    json_entry_id bigint      REFERENCES import_entries (id),
    main_entry_id bigint      REFERENCES import_entries (id),
    variant       text,
    sha256        bytea,
    media_id      uuid        REFERENCES media (id) ON DELETE SET NULL,
    state         text        NOT NULL DEFAULT 'indexed'
                  CHECK (state IN ('indexed', 'matched', 'imported', 'duplicate', 'skipped', 'error')),
    message       text,
    UNIQUE (run_id, zip_path, entry_name)
);
CREATE INDEX import_entries_run_folder_idx ON import_entries (run_id, folder);
CREATE INDEX import_entries_state_idx ON import_entries (run_id, state);

-- Regeln für die Anzeige-Kategorien (Kamera, WhatsApp, …)
CREATE TABLE source_rules (
    id           integer     GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    priority     integer     NOT NULL,
    category_key text        NOT NULL,
    label        text        NOT NULL,
    match_field  text        NOT NULL CHECK (match_field IN
                 ('owner_package_name', 'relative_path', 'bucket_display_name', 'origin', 'takeout_device_folder', 'original_filename')),
    pattern      text        NOT NULL,               -- regulärer Ausdruck, case-insensitive
    is_active    boolean     NOT NULL DEFAULT true,
    updated_at   timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE audit_log (
    id         bigint      GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    user_id    bigint,
    session_id uuid,
    event      text        NOT NULL,
    details    jsonb       NOT NULL DEFAULT '{}',
    ip         inet,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX audit_log_created_idx ON audit_log (created_at);

-- Zustand für Alarm-Entprellung u. ä.
CREATE TABLE system_state (
    key        text        PRIMARY KEY,
    value      jsonb       NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now()
);
