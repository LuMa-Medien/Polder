-- Dashboard: Betriebsdaten der Server (docs/API.md „Dashboard: Betriebsdaten der Server“).
--
-- Zeitreihen für Webserver-Anfragen/s, Datenbank-Verbindungen und Datenbank-Abfragen/s in denselben 5-Minuten-/
-- Stunden-/Tageseimern wie CPU & Co. (Gewicht = Sekunden der Meldungen, die den Wert enthielten; Mittel und Maximum).
-- Ältere Agents melden diese Werte nicht: Gewicht 0, Maximum NULL – Höchstwerte und Reihen bleiben dann leer.
ALTER TABLE device_metrics
    ADD COLUMN web_w      integer NOT NULL DEFAULT 0,
    ADD COLUMN rps_sum    real    NOT NULL DEFAULT 0,
    ADD COLUMN rps_max    real,
    ADD COLUMN db_w       integer NOT NULL DEFAULT 0,
    ADD COLUMN dbconn_sum real    NOT NULL DEFAULT 0,
    ADD COLUMN dbconn_max real,
    ADD COLUMN qps_sum    real    NOT NULL DEFAULT 0,
    ADD COLUMN qps_max    real;

-- Selten wechselnde Betriebsdaten je Gerät (Dienste, TLS-Zertifikate, Paket-Updates, Neustart nötig): letzter
-- gemeldeter Stand, geprüft und bereinigt. Der Agent meldet „ops“ nur bei Änderung bzw. alle paar Minuten; eine
-- Meldung ersetzt den Stand vollständig (fehlende Gruppe = auf dem Server nicht ermittelbar).
CREATE TABLE device_ops_latest (
    device_id   uuid        PRIMARY KEY REFERENCES devices (id) ON DELETE CASCADE,
    reported_at timestamptz NOT NULL,
    ops         jsonb       NOT NULL
);
