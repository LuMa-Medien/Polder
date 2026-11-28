<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Auth\AuthMiddleware;
use Polder\Http\Json;
use Polder\Media\CollectionRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** GET /albums, GET /people (Medienlisten je Album/Person: MediaController). */
final class CollectionController
{
    public function __construct(private readonly CollectionRepository $collections)
    {
    }

    public function albums(Request $request, Response $response): Response
    {
        return Json::write($response, ['albums' => $this->collections->albums(AuthMiddleware::context($request)->userId)]);
    }

    public function people(Request $request, Response $response): Response
    {
        return Json::write($response, ['people' => $this->collections->people(AuthMiddleware::context($request)->userId)]);
    }
}
