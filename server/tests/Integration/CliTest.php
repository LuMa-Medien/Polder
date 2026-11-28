<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Cli\Application;
use Polder\Cli\Output;
use Polder\Tests\Http\HttpTestCase;

final class CliTest extends HttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        putenv('POLDER_LANG=de'); // diese Tests prüfen die deutschen CLI-Ausgaben
    }

    protected function tearDown(): void
    {
        putenv('POLDER_LANG');
        parent::tearDown();
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: string}
     */
    private function cli(array $argv): array
    {
        $mem = fopen('php://memory', 'w+');
        self::assertNotFalse($mem);
        $code = $this->c->get(Application::class)->run(array_merge(['polder'], $argv), new Output($mem, $mem));
        rewind($mem);
        return [$code, (string) stream_get_contents($mem)];
    }

    public function testSessionCommands(): void
    {
        $uid = $this->createUser('active', 'x@example.org');
        $t1 = $this->login($uid, 'Handy');
        $this->login($uid, 'Tablet');
        [$code, $out] = $this->cli(['session:list', "--user=$uid"]);
        self::assertSame(0, $code);
        self::assertStringContainsString('Handy', $out);
        self::assertStringContainsString('Tablet', $out);

        $id = (string) $this->db->value("SELECT id FROM sessions WHERE device_name = 'Tablet'");
        [$code] = $this->cli(['session:revoke', $id]);
        self::assertSame(0, $code);
        self::assertNotNull($this->db->value('SELECT revoked_at FROM sessions WHERE id = ?', [$id]));
        self::assertSame(200, $this->request('GET', '/me', null, [], $t1)->getStatusCode());

        [$code, $out] = $this->cli(['session:revoke', "--user=$uid"]);
        self::assertSame(0, $code);
        self::assertStringContainsString('1 Sitzung', $out);
        self::assertSame(401, $this->request('GET', '/me', null, [], $t1)->getStatusCode());
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'session_revoked_admin'"));
        self::assertSame(2, $this->cli(['session:revoke', 'keine-id'])[0]);
    }

    public function testStorageAndJobCommands(): void
    {
        $uid = $this->createUser();
        $token = $this->login($uid);
        $this->uploadViaApi($token, random_bytes(2000), 'a.jpg');
        $this->runJobs(['storage.store']);

        [$code, $out] = $this->cli(['storage:status']);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('erreichbar', $out);
        self::assertStringContainsString('verified', $out);
        self::assertStringContainsString('media', $out);

        [$code, $out] = $this->cli(['storage:verify', '--all']);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Geprüft: 1 Datei(en)', $out);

        $blob = (string) $this->db->value("SELECT id FROM blobs WHERE kind = 'original'");
        [$code] = $this->cli(['storage:verify', "--blob=$blob"]);
        self::assertSame(0, $code);

        $this->db->exec("UPDATE jobs SET state = 'failed', last_error = 'Testfehler', finished_at = now() WHERE type = 'media.extract'");
        [$code, $out] = $this->cli(['jobs:list', '--state=failed']);
        self::assertSame(0, $code);
        self::assertStringContainsString('Testfehler', $out);
        [$code, $out] = $this->cli(['jobs:retry', '--all-failed']);
        self::assertSame(0, $code, $out);
        self::assertSame('queued', $this->db->value("SELECT state FROM jobs WHERE type = 'media.extract'"));
        self::assertSame(0, (int) $this->db->value("SELECT attempts FROM jobs WHERE type = 'media.extract'"));

        [$code, $out] = $this->cli(['schedule:tick']);
        self::assertSame(0, $code);
        self::assertStringContainsString('monitor.check', $out);
    }

    public function testNotifySend(): void
    {
        [$code] = $this->cli(['notify:send', '--level=critical', '--title=Dienst fehlgeschlagen', '--body=Unit x', '--dedupe=unit-x']);
        self::assertSame(0, $code);
        self::assertSame([['level' => 'critical', 'title' => 'Dienst fehlgeschlagen', 'body' => 'Unit x', 'dedupe' => 'unit-x']], $this->notifier->sent);
        self::assertSame(2, $this->cli(['notify:send', '--level=laut', '--title=x'])[0]);
        self::assertSame(0, $this->cli(['notify:test'])[0]);
    }
}
