<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Http\Time;
use Polder\Playback\ProxyJobs;
use Polder\Upload\UploadService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Proxy-Jobs für Desktop-Geräte (docs/API.md „Vom PC erzeugte Abspielversionen“): nur mit dem Agent-Token eines
 * aktiven Geräts (andere Sitzungen → 404 wie /agent/*). Hochladen weiter über /uploads/{id} (PATCH/HEAD/complete).
 */
final class ProxyJobController
{
    public function __construct(private readonly ProxyJobs $jobs)
    {
    }

    /** GET /devices/self/proxy-jobs?limit=1 */
    public function list(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $device = $this->jobs->device($ctx->userId, $ctx->sessionId);
        $raw = $request->getQueryParams()['limit'] ?? '1';
        if (!is_string($raw) || !preg_match('/^\d{1,2}$/', $raw) || (int) $raw < 1 || (int) $raw > 10) {
            throw ApiException::badRequest('err.invalid_limit_parameter_1_10');
        }
        return Json::write($response, ['jobs' => $this->jobs->next($device, (int) $raw)]);
    }

    /** @param array<string, string> $args */
    public function heartbeat(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $device = $this->jobs->device($ctx->userId, $ctx->sessionId);
        return Json::write($response, $this->jobs->heartbeat($device, Input::uuidArg($args['id'] ?? null)));
    }

    /** @param array<string, string> $args */
    public function release(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $this->jobs->release($this->jobs->device($ctx->userId, $ctx->sessionId), Input::uuidArg($args['id'] ?? null));
        return Json::noContent($response);
    }

    /** @param array<string, string> $args */
    public function fail(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $device = $this->jobs->device($ctx->userId, $ctx->sessionId);
        $in = Input::json($request);
        $error = $in->string('error', true, ProxyJobs::MAX_ERROR_LENGTH);
        $in->validate();
        $this->jobs->fail($device, Input::uuidArg($args['id'] ?? null), (string) $error);
        return Json::noContent($response);
    }

    /** @param array<string, string> $args */
    public function upload(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        $device = $this->jobs->device($ctx->userId, $ctx->sessionId);
        $upload = $this->jobs->openUpload($device, $ctx->sessionId, Input::uuidArg($args['id'] ?? null), Input::json($request));
        return Json::write($response, [
            'uploadId' => (string) $upload['id'],
            'offset' => (int) $upload['received'],
            'chunkSize' => UploadService::CHUNK_SIZE,
            'expiresAt' => Time::iso($upload['expires_at']),
        ], 201);
    }
}
