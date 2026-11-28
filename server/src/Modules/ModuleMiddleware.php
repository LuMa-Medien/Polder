<?php

declare(strict_types=1);

namespace Polder\Modules;

use Polder\Http\AppFactory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Sperrt die API-Routen abgeschalteter Module: 404 module_disabled (docs/API.md „Module“). Anmeldung, Konto,
 * Verwaltung, Speicher und Clients sind nie gesperrt – ein Administrator kann ein Modul also jederzeit wieder
 * einschalten. Die Zuordnung Pfad → Modul steht in Modules::modulesForPath.
 */
final class ModuleMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Modules $modules)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if (str_starts_with($path, AppFactory::BASE_PATH . '/')) {
            $path = substr($path, strlen(AppFactory::BASE_PATH));
        }
        $need = Modules::modulesForPath($path);
        if ($need !== null) {
            $this->modules->require(...$need);
        }
        return $handler->handle($request);
    }
}
