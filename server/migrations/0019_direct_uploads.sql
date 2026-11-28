-- Sehr große Dateien ohne vollständige Spool-Kopie („Direktmodus“, docs/KONZEPT.md Abschnitt 15).
--
-- Dateien ab SPOOL_DIRECT_THRESHOLD_GB (bzw. Dateien, die gerade nicht in den Spool passen) werden beim Empfang
-- stückweise verschlüsselt und als Segmentdateien direkt auf die Storage Box geschrieben (LMC1 Version 2, geteilte
-- Ablage: Kopfdatei <schlüssel> + Segmente <schlüssel>.s<k>). Auf der SSD liegt je Upload höchstens ein Segment.

-- Blobs in geteilter Ablage: Segment-Exponent (Chunks je Segment = 2^e); NULL = eine Datei (LMC1 Version 1).
ALTER TABLE blobs ADD COLUMN segment_exp smallint CHECK (segment_exp BETWEEN 0 AND 10);
-- Kopf ohne Metadaten (124 Byte, DEK mit dem Hauptschlüssel verschlüsselt), bis der Storage-Worker die Kopfdatei mit
-- den endgültigen Metadaten geschrieben und den Blob geprüft hat; danach NULL (der Kopf liegt dann nur auf der Box).
ALTER TABLE blobs ADD COLUMN lmc_head bytea;
-- Stückweise Zurücklese-Prüfung (große Blobs): nächster zu prüfender Chunk und SHA-256-Zwischenstand
ALTER TABLE blobs ADD COLUMN verify_next_chunk bigint;
ALTER TABLE blobs ADD COLUMN verify_hash_state text;
ALTER TABLE blobs ADD CONSTRAINT blobs_segmented_head CHECK (lmc_head IS NULL OR segment_exp IS NOT NULL);

-- Laufende Direkt-Übertragungen (Upload, Datei-Upload, Workspace-Link, Import). Die Segmente gehören erst dann
-- einem Blob, wenn er mit derselben ID angelegt wurde (Abschluss); bis dahin räumt diese Zeile sie bei Abbruch,
-- Ablauf oder Duplikat wieder von der Box (Zustand „discard“, Job storage.direct_discard).
CREATE TABLE direct_uploads (
    blob_id      uuid        PRIMARY KEY,
    upload_id    uuid        UNIQUE REFERENCES uploads (id) ON DELETE SET NULL,
    user_id      bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    box_id       smallint    NOT NULL REFERENCES storage_boxes (id),
    storage_key  text        NOT NULL,
    size         bigint      NOT NULL CHECK (size >= 0),
    segment_exp  smallint    NOT NULL CHECK (segment_exp BETWEEN 0 AND 10),
    -- Kopf ohne Metadaten (124 Byte): Datei-ID, Größe, DEK (mit dem Hauptschlüssel verschlüsselt), Nonce-Präfix
    head         bytea       NOT NULL,
    -- Klartext-Bytes in fertig geschriebenen Segmenten und der SHA-256-Zwischenstand genau bis dorthin
    flushed      bigint      NOT NULL DEFAULT 0,
    flushed_hash text,
    state        text        NOT NULL DEFAULT 'open' CHECK (state IN ('open', 'discard')),
    created_at   timestamptz NOT NULL DEFAULT now(),
    updated_at   timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX direct_uploads_box_idx ON direct_uploads (box_id) WHERE state = 'open';
