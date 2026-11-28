-- Dashboard: Auslastung von Servern und Storage Boxen (docs/API.md „Dashboard“).
--
-- Kompakt statt Rohdaten: Der Heartbeat (alle 20 s) wird direkt in den laufenden 5-Minuten-Eimer
-- eingerechnet (UPSERT: Summe der gewichteten Werte, Gewicht = Sekunden, Maximum). Der Scheduler
-- (metrics.rollup) verdichtet 5-Minuten-Eimer zu Stunden, Stunden zu Tagen und löscht nach der
-- Aufbewahrung: 5 min 8 Tage, Stunde 400 Tage, Tag 5 Jahre. Je Gerät sind das höchstens rund
-- 2 300 + 9 600 + 1 830 Zeilen, unabhängig vom Heartbeat-Takt.
--
-- res: 1 = 5 Minuten, 2 = Stunde, 3 = Tag; t = Beginn des Eimers (UTC).
-- Mittel = <wert>_sum / weight, Maximum = <wert>_max. Werte als real (7 Stellen genügen fürs Dashboard).

-- Server-Werte je Agent-Gerät
CREATE TABLE device_metrics (
    device_id  uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    res        smallint    NOT NULL CHECK (res IN (1, 2, 3)),
    t          timestamptz NOT NULL,
    -- Summe der Intervallsekunden der eingerechneten Meldungen (je Wert, der gemeldet wurde)
    cpu_w      integer     NOT NULL DEFAULT 0,
    cpu_sum    real        NOT NULL DEFAULT 0,
    cpu_max    real,
    mem_w      integer     NOT NULL DEFAULT 0,
    mem_sum    real        NOT NULL DEFAULT 0,
    mem_max    real,
    load_w     integer     NOT NULL DEFAULT 0,
    load_sum   real        NOT NULL DEFAULT 0,
    load_max   real,
    net_w      integer     NOT NULL DEFAULT 0,
    rx_sum     real        NOT NULL DEFAULT 0,
    rx_max     real,
    tx_sum     real        NOT NULL DEFAULT 0,
    tx_max     real,
    PRIMARY KEY (device_id, res, t)
);
-- Löschen nach Aufbewahrung und Verdichtung ohne Vollscan
CREATE INDEX device_metrics_res_t_idx ON device_metrics (res, t);

-- Belegung der Dateisysteme je Gerät und Mountpunkt (Prozent; Bytes für die Anzeige)
CREATE TABLE filesystem_metrics (
    device_id      uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    mount          text        NOT NULL,
    res            smallint    NOT NULL CHECK (res IN (1, 2, 3)),
    t              timestamptz NOT NULL,
    weight         integer     NOT NULL,
    used_pct_sum   real        NOT NULL,
    used_pct_max   real        NOT NULL,
    used_bytes_max bigint      NOT NULL,
    capacity_bytes bigint      NOT NULL,
    PRIMARY KEY (device_id, mount, res, t)
);
CREATE INDEX filesystem_metrics_res_t_idx ON filesystem_metrics (res, t);

-- Storage Boxen, zusammengeführt nach Kennung (account, z. B. u123456; Boxen des Speicherpools ohne
-- erkennbare Kennung: pool-<Box-Nummer>). owner trennt die Messquellen: 0 = Speicherpool (der Server misst
-- selbst), sonst users.id (Agents dieses Nutzers). Beim Lesen werden die für den Nutzer sichtbaren Quellen
-- zusammengeführt – ein Agent kann so keine Werte in die Reihe eines anderen Nutzers schreiben.
CREATE TABLE storage_box_metrics (
    box            text        NOT NULL,
    owner          bigint      NOT NULL,
    res            smallint    NOT NULL CHECK (res IN (1, 2, 3)),
    t              timestamptz NOT NULL,
    weight         integer     NOT NULL,
    used_pct_sum   real        NOT NULL,
    used_pct_max   real        NOT NULL,
    used_bytes_max bigint      NOT NULL,
    capacity_bytes bigint      NOT NULL,
    PRIMARY KEY (box, owner, res, t)
);
CREATE INDEX storage_box_metrics_res_t_idx ON storage_box_metrics (res, t);

-- Letzte Meldung je Gerät (für „current“ und die Storage Boxen auf Servern), geprüft und bereinigt
CREATE TABLE device_metrics_latest (
    device_id   uuid        PRIMARY KEY REFERENCES devices (id) ON DELETE CASCADE,
    reported_at timestamptz NOT NULL,
    metrics     jsonb       NOT NULL
);

-- Kennung der Pool-Boxen (aus der Mount-Quelle, z. B. //u123456-sub1.your-storagebox.de/…), damit sie mit
-- Messungen der Agents zusammengeführt werden; bleibt erhalten, solange die Box nicht eingebunden ist
ALTER TABLE storage_boxes ADD COLUMN account text, ADD COLUMN host text;
