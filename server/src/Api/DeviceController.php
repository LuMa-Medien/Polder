<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\DeviceAccess;
use Polder\Access\Limits;
use Polder\Access\Permissions;
use Polder\Access\Usage;
use Polder\Auth\AuthMiddleware;
use Polder\Auth\LoginService;
use Polder\Auth\SessionService;
use Polder\Backup\BackupRepos;
use Polder\Backup\BackupUnlocks;
use Polder\Backup\DevicePresenter;
use Polder\Backup\DeviceRepository;
use Polder\Backup\DeviceSettings;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Geräte: Agents (PCs/Server) und App-/Browser-Sitzungen in einer Liste, Einstellungen, Befehle, Läufe.
 * Fremde Geräte → 404.
 */
final class DeviceController
{
    public function __construct(
        private readonly Database $db,
        private readonly DeviceRepository $devices,
        private readonly BackupRepos $repos,
        private readonly SessionService $sessions,
        private readonly LoginService $login,
        private readonly BackupUnlocks $unlocks,
        private readonly DeviceAccess $access,
        private readonly Usage $usage,
    ) {
    }

    public function list(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        AuthMiddleware::access($request)->require(Permissions::DEVICES_VIEW);
        $now = time();
        $out = array_map(fn (array $d): array => DevicePresenter::agent($d, $now), $this->devices->listAgents($ctx->userId));
        foreach ($this->access->orgDevices(AuthMiddleware::access($request)) as $d) {
            $out[] = DevicePresenter::agent($d, $now);
        }
        foreach ($this->devices->listAppSessions($ctx->userId) as $s) {
            $out[] = DevicePresenter::app($s);
        }
        return Json::write($response, ['devices' => $out]);
    }

    /** @param array<string, string> $args */
    public function get(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        AuthMiddleware::access($request)->require(Permissions::DEVICES_VIEW);
        $agent = $this->access->find(AuthMiddleware::access($request), $id);
        if ($agent !== null) {
            return Json::write($response, DevicePresenter::agent($agent));
        }
        $app = $this->devices->findAppSession($ctx->userId, $id) ?? throw ApiException::notFound();
        return Json::write($response, DevicePresenter::app($app));
    }

