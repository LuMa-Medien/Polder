-- Trigger-Funktion aus 0022 mit dem aktuellen Benachrichtigungskanal der Worker neu anlegen.
-- Installationen, die 0022 mit einem früheren Kanalnamen eingespielt haben, wecken die Storage-Worker sonst erst
-- beim nächsten Abfrageintervall. Für neue Installationen ändert sich nichts (gleicher Inhalt wie 0022).
CREATE OR REPLACE FUNCTION playback_version_deleted() RETURNS trigger LANGUAGE plpgsql AS $$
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
