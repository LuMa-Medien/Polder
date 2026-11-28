-- Dashboard-Anzeige ohne Anmeldung (Web-Displays) und Namen der Storage Boxen
-- (docs/API.md „Dashboard-Anzeige ohne Anmeldung (Web-Displays) und Namen der Storage Boxen“).

-- Display-Links: geheimer Link „#/display/ldd_…“ zeigt das Dashboard eines Nutzers ohne Sitzung (nur lesend).
-- In der DB steht nur SHA-256(Token); ref_key (Zufall je Display) bildet die undurchsichtigen Referenzen
-- der Objekte im Display-Dashboard (HMAC), damit sie nur für dieses Display gelten und keine IDs verraten.
CREATE TABLE dashboard_displays (
    id               uuid        PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id          bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    token_hash       bytea       NOT NULL UNIQUE,
    ref_key          bytea       NOT NULL,
    label            text        NOT NULL,
    include_desktops boolean     NOT NULL DEFAULT false,
    created_at       timestamptz NOT NULL DEFAULT now(),
    -- höchstens minütlich geschrieben
    last_used_at     timestamptz,
    revoked_at       timestamptz
);
CREATE INDEX dashboard_displays_user_idx ON dashboard_displays (user_id, created_at);

-- Anzeigenamen der Storage Boxen (box = Kennung wie im Dashboard, z. B. u123456 oder pool-1).
-- owner 0 = global (Boxen des Speicherpools, nur Admins), sonst users.id (Boxen aus Agent-Messungen, je Nutzer).
CREATE TABLE storage_box_names (
    box        text        NOT NULL,
    owner      bigint      NOT NULL,
    name       text        NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (box, owner)
);
