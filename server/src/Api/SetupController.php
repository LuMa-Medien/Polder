<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\I18n\Translator;
use Polder\Auth\LoginService;
use Polder\Auth\Passwords;
use Polder\Auth\UserPresenter;
use Polder\Config\Config;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Polder\Modules\Modules;
use Polder\Setup\InstanceSettings;
use Polder\Setup\SetupService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Öffentliche Endpunkte ohne Anmeldung: Anmeldewege und Instanzname (GET /auth/config) sowie die
 * Einrichtung (GET /setup, POST /setup/verify, POST /setup). docs/API.md „Einrichtung und Anmeldewege“.
 */
final class SetupController
{
    private const UUID_RE = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    public function __construct(
        private readonly SetupService $setup,
        private readonly InstanceSettings $settings,
        private readonly LoginService $login,
        private readonly Config $config,
        private readonly Modules $modules,
        private readonly \Polder\Auth\Ldap\LdapAuthenticator $ldap,
    ) {
    }

    /**
     * Was Clients nach Eingabe der Server-Adresse wissen müssen. Nur öffentliche Werte (dieselben, die ohnehin in
     * einer App bzw. im Browser landen), nie Geheimnisse.
     */
    public function config(Request $request, Response $response): Response
    {
        $get = fn (string $k): string => trim((string) $this->config->get($k, ''));
        $fcm = null;
        if ($get('FCM_ANDROID_APP_ID') !== '' && $get('FCM_ANDROID_API_KEY') !== '' && $get('FCM_PROJECT_ID') !== '' && $get('FCM_SENDER_ID') !== '') {
            $fcm = ['projectId' => $get('FCM_PROJECT_ID'), 'applicationId' => $get('FCM_ANDROID_APP_ID'),
                'apiKey' => $get('FCM_ANDROID_API_KEY'), 'senderId' => $get('FCM_SENDER_ID')];
        }
        $mode = $this->login->registrationMode();
        return Json::write($response, [
            'instanceName' => $this->settings->instanceName(),
            // Standardsprache der Instanz (en|de); Clients nehmen vor der Anmeldung die Browser-/Systemsprache und fallen darauf zurück
            'locale' => \Polder\I18n\Translator::defaultLocale(),
            'setupRequired' => $this->setup->required(),
            'login' => [
                'password' => true,
                'google' => $get('GOOGLE_WEB_CLIENT_ID') === '' ? null : ['webClientId' => $get('GOOGLE_WEB_CLIENT_ID')],
                'registration' => $mode,
                // LDAP: die Anmeldeseite fragt dann nach „E-Mail oder Benutzername“
                'ldap' => $this->ldap->enabled(),
            ],
            'push' => ['fcm' => $fcm],
            // aktive Module (backup, dashboard, photos, drive): Apps blenden abgeschaltete Bereiche aus
            'modules' => $this->modules->enabled(),
        ])->withHeader('Cache-Control', 'no-store');
    }

    /** 200 solange die Einrichtung offen ist, danach 404. Verrät keine Konten (die erst nach gültigem Key). */
    public function status(Request $request, Response $response): Response
    {
        if (!$this->setup->required()) {
            throw ApiException::notFound();
        }
        return Json::write($response, [
            'required' => true,
            'keyConfigured' => $this->setup->keyConfigured(),
            'passwordMinLength' => Passwords::MIN_LENGTH,
        ])->withHeader('Cache-Control', 'no-store');
    }

    /** Key prüfen (zählt als Versuch) und den nächsten Schritt liefern: Modus, Administratoren, Grundeinstellungen. */
    public function verify(Request $request, Response $response): Response
    {
        if (!$this->setup->required()) {
            throw new ApiException(409, 'setup_completed', 'err.setup_has_already_been_completed');
        }
        $in = Input::json($request);
        $key = $in->string('setupKey', true, 100);
        $in->validate();
        $this->setup->checkKey((string) $key, AuthController::ip($request));
        return Json::write($response, $this->setup->overview())->withHeader('Cache-Control', 'no-store');
    }

