<?php

declare(strict_types=1);

namespace Polder\Settings;

/**
 * Einstellungen, die Administratoren in der Weboberfläche ändern dürfen (docs/API.md „Verwaltung: Einstellungen“).
 * Der Schlüssel ist derselbe wie in polder.env: Ein Wert in der Datenbank hat Vorrang vor polder.env, ohne Wert
 * gilt polder.env bzw. der Standard. polder.env behält damit nur Startwerte (Datenbank, Schlüssel, Verzeichnisse).
 *
 * type: text | url | email | emails | list | multi | int | bool | enum | secret | json-secret
 * LDAP: uris (ldap(s)://-Adressen) | dn | attr (Attributname) | filter (Suchfilter mit Platzhaltern) | pem | groupmap (JSON)
 * (multi: Auswahl mehrerer Werte aus options, kommagetrennt gespeichert, mindestens einer)
 * apply: sofort (API) – Worker übernehmen Änderungen nach spätestens einer Minute (sie starten neu, siehe
 * WorkerRunner), Client-Builds beim nächsten polder-update.
 */
final class SettingsRegistry
{
    /** @return array<string, array{group: string, type: string, label: string, help?: string, default?: string, options?: list<string>, min?: int, max?: int}> */
    public static function all(): array
    {
        return [
            // Allgemein
            'instance_name' => ['group' => 'general', 'type' => 'text', 'label' => 'setting.instance_name.label', 'default' => 'Polder', 'max' => 60,
                'help' => 'setting.instance_name.help'],
            'DEFAULT_LOCALE' => ['group' => 'general', 'type' => 'enum', 'label' => 'setting.DEFAULT_LOCALE.label', 'default' => 'en',
                'options' => ['en', 'de'], 'help' => 'setting.DEFAULT_LOCALE.help'],
            'PUBLIC_URL' => ['group' => 'general', 'type' => 'url', 'label' => 'setting.PUBLIC_URL.label',
                'help' => 'setting.PUBLIC_URL.help'],
            // Module und Startseite (Polder\Modules\Modules)
            'MODULES' => ['group' => 'modules', 'type' => 'multi', 'label' => 'setting.MODULES.label', 'default' => 'backup,dashboard,photos,drive',
                'options' => ['backup', 'dashboard', 'photos', 'drive'],
                'help' => 'setting.MODULES.help'],
            'START_PAGE' => ['group' => 'modules', 'type' => 'enum', 'label' => 'setting.START_PAGE.label',
                'options' => ['devices', 'backups', 'dashboard', 'photos', 'drive'],
                'help' => 'setting.START_PAGE.help'],
            // Konten
            'REGISTRATION_MODE' => ['group' => 'accounts', 'type' => 'enum', 'label' => 'setting.REGISTRATION_MODE.label', 'default' => 'approval',
                'options' => ['approval', 'open', 'closed'],
                'help' => 'setting.REGISTRATION_MODE.help'],
            'SESSION_TTL_DAYS' => ['group' => 'accounts', 'type' => 'int', 'label' => 'setting.SESSION_TTL_DAYS.label', 'default' => '180', 'min' => 1, 'max' => 3650],
            // Mail
            'SMTP_DSN' => ['group' => 'mail', 'type' => 'secret', 'label' => 'setting.SMTP_DSN.label',
                'help' => 'setting.SMTP_DSN.help'],
            'MAIL_FROM' => ['group' => 'mail', 'type' => 'email', 'label' => 'setting.MAIL_FROM.label'],
            'ALERT_MAIL_TO' => ['group' => 'mail', 'type' => 'emails', 'label' => 'setting.ALERT_MAIL_TO.label', 'help' => 'setting.ALERT_MAIL_TO.help'],
            // Google-Anmeldung
            'GOOGLE_WEB_CLIENT_ID' => ['group' => 'google', 'type' => 'text', 'label' => 'setting.GOOGLE_WEB_CLIENT_ID.label',
                'help' => 'setting.GOOGLE_WEB_CLIENT_ID.help'],
            'GOOGLE_ANDROID_CLIENT_IDS' => ['group' => 'google', 'type' => 'list', 'label' => 'setting.GOOGLE_ANDROID_CLIENT_IDS.label',
                'help' => 'setting.GOOGLE_ANDROID_CLIENT_IDS.help'],
            // LDAP-Anmeldung (Polder\Auth\Ldap; Verwaltung → LDAP). Das Bind-Passwort ist geheim (nie in Antworten).
            'LDAP_ENABLED' => ['group' => 'ldap', 'type' => 'bool', 'label' => 'setting.LDAP_ENABLED.label', 'default' => '0',
                'help' => 'setting.LDAP_ENABLED.help'],
            'LDAP_URI' => ['group' => 'ldap', 'type' => 'uris', 'label' => 'setting.LDAP_URI.label',
                'help' => 'setting.LDAP_URI.help'],
            'LDAP_START_TLS' => ['group' => 'ldap', 'type' => 'bool', 'label' => 'setting.LDAP_START_TLS.label', 'default' => '1',
                'help' => 'setting.LDAP_START_TLS.help'],
            'LDAP_ALLOW_PLAIN' => ['group' => 'ldap', 'type' => 'bool', 'label' => 'setting.LDAP_ALLOW_PLAIN.label', 'default' => '0',
                'help' => 'setting.LDAP_ALLOW_PLAIN.help'],
            'LDAP_CA_CERT' => ['group' => 'ldap', 'type' => 'pem', 'label' => 'setting.LDAP_CA_CERT.label',
                'help' => 'setting.LDAP_CA_CERT.help'],
            'LDAP_BIND_DN' => ['group' => 'ldap', 'type' => 'dn', 'label' => 'setting.LDAP_BIND_DN.label',
                'help' => 'setting.LDAP_BIND_DN.help'],
            'LDAP_BIND_PASSWORD' => ['group' => 'ldap', 'type' => 'secret', 'label' => 'setting.LDAP_BIND_PASSWORD.label', 'help' => 'setting.LDAP_BIND_PASSWORD.help'],
            'LDAP_USER_BASE' => ['group' => 'ldap', 'type' => 'dn', 'label' => 'setting.LDAP_USER_BASE.label', 'help' => 'setting.LDAP_USER_BASE.help'],
            'LDAP_USER_FILTER' => ['group' => 'ldap', 'type' => 'filter', 'label' => 'setting.LDAP_USER_FILTER.label', 'default' => '(&(objectClass=person)(uid={username}))',
                'placeholders' => ['username'], 'required' => ['username'],
                'help' => 'setting.LDAP_USER_FILTER.help'],
            'LDAP_ATTR_LOGIN' => ['group' => 'ldap', 'type' => 'attr', 'label' => 'setting.LDAP_ATTR_LOGIN.label', 'default' => 'uid'],
            'LDAP_ATTR_EMAIL' => ['group' => 'ldap', 'type' => 'attr', 'label' => 'setting.LDAP_ATTR_EMAIL.label', 'default' => 'mail'],
            'LDAP_ATTR_NAME' => ['group' => 'ldap', 'type' => 'attr', 'label' => 'setting.LDAP_ATTR_NAME.label', 'default' => 'cn'],
            'LDAP_ATTR_ID' => ['group' => 'ldap', 'type' => 'attr', 'label' => 'setting.LDAP_ATTR_ID.label',
                'help' => 'setting.LDAP_ATTR_ID.help'],
            'LDAP_GROUP_BASE' => ['group' => 'ldap', 'type' => 'dn', 'label' => 'setting.LDAP_GROUP_BASE.label',
                'help' => 'setting.LDAP_GROUP_BASE.help'],
            'LDAP_GROUP_FILTER' => ['group' => 'ldap', 'type' => 'filter', 'label' => 'setting.LDAP_GROUP_FILTER.label', 'default' => '(&(objectClass=groupOfNames)(member={dn}))',
                'placeholders' => ['dn', 'username'], 'required' => ['dn'],
                'help' => 'setting.LDAP_GROUP_FILTER.help'],
            'LDAP_GROUP_MAP' => ['group' => 'ldap', 'type' => 'groupmap', 'label' => 'setting.LDAP_GROUP_MAP.label',
                'help' => 'setting.LDAP_GROUP_MAP.help'],
            'LDAP_AUTO_CREATE' => ['group' => 'ldap', 'type' => 'bool', 'label' => 'setting.LDAP_AUTO_CREATE.label', 'default' => '0',
                'help' => 'setting.LDAP_AUTO_CREATE.help'],
            'LDAP_BLOCK_LOCAL' => ['group' => 'ldap', 'type' => 'bool', 'label' => 'setting.LDAP_BLOCK_LOCAL.label', 'default' => '0',
                'help' => 'setting.LDAP_BLOCK_LOCAL.help'],
            // Push
            'FCM_PROJECT_ID' => ['group' => 'push', 'type' => 'text', 'label' => 'setting.FCM_PROJECT_ID.label'],
            'FCM_SENDER_ID' => ['group' => 'push', 'type' => 'text', 'label' => 'setting.FCM_SENDER_ID.label'],
            'FCM_ANDROID_APP_ID' => ['group' => 'push', 'type' => 'text', 'label' => 'setting.FCM_ANDROID_APP_ID.label', 'help' => 'setting.FCM_ANDROID_APP_ID.help'],
            'FCM_ANDROID_API_KEY' => ['group' => 'push', 'type' => 'text', 'label' => 'setting.FCM_ANDROID_API_KEY.label',
                'help' => 'setting.FCM_ANDROID_API_KEY.help'],
            'FCM_SERVICE_ACCOUNT_JSON' => ['group' => 'push', 'type' => 'json-secret', 'label' => 'setting.FCM_SERVICE_ACCOUNT_JSON.label',
                'help' => 'setting.FCM_SERVICE_ACCOUNT_JSON.help'],
            // Aufbewahrung und Grenzen
            'TRASH_RETENTION_DAYS' => ['group' => 'retention', 'type' => 'int', 'label' => 'setting.TRASH_RETENTION_DAYS.label', 'default' => '30', 'min' => 1, 'max' => 3650],
            'FILE_VERSION_DAYS' => ['group' => 'retention', 'type' => 'int', 'label' => 'setting.FILE_VERSION_DAYS.label', 'default' => '30', 'min' => 0, 'max' => 3650],
            'FILE_VERSION_MAX' => ['group' => 'retention', 'type' => 'int', 'label' => 'setting.FILE_VERSION_MAX.label', 'default' => '100', 'min' => 0, 'max' => 10000],
            'CHANGES_RETENTION_DAYS' => ['group' => 'retention', 'type' => 'int', 'label' => 'setting.CHANGES_RETENTION_DAYS.label', 'default' => '365', 'min' => 30, 'max' => 3650],
            'SPOOL_MIN_FREE_PERCENT' => ['group' => 'limits', 'type' => 'int', 'label' => 'setting.SPOOL_MIN_FREE_PERCENT.label', 'default' => '15', 'min' => 0, 'max' => 90],
            'SPOOL_WARN_FREE_PERCENT' => ['group' => 'limits', 'type' => 'int', 'label' => 'setting.SPOOL_WARN_FREE_PERCENT.label', 'default' => '25', 'min' => 0, 'max' => 95],
            'STORAGE_RESERVE_PERCENT' => ['group' => 'limits', 'type' => 'int', 'label' => 'setting.STORAGE_RESERVE_PERCENT.label', 'default' => '5', 'min' => 0, 'max' => 50],
            'STORAGE_RESERVE_MIN_GB' => ['group' => 'limits', 'type' => 'int', 'label' => 'setting.STORAGE_RESERVE_MIN_GB.label', 'default' => '50', 'min' => 0, 'max' => 100000],
            'NOTIFY_MAX_PER_HOUR' => ['group' => 'limits', 'type' => 'int', 'label' => 'setting.NOTIFY_MAX_PER_HOUR.label', 'default' => '30', 'min' => 1, 'max' => 1000],
            // Clients, die der Server selbst baut (polder-build-clients)
            'CLIENT_BUILD_AGENT' => ['group' => 'clients', 'type' => 'bool', 'label' => 'setting.CLIENT_BUILD_AGENT.label', 'default' => '1'],
            'CLIENT_BUILD_WINDOWS' => ['group' => 'clients', 'type' => 'bool', 'label' => 'setting.CLIENT_BUILD_WINDOWS.label', 'default' => '0',
                'help' => 'setting.CLIENT_BUILD_WINDOWS.help'],
            'CLIENT_BUILD_ANDROID' => ['group' => 'clients', 'type' => 'bool', 'label' => 'setting.CLIENT_BUILD_ANDROID.label', 'default' => '0',
                'help' => 'setting.CLIENT_BUILD_ANDROID.help'],
            // polder-update: Clients danach neu bauen (sonst bleibt es beim alten Stand, bis jemand polder-build-clients ausführt)
            'CLIENT_BUILD_ON_UPDATE' => ['group' => 'clients', 'type' => 'bool', 'label' => 'setting.CLIENT_BUILD_ON_UPDATE.label', 'default' => '1',
                'help' => 'setting.CLIENT_BUILD_ON_UPDATE.help'],
            // Update-Prüfung (Polder\Maintenance\UpdateCheck, täglich): nur Hinweis und Benachrichtigung, kein automatisches Update
            'UPDATE_CHECK_ENABLED' => ['group' => 'updates', 'type' => 'bool', 'label' => 'setting.UPDATE_CHECK_ENABLED.label', 'default' => '1',
                'help' => 'setting.UPDATE_CHECK_ENABLED.help'],
            'UPDATE_CHECK_URL' => ['group' => 'updates', 'type' => 'url', 'label' => 'setting.UPDATE_CHECK_URL.label',
                'default' => 'https://api.github.com/repos/LuMa-Medien/polder/releases/latest',
                'help' => 'setting.UPDATE_CHECK_URL.help'],
        ];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /** @return list<string> Schlüssel, die nicht in polder.env stehen (nur Datenbank). */
    public static function dbOnly(): array
    {
        return ['instance_name'];
    }

    public static function isSecret(string $key): bool
    {
        $t = self::all()[$key]['type'] ?? '';
        return $t === 'secret' || $t === 'json-secret';
    }

    public const GROUPS = [
        'general' => 'settings.group.general',
        'modules' => 'settings.group.modules',
        'accounts' => 'settings.group.accounts',
        'mail' => 'settings.group.mail',
        'google' => 'settings.group.google',
        'ldap' => 'settings.group.ldap',
        'push' => 'settings.group.push',
        'retention' => 'settings.group.retention',
        'limits' => 'settings.group.limits',
        'clients' => 'settings.group.clients',
        'updates' => 'settings.group.updates',
    ];
}