    /**
     * Name und Einstellungen (vollständig) ändern. Mit einem Agent-Token nur das eigene Gerät und nur
     * settings.syncFolders (übrige Felder werden ignoriert). Mit einer Web-/App-Sitzung lassen sich Sync-Ordner nur
     * pausieren oder entfernen (DeviceSettings::SYNC_ONLY_ON_DEVICE); eine kürzere Aufbewahrung verlangt die
     * Freischaltung mit dem Backup-Passwort (X-Backup-Unlock, sonst 403 backup_locked).
     *
     * @param array<string, string> $args
     */
    public function patch(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $in = Input::json($request);
        $self = $this->devices->agentForSession($ctx->userId, $ctx->sessionId);
        if ($self !== null) {
            if ((string) $self['id'] !== $id) {
                throw ApiException::notFound();
            }
            $settings = $in->raw('settings');
            if (!is_array($settings) || !array_key_exists('syncFolders', $settings)) {
                throw ApiException::validation(['settings.syncFolders' => 'err.required']);
            }
            [$folders, $errors] = DeviceSettings::validateSyncFolders($settings['syncFolders']);
            if ($folders === null) {
                throw ApiException::validation($errors);
            }
            if ($folders !== [] && $self['kind'] === 'server') {
                // „polder-agent kind desktop“ allein genügt nicht: die Geräteart beim Server ändert nur erneutes Koppeln
                throw ApiException::validation(['settings.syncFolders' => DeviceSettings::NO_SYNC_ON_SERVERS
                    . ' (Gerät neu als PC koppeln: polder-agent pair --force --kind desktop)']);
            }
            $this->devices->updateSyncFolders($ctx->userId, $id, $folders);
        } else {
            $acc = AuthMiddleware::access($request);
            $device = $this->access->find($acc, $id, true) ?? throw ApiException::notFound();
            $owner = (int) $device['user_id'];
            $own = $owner === $ctx->userId;
            $acc->require(Permissions::DEVICES_VIEW);
            // Organisation des Geräts: nur der Eigentümer legt sie fest (Mitglied mit Rolle member, admin oder owner)
            $orgChange = false;
            $newOrg = null;
            if ($in->has('orgId')) {
                $raw = $in->raw('orgId');
                if ($raw !== null && !is_int($raw)) {
                    $in->addError('orgId', 'err.organization_number_or_null_expected');
                } elseif (!$own) {
                    throw new ApiException(403, 'permission_denied', 'err.only_the_device_owner_can_set_the_organization', ['permission' => 'org.manage']);
                } else {
                    $newOrg = $raw;
                    $orgChange = $newOrg !== ($device['org_id'] === null ? null : (int) $device['org_id']);
                    if ($orgChange && $newOrg !== null && !in_array($this->access->orgRole($ctx->userId, $newOrg), ['owner', 'admin', 'member'], true)) {
                        $in->addError('orgId', 'err.not_a_member_of_this_organization_or_viewer_only');
                    }
                }
            }
            $name = $in->string('name', false, 100);
            if ($in->has('name') && $name === null && $in->errors() === []) {
                $in->addError('name', 'err.must_not_be_empty');
            }
            if ($name !== null) {
                $name = trim($name);
                if ($name === '' || preg_match('/\p{Cc}/u', $name)) {
                    $in->addError('name', 'err.name_without_control_characters_expected');
                }
            }
            // Speichern der Einstellungen bestätigt sie für die Backups (backupConfirmedAt), außer mit
            // confirmBackup=false (Web: Zwischenstände, bestätigt wird mit „Sicherung aktivieren“)
            $confirm = $in->bool('confirmBackup') ?? true;
            $settings = null;
            if ($in->has('settings')) {
                $raw = $in->raw('settings');
                [$settings, $errors] = DeviceSettings::validate($raw);
                foreach ($errors as $k => $m) {
                    $in->addError($k, $m);
                }
                if (($settings['syncFolders'] ?? []) !== [] && $device['kind'] === 'server') {
                    $in->addError('settings.syncFolders', DeviceSettings::NO_SYNC_ON_SERVERS);
                }
                $stored = DeviceSettings::fromStored($device['settings'], (string) $device['kind']);
                if ($settings !== null) {
                    $syncError = DeviceSettings::syncFolderChangeError((array) $stored['syncFolders'], (array) ($settings['syncFolders'] ?? []));
                    if ($syncError !== null) {
                        $in->addError('settings.syncFolders', $syncError);
                    }
                }
                // excludePaths ist optional: ohne das Feld (ältere Clients) bleibt die Ordnerauswahl erhalten
                if ($settings !== null && is_array($raw) && !array_key_exists('excludePaths', $raw)) {
                    $settings['excludePaths'] = DeviceSettings::fromStored($device['settings'], (string) $device['kind'])['excludePaths'];
                }
                // proxyJobs ebenso (360°-Abspielversionen, kam später dazu)
                if ($settings !== null && is_array($raw) && !array_key_exists('proxyJobs', $raw)) {
                    $settings['proxyJobs'] = DeviceSettings::fromStored($device['settings'], (string) $device['kind'])['proxyJobs'];
                }
                // databases ebenso: ohne das Feld bleiben Auswahl und Regeln erhalten; das frühere databaseDumps
                // schaltet dann nur die Dumps ein oder aus
                if ($settings !== null && is_array($raw) && !array_key_exists('databases', $raw)) {
                    $databases = DeviceSettings::fromStored($device['settings'], (string) $device['kind'])['databases'];
                    if (is_bool($raw['databaseDumps'] ?? null)) {
                        $databases['enabled'] = $raw['databaseDumps'];
                    }
                    $settings['databases'] = $databases;
                }
            }
            $in->validate();
            if ($name !== null || $settings !== null) {
                $acc->require(Permissions::BACKUP_CONFIGURE);
            }
            if ($settings !== null) {
                // Längste Aufbewahrung: nur Neues wird blockiert – ist sie schon über dem Limit, darf sie nicht noch länger werden
                $storedRetention = (array) DeviceSettings::fromStored($device['settings'], (string) $device['kind'])['retention'];
                $newMax = max(array_map('intval', (array) $settings['retention']));
                if ($newMax > max(array_map('intval', $storedRetention))) {
                    Usage::checkValue($acc, Limits::RETENTION_DAYS, $newMax);
                }
            }
            if ($settings !== null && DeviceSettings::retentionShortened(
                (array) DeviceSettings::fromStored($device['settings'], (string) $device['kind'])['retention'],
                (array) $settings['retention'],
            )) {
                $acc->require(Permissions::BACKUP_DELETE_SNAPSHOTS);
                $this->unlocks->require($ctx->userId, $ctx->sessionId, $request->getHeaderLine(BackupUnlocks::HEADER));
                $this->login->audit($ctx->userId, $ctx->sessionId, 'device_retention_shortened', ['device' => $id], AuthController::ip($request));
            }
            $this->devices->updateSettings($owner, $id, $name, $settings, $confirm && $device['revoked_at'] === null);
            if ($orgChange) {
                $this->db->exec('UPDATE devices SET org_id = ?, updated_at = now() WHERE id = ?', [$newOrg, $id]);
                $this->login->audit($ctx->userId, $ctx->sessionId, 'device_org_changed', ['device' => $id, 'org' => $newOrg], AuthController::ip($request));
            }
            return Json::write($response, DevicePresenter::agent($this->devices->findAgent($owner, $id) ?? throw ApiException::notFound()));
        }
        return Json::write($response, DevicePresenter::agent($this->devices->findAgent($ctx->userId, $id) ?? throw ApiException::notFound()));
    }

