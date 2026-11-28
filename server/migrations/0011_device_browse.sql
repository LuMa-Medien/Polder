-- Ordnerauswahl für Geräte-Backups (docs/API.md „Ordnerauswahl“, Konzept 5.3): Das Web fragt die Ordner eines
-- online Agent-Geräts an, der Agent holt die Anfrage mit dem Heartbeat ab und liefert die Einträge.
-- Anfragen verfallen nach 2 min (expires_at), Zeilen werden 10 min nach der Antwort bzw. nach dem Anlegen
-- nicht mehr ausgeliefert und vom Wartungsjob (maintenance.cleanup) gelöscht.
CREATE TABLE device_browse_requests (
    id           uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    device_id    uuid        NOT NULL REFERENCES devices (id) ON DELETE CASCADE,
    created_by   bigint      REFERENCES users (id) ON DELETE SET NULL,
    -- '' = Wurzeln (Windows: Laufwerke, macOS/Linux: /)
    path         text        NOT NULL,
    state        text        NOT NULL DEFAULT 'pending' CHECK (state IN ('pending', 'done', 'error')),
    entries      jsonb       NOT NULL DEFAULT '[]',
    truncated    boolean     NOT NULL DEFAULT false,
    error        text,
    created_at   timestamptz NOT NULL DEFAULT now(),
    expires_at   timestamptz NOT NULL,
    delivered_at timestamptz,
    answered_at  timestamptz,
    CHECK (state = 'pending' OR answered_at IS NOT NULL)
);
CREATE INDEX device_browse_requests_device_idx ON device_browse_requests (device_id, created_at);
CREATE INDEX device_browse_requests_created_idx ON device_browse_requests (created_at);
