-- Dashboard: Betriebsdetails eines Servers (docs/API.md „Dashboard: Betriebsdetails eines Servers (Drill-down)“).
--
-- Letzter gemeldeter Stand von „ops.details“ je Gerät (Zertifikate, ausstehende Updates, fehlgeschlagene Units,
-- HTTP-5xx-Übersicht, Einträge der Fehlerprotokolle), geprüft und bereinigt (OpsDetailsInput, ≤ 256 KB). Der Agent
-- meldet die Details nur bei Änderung bzw. alle 30 Minuten; eine Meldung ersetzt den Stand vollständig. Abrufbar
-- nur für den Eigentümer (GET /devices/{id}/ops) – nie auf Displays, nie in Push/Mail. Als json (nicht jsonb), damit die
-- Felder in der Reihenfolge des Vertrags ausgeliefert werden; abgefragt wird nur der ganze Stand.
CREATE TABLE device_ops_details (
    device_id   uuid        PRIMARY KEY REFERENCES devices (id) ON DELETE CASCADE,
    reported_at timestamptz NOT NULL,
    details     json        NOT NULL
);

-- Zertifikate „nicht mehr überwachen“ (Dashboard-Einstellung des Eigentümers, ändert nichts am Server): zählen
-- nicht für tls.earliestExpiry, Ampel und „tls_expiring“. last_seen_at = zuletzt vom Agent gemeldet (bzw. beim
-- Anlegen); nach 30 Tagen ohne Meldung wird der Eintrag entfernt.
CREATE TABLE device_cert_ignores (
    device_id    uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    fingerprint  text        NOT NULL CHECK (fingerprint ~ '^[0-9a-f]{64}$'),
    created_at   timestamptz NOT NULL DEFAULT now(),
    last_seen_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (device_id, fingerprint)
);
CREATE INDEX device_cert_ignores_seen ON device_cert_ignores (last_seen_at);
