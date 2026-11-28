-- Review Runde 2: Indizes für Fremdschlüssel/Trigger, Feed nicht durch Sitzungs-Aufräumen fluten,
-- Hash-Zwischenstand für Uploads.

-- H2: Blob → Medium (Trigger blob_state_changed, Speichern/Prüfen/Löschen)
CREATE INDEX media_original_blob_idx ON media (original_blob_id);

-- M9: ON DELETE SET NULL/CASCADE ohne Seq Scan
CREATE INDEX import_entries_media_idx ON import_entries (media_id) WHERE media_id IS NOT NULL;
CREATE INDEX import_entries_json_idx ON import_entries (json_entry_id) WHERE json_entry_id IS NOT NULL;
CREATE INDEX import_entries_main_idx ON import_entries (main_entry_id) WHERE main_entry_id IS NOT NULL;

-- M1: Sitzung löschen setzt media_sources.session_id auf NULL – das ist für die App unsichtbar und
-- darf keinen Feed-Eintrag je Herkunft erzeugen. Update-Trigger nur noch für sichtbare Spalten.
CREATE INDEX media_sources_session_idx ON media_sources (session_id) WHERE session_id IS NOT NULL;
DROP TRIGGER media_sources_changes ON media_sources;
CREATE TRIGGER media_sources_changes AFTER INSERT OR DELETE ON media_sources
    FOR EACH ROW EXECUTE FUNCTION media_child_changed();
CREATE TRIGGER media_sources_changes_upd AFTER UPDATE OF media_id, origin, device_name, relative_path,
        bucket_display_name, owner_package_name, original_filename, takeout_path, takeout_album,
        takeout_device_folder, is_primary ON media_sources
    FOR EACH ROW EXECUTE FUNCTION media_child_changed();

-- N11: SHA-256-Zwischenstand je Upload (serialisierter HashContext passend zu „received“)
ALTER TABLE uploads ADD COLUMN hash_state text;

-- N10: Paketliste und Bereinigung des Änderungsprotokolls
CREATE INDEX changes_created_idx ON changes (created_at);
