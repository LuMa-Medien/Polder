<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Auth\SessionService;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SessionController
{
    public function __construct(private readonly SessionService $sessions)
    {
    }

    public function list(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $out = array_map(fn (array $s): array => [
            'id' => (string) $s['id'],
            'deviceName' => $s['device_name'],
            'deviceModel' => $s['device_model'],
            'appVersion' => $s['app_version'],
            'createdAt' => Time::iso($s['created_at']),
            'lastUsedAt' => Time::iso($s['last_used_at']),
            'expiresAt' => Time::iso($s['expires_at']),
            'current' => (string) $s['id'] === $ctx->sessionId,
        ], $this->sessions->listActive($ctx->userId));
        return Json::write($response, ['sessions' => $out]);
    }

    /** @param array<string, string> $args */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        if (!$this->sessions->revoke($ctx->userId, Input::uuidArg($args['id'] ?? null))) {
            throw ApiException::notFound();
        }
        return Json::noContent($response);
    }

    public function fcmToken(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $in = Input::json($request);
        if (!$in->has('token')) {
            $in->addError('token', 'err.required');
        }
        $token = $in->string('token', false, 4096);
        $in->validate();
        $this->sessions->setFcmToken($ctx->userId, $ctx->sessionId, $token);
        return Json::noContent($response);
    }
}
