<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Auth\AuthMiddleware;
use Polder\Http\ApiException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * /agent/*: nur mit der Sitzung eines (nicht widerrufenen) Agents. Läuft nach AuthMiddleware und hängt
 * die Gerätezeile als Attribut „agentDevice“ an. Andere Sitzungen (App, Browser) → 404.
 */
final class AgentMiddleware implements MiddlewareInterface
{
    public const ATTRIBUTE = 'agentDevice';

    public function __construct(private readonly DeviceRepository $devices)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $ctx = AuthMiddleware::context($request);
        $device = $this->devices->agentForSession($ctx->userId, $ctx->sessionId);
        if ($device === null) {
            throw ApiException::notFound();
        }
        return $handler->handle($request->withAttribute(self::ATTRIBUTE, $device));
    }

    /** @return array<string, mixed> */
    public static function device(ServerRequestInterface $request): array
    {
        $d = $request->getAttribute(self::ATTRIBUTE);
        if (!is_array($d)) {
            throw ApiException::notFound();
        }
        return $d;
    }
}
