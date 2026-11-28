<?php

declare(strict_types=1);

namespace Polder\Http;

use Polder\I18n\Translator;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Polder\Storage\StorageUnavailableException;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;

/**
 * Äußerste Middleware: übersetzt alle Fehler in JSON mit den Codes aus docs/API.md.
 * Logs enthalten Pfad, Methode und Nutzer-ID – keine Tokens, keine Query-Strings.
 */
final class ErrorMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly ResponseFactoryInterface $responses,
        private readonly LoggerInterface $log,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        Translator::resetRequest();
        Translator::setAccept($request->getHeaderLine('Accept-Language'));
        try {
            return $handler->handle($request);
        } catch (ApiException $e) {
            if ($e->status >= 500) {
                $this->log->warning('API-Fehler', $this->context($request) + ['code' => $e->errorCode]);
            }
            $response = Json::error($this->responses->createResponse(), $e->status, $e->errorCode, $e->getMessage(), $e->extra);
            foreach ($e->headers as $k => $v) {
                $response = $response->withHeader($k, $v);
            }
            return $response;
        } catch (HttpNotFoundException) {
            return Json::error($this->responses->createResponse(), 404, 'not_found', 'err.not_found');
        } catch (HttpMethodNotAllowedException $e) {
            return Json::error($this->responses->createResponse(), 405, 'method_not_allowed', 'err.method_not_allowed')
                ->withHeader('Allow', implode(', ', $e->getAllowedMethods()));
        } catch (StorageUnavailableException) {
            return Json::error($this->responses->createResponse(), 503, 'storage_unavailable', 'err.storage_currently_unreachable')
                ->withHeader('Retry-After', '30');
        } catch (\Throwable $e) {
            $this->log->error('Unerwarteter Fehler', $this->context($request) + [
                'exception' => get_class($e),
                // DB-Meldungen können Inhalte (z. B. Schlüsselwerte) enthalten → nur SQLSTATE
                'error' => $e instanceof \PDOException ? 'SQLSTATE ' . $e->getCode() : $e->getMessage(),
                'at' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);
            return Json::error($this->responses->createResponse(), 500, 'internal', 'err.server_error');
        }
    }

    /** @return array<string, mixed> */
    private function context(ServerRequestInterface $request): array
    {
        $auth = $request->getAttribute('auth');
        return [
            'method' => $request->getMethod(),
            'path' => $request->getUri()->getPath(),
            'user' => $auth instanceof \Polder\Auth\AuthContext ? $auth->userId : null,
        ];
    }
}