    public function complete(Request $request, Response $response): Response
    {
        if (!$this->setup->required()) {
            throw new ApiException(409, 'setup_completed', 'err.setup_has_already_been_completed');
        }
        $in = Input::json($request);
        $key = $in->string('setupKey', true, 100);
        $adopt = $this->setup->mode() === 'adopt';
        $account = ['password' => ''];
        $password = $in->raw('password');
        if (!is_string($password)) {
            $in->addError('password', 'err.required');
        } else {
            $account['password'] = $password;
        }
        if ($adopt) {
            $adminId = $in->int('adminId', true, 1);
            if ($adminId !== null) {
                $account['adminId'] = $adminId;
            }
            // Ein neues Passwort (Administrator bisher ohne Passwort) muss die Regeln erfüllen; geprüft in complete()
        } else {
            $name = $in->string('name', true, 100);
            $email = $in->string('email', true, 254);
            if ($email !== null && filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
                $in->addError('email', 'err.valid_email_address_expected');
            }
            if ($name !== null && (trim($name) === '' || preg_match('/\p{Cc}/u', $name) === 1)) {
                $in->addError('name', 'err.not_empty_no_control_chars');
            }
            if (is_string($password) && ($p = Passwords::problem($password)) !== null) {
                $in->addError('password', $p);
            }
            $account['name'] = trim((string) $name);
            $account['email'] = trim((string) $email);
        }
        $instanceName = $in->string('instanceName', false, InstanceSettings::NAME_MAX);
        if ($instanceName !== null && (trim($instanceName) === '' || preg_match('/\p{Cc}/u', $instanceName) === 1)) {
            $in->addError('instanceName', 'err.not_empty_no_control_chars');
        }
        $publicUrl = $in->string('publicUrl', false, 300);
        if ($publicUrl !== null) {
            $p = parse_url(trim($publicUrl));
            if (!is_array($p) || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['query'])) {
                $in->addError('publicUrl', 'err.https_address_expected');
            }
        }
        $registration = $in->enum('registrationMode', ['approval', 'open', 'closed']);
        // Sprache der Einrichtung (en|de): wird Standardsprache der Instanz (DEFAULT_LOCALE)
        $locale = $in->enum('locale', \Polder\I18n\Translator::LOCALES);
        $modules = null;
        if ($in->has('modules') && $in->raw('modules') !== null) {
            $m = $in->raw('modules');
            if (!is_array($m) || !array_is_list($m) || array_filter($m, 'is_string') !== $m) {
                $in->addError('modules', 'err.list_of_modules_expected');
            } else {
                $chosen = Modules::parse(implode(',', $m));
                if ($chosen === [] || count($chosen) !== count(array_unique(array_map('strtolower', $m)))) {
                    $in->addError('modules', Translator::m('err.at_least_one_known_module', ['modules' => implode(', ', Modules::ids())]));
                } else {
                    $modules = implode(',', $chosen);
                }
            }
        }
        $deviceName = $in->string('deviceName', false, 200);
        $installationId = $in->string('installationId', false, 36, self::UUID_RE);
        $in->validate();

        if ($adopt && isset($account['adminId'])) {
            // Passwortregeln nur, wenn der Administrator noch keins hat (neues Passwort)
            foreach ($this->setup->overview()['admins'] as $a) {
                if ($a['id'] === $account['adminId'] && !$a['hasPassword'] && ($p = Passwords::problem($account['password'])) !== null) {
                    throw new ApiException(422, 'validation_failed', 'err.invalid_input', ['fields' => ['password' => $p]]);
                }
            }
        }
        $result = $this->setup->complete(
            (string) $key,
            $account,
            [
                'instanceName' => trim($instanceName ?? '') !== '' ? trim((string) $instanceName) : $this->settings->instanceName(),
                'publicUrl' => $publicUrl === null ? null : rtrim(trim($publicUrl), '/'),
                'registrationMode' => $registration,
                'modules' => $modules,
            ],
            $deviceName,
            AuthController::ip($request),
            $installationId !== null ? strtolower($installationId) : null,
        );
        if ($locale !== null) {
            $this->settings->set('DEFAULT_LOCALE', $locale, (int) $result['user']['id']);
        }
        return Json::write($response, [
            'token' => $result['token'],
            'expiresAt' => Time::iso($result['expires_at']),
            'user' => UserPresenter::present($result['user']),
        ], 201);
    }
}
