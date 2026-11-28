-- Dashboard: Software, Dienste, Verfügbarkeit, Änderungsverlauf und Domain-Ablauf der Server (docs/API.md „Dashboard:
-- Software, Dienste und HTTP-Statistik“, „Dashboard: Verfügbarkeit der Server“ und „Dashboard: Systemzustand“).

-- Weitere Teile der Betriebsdetails, die der Agent getrennt von „ops.details“ meldet (eigener Takt und eigene
-- Größengrenze): software = installierte Software (alle 6 h ermittelt, ≤ 384 KB), runtime = laufende Dienste,
-- Timer, Ports, Container (≤ 192 KB). Eine Meldung ersetzt den Teil; geprüft und bereinigt (OpsPartsInput).
-- Abrufbar nur für den Eigentümer (GET /devices/{id}/ops, …/ops/packages) – nie auf Displays, nie in Push/Mail.
CREATE TABLE device_ops_parts (
    device_id   uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    part        text        NOT NULL CHECK (part IN ('software', 'runtime')),
    reported_at timestamptz NOT NULL,
    data        json        NOT NULL,
    PRIMARY KEY (device_id, part)
);

-- Erreichbarkeit: vom Agent gemeldete Startzeiten (Ursache einer Lücke) und die Zusammenfassung seiner
-- fehlgeschlagenen Verbindungsversuche (24 h); connectivity_since = seit wann die Lücken erfasst werden (erster
-- Heartbeat nach dieser Migration bzw. der Kontakt davor).
ALTER TABLE devices
    ADD COLUMN boot_time          timestamptz,
    ADD COLUMN agent_started_at   timestamptz,
    ADD COLUMN agent_failures     jsonb,
    ADD COLUMN connectivity_since timestamptz;

-- Ausfälle (Lücken ohne Kontakt > 90 s) der Server: started_at = letzter Kontakt davor, ended_at = erster Kontakt
-- danach; ein laufender Ausfall steht nicht hier, sondern ergibt sich aus devices.last_seen_at. Ursache geschätzt:
-- reboot (Startzeit des Rechners hat sich geändert), agent_restart (nur die des Agents), network (sonst).
-- Aufbewahrung 365 Tage (metrics.rollup).
CREATE TABLE device_outages (
    id         bigserial   PRIMARY KEY,
    device_id  uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    started_at timestamptz NOT NULL,
    ended_at   timestamptz NOT NULL,
    cause      text        NOT NULL CHECK (cause IN ('reboot', 'agent_restart', 'network')),
    CHECK (ended_at > started_at)
);
CREATE INDEX device_outages_device ON device_outages (device_id, ended_at DESC);
CREATE INDEX device_outages_ended ON device_outages (ended_at);

-- Änderungsverlauf der Server (Reiter „Änderungen“): beim Speichern von software/runtime der Unterschied zum vorigen
-- Stand – Pakete neu/entfernt/Version geändert, Container neu/entfernt/Abbild geändert, aktivierte Dienste neu/beendet.
-- Aufbewahrung 90 Tage und höchstens 2000 Einträge je Gerät. Nur für den Eigentümer (GET /devices/{id}/ops).
CREATE TABLE device_ops_changes (
    id        bigserial   PRIMARY KEY,
    device_id uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    at        timestamptz NOT NULL,
    kind      text        NOT NULL CHECK (kind IN ('package_added', 'package_removed', 'package_changed', 'container_added',
                                                   'container_removed', 'container_image', 'service_added', 'service_removed')),
    name      text        NOT NULL,
    old_value text,
    new_value text
);
CREATE INDEX device_ops_changes_device ON device_ops_changes (device_id, id DESC);
CREATE INDEX device_ops_changes_at ON device_ops_changes (at);

-- Ablauf der Domain-Registrierungen (RDAP; öffentliche Angaben, je registrierbarer Domain einmal für alle Nutzer; Job
-- domains.check täglich). Welche Domain zu welchem Server gehört, ergibt sich beim Lesen aus dessen Details.
CREATE TABLE domain_expiry (
    domain         text        PRIMARY KEY CHECK (domain ~ '^[a-z0-9.-]{3,253}$'),
    expires_at     timestamptz,
    checked_at     timestamptz,
    error          text,
    last_wanted_at timestamptz NOT NULL DEFAULT now()
);
