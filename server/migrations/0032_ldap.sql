-- LDAP-Anmeldung (docs/API.md „LDAP“): Konten können aus einem Verzeichnisdienst stammen. Verknüpft wird über eine
-- stabile Kennung des Eintrags (entryUUID, objectGUID …), nicht über den DN oder die E-Mail-Adresse; so überlebt
-- ein Konto das Umbenennen oder Verschieben im Verzeichnis. Ein LDAP-Konto hat kein Passwort in Polder.
ALTER TABLE users ADD COLUMN auth_source text NOT NULL DEFAULT 'local' CHECK (auth_source IN ('local', 'ldap'));
ALTER TABLE users ADD COLUMN ldap_id text;
ALTER TABLE users ADD COLUMN ldap_login text;
ALTER TABLE users ADD COLUMN ldap_dn text;
ALTER TABLE users ADD COLUMN ldap_synced_at timestamptz;
-- Instanz-Administrator-Recht stammt aus einer LDAP-Gruppe (und wird mit ihr wieder entzogen)
ALTER TABLE users ADD COLUMN ldap_admin boolean NOT NULL DEFAULT false;
-- Kennung des Eintrags bzw. vom Administrator vorbereiteter Anmeldename (bis zur ersten Anmeldung ohne Kennung)
CREATE UNIQUE INDEX users_ldap_id_uniq ON users (ldap_id) WHERE ldap_id IS NOT NULL;
CREATE UNIQUE INDEX users_ldap_login_uniq ON users (lower(ldap_login)) WHERE ldap_login IS NOT NULL;
ALTER TABLE users DROP CONSTRAINT users_login_method;
ALTER TABLE users ADD CONSTRAINT users_login_method
    CHECK (google_sub IS NOT NULL OR password_hash IS NOT NULL OR auth_source = 'ldap');

-- Mitgliedschaften, die eine LDAP-Gruppen-Zuordnung angelegt hat: nur diese entfernt die Zuordnung auch wieder
ALTER TABLE org_members ADD COLUMN ldap_managed boolean NOT NULL DEFAULT false;
