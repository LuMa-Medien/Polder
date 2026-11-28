-- Datenbank-Dumps der Agents (docs/API.md „Datenbanken“): MySQL/MariaDB/PostgreSQL auf Servern werden nur
-- gelesen und je Datenbank als eigener restic-Snapshot (Tag luma-db) gesichert. Der Server speichert den vom
-- Agent gemeldeten Bestand, manuell eingegebene Zugangsdaten und die Zeitpunkte der letzten Dumps mit Inhalt.

-- Bestand je Gerät (DbInventory, zuletzt gemeldet)
CREATE TABLE device_db_inventory (
    device_id   uuid        PRIMARY KEY REFERENCES devices (id) ON DELETE CASCADE,
    inventory   jsonb       NOT NULL,
    scanned_at  timestamptz,
    updated_at  timestamptz NOT NULL DEFAULT now()
);

-- Manuelle Zugangsdaten je Instanz: Passwort wie das Backup-Passwort als Envelope mit dem Hauptschlüssel
-- verschlüsselt (Aufbau siehe Polder\Backup\DbCredentials); der Benutzername ist kein Geheimnis.
CREATE TABLE device_db_credentials (
    device_id   uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    instance    text        NOT NULL CHECK (instance ~ '^[a-z0-9][a-z0-9._-]{0,99}$'),
    user_name   text        NOT NULL,
    sealed      bytea       NOT NULL,
    kek_version integer     NOT NULL,
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (device_id, instance)
);
CREATE INDEX device_db_credentials_kek_idx ON device_db_credentials (kek_version);

-- Letzter Dump mit Inhalt je Tabelle (aus summary.databases der Läufe; für contentEveryDays)
CREATE TABLE device_db_content_dumps (
    device_id   uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    instance    text        NOT NULL,
    database    text        NOT NULL,
    table_name  text        NOT NULL,
    dumped_at   timestamptz NOT NULL,
    PRIMARY KEY (device_id, instance, database, table_name)
);

-- Befehl db_scan: Bestand neu erfassen und melden
ALTER TABLE device_commands DROP CONSTRAINT IF EXISTS device_commands_type_check;
ALTER TABLE device_commands ADD CONSTRAINT device_commands_type_check
    CHECK (type IN ('backup_now', 'sync_now', 'cancel', 'db_scan'));

-- Einstellungen: databaseDumps (bool) → databases (Auswahl je Datenbank/Tabelle). Standard wie bisher:
-- eingeschaltet, wenn databaseDumps gesetzt war (fehlte es: bei Servern).
UPDATE devices
SET settings = (settings - 'databaseDumps') || jsonb_build_object('databases', jsonb_build_object(
        'enabled', CASE WHEN jsonb_typeof(settings -> 'databaseDumps') = 'boolean'
                        THEN (settings ->> 'databaseDumps')::boolean ELSE kind = 'server' END,
        'defaultMode', 'full', 'instances', '{}'::jsonb, 'rules', '[]'::jsonb))
WHERE NOT settings ? 'databases';
