-- Review-Befunde Server-Kern: Sicherungsstatus im Änderungs-Feed, lückenloser Feed, Scrub-Wiederholung

-- 1) Wechsel des Blob-Zustands (z. B. → verified = „gesichert“, → failed) ändert backupState des
--    Mediums: Änderung protokollieren, damit die App es über /sync/changes erfährt.
CREATE FUNCTION blob_state_changed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO changes (user_id, entity, entity_id, op)
        SELECT m.user_id, 'media', m.id, 'upsert' FROM media m WHERE m.original_blob_id = NEW.id;
    RETURN NULL;
END $$;
CREATE TRIGGER blobs_state_changes AFTER UPDATE OF state ON blobs FOR EACH ROW
    WHEN (NEW.kind = 'original' AND OLD.state IS DISTINCT FROM NEW.state)
    EXECUTE FUNCTION blob_state_changed();

-- 2) Änderungs-Feed ohne Lücken: seq (Identity) wird beim Einfügen vergeben, sichtbar wird eine
--    Zeile aber erst beim Commit – in anderer Reihenfolge. Jede Zeile merkt sich ihre Transaktion;
--    ausgeliefert werden nur Zeilen abgeschlossener Transaktionen (txid < xmin des Snapshots),
--    sortiert nach (txid, seq). Neue Zeilen haben dann immer eine größere Position als der Cursor.
ALTER TABLE changes ADD COLUMN txid xid8 NOT NULL DEFAULT pg_current_xact_id();
CREATE INDEX changes_user_txid_seq_idx ON changes (user_id, txid, seq);

-- 3) Scrubbing: vorübergehender Lesefehler bei erreichbarer Box → einmal später erneut prüfen,
--    erst beim zweiten Fehler in Folge „failed“.
ALTER TABLE blobs ADD COLUMN scrub_soft_failures integer NOT NULL DEFAULT 0;
