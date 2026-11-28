-- Urhebernennung und Nutzungsrechte bei Workspace-Link-Uploads (docs/API.md „Urhebernennung und Nutzungsrechte
-- bei Link-Uploads“).
--
-- Je Link: Abfrage der Urhebernennung (Instagram, TikTok, weitere Plattform) und ein Nutzungsrechtstext, den Hochladende
-- bestätigen müssen. Je so hochgeladener Datei bleibt der Nachweis dauerhaft beim Eigentümer (solange die Datei
-- existiert; endgültiges Löschen des Knotens löscht ihn mit). Der Volltext steht je Konto und Text-ID (SHA-256)
-- nur einmal in der DB. Keine IP-Adressen.

ALTER TABLE workspace_links
    ADD COLUMN attribution_enabled  boolean NOT NULL DEFAULT false,
    ADD COLUMN usage_rights_enabled boolean NOT NULL DEFAULT false,
    -- bleibt beim Ausschalten erhalten (Wiedereinschalten ohne Neueingabe)
    ADD COLUMN usage_rights_text    text CHECK (usage_rights_text IS NULL OR char_length(usage_rights_text) BETWEEN 20 AND 4000),
    ADD CONSTRAINT workspace_links_usage_rights_check CHECK (NOT usage_rights_enabled OR usage_rights_text IS NOT NULL);

-- Bestätigte Nutzungsrechtstexte: einmal je Konto und Text-ID (SHA-256 über den UTF-8-Text)
CREATE TABLE workspace_consent_texts (
    owner_id   bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    text_id    bytea       NOT NULL CHECK (octet_length(text_id) = 32),
    text       text        NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (owner_id, text_id)
);

-- Nachweis je Datei. workspace_id/link_id ohne Fremdschlüssel: der Nachweis überlebt das Löschen des Workspace.
CREATE TABLE file_workspace_uploads (
    node_id       uuid        PRIMARY KEY REFERENCES file_nodes (id) ON DELETE CASCADE,
    owner_id      bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    workspace_id  uuid        NOT NULL,
    link_id       uuid        NOT NULL,
    link_label    text        NOT NULL,
    at            timestamptz NOT NULL DEFAULT now(),
    uploader_name text,
    -- { creditRequired, instagram, tiktok, other } oder NULL (nicht abgefragt bzw. nichts angegeben)
    attribution   jsonb,
    -- bestätigter Text (NULL = kein Nutzungsrecht verlangt)
    usage_text_id bytea,
    FOREIGN KEY (owner_id, usage_text_id) REFERENCES workspace_consent_texts (owner_id, text_id)
);
CREATE INDEX file_workspace_uploads_workspace_idx ON file_workspace_uploads (workspace_id, at, node_id);

-- Aktivität: Angaben beim Upload
ALTER TABLE workspace_activity
    ADD COLUMN attribution           jsonb,
    ADD COLUMN usage_rights_accepted boolean;
