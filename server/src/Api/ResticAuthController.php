<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Backup\ResticAuth;
use Polder\Modules\Modules;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /internal/restic-auth – nur für nginx auth_request vor /restic/ (in nginx nicht öffentlich erreichbar).
 * nginx setzt X-Original-URI und X-Original-Method; ohne sie wird abgelehnt. Antwort ohne Body:
 * 204 + X-Polder-Restic-Port (Port des rest-servers der Box), sonst 401/403 ohne Details.
 */
final class ResticAuthController
{
    public function __construct(private readonly ResticAuth $auth, private readonly Modules $modules)
    {
    }

    public function check(Request $request, Response $response): Response
    {
        // Modul Backups abgeschaltet: kein Zugriff auf die Repositories (nginx braucht 401/403, kein JSON-Fehler)
        if (!$this->modules->isEnabled(Modules::BACKUP)) {
            return self::deny($response, 403);
        }
        $uri = $request->getHeaderLine('X-Original-URI');
        $method = $request->getHeaderLine('X-Original-Method');
        if ($uri === '' || $method === '') {
            return self::deny($response, 403);
        }
        [$result, $port] = $this->auth->check($request->getHeaderLine('Authorization'), $uri, $method);
        if ($result !== ResticAuth::ALLOW || $port === null) {
            return self::deny($response, $result === ResticAuth::UNAUTHORIZED ? 401 : 403);
        }
        return $response->withStatus(204)->withHeader('X-Polder-Restic-Port', (string) $port)->withHeader('Cache-Control', 'no-store');
    }

    private static function deny(Response $response, int $status): Response
    {
        return $response->withStatus($status)->withHeader('Cache-Control', 'no-store');
    }
}
