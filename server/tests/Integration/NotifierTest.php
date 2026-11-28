<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Notify\AdminNotifier;
use Polder\Tests\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Polder\Tests\Support\RecordingMailer;

final class NotifierTest extends TestCase
{
    /** @var list<array{request: RequestInterface}> */
    private array $history = [];
    private MockHandler $mock;
    private RecordingMailer $mailer;

    private function notifier(bool $fcm = true, bool $mail = true): AdminNotifier
    {
        $env = POLDER_TEST_ENV;
        if ($fcm) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            self::assertNotFalse($key);
            openssl_pkey_export($key, $pem);
            $file = POLDER_TEST_TMP . '/sa.json';
            file_put_contents($file, json_encode([
                'type' => 'service_account', 'client_email' => 'polder@test.iam.gserviceaccount.com',
                'private_key' => $pem, 'private_key_id' => 'k1', 'token_uri' => 'https://oauth2.googleapis.com/token',
            ]));
            $env['FCM_PROJECT_ID'] = 'polder-test';
            $env['FCM_SERVICE_ACCOUNT_FILE'] = $file;
        }
        if ($mail) {
            $env['MAIL_FROM'] = 'cloud@example.org';
            $env['SMTP_DSN'] = 'null://null';
        }
        $this->mock = new MockHandler();
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $this->mailer = new RecordingMailer();
        return new AdminNotifier(Config::fromArray($env), $this->c->get(Database::class), new NullLogger(),
            new Client(['handler' => $stack]), new ArrayAdapter(), $mail ? $this->mailer : null);
    }

    private function adminWithDevice(string $fcm): void
    {
        $uid = $this->createUser('active', 'admin@example.org', true);
        $this->db->exec("INSERT INTO sessions (user_id, token_hash, expires_at, fcm_token) VALUES (?, ?, now() + interval '1 day', ?)",
            [$uid, Database::bytes(random_bytes(32)), $fcm]);
    }

    public function testPushToAdminDevicesWithDedupeAndMailForCritical(): void
    {
        $this->adminWithDevice('fcm-ok');
        $this->adminWithDevice('fcm-gone');
        // Nicht-Admin und widerrufene Sitzung bekommen nichts
        $u = $this->createUser('active', 'user@example.org', false);
        $this->db->exec("INSERT INTO sessions (user_id, token_hash, expires_at, fcm_token) VALUES (?, ?, now() + interval '1 day', 'fcm-user')", [$u, Database::bytes(random_bytes(32))]);

        $n = $this->notifier();
        $this->mock->append(
            new Response(200, [], json_encode(['access_token' => 'ya29.test', 'expires_in' => 3600])),
            new Response(200, [], '{"name":"projects/polder-test/messages/1"}'),
            new Response(404, [], '{"error":{"status":"NOT_FOUND","details":[{"errorCode":"UNREGISTERED"}]}}'),
        );
        $r = $n->deliver('critical', 'Storage box unreachable', 'Seit 10 Minuten.', 'storage-down');
        self::assertSame(1, $r['push_sent']);
        self::assertSame(1, $r['push_failed']);
        self::assertTrue($r['mail_sent']);

        self::assertCount(3, $this->history);
        $tokenReq = $this->history[0]['request'];
        self::assertSame('https://oauth2.googleapis.com/token', (string) $tokenReq->getUri());
        parse_str((string) $tokenReq->getBody(), $form);
        self::assertSame('urn:ietf:params:oauth:grant-type:jwt-bearer', $form['grant_type']);
        self::assertSame(3, substr_count((string) $form['assertion'], '.') + 1);

        $push = $this->history[1]['request'];
        self::assertSame('https://fcm.googleapis.com/v1/projects/polder-test/messages:send', (string) $push->getUri());
        self::assertSame('Bearer ya29.test', $push->getHeaderLine('Authorization'));
        $msg = json_decode((string) $push->getBody(), true)['message'];
        self::assertSame(['title' => 'Storage box unreachable', 'body' => 'Seit 10 Minuten.'], $msg['notification']);
        self::assertSame(['type' => 'alert', 'level' => 'critical'], $msg['data']);
        self::assertSame('high', $msg['android']['priority']);
        self::assertSame('alerts', $msg['android']['notification']['channel_id']);

        // UNREGISTERED → Token entfernt
        self::assertNull($this->db->value("SELECT fcm_token FROM sessions WHERE fcm_token = 'fcm-gone'"));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM sessions WHERE fcm_token IS NULL'));
        self::assertCount(1, $this->mailer->mails);

        // Entprellung: gleicher Schlüssel innerhalb des Fensters → nichts
        $r = $n->deliver('critical', 'Storage box unreachable', 'immer noch', 'storage-down');
        self::assertTrue($r['suppressed']);
        self::assertCount(3, $this->history);
        self::assertCount(1, $this->mailer->mails);
        // nach Ablauf des Fensters wieder (Access-Token aus dem Cache)
        $this->db->exec("UPDATE system_state SET updated_at = now() - interval '2 hours' WHERE key = 'notify:storage-down'");
        $this->mock->append(new Response(200, [], '{}'));
        $r = $n->deliver('warning', 'Storage box unreachable', 'noch immer', 'storage-down');
        self::assertFalse($r['suppressed']);
        self::assertSame(1, $r['push_sent']);
        self::assertCount(4, $this->history);
        self::assertSame('normal', json_decode((string) $this->history[3]['request']->getBody(), true)['message']['android']['priority']);
        self::assertCount(1, $this->mailer->mails); // warning → keine Mail
    }

    public function testMissingConfigurationOnlyLogsAndNeverThrows(): void
    {
        $this->adminWithDevice('fcm-ok');
        $n = $this->notifier(false, false);
        $r = $n->deliver('critical', 'Test', 'Text');
        self::assertFalse($r['push_configured']);
        self::assertFalse($r['mail_configured']);
        self::assertCount(0, $this->history);

        // HTTP-Fehler beim Token: send() wirft nicht
        $n = $this->notifier(true, false);
        $this->mock->append(new Response(500, [], 'kaputt'));
        $n->send('info', 'Test', 'Text');
        self::assertCount(1, $this->history);
    }
}
