<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\Permissions;
use Polder\Auth\AuthMiddleware;
use Polder\Backup\AgentMiddleware;
use Polder\Backup\DeviceBrowse;
use Polder\Backup\DeviceRepository;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Ordnerauswahl für Geräte-Backups (docs/API.md „Ordnerauswahl“): Web fragt an und pollt, der Agent antwortet.
 * Nur eigene, nicht entfernte Agent-Geräte (sonst 404); Anfragen nur mit einer App-/Browser-Sitzung.
 */
final class BrowseController
{
    public function __construct(
        private readonly DeviceRepository $devices,
        private readonly DeviceBrowse $browse,
    ) {
    }

    /**
     * POST /devices/{id}/browse { "path": "" } → 202 { requestId, state }
     *
     * @param array<string, string> $args
     */
    public function start(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        AuthMiddleware::access($request)->require(Permissions::BACKUP_CONFIGURE);
        $id = Input::uuidArg($args['id'] ?? null);
        $in = Input::json($request);
        $path = '';
        if ($in->has('path') && $in->raw('path') !== null) {
            $raw = $in->raw('path');
            if (!is_string($raw) || !DeviceBrowse::isValidPath($raw)) {
                $in->addError('path', 'err.empty_roots_or_absolute_path_expected');
            } else {
                $path = $raw;
            }
        }
        $in->validate();
        // Ein Agent-Token darf nicht in den Ordnern anderer Geräte blättern
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $device = $this->activeAgent($ctx->userId, $id);
        if ($device['online'] !== true) {
            throw new ApiException(409, 'device_offline', 'err.device_is_not_online');
        }
        $requestId = $this->browse->create($ctx->userId, $id, $path);
        return Json::write($response, ['requestId' => $requestId, 'state' => 'pending'], 202);
    }

    /**
     * GET /devices/{id}/browse/{requestId} → { state, path, entries, truncated, error }
     *
     * @param array<string, string> $args
     */
    public function result(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        AuthMiddleware::access($request)->require(Permissions::BACKUP_CONFIGURE);
        $id = Input::uuidArg($args['id'] ?? null);
        $requestId = Input::uuidArg($args['requestId'] ?? null);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $this->activeAgent($ctx->userId, $id);
        $row = $this->browse->find($ctx->userId, $id, $requestId) ?? throw ApiException::notFound();
        return Json::write($response, DeviceBrowse::present($row));
    }

    /**
     * POST /agent/browse/{id} { entries, truncated?, error } → 204 (nur das Gerät, dem die Anfrage gehört)
     *
     * @param array<string, string> $args
     */
    public function answer(Request $request, Response $response, array $args): Response
    {
        $device = AgentMiddleware::device($request);
        $requestId = Input::uuidArg($args['id'] ?? null);
        $in = Input::json($request);
        $error = $in->string('error', false, DeviceBrowse::MAX_ERROR_LENGTH);
        $truncated = $in->bool('truncated') ?? false;
        [$entries, $cut, $errors] = DeviceBrowse::validateEntries($in->has('entries') ? $in->raw('entries') : []);
        foreach ($errors as $k => $m) {
            $in->addError($k, $m);
        }
        $in->validate();
        if ($error !== null && trim($error) === '') {
            $error = null;
        }
        if (!$this->browse->answer((string) $device['id'], $requestId, $entries, $truncated || $cut, $error)) {
            throw ApiException::notFound();
        }
        return Json::noContent($response);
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
}
