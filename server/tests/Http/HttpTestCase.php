<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Auth\SessionService;
use Polder\Http\AppFactory;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Polder\Jobs\RetryLater;
use Polder\Notify\Notifier;
use Polder\Storage\Spool;
use Polder\Tests\Support\RecordingNotifier;
use Polder\Tests\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;

/**
 * HTTP-Tests direkt gegen die Slim-App (Anfragen im Speicher, kein Server).
 */
abstract class HttpTestCase extends TestCase
{
    /** @var App<ContainerInterface>|null */
    private ?App $app = null;
    protected RecordingNotifier $notifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->notifier = new RecordingNotifier();
        $this->c->set(Notifier::class, $this->notifier);
        // Testrechner haben oft wenig freien Platz in Prozent: Spool-Schutz hier abschalten
        $this->c->set(Spool::class, new Spool(POLDER_TEST_TMP . '/spool', 0, 0));
        if (getenv('POLDER_TEST_LOG') === false) {
            $this->c->set(LoggerInterface::class, new NullLogger());
        }
    }

    /** @return App<ContainerInterface> */
    protected function app(): App
    {
        return $this->app ??= AppFactory::create($this->c);
    }

    /**
     * @param array<mixed>|string|null $body Array → JSON
     * @param array<string, string> $headers
     */
    protected function request(string $method, string $path, array|string|null $body = null, array $headers = [], ?string $token = null): ResponseInterface
    {
        $uri = AppFactory::BASE_PATH . $path;
        $req = (new ServerRequestFactory())->createServerRequest($method, $uri, ['REMOTE_ADDR' => '127.0.0.1']);
        $query = parse_url($uri, PHP_URL_QUERY);
        if (is_string($query)) {
            parse_str($query, $q);
            $req = $req->withQueryParams($q);
        }
        if (is_array($body)) {
            $body = json_encode($body, JSON_THROW_ON_ERROR);
            $headers += ['Content-Type' => 'application/json'];
        }
        if ($body !== null) {
            $req = $req->withBody((new StreamFactory())->createStream($body))->withHeader('Content-Length', (string) strlen($body));
        }
        foreach ($headers as $k => $v) {
            $req = $req->withHeader($k, $v);
        }
        if ($token !== null) {
            $req = $req->withHeader('Authorization', 'Bearer ' . $token);
        }
        return $this->app()->handle($req);
    }

    /** @return array<string, mixed> */
    protected function json(ResponseInterface $res): array
    {
        $data = json_decode((string) $res->getBody(), true);
        self::assertIsArray($data, 'JSON erwartet: ' . $res->getBody());
        return $data;
    }

    protected function assertError(ResponseInterface $res, int $status, string $code): void
    {
        self::assertSame($status, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame($code, $this->json($res)['error']['code'] ?? null);
    }

    protected function login(int $userId, string $device = 'Testgerät'): string
    {
        return $this->c->get(SessionService::class)->create($userId, $device, 'Model', '1.0')['token'];
    }

    /**
     * Lädt eine Datei vollständig über die API hoch und liefert die Medien-ID.
     *
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $source
     */
    protected function uploadViaApi(string $token, string $content, string $filename = 'IMG_1.jpg', array $meta = [], array $source = []): string
    {
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content),
            'size' => strlen($content),
            'source' => $source + ['originalFilename' => $filename, 'relativePath' => 'DCIM/Camera/', 'bucketDisplayName' => 'Camera'],
            'meta' => $meta + ['mediaType' => 'image', 'mimeType' => 'image/jpeg', 'takenAt' => '2024-05-01T08:00:00Z', 'takenAtOffsetMin' => 120],
        ], [], $token);
        $data = $this->json($res);
        if (($data['status'] ?? null) === 'exists') {
            return (string) $data['media']['id'];
        }
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $id = (string) $data['uploadId'];
        $res = $this->request('PATCH', "/uploads/$id", $content, ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream'], $token);
        self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
        $res = $this->request('POST', "/uploads/$id/complete", null, [], $token);
        self::assertContains($res->getStatusCode(), [200, 201], (string) $res->getBody());
        return (string) $this->json($res)['media']['id'];
    }

    /**
     * Führt wartende Jobs synchron aus (Verzögerungen werden ignoriert).
     *
     * @param list<string>|null $types nur diese Jobtypen
     * @return list<string> ausgeführte Jobtypen
     */
    protected function runJobs(?array $types = null, int $max = 200): array
    {
        /** @var array<string, class-string<JobHandler>> $handlers */
        $handlers = require dirname(__DIR__, 2) . '/config/jobs.php';
        $done = [];
        $queue = $this->c->get(JobQueue::class);
        $postponed = [0];
        for ($n = 0; $n < $max; $n++) {
            $params = [];
            $filter = ' AND NOT (id = ANY(\'{' . implode(',', $postponed) . '}\'::bigint[]))';
            if ($types !== null) {
                $filter .= ' AND type = ANY(?::text[])';
                $params[] = '{' . implode(',', $types) . '}';
            }
            $this->db->exec("UPDATE jobs SET run_after = now() WHERE state = 'queued'" . $filter, $params);
            $candidate = $this->db->one("SELECT id FROM jobs WHERE state = 'queued'" . $filter . ' ORDER BY priority, id LIMIT 1', $params);
            if ($candidate === null) {
                break;
            }
            $job = $this->db->one(
                "UPDATE jobs SET state = 'running', attempts = attempts + 1, locked_by = 'test', locked_at = now()
                 WHERE id = ? RETURNING id, type, payload",
                [$candidate['id']],
            );
            self::assertNotNull($job);
            $job['id'] = (int) $job['id'];
            $job['payload'] = json_decode((string) $job['payload'], true) ?: [];
            /** @var JobHandler $handler */
            $handler = $this->c->get($handlers[$job['type']]);
            try {
                $handler->handle($job['payload']);
                $queue->complete($job['id']);
            } catch (RetryLater $e) {
                $queue->postpone($job['id'], 3600, $e->getMessage());
                $postponed[] = $job['id'];
                $done[] = $job['type'] . ':retry';
                continue;
            }
            $done[] = $job['type'];
        }
        return $done;
    }
}
