-- 360°-Aufnahmen, Nacharbeiten (docs/KONZEPT-360.md 4.2):

-- 1) Sync-Feed: Das Media-Objekt eines Originals enthält Daten seiner verknüpften Medien – `playback` die
--    Proxy-Videos (proxy_of: Papierkorb-Zustand, Größe, Codec, Projektion), und ob es ausgeblendet ist, hängt am
--    Papierkorb-Zustand seiner bearbeiteten Version (edited_from). Ändert sich davon etwas am verknüpften Medium,
--    gilt auch das Original als geändert. (Endgültiges Löschen ist schon abgedeckt: die Verknüpfung entfällt per
--    ON DELETE CASCADE, media_links_changes meldet beide Seiten.)
CREATE FUNCTION media_link_target_changed() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO changes (user_id, entity, entity_id, op)
        SELECT o.user_id, 'media', o.id, 'upsert'
        FROM media_links l JOIN media o ON o.id = l.related_media_id
        WHERE l.media_id = NEW.id AND l.kind IN ('proxy_of', 'edited_from') AND o.user_id = NEW.user_id;
    RETURN NULL;
END $$;
CREATE TRIGGER media_link_target_changes AFTER UPDATE ON media FOR EACH ROW
    WHEN (OLD.trashed_at IS DISTINCT FROM NEW.trashed_at
       OR OLD.projection IS DISTINCT FROM NEW.projection
       OR OLD.projection_params IS DISTINCT FROM NEW.projection_params
       OR OLD.video_codec IS DISTINCT FROM NEW.video_codec
       OR OLD.width IS DISTINCT FROM NEW.width
       OR OLD.height IS DISTINCT FROM NEW.height
       OR OLD.mime IS DISTINCT FROM NEW.mime
       OR OLD.size IS DISTINCT FROM NEW.size)
    EXECUTE FUNCTION media_link_target_changed();

-- 2) Proxy-Videos, die vom Zustand ihres Originals abweichen (verknüpft, während das Original schon im Papierkorb lag,
--    oder einzeln wiederhergestellt), übernehmen Papierkorb und Archiv des Originals.
UPDATE media p SET trashed_at = o.trashed_at, archived_at = o.archived_at
FROM media_links l JOIN media o ON o.id = l.related_media_id
WHERE l.kind = 'proxy_of' AND p.id = l.media_id AND o.user_id = p.user_id
  AND (p.trashed_at IS DISTINCT FROM o.trashed_at OR p.archived_at IS DISTINCT FROM o.archived_at);
