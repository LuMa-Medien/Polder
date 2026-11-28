-- Speicherpool: mehrere Storage Boxen, „nur auffüllen“ (docs/KONZEPT-DATEIEN-BACKUP.md, Abschnitt 2).
--
-- Box 1 ist die bestehende Box. data_dir = NULL heißt: alle Pfade (STORAGE_DIR, STORAGE_VERIFY_DIR,
-- STORAGE_MARKER, STORAGE_STATE_FILE, STORAGE_VERIFY_STATE_FILE) kommen aus der polder.env.
-- Weitere Boxen trägt „polder storage:register“ ein (deploy/bin/polder-storage-add); ihre ID ist die
-- Box-Nummer aus dem Mount-Namen (/mnt/storagebox-<nr>) und bestimmt den rest-server-Port (8100 + id).
CREATE TABLE storage_boxes (
    id                smallint    PRIMARY KEY CHECK (id >= 1),
    name              text        NOT NULL UNIQUE CHECK (name ~ '^[a-z][a-z0-9_-]{0,31}$'),
    data_dir          text,
    verify_dir        text,
    marker            text,
    state_file        text,
    verify_state_file text,
    -- Belegung laut statvfs auf dem Mount (gecacht, monitor.check aktualisiert alle 10 Minuten)
    capacity_bytes    bigint,
    used_bytes        bigint,
    stats_at          timestamptz,
    accepts_new       boolean     NOT NULL DEFAULT true,
    created_at        timestamptz NOT NULL DEFAULT now(),
    -- nur Box 1 darf ihre Pfade aus der Konfiguration beziehen
    CHECK (id = 1 OR (data_dir IS NOT NULL AND marker IS NOT NULL AND state_file IS NOT NULL))
);
INSERT INTO storage_boxes (id, name) VALUES (1, 'box1');

-- Box eines Blobs. NULL, solange der Blob nur im Spool liegt: die Box wählt erst der Storage-Worker
-- (storage.store) und trägt sie ein, bevor er die Datei schreibt. Alle bisherigen Blobs außer reinen
-- Spool-Blobs liegen auf Box 1 (bzw. lagen dort: deleting/deleted).
ALTER TABLE blobs ADD COLUMN box_id smallint REFERENCES storage_boxes (id);
UPDATE blobs SET box_id = 1 WHERE state <> 'spooled';
-- Gespeicherte bzw. geprüfte Blobs liegen immer auf einer Box. Schützt auch das Update selbst: Worker mit dem
-- alten Code laufen während „db:migrate“ weiter (polder-update startet sie erst danach neu) und würden einen
-- Spool-Blob sonst ohne box_id auf „stored“/„verified“ setzen – die Datei wäre danach nicht mehr lesbar
-- (boxFor) und das Scrubbing meldete sie als defekt. So schlägt ihr Update fehl, der Job wird wiederholt und
-- der neue Worker speichert den Blob regulär (Box wählen, schreiben, prüfen).
ALTER TABLE blobs ADD CONSTRAINT blobs_stored_on_box CHECK (box_id IS NOT NULL OR state NOT IN ('stored', 'verified'));

-- storage_key (data/ab/…) ist nur je Box eindeutig. Spool-Blobs (box_id NULL) kollidieren nicht:
-- NULL gilt in Unique-Indizes als verschieden, und der Schlüssel folgt ohnehin aus der zufälligen Blob-ID.
ALTER TABLE blobs DROP CONSTRAINT blobs_storage_key_key;
ALTER TABLE blobs ADD CONSTRAINT blobs_box_storage_key_key UNIQUE (box_id, storage_key);
