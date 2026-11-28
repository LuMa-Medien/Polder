<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Media\CursorInvalidException;
use Polder\Media\SourceRules;
use Polder\Media\SyncService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SyncController
{
    public function __construct(private readonly SyncService $sync, private readonly SourceRules $rules)
    {
    }

    public function state(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        return Json::write($response, [
            'cursor' => $this->sync->currentCursor($ctx->userId),
            'sourceRulesVersion' => $this->rules->version(),
        ]);
    }

    public function changes(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        $cursor = Input::queryString($request, 'cursor') ?? '';
        if (!SyncService::isValidCursor($cursor)) {
            throw ApiException::badRequest('err.invalid_cursor');
        }
        $limit = Input::queryInt($request, 'limit', 500, 1, 1000);
        try {
            return Json::write($response, $this->sync->changes($ctx->userId, $cursor, $limit));
        } catch (CursorInvalidException $e) {
            // App: Cursor verwerfen und Erstsynchronisierung (sync/state → /media …)
            throw new ApiException(409, 'cursor_invalid', $e->getMessage());
        }
    }
}
