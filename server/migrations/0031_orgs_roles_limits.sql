-- Organisationen, Rollen, Rechte und Limits (docs/API.md „Rechte, Rollen und Limits“).
--
-- Rollen sind Vorlagen mit Rechte-Set und Limits (instanzweit); ein Konto hat eine Rolle und kann Rechte
-- (permission_overrides: Schlüssel => true erlauben / false verbieten, fehlt = erbt) und Limits (limit_overrides:
-- Name => Zahl bzw. null = unbegrenzt, fehlt = erbt) überschreiben. is_admin bleibt „Instanz-Administrator“ (alles).
-- Konten ohne Rolle (role_id NULL, z. B. neu angelegt) gelten als „Standard“.

CREATE TABLE roles (
    id          bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    key         text        NOT NULL UNIQUE CHECK (key ~ '^[a-z][a-z0-9_-]{0,39}$'),
    name        text        NOT NULL CHECK (length(name) BETWEEN 1 AND 100),
    description text,
    builtin     boolean     NOT NULL DEFAULT false,
    permissions jsonb       NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(permissions) = 'array'),
    limits      jsonb       NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(limits) = 'object'),
    created_at  timestamptz NOT NULL DEFAULT now(),
    updated_at  timestamptz NOT NULL DEFAULT now()
);

ALTER TABLE users ADD COLUMN role_id bigint REFERENCES roles (id) ON DELETE RESTRICT;
ALTER TABLE users ADD COLUMN permission_overrides jsonb NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(permission_overrides) = 'object');
ALTER TABLE users ADD COLUMN limit_overrides jsonb NOT NULL DEFAULT '{}' CHECK (jsonb_typeof(limit_overrides) = 'object');
CREATE INDEX users_role_idx ON users (role_id);

CREATE TABLE orgs (
    id         bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    name       text        NOT NULL CHECK (length(name) BETWEEN 1 AND 100),
    created_at timestamptz NOT NULL DEFAULT now()
);

-- Mitglieder mit Rolle in der Organisation: owner und admin verwalten, member nur das Eigene, viewer sieht nur
CREATE TABLE org_members (
    org_id     bigint      NOT NULL REFERENCES orgs (id) ON DELETE CASCADE,
    user_id    bigint      NOT NULL REFERENCES users (id) ON DELETE CASCADE,
    role       text        NOT NULL CHECK (role IN ('owner', 'admin', 'member', 'viewer')),
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (org_id, user_id)
);
CREATE INDEX org_members_user_idx ON org_members (user_id);

-- Geräte gehören einem Konto und optional einer Organisation (NULL = persönlich)
ALTER TABLE devices ADD COLUMN org_id bigint REFERENCES orgs (id) ON DELETE SET NULL;
CREATE INDEX devices_org_idx ON devices (org_id) WHERE org_id IS NOT NULL;

-- Mitgelieferte Rollen. „standard“ = was normale Konten bisher durften (alles außer Verwaltung); „betrachter“ nur
-- ansehen; „administrator“ alles. Die Rechte-Listen entsprechen Polder\Access\Permissions (Test: PermissionsTest).
-- Bisher konnte der Administrator die Wahl der Startseite global ausschalten (START_PAGE_USER_CHOICE): dann fehlt
-- das Recht startpage.choose in der Standardrolle.
INSERT INTO roles (key, name, description, builtin, permissions, limits) VALUES
    ('standard', 'Standard', 'Normales Konto: Geräte, Backups, Dashboard, Fotos und Dateien – ohne Verwaltung.', true,
     (SELECT CASE WHEN EXISTS (SELECT 1 FROM instance_settings WHERE key = 'START_PAGE_USER_CHOICE' AND lower(value) IN ('0', 'false'))
                  THEN '["devices.view","devices.pair","devices.remove","devices.view_org","backup.view","backup.configure","backup.restore","backup.delete_snapshots","dashboard.view","dashboard.metrics","dashboard.ops","dashboard.ops.services","dashboard.ops.updates","dashboard.ops.tls","dashboard.ops.software","dashboard.ops.system","dashboard.ops.processes","dashboard.ops.dbload","dashboard.ops.http","dashboard.ops.availability","dashboard.arrange","dashboard.displays","photos.use","photos.share","drive.use","drive.share","drive.workspaces"]'::jsonb
                  ELSE '["devices.view","devices.pair","devices.remove","devices.view_org","backup.view","backup.configure","backup.restore","backup.delete_snapshots","dashboard.view","dashboard.metrics","dashboard.ops","dashboard.ops.services","dashboard.ops.updates","dashboard.ops.tls","dashboard.ops.software","dashboard.ops.system","dashboard.ops.processes","dashboard.ops.dbload","dashboard.ops.http","dashboard.ops.availability","dashboard.arrange","dashboard.displays","photos.use","photos.share","drive.use","drive.share","drive.workspaces","startpage.choose"]'::jsonb END),
     '{}'),
    ('betrachter', 'Betrachter', 'Sieht Geräte, Backups, Dashboard, Fotos und Dateien, ändert aber nichts an Geräten und Backups.', true,
     '["devices.view","devices.view_org","backup.view","dashboard.view","dashboard.metrics","photos.use","drive.use"]', '{}'),
    ('administrator', 'Administrator', 'Alle Rechte, auch die Verwaltung.', true,
     '["devices.view","devices.pair","devices.remove","devices.view_org","backup.view","backup.configure","backup.restore","backup.delete_snapshots","dashboard.view","dashboard.metrics","dashboard.ops","dashboard.ops.services","dashboard.ops.updates","dashboard.ops.tls","dashboard.ops.software","dashboard.ops.system","dashboard.ops.processes","dashboard.ops.dbload","dashboard.ops.http","dashboard.ops.availability","dashboard.arrange","dashboard.displays","photos.use","photos.share","drive.use","drive.share","drive.workspaces","startpage.choose","admin.users","admin.orgs","admin.settings","admin.modules","admin.storage","admin.clients","admin.audit"]', '{}');

UPDATE users SET role_id = (SELECT id FROM roles WHERE key = CASE WHEN users.is_admin THEN 'administrator' ELSE 'standard' END);

-- Standard-Organisation (Name der Instanz): alle bestehenden Konten sind Mitglied, Instanz-Administratoren als owner.
-- Bestehende Geräte bleiben persönlich (org_id NULL) – für eine bestehende Installation ändert sich nichts.
INSERT INTO orgs (name) VALUES (coalesce((SELECT nullif(btrim(value), '') FROM instance_settings WHERE key = 'instance_name'), 'Polder'));
INSERT INTO org_members (org_id, user_id, role)
    SELECT (SELECT min(id) FROM orgs), u.id, CASE WHEN u.is_admin THEN 'owner' ELSE 'member' END FROM users u;