    /**
     * Gerät entfernen: Agent-Token widerrufen (mit deleteBackups=true wird das Repository nach 7 Tagen gelöscht – nur mit
     * X-Backup-Unlock, sonst 403 backup_locked);
     * App-/Browser-Geräte: Sitzung widerrufen.
     *
     * @param array<string, string> $args
     */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $deleteBackups = match (Input::queryString($request, 'deleteBackups')) {
            null, 'false', '0' => false,
            'true', '1' => true,
            default => throw ApiException::badRequest('err.invalid_deletebackups_parameter'),
        };
        // Geräte sind „nur anhängen“: ein (evtl. kompromittiertes) Agent-Token darf weder Geräte entfernen noch
        // deren Backups zum Löschen vormerken – das geht nur im Web bzw. in der App.
        self::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $acc = AuthMiddleware::access($request);
        $agent = $this->access->find($acc, $id, true);
        if ($agent !== null) {
            $acc->require(Permissions::DEVICES_REMOVE);
            if ($deleteBackups) {
                $acc->require(Permissions::BACKUP_DELETE_SNAPSHOTS);
            }
            $owner = (int) $agent['user_id'];
            // Backups löschen nur nach Eingabe des Backup-Passworts (eine gestohlene Sitzung allein genügt nicht);
            // das Gerät nur entfernen (Token widerrufen) geht ohne – etwa sofort nach dem Verlust eines Laptops.
            if ($deleteBackups) {
                $this->unlocks->require($ctx->userId, $ctx->sessionId, $request->getHeaderLine(BackupUnlocks::HEADER));
            }
            $this->devices->revoke($owner, $id);
            if ($deleteBackups) {
                $this->repos->requestDelete($owner, $id);
            }
            $this->login->audit($ctx->userId, $ctx->sessionId, 'device_removed', ['device' => $id, 'deleteBackups' => $deleteBackups], AuthController::ip($request));
            return Json::noContent($response);
        }
        if ($this->devices->findAppSession($ctx->userId, $id) === null || !$this->sessions->revoke($ctx->userId, $id)) {
            throw ApiException::notFound();
        }
        return Json::noContent($response);
    }

    /**
     * Aktion nur mit einer App-/Browser-Sitzung: mit dem Token eines Agents → 403 forbidden.
     *
     * @throws ApiException
     */
    public static function denyAgent(DeviceRepository $devices, int $userId, string $sessionId): void
    {
        if ($devices->agentForSession($userId, $sessionId) !== null) {
            throw new ApiException(403, 'forbidden', 'err.not_allowed_with_an_agent_token_web_or_app_only');
        }
    }

    /** @param array<string, string> $args */
    public function command(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $in = Input::json($request);
        $type = $in->enum('type', ['backup_now', 'sync_now', 'cancel'], true);
        $in->validate();
        // Ein Agent-Token könnte sonst die Backups der anderen Geräte laufend abbrechen
        self::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $acc = AuthMiddleware::access($request);
        $device = $this->access->find($acc, $id, true);
        if ($device === null || $device['revoked_at'] !== null) {
            throw ApiException::notFound();
        }
        $acc->require(Permissions::BACKUP_CONFIGURE);
        $owner = (int) $device['user_id'];
        if ($type === 'backup_now') {
            // „Jetzt sichern“ gilt als Bestätigung der Einstellungen: danach laufen auch die geplanten Backups
            $this->devices->confirmBackup($owner, $id);
        }
        $commandId = $this->devices->addCommand($owner, $id, (string) $type);
        return Json::write($response, ['id' => $commandId, 'type' => $type], 202);
    }

    /**
     * Backup-Einstellungen bestätigen („Einstellungen passen – Sicherung aktivieren“): neue Server sichern erst danach
     * planmäßig. Nur mit App-/Browser-Sitzung (Agent-Token → 403), nur aktive eigene Agents (sonst 404); schon
     * bestätigte Geräte bleiben unverändert. Liefert das Gerät.
     *
     * @param array<string, string> $args
     */
    public function confirmBackup(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        self::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $acc = AuthMiddleware::access($request);
        $device = $this->access->find($acc, $id, true);
        if ($device === null || $device['revoked_at'] !== null) {
            throw ApiException::notFound();
        }
        $acc->require(Permissions::BACKUP_CONFIGURE);
        if ($this->devices->confirmBackup((int) $device['user_id'], $id)) {
            $this->login->audit($ctx->userId, $ctx->sessionId, 'device_backup_confirmed', ['device' => $id], AuthController::ip($request));
        }
        return Json::write($response, DevicePresenter::agent($this->devices->findAgent((int) $device['user_id'], $id) ?? throw ApiException::notFound()));
    }

    /** @param array<string, string> $args */
    public function runs(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $id = Input::uuidArg($args['id'] ?? null);
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::BACKUP_VIEW);
        $device = $this->access->find($acc, $id) ?? throw ApiException::notFound();
        $limit = Input::queryInt($request, 'limit', 50, 1, 200);
        $rows = $this->db->all(
            'SELECT r.* FROM backup_runs r JOIN devices d ON d.id = r.device_id
             WHERE d.user_id = ? AND r.device_id = ? ORDER BY r.started_at DESC LIMIT ?',
            [(int) $device['user_id'], $id, $limit],
        );
        return Json::write($response, ['runs' => array_map(self::run(...), $rows)]);
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    public static function run(array $r): array
    {
        $summary = is_string($r['summary']) ? json_decode($r['summary'], true) : $r['summary'];
        return [
            'id' => (string) $r['id'],
            'startedAt' => Time::iso($r['started_at']),
            'finishedAt' => Time::iso($r['finished_at']),
            'status' => (string) $r['status'],
            'snapshotId' => $r['snapshot_id'],
            'summary' => is_array($summary) ? $summary : null,
            'error' => $r['error'],
        ];
    }
}
