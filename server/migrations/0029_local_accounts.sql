-- Lokale Konten mit Passwort (ohne Google) und Einstellungen der Instanz (Einrichtungsassistent, docs/API.md
-- „Einrichtung“). Bestehende Google-Konten bleiben unverändert; google_sub ist nur noch für Google-Konten gesetzt.
ALTER TABLE users ALTER COLUMN google_sub DROP NOT NULL;
ALTER TABLE users ADD COLUMN password_hash text;
ALTER TABLE users ADD COLUMN password_changed_at timestamptz;
-- Jedes Konto hat mindestens einen Anmeldeweg
ALTER TABLE users ADD CONSTRAINT users_login_method CHECK (google_sub IS NOT NULL OR password_hash IS NOT NULL);
-- Anmeldung per E-Mail und Passwort: je Adresse höchstens ein Passwort-Konto
CREATE UNIQUE INDEX users_password_email_uniq ON users (lower(email)) WHERE password_hash IS NOT NULL;

-- Einstellungen der Instanz, von Administratoren in der Weboberfläche änderbar (docs/API.md „Verwaltung“).
-- Schlüssel wie in polder.env (z. B. PUBLIC_URL) bzw. klein geschrieben für interne Werte (instance_name,
-- setup_key_hash). Geheimnisse (SMTP-Passwort, FCM-Dienstkonto …) stehen nur verschlüsselt in sealed:
-- Datenschlüssel mit dem Hauptschlüssel (KEK, kek_version) verpackt, Aufbau siehe Polder\Setup\InstanceSettings.
CREATE TABLE instance_settings (
    key         text        PRIMARY KEY CHECK (key ~ '^[A-Za-z][A-Za-z0-9_]{0,63}$'),
    value       text,
    sealed      bytea,
    kek_version smallint,
    updated_at  timestamptz NOT NULL DEFAULT now(),
    updated_by  bigint      REFERENCES users (id) ON DELETE SET NULL,
    CHECK ((value IS NULL) <> (sealed IS NULL)),
    CHECK ((sealed IS NULL) = (kek_version IS NULL))
);
