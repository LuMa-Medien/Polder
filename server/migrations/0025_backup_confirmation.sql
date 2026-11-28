-- Erste Sicherung erst nach Bestätigung (docs/API.md „Erste Sicherung erst nach Bestätigung“)
--
-- backup_confirmed_at: Zeitpunkt, zu dem der Nutzer die Backup-Einstellungen des Geräts bestätigt hat (Knopf
-- „Sicherung aktivieren“, Speichern der Einstellungen oder „Jetzt sichern“). NULL = Einrichtung offen: der Agent
-- startet keine geplanten Backups. Neue Server (kind = 'server') beginnen mit NULL, PCs gelten beim Koppeln als
-- bestätigt (sie sichern wie bisher sofort).
ALTER TABLE devices ADD COLUMN backup_confirmed_at timestamptz;

-- Schon gekoppelte Geräte gelten als bestätigt: bei laufenden Servern ändert sich nichts
UPDATE devices SET backup_confirmed_at = created_at WHERE backup_confirmed_at IS NULL;
