<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\Limits;
use Polder\Access\Permissions;
use Polder\Access\Usage;
use Polder\Auth\AuthMiddleware;
use Polder\Auth\LoginService;
use Polder\Auth\UserPresenter;
use Polder\Backup\BackupRepos;
use Polder\Backup\BackupSecrets;
use Polder\Backup\BackupUnlocks;
use Polder\Backup\DevicePresenter;
use Polder\Backup\DeviceRepository;
use Polder\Backup\PairingService;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** Kopplung eines Agents per Code (docs/API.md „Kopplung“). pair und poll sind ohne Anmeldung (Rate-Limit in nginx). */
final class PairingController
{
    private const UUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    public function __construct(
        private readonly PairingService $pairing,
        private readonly DeviceRepository $devices,
        private readonly BackupRepos $repos,
        private readonly LoginService $login,
        private readonly BackupSecrets $secrets,
        private readonly BackupUnlocks $unlocks,
        private readonly Usage $usage,
    ) {
    }

    public function start(Request $request, Response $response): Response
    {
        $in = Input::json($request);
        $name = $in->string('name', true, 100);
        if ($name !== null && (trim($name) === '' || preg_match('/\p{Cc}/u', $name))) {
            $in->addError('name', 'err.name_without_control_characters_expected');
        }
        $platform = $in->enum('platform', ['windows', 'macos', 'linux'], true);
        $kind = $in->enum('kind', ['desktop', 'server'], true);
        $hostname = $in->string('hostname', false, 255);
        $osVersion = $in->string('osVersion', false, 200);
        $agentVersion = $in->string('agentVersion', false, 50);
        $installationId = $in->string('installationId', false, 36, self::UUID);
        $in->validate();
        $p = $this->pairing->start([
            'name' => trim((string) $name),
            'platform' => (string) $platform,
            'kind' => (string) $kind,
            'hostname' => $hostname,
            'os_version' => $osVersion,
            'agent_version' => $agentVersion,
            'installation_id' => $installationId === null ? null : strtolower($installationId),
        ]);
        return Json::write($response, [
            'pairingId' => $p['id'],
            'code' => $p['code'],
            'pollToken' => $p['poll_token'],
            'expiresAt' => Time::iso($p['expires_at']),
            'url' => $this->repos->publicUrl() . '/#/devices/pair?code=' . $p['code'],
        ], 201);
    }

    public function poll(Request $request, Response $response): Response
    {
        $in = Input::json($request);
        $id = $in->string('pairingId', true, 36, self::UUID);
        $token = $in->string('pollToken', true, 200);
        $in->validate();
        $r = $this->pairing->poll(strtolower((string) $id), (string) $token);
        if ($r['state'] === 'expired') {
            return Json::write($response, ['state' => 'expired'], 410);
        }
        if ($r['state'] === 'pending') {
            return Json::write($response, ['state' => 'pending']);
        }
        return Json::write($response, [
            'state' => 'approved',
            'token' => $r['token'] ?? '',
            'deviceId' => $r['device_id'] ?? '',
            'user' => UserPresenter::present($r['user'] ?? throw new \RuntimeException('Kopplung ohne Nutzer')),
        ]);
    }

    /** @param array<string, string> $args */
    public function info(Request $request, Response $response, array $args): Response
    {
        AuthMiddleware::context($request);
        $p = $this->pairing->pending((string) ($args['code'] ?? '')) ?? throw ApiException::notFound('err.code_unknown_or_expired');
        return Json::write($response, [
            'name' => $p['name'],
            'platform' => $p['platform'],
            'kind' => $p['kind'],
            'hostname' => $p['hostname'],
            'expiresAt' => Time::iso($p['expires_at']),
        ]);
    }

    public function approve(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        // Ein Agent-Token koppelt keine weiteren Geräte (und übernimmt keine fremden Repositories)
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $in = Input::json($request);
        $code = $in->string('code', true, 20);
        $replaces = $in->string('replacesDeviceId', false, 36, self::UUID);
        $in->validate();
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::DEVICES_PAIR);
        // Limits: Server und PCs getrennt; ein ersetztes oder weiterverwendetes Gerät zählt nicht zusätzlich
        $kind = $this->pairing->newDeviceKind($ctx->userId, (string) $code, $replaces === null ? null : strtolower($replaces));
        if ($kind !== null) {
            $this->usage->check($acc, $kind === 'server' ? Limits::BACKUP_SERVERS : Limits::BACKUP_DESKTOPS);
        }
        // Ein gekoppeltes Gerät bekommt das Backup-Passwort (/agent/config) und darf die Backups der PCs des Kontos
        // lesen. Ist das Passwort festgelegt, verlangt das Koppeln deshalb die Freischaltung (X-Backup-Unlock) –
        // eine gestohlene Sitzung allein kann kein eigenes Gerät koppeln und so an Passwort und Backups kommen.
        if ($this->secrets->status($ctx->userId)['set']) {
            $this->unlocks->require($ctx->userId, $ctx->sessionId, $request->getHeaderLine(BackupUnlocks::HEADER));
        }
        $deviceId = $this->pairing->approve($ctx->userId, (string) $code, $replaces === null ? null : strtolower($replaces));
        $this->login->audit($ctx->userId, $ctx->sessionId, 'device_paired', ['device' => $deviceId, 'replaces' => $replaces], AuthController::ip($request));
        return Json::write($response, DevicePresenter::agent($this->devices->findAgent($ctx->userId, $deviceId) ?? throw ApiException::notFound()));
    }
}
