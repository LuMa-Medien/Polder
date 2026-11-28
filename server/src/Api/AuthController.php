<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\Access;
use Polder\Access\AccessAdmin;
use Polder\Access\Permissions;
use Polder\Access\Usage;
use Polder\Auth\AuthMiddleware;
use Polder\Auth\LoginService;
use Polder\Auth\Passwords;
use Polder\Auth\SessionService;
use Polder\Auth\UserPresenter;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Polder\I18n\Translator;
use Polder\Modules\Modules;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class AuthController
{
    public function __construct(
        private readonly LoginService $login,
        private readonly SessionService $sessions,
        private readonly Modules $modules,
        private readonly Database $db,
        private readonly Usage $usage,
        private readonly AccessAdmin $access,
    ) {
    }

    public function google(Request $request, Response $response): Response
    {
        $in = Input::json($request);
        $idToken = $in->string('idToken', true, 8192);
        $deviceName = $in->string('deviceName', false, 200);
        $deviceModel = $in->string('deviceModel', false, 200);
        $appVersion = $in->string('appVersion', false, 50);
        $installationId = $in->string('installationId', false, 36, '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/');
        $in->validate();
        $result = $this->login->login(
            (string) $idToken,
            $deviceName,
            $deviceModel,
            $appVersion,
            self::ip($request),
            $installationId !== null ? strtolower($installationId) : null,
        );
        return Json::write($response, [
            'token' => $result['token'],
            'expiresAt' => Time::iso($result['expires_at']),
            'user' => UserPresenter::present($result['user']),
        ]);
    }

    public function password(Request $request, Response $response): Response
    {
        $in = Input::json($request);
        $email = $in->string('email', true, 254);
        $password = $in->raw('password');
        $deviceName = $in->string('deviceName', false, 200);
        $deviceModel = $in->string('deviceModel', false, 200);
        $appVersion = $in->string('appVersion', false, 50);
        $installationId = $in->string('installationId', false, 36, '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/');
        if (!is_string($password) || $password === '' || strlen($password) > Passwords::MAX_LENGTH) {
            $in->addError('password', 'err.required');
        }
        $in->validate();
        $result = $this->login->loginWithPassword(
            (string) $email,
            (string) $password,
            $deviceName,
            $deviceModel,
            $appVersion,
            self::ip($request),
            $installationId !== null ? strtolower($installationId) : null,
        );
        return Json::write($response, [
            'token' => $result['token'],
            'expiresAt' => Time::iso($result['expires_at']),
            'user' => UserPresenter::present($result['user']),
        ]);
    }

    public function register(Request $request, Response $response): Response
    {
        $in = Input::json($request);
        $email = $in->string('email', true, 254);
        $name = $in->string('displayName', false, 100);
        $password = $in->raw('password');
        $deviceName = $in->string('deviceName', false, 200);
        $deviceModel = $in->string('deviceModel', false, 200);
        $appVersion = $in->string('appVersion', false, 50);
        $installationId = $in->string('installationId', false, 36, '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/');
        if ($email !== null && filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            $in->addError('email', 'err.valid_email_address_expected');
        }
        if (!is_string($password)) {
            $in->addError('password', 'err.required');
        } elseif (($p = Passwords::problem($password)) !== null) {
            $in->addError('password', $p);
        }
        $in->validate();
        $result = $this->login->register(
            (string) $email,
            $name !== null && trim($name) !== '' ? trim($name) : null,
            (string) $password,
            $deviceName,
            $deviceModel,
            $appVersion,
            self::ip($request),
            $installationId !== null ? strtolower($installationId) : null,
        );
        return Json::write($response, [
            'token' => $result['token'],
            'expiresAt' => Time::iso($result['expires_at']),
            'user' => UserPresenter::present($result['user']),
        ], 201);
    }

    public function logout(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $this->sessions->revoke($ctx->userId, $ctx->sessionId);
        $this->login->audit($ctx->userId, $ctx->sessionId, 'logout', [], self::ip($request));
        return Json::noContent($response);
    }

    public function me(Request $request, Response $response): Response
    {
        return Json::write($response, $this->meBody(AuthMiddleware::context($request)->userId, AuthMiddleware::context($request)->user, AuthMiddleware::access($request)));
    }

    /**
     * Eigene Einstellungen ändern: startPage (Bereich oder null = Standard der Instanz). Nur wenn Administratoren
     * das Konto das Recht startpage.choose hat und der Bereich aktiv ist.
     */
    public function updateMe(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $in = Input::json($request);
        if ($in->has('locale')) {
            $raw = $in->raw('locale');
            if ($raw !== null && (!is_string($raw) || !in_array($raw, Translator::LOCALES, true))) {
                $in->addError('locale', Translator::m('err.allowed', ['values' => implode(', ', Translator::LOCALES) . ', null']));
            }
            $in->validate();
            $this->db->exec('UPDATE users SET locale = ? WHERE id = ?', [$raw, $ctx->userId]);
            Translator::setUser(is_string($raw) ? $raw : null);
        }
        if ($in->has('startPage')) {
            $raw = $in->raw('startPage');
            if ($raw !== null && !is_string($raw)) {
                $in->addError('startPage', 'err.area_or_null_expected');
            } elseif (is_string($raw) && !array_key_exists($raw, Modules::AREAS)) {
                $in->addError('startPage', Translator::m('err.allowed', ['values' => implode(', ', array_keys(Modules::AREAS))]));
            }
            $in->validate();
            if ($raw !== null && !AuthMiddleware::access($request)->can(Permissions::STARTPAGE_CHOOSE)) {
                throw new ApiException(403, 'start_page_locked', 'err.an_administrator_sets_the_start_page');
            }
            if ($raw !== null && !in_array($raw, $this->modules->activeAreas(), true)) {
                throw ApiException::validation(['startPage' => 'err.this_area_is_not_enabled']);
            }
            $this->db->exec('UPDATE users SET start_page = ? WHERE id = ?', [$raw, $ctx->userId]);
        }
        return Json::write($response, $this->meBody($ctx->userId, $ctx->user, AuthMiddleware::access($request)));
    }

    /**
     * Konto samt Modulen und Startseite: modules (aktive Module), startPage (wirksam), ownStartPage (eigene Wahl,
     * auch wenn sie gerade nicht gilt), defaultStartPage (Standard der Instanz), userMayChooseStartPage, areas (wählbare Bereiche).
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    private function meBody(int $userId, array $user, Access $access): array
    {
        $user['locale'] = $this->db->value('SELECT locale FROM users WHERE id = ?', [$userId]);
        $own = $this->db->value('SELECT start_page FROM users WHERE id = ?', [$userId]);
        $own = is_string($own) ? $own : null;
        return UserPresenter::present($user) + [
            'modules' => $this->modules->enabled(),
            'areas' => $this->modules->activeAreas(),
            'startPage' => $this->modules->startPageFor($own, $access->can(Permissions::STARTPAGE_CHOOSE)),
            'ownStartPage' => $own,
            // wirksame Sprache (Konto, sonst Standard der Instanz) und Standard der Instanz
            'effectiveLocale' => $user['locale'] ?? Translator::defaultLocale(),
            'defaultLocale' => Translator::defaultLocale(),
            'defaultStartPage' => $this->modules->defaultStartPage(),
            'userMayChooseStartPage' => $access->can(Permissions::STARTPAGE_CHOOSE),
            // Rechte (wirksam: Rolle, Überschreibungen, Hierarchie, aktive Module), Limits mit Nutzung, Organisationen
            'role' => ['id' => $access->roleId, 'key' => $access->roleKey],
            'permissions' => $access->permissions(),
            'limits' => $this->usage->overview($userId, $access),
            'orgs' => $this->access->userOrgs($userId),
        ];
    }

    public static function ip(Request $request): ?string
    {
        $ip = $request->getServerParams()['REMOTE_ADDR'] ?? null;
        return is_string($ip) ? $ip : null;
    }
}
