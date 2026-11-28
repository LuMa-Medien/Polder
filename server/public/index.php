<?php

declare(strict_types=1);

/*
 * Polder – Front-Controller der API (Basis /api/v1). nginx leitet alle API-Anfragen hierher.
 * Lokal: php -S 127.0.0.1:8089 -t public
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Polder\App\Kernel;
use Polder\Http\AppFactory;
use Polder\Http\StreamingEmitter;
use Psr\Log\LoggerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Stream;

ini_set('display_errors', '0');
// Downloads können lange laufen (große Videos); Uploads werden stückweise geschickt
set_time_limit(0);
ignore_user_abort(false);

$container = Kernel::container();
$app = AppFactory::create($container);

$request = ServerRequestFactory::createFromGlobals();
// Body direkt aus php://input streamen (ohne zusätzliche Zwischenkopie)
$input = fopen('php://input', 'rb');
if ($input !== false) {
    $request = $request->withBody(new Stream($input));
}

$response = $app->handle($request);
try {
    (new StreamingEmitter())->emit($response, $request->getMethod() !== 'HEAD');
} catch (\Throwable $e) {
    // Kopfzeilen sind schon gesendet (z. B. Box mitten im Download weggefallen): nur protokollieren
    $container->get(LoggerInterface::class)->error('Fehler beim Senden der Antwort', [
        'path' => $request->getUri()->getPath(),
        'exception' => get_class($e),
        'error' => $e->getMessage(),
    ]);
}
