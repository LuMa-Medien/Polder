<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\I18n\Translator;
use Polder\Access\Permissions;
use Polder\Auth\AuthMiddleware;
use Polder\Auth\Ldap\LdapAuthenticator;
use Polder\Auth\Ldap\LdapExtConnector;
use Polder\Auth\Ldap\GroupMap;
use Polder\Db\Database;
use Polder\Auth\Passwords;
use Polder\Config\Config;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Modules\Modules;
use Polder\Settings\SettingsService;
use Polder\Users\UserAdmin;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Polder\Maintenance\UpdateCheck;

/**
 * Verwaltung für Administratoren (docs/API.md „Verwaltung“): Einstellungen und Konten. Andere Konten
 * bekommen 404 (die Endpunkte sind für sie nicht vorhanden).
 */
final class AdminController
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly UserAdmin $users,
        private readonly Config $config,
        private readonly Modules $modules,
        private readonly LdapAuthenticator $ldap,
        private readonly Database $db,
        private readonly UpdateCheck $updates,
    ) {
    }

    /** Recht der Verwaltung prüfen (ohne: 404, die Endpunkte sind dann nicht vorhanden); liefert die Konto-ID. */
    private static function admin(Request $request, string $permission): int
    {
        AuthMiddleware::access($request)->require($permission);
        return AuthMiddleware::context($request)->userId;
    }

    /** Stand der Update-Prüfung (neuere Polder-Version?) für den Hinweis in der Weboberfläche. */
    public function update(Request $request, Response $response): Response
    {
        self::admin($request, Permissions::ADMIN_SETTINGS);
        return Json::write($response, $this->updates->status())->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Module der Instanz mit Zustand und Datenbestand (hasData), wählbare Bereiche und Startseite.
     * Ändern: PATCH /admin/settings mit MODULES, START_PAGE, START_PAGE_USER_CHOICE.
     */
    public function modules(Request $request, Response $response): Response
    {
        self::admin($request, Permissions::ADMIN_MODULES);
        return Json::write($response, $this->modules->describe())->withHeader('Cache-Control', 'no-store');
    }

    public function settings(Request $request, Response $response): Response
    {
        self::admin($request, Permissions::ADMIN_SETTINGS);
        return Json::write($response, [
            'settings' => $this->settings->list(),
            // Nur lesend: Speicherorte ändern braucht root (Mounts, Rechte) – Befehle stehen in der Oberfläche
            'storage' => [
                'dataDir' => $this->config->get('STORAGE_DIR'),
                'verifyDir' => $this->config->get('STORAGE_VERIFY_DIR'),
                'resticDir' => $this->config->get('RESTIC_REPO_DIR'),
                'spoolDir' => $this->config->get('SPOOL_DIR'),
                'commands' => [
                    'addStorage' => 'sudo polder-storage-add <nr> <host> <benutzer>',
                    'changeData' => 'sudo /opt/polder/deploy/install.sh storage',
                    'status' => 'sudo polder-storage-watchdog status',
                ],
            ],
        ])->withHeader('Cache-Control', 'no-store');
    }

    public function updateSettings(Request $request, Response $response): Response
    {
        $by = self::admin($request, Permissions::ADMIN_SETTINGS);
        $body = json_decode((string) $request->getBody(), true);
        if (!is_array($body) || !is_array($body['settings'] ?? null) || array_is_list($body['settings'])) {
            throw ApiException::badRequest('err.settings_key_value_null_expected');
        }
        $changed = $this->settings->update($body['settings'], $by);
        return Json::write($response, ['changed' => $changed, 'settings' => $this->settings->list()]);
    }

    public function users(Request $request, Response $response): Response
    {
        self::admin($request, Permissions::ADMIN_USERS);
        $status = $request->getQueryParams()['status'] ?? null;
        if ($status !== null && !in_array($status, UserAdmin::STATUSES, true)) {
            throw ApiException::badRequest('err.status_pending_active_or_blocked');
        }
        return Json::write($response, ['users' => array_map([UserAdmin::class, 'present'], $this->users->list($status))]);
    }

    public function createUser(Request $request, Response $response): Response
    {
        $by = self::admin($request, Permissions::ADMIN_USERS);
        $in = Input::json($request);
        $email = $in->string('email', true, 254);
        $name = $in->string('displayName', false, 100);
        $password = $in->raw('password');
        $status = $in->enum('status', UserAdmin::STATUSES) ?? 'active';
        $admin = $in->bool('isAdmin') ?? false;
        $source = $in->enum('source', ['local', 'ldap']) ?? 'local';
        $ldapLogin = $in->string('ldapLogin', false, 256);
        if ($source === 'ldap') {
            $in->validate();
            if ($admin) {
                throw ApiException::validation(['isAdmin' => 'err.ldap_accounts_get_the_administrator_permission_t']);
            }
            $id = $this->users->createLdap((string) $email, $name, (string) $ldapLogin, $status, $by);
            return Json::write($response, UserAdmin::present($this->users->get($id) ?? []), 201);
        }
        if (!is_string($password)) {
            $in->addError('password', Translator::m('err.required_min_chars', ['min' => Passwords::MIN_LENGTH]));
        }
        $in->validate();
        if ($admin && !AuthMiddleware::access($request)->instanceAdmin) {
            throw new ApiException(403, 'permission_denied', 'err.only_instance_administrators_can_grant_the_admin', ['permission' => 'instance_admin']);
        }
        $id = $this->users->create((string) $email, $name, (string) $password, $status, $admin, $by);
        return Json::write($response, UserAdmin::present($this->users->get($id) ?? []), 201);
    }

    /** @param array{id: string} $args */
    public function updateUser(Request $request, Response $response, array $args): Response
    {
        $by = self::admin($request, Permissions::ADMIN_USERS);
        $in = Input::json($request);
        $status = $in->enum('status', UserAdmin::STATUSES);
        $admin = $in->bool('isAdmin');
        $name = $in->string('displayName', false, 100);
        $in->validate();
        $acc = AuthMiddleware::access($request);
        if (!$acc->instanceAdmin) {
            $target = $this->users->get((int) $args['id']);
            if ($admin !== null || ($target !== null && (bool) $target['is_admin'])) {
                throw new ApiException(403, 'permission_denied', 'err.only_instance_administrators_can_change_instance', ['permission' => 'instance_admin']);
            }
        }
        $u = $this->users->update((int) $args['id'], $status, $admin, $name, $by);
        return Json::write($response, UserAdmin::present($u));
    }

    /** @param array{id: string} $args */
    public function setPassword(Request $request, Response $response, array $args): Response
    {
        $by = self::admin($request, Permissions::ADMIN_USERS);
        $in = Input::json($request);
        $password = $in->raw('password');
        if (!is_string($password)) {
            $in->addError('password', 'err.required');
        }
        $in->validate();
        if (!AuthMiddleware::access($request)->instanceAdmin && (bool) ($this->users->get((int) $args['id'])['is_admin'] ?? false)) {
            throw new ApiException(403, 'permission_denied', 'err.only_instance_administrators_can_change_instance', ['permission' => 'instance_admin']);
        }
        $this->users->setPassword((int) $args['id'], (string) $password, $by);
        return Json::noContent($response);
    }

    /**
     * Für die LDAP-Seite: ist die PHP-Erweiterung da, welche Rollen und Organisationen sind für die Gruppen-Zuordnung
     * wählbar (Verwaltung → Einstellungen reicht dafür; Rollen/Organisationen verlangen sonst eigene Rechte).
     */
    public function ldapInfo(Request $request, Response $response): Response
    {
        self::admin($request, Permissions::ADMIN_SETTINGS);
        $s = $this->ldap->settings();
        return Json::write($response, [
            'extension' => LdapExtConnector::available(),
            'enabled' => $s->enabled,
            'problems' => $s->problems(),
            'usesPlainText' => $s->usesPlainText(),
            'bindPasswordSet' => $s->bindPassword() !== null,
            'roles' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'key' => (string) $r['key'], 'name' => (string) $r['name']],
                $this->db->all('SELECT id, key, name FROM roles ORDER BY builtin DESC, lower(name)')),
            'orgs' => array_map(static fn (array $o): array => ['id' => (int) $o['id'], 'name' => (string) $o['name']],
                $this->db->all('SELECT id, name FROM orgs ORDER BY lower(name)')),
            'orgRoles' => GroupMap::ORG_ROLES,
            'groupMap' => $s->groupMap,
        ])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Verbindungstest mit den gespeicherten Einstellungen: Verbindung, Bind, Suche nach dem Testnutzer, Attribute,
     * Gruppen und – wenn ein Passwort mitkommt – dessen Prüfung. Das Passwort wird weder gespeichert noch protokolliert.
     */
    public function ldapTest(Request $request, Response $response): Response
    {
        $by = self::admin($request, Permissions::ADMIN_SETTINGS);
        $in = Input::json($request);
        $username = $in->string('username', true, LdapAuthenticator::MAX_USERNAME);
        $password = $in->raw('password');
        if ($password !== null && (!is_string($password) || strlen($password) > Passwords::MAX_LENGTH)) {
            $in->addError('password', 'err.text_expected');
        }
        $in->validate();
        $r = $this->ldap->diagnose((string) $username, is_string($password) ? $password : null);
        $this->db->exec(
            "INSERT INTO audit_log (user_id, event, details) VALUES (?, 'ldap_test', ?::jsonb)",
            [$by, ['ok' => $r['ok'], 'steps' => array_map(static fn (array $st): array => ['step' => $st['step'], 'ok' => $st['ok']], $r['steps'])]],
        );
        $id = $r['identity'];
        $rules = $this->ldap->settings()->groupMap;
        $eval = $id === null ? null : GroupMap::evaluate($rules, $id->groups);
        return Json::write($response, [
            'ok' => $r['ok'],
            'steps' => $r['steps'],
            'user' => $id === null ? null : [
                'login' => $id->login,
                'email' => $id->email,
                'displayName' => $id->name,
                'hasStableId' => $id->id !== '',
                'groups' => array_map(static fn (array $g): array => ['dn' => $g['dn'], 'name' => $g['name']], $id->groups),
            ],
            // Was die Gruppen-Zuordnung für diesen Nutzer ergäbe
            'mapping' => $eval === null ? null : [
                'role' => $eval['role'],
                'instanceAdmin' => $eval['instanceAdmin'],
                'orgs' => array_map(static fn (int $o, string $r): array => ['orgId' => $o, 'role' => $r], array_keys($eval['orgs']), array_values($eval['orgs'])),
            ],
        ])->withHeader('Cache-Control', 'no-store');
    }
}
