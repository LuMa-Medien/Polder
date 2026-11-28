-- Takeout-Import: Google Drive und übrige Google-Produkte (docs/KONZEPT-DATEIEN-BACKUP.md, Abschnitt 4)

-- Läufe: gewählte Produktgruppen und Arbeitsfläche für die TARs der übrigen Produkte.
-- Bestehende Läufe haben nur Fotos verarbeitet; neue Läufe standardmäßig alle drei Gruppen.
ALTER TABLE import_runs ADD COLUMN products text[] NOT NULL DEFAULT '{photos}';
ALTER TABLE import_runs ALTER COLUMN products SET DEFAULT '{photos,drive,other}';
ALTER TABLE import_runs ADD CONSTRAINT import_runs_products_check
    CHECK (cardinality(products) > 0 AND products <@ ARRAY['photos', 'drive', 'other']::text[]);
ALTER TABLE import_runs ADD COLUMN staging_dir text;
-- neue Phase „packing“ (übrige Produkte: TAR → .tar.xz → Dateien/Google Takeout) zwischen linking und done
ALTER TABLE import_runs DROP CONSTRAINT import_runs_state_check;
ALTER TABLE import_runs ADD CONSTRAINT import_runs_state_check
    CHECK (state IN ('indexing', 'matching', 'importing', 'linking', 'packing', 'done', 'failed'));

-- Einträge: Produktgruppe/Produkt, Ziel (Pfad in „Dateien“ bzw. im TAR), Stand in der Arbeitsfläche.
--   kind drive         Datei unter Takeout/Drive/        → Dateien/Google Drive/<Pfad>
--   kind drive_folder  Ordner-Eintrag unter Drive/       → (leerer) Ordner in Dateien/Google Drive/
--   kind takeout       Eintrag eines übrigen Produkts    → TAR in der Arbeitsfläche → Dateien/Google Takeout/<Produkt>.tar.xz
--   state staged       steht vollständig im TAR (pack_part, tar_end = Ende des Eintrags im TAR)
-- Einträge einer nicht gewählten Gruppe: kind other, state skipped, product_group gesetzt.
ALTER TABLE import_entries
    ADD COLUMN product_group text CHECK (product_group IN ('photos', 'drive', 'other')),
    ADD COLUMN product       text,
    ADD COLUMN target        text,
    ADD COLUMN mtime         bigint,
    ADD COLUMN pack_part     integer,
    ADD COLUMN tar_end       bigint,
    ADD COLUMN file_node_id  uuid REFERENCES file_nodes (id) ON DELETE SET NULL;
ALTER TABLE import_entries DROP CONSTRAINT import_entries_kind_check;
ALTER TABLE import_entries ADD CONSTRAINT import_entries_kind_check
    CHECK (kind IN ('media', 'json', 'album_meta', 'other', 'drive', 'drive_folder', 'takeout'));
ALTER TABLE import_entries DROP CONSTRAINT import_entries_state_check;
ALTER TABLE import_entries ADD CONSTRAINT import_entries_state_check
    CHECK (state IN ('indexed', 'matched', 'staged', 'imported', 'duplicate', 'skipped', 'error'));
UPDATE import_entries SET product_group = 'photos' WHERE kind IN ('media', 'json', 'album_meta');

CREATE INDEX import_entries_group_idx ON import_entries (run_id, product_group, kind, state);
-- Kollisionen gleicher Zielnamen (Drive: ohne Groß-/Kleinschreibung, TAR: exakt)
CREATE INDEX import_entries_target_idx ON import_entries (run_id, lower(target)) WHERE target IS NOT NULL;
CREATE INDEX import_entries_pack_idx ON import_entries (run_id, product, pack_part) WHERE kind = 'takeout';
CREATE INDEX import_entries_node_idx ON import_entries (file_node_id) WHERE file_node_id IS NOT NULL;

-- Teile der übrigen Produkte (ein TAR je Produkt und Teil in der Arbeitsfläche)
--   open      wird beschrieben; tar_bytes = Länge bis zum letzten vollständig verbuchten Eintrag
--   closed    vollständig (alle Quellen gelesen oder Größengrenze erreicht), wartet auf xz und Übernahme
--   imported  als .tar.xz in „Dateien/Google Takeout/“ übernommen, Arbeitsdateien gelöscht
-- piece_bytes: die .tar.xz passt als Ganzes nicht in den Spool und wird in Stücke dieser Größe geteilt
--   („<Datei>.001“, „.002“ …, zusammengesetzt mit cat); pieces_done = bereits übernommene Stücke,
--   file_node_id = erstes Stück.
CREATE TABLE import_packs (
    run_id       uuid        NOT NULL REFERENCES import_runs (id) ON DELETE CASCADE,
    product      text        NOT NULL,
    part         integer     NOT NULL CHECK (part > 0),
    state        text        NOT NULL DEFAULT 'open' CHECK (state IN ('open', 'closed', 'imported')),
    tar_bytes    bigint      NOT NULL DEFAULT 0,
    entries      integer     NOT NULL DEFAULT 0,
    content_bytes bigint     NOT NULL DEFAULT 0,
    max_mtime    bigint,
    file_name    text,
    xz_bytes     bigint,
    sha256       bytea,
    piece_bytes  bigint      CHECK (piece_bytes > 0),
    pieces_done  integer     NOT NULL DEFAULT 0,
    file_node_id uuid        REFERENCES file_nodes (id) ON DELETE SET NULL,
    created_at   timestamptz NOT NULL DEFAULT now(),
    finished_at  timestamptz,
    PRIMARY KEY (run_id, product, part)
);
