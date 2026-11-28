-- Anordnung der Server-Kacheln im Dashboard je Nutzer (docs/API.md „Dashboard: Anordnung der Server“).
-- Gilt für die normale Übersicht und die Display-Links des Nutzers. Geräte ohne Zeile (z. B. neu gekoppelt)
-- folgen hinter den angeordneten in der Standardreihenfolge (alphabetisch); entfernte (widerrufene) Geräte
-- übergeht das Dashboard, gelöschte Geräte bzw. Nutzer nehmen ihre Zeilen mit (ON DELETE CASCADE).
CREATE TABLE dashboard_server_order (
    user_id    bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    device_id  uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    -- 0, 1, 2 … (lückenlos je Nutzer beim Speichern)
    position   integer     NOT NULL CHECK (position >= 0),
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id, device_id)
);
CREATE INDEX dashboard_server_order_device_idx ON dashboard_server_order (device_id);
