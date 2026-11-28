-- Startseite je Konto (docs/API.md „Startseite“): Bereich, den die Weboberfläche nach der Anmeldung öffnet.
-- NULL = keine eigene Wahl (es gilt die Standard-Startseite der Instanz bzw. der erste aktive Bereich).
-- Der Wert wird beim Lesen gegen die aktiven Module geprüft; fällt ein Bereich weg, bleibt er hier stehen und
-- gilt wieder, sobald das Modul wieder aktiv ist.
ALTER TABLE users ADD COLUMN start_page text CHECK (start_page IN ('devices', 'backups', 'dashboard', 'photos', 'drive'));
