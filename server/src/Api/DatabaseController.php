<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\Permissions;
use Polder\Auth\AuthMiddleware;
use Polder\Auth\LoginService;
use Polder\Backup\AgentMiddleware;
use Polder\Backup\BackupUnlocks;
use Polder\Backup\DatabaseSettings;
use Polder\Backup\DbCredentials;
use Polder\Backup\DbInventory;
use Polder\Backup\DeviceRepository;
use Polder\Backup\DeviceSettings;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Datenbank-Dumps (docs/API.md „Datenbanken“): Bestand vom Agent, Anzeige und Auswahl im Web, manuelle
 * Zugangsdaten, Liste der Dumps. Der Agent darf nur seinen Bestand melden (PUT /agent/databases); alle
 * Endpunkte unter /devices/{id}/… nur mit App-/Browser-Sitzung (Agent-Token → 403), fremde Geräte → 404.
 */
final class DatabaseController
{
    public function __construct(
        private readonly DeviceRepository $devices,
        private readonly DbInventory $inventory,
        private readonly DbCredentials $credentials,
        private readonly BackupUnlocks $unlocks,
        private readonly LoginService $login,
    ) {
    }

    /** PUT /agent/databases DbInventory → 204 */
    public function report(Request $request, Response $response): Response
    {
        $device = AgentMiddleware::device($request);
        [$inventory, $errors] = DbInventory::validate(self::body($request));
        if ($inventory === null) {
            throw ApiException::validation($errors);
        }
        $this->inventory->store((string) $device['id'], $inventory);
        return Json::noContent($response);
    }

    /**
     * GET /devices/{id}/databases → { inventory, settings, lastContentDump, credentials }
     *
     * @param array<string, string> $args
     */
    public function get(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        AuthMiddleware::access($request)->require(Permissions::BACKUP_VIEW);
        $id = Input::uuidArg($args['id'] ?? null);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $device = $this->devices->findAgent($ctx->userId, $id) ?? throw ApiException::notFound();
        return Json::write($response, [
            'inventory' => $this->inventory->load($id),
            'settings' => DeviceSettings::fromStored($device['settings'], (string) $device['kind'])['databases'],
            'lastContentDump' => $this->inventory->lastContentDump($id),
            // ohne Passwörter: nur, für welche Instanzen Zugangsdaten hinterlegt sind
            'credentials' => $this->credentials->listInstances($id),
        ]);
    }

    /**
     * POST /devices/{id}/databases/scan → 202 { id, type: "db_scan" } (Gerät offline → 409 device_offline)
     *
     * @param array<string, string> $args
     */
    public function scan(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        AuthMiddleware::access($request)->require(Permissions::BACKUP_CONFIGURE);
        $id = Input::uuidArg($args['id'] ?? null);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        if ($this->activeAgent($ctx->userId, $id)['online'] !== true) {
            throw new ApiException(409, 'device_offline', 'err.device_is_not_online');
        }
        $commandId = $this->devices->addCommand($ctx->userId, $id, 'db_scan');
        return Json::write($response, ['id' => $commandId, 'type' => 'db_scan'], 202);
    }

    /**
     * PUT /devices/{id}/databases/credentials { instance, user, password } → 204 (danach Befehl db_scan)
     *
     * @param array<string, string> $args
     */
    public function putCredentials(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        AuthMiddleware::access($request)->require(Permissions::BACKUP_CONFIGURE);
        $id = Input::uuidArg($args['id'] ?? null);
        $in = Input::json($request);
        $instance = $in->raw('instance');
        if (!DatabaseSettings::validInstanceId($instance)) {
            $in->addError('instance', 'err.instance_id_expected');
        }
        $user = $this->text($in, 'user', DbCredentials::validateUser(...));
        $password = $this->text($in, 'password', DbCredentials::validatePassword(...));
        $in->validate();
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $this->activeAgent($ctx->userId, $id);
        $this->credentials->put($id, (string) $instance, (string) $user, (string) $password);
        $this->devices->addCommand($ctx->userId, $id, 'db_scan');
        $this->login->audit($ctx->userId, $ctx->sessionId, 'device_db_credentials_set', ['device' => $id, 'instance' => $instance], AuthController::ip($request));
        return Json::noContent($response);
    }

    /**
     * DELETE /devices/{id}/databases/credentials?instance=… → 204
     *
     * @param array<string, string> $args
     */
    public function deleteCredentials(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        AuthMiddleware::access($request)->require(Permissions::BACKUP_CONFIGURE);
        $id = Input::uuidArg($args['id'] ?? null);
        $instance = Input::queryString($request, 'instance');
        if (!DatabaseSettings::validInstanceId($instance)) {
            throw ApiException::validation(['instance' => 'err.instance_id_expected']);
        }
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $this->devices->findAgent($ctx->userId, $id) ?? throw ApiException::notFound();
        if ($this->credentials->delete($id, (string) $instance)) {
            $this->login->audit($ctx->userId, $ctx->sessionId, 'device_db_credentials_deleted', ['device' => $id, 'instance' => $instance], AuthController::ip($request));
        }
        return Json::noContent($response);
    }

    /**
     * GET /devices/{id}/database-dumps (X-Backup-Unlock) → { dumps: [ { instance, database, kind, snapshotId, time, bytes, path } ] }
     *
     * @param array<string, string> $args
     */
    public function dumps(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        AuthMiddleware::access($request)->require(Permissions::BACKUP_RESTORE);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $this->unlocks->require($ctx->userId, $ctx->sessionId, $request->getHeaderLine(BackupUnlocks::HEADER));
        $device = $this->devices->findAgent($ctx->userId, Input::uuidArg($args['id'] ?? null)) ?? throw ApiException::notFound();
        $dumps = $device['repo_id'] === null ? [] : $this->inventory->dumps($ctx->userId, (string) $device['repo_id']);
        return Json::write($response, ['dumps' => $dumps]);
    }

    /** @param callable(string): ?string $check */
    private function text(Input $in, string $key, callable $check): ?string
    {
        $v = $in->raw($key);
        if (!is_string($v)) {
            $in->addError($key, $v === null ? 'err.required' : 'err.text_expected');
            return null;
        }
        $error = $check($v);
        if ($error !== null) {
            $in->addError($key, $error);
            return null;
        }
        return $v;
    }

    /**
     * Eigenes, nicht entferntes Agent-Gerät (sonst 404).
     *
     * @return array<string, mixed>
     */
    private function activeAgent(int $userId, string $deviceId): array
    {
        $device = $this->devices->findAgent($userId, $deviceId);
        if ($device === null || $device['revoked_at'] !== null) {
            throw ApiException::notFound();
        }
        return $device;
    }

    /** JSON-Body bis 16 MB (der Bestand kann viele Tabellen enthalten); 413 darüber, 400 bei ungültigem JSON. */
    private static function body(Request $request): mixed
    {
        $body = $request->getBody();
        $raw = '';
        while (!$body->eof()) {
            $raw .= $body->read(1048576);
            if (strlen($raw) > DbInventory::MAX_BODY_BYTES) {
                throw ApiException::payloadTooLarge();
            }
        }
        try {
            return json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ApiException::badRequest('err.invalid_json');
        }
    }
}
