-- Eine Sitzung je App-Installation: Die App sendet beim Login eine zufällige, dauerhafte
-- Installations-ID. Ein neuer Login derselben Installation widerruft deren ältere Sitzungen
-- (vorher erschien dasselbe Gerät nach jedem erneuten Anmelden zusätzlich in der Geräteliste).
ALTER TABLE sessions ADD COLUMN installation_id uuid;
CREATE INDEX sessions_user_installation_idx ON sessions (user_id, installation_id) WHERE revoked_at IS NULL;
