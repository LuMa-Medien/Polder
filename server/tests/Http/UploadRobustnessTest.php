<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Media\MediaDeleter;
use Polder\Storage\Spool;

/**
 * Review-Befunde 7 (Papierkorb-Duplikat/Sperre), 9 (Spool über PATCH) und Upload-Robustheit
 * (atomarer Abschluss, keine leere Datei, Verlängerung der Gültigkeit).
 */
final class UploadRobustnessTest extends HttpTestCase
{
    private int $uid;
    private string $token;
    /** @var list<\PDO> */
    private array $extra = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->token = $this->login($this->uid);
    }

    protected function tearDown(): void
    {
        foreach ($this->extra as $pdo) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
        $this->extra = [];
        $this->db->pdo()->exec('DROP TRIGGER IF EXISTS test_fail_complete ON uploads; DROP FUNCTION IF EXISTS test_fail_complete()');
        parent::tearDown();
    }

    /** @return array{0: string, 1: string} [uploadId, content] */
    private function openUpload(int $size = 5000): array
    {
        $content = random_bytes($size);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content),
            'source' => ['originalFilename' => 'IMG_1.jpg', 'relativePath' => 'DCIM/Camera/'],
            'meta' => ['mediaType' => 'image', 'mimeType' => 'image/jpeg', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        return [(string) $this->json($res)['uploadId'], $content];
    }

    private function patch(string $id, string $data, int $offset = 0): \Psr\Http\Message\ResponseInterface
    {
        return $this->request('PATCH', "/uploads/$id", $data, ['Upload-Offset' => (string) $offset, 'Content-Type' => 'application/offset+octet-stream'], $this->token);
    }

    // ---- Befund 7 -------------------------------------------------------------------------

    public function testPurgeTakesTheSameLockAsIngest(): void
    {
        $content = random_bytes(1000);
        $m = $this->uploadViaApi($this->token, $content, 'a.jpg');
        $this->request('DELETE', "/media/$m", null, [], $this->token);

        // Parallel läuft ein Upload derselben Datei (hält die Ingest-Sperre)
        $other = new \PDO(POLDER_TEST_ENV['DB_DSN'], POLDER_TEST_ENV['DB_USER'], POLDER_TEST_ENV['DB_PASSWORD'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->extra[] = $other;
        $other->beginTransaction();
        $other->prepare('SELECT pg_advisory_xact_lock(?::int, hashtext(?))')->execute([$this->uid % 2147483647, hash('sha256', $content)]);

        $this->db->pdo()->exec("SET lock_timeout = '300ms'");
        try {
            $this->c->get(MediaDeleter::class)->purge($this->uid, $m);
            self::fail('Endgültiges Löschen muss auf die Ingest-Sperre warten');
        } catch (\PDOException $e) {
            self::assertSame('55P03', $e->getCode()); // lock_not_available
        } finally {
            $this->db->pdo()->exec('RESET lock_timeout');
        }
        self::assertNotNull($this->db->value('SELECT id FROM media WHERE id = ?', [$m]));

        $other->rollBack();
        self::assertTrue($this->c->get(MediaDeleter::class)->purge($this->uid, $m));
    }

    public function testExistsAnswerForTrashedMediaCarriesTrashedAt(): void
    {
        $content = random_bytes(1000);
        $m = $this->uploadViaApi($this->token, $content, 'a.jpg');
        $this->request('DELETE', "/media/$m", null, [], $this->token);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content),
            'source' => ['originalFilename' => 'b.jpg'], 'meta' => ['mediaType' => 'image', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        $data = $this->json($res);
        self::assertSame('exists', $data['status']);
        self::assertNotNull($data['media']['trashedAt']);
        // /media/check bleibt unverändert
        self::assertSame(['existing' => [hash('sha256', $content) => $m]], $this->json($this->request('POST', '/media/check', ['sha256' => [hash('sha256', $content)]], [], $this->token)));
    }

    // ---- Befund 9 -------------------------------------------------------------------------

    public function testNewUploadCountsRemainingBytesOfOpenUploads(): void
    {
        // Ein anderer offener Upload hat noch riesige Restgröße angekündigt
        $other = $this->createUser('active', 'b@example.org');
        $this->db->exec(
            "INSERT INTO uploads (user_id, sha256, size, received, spool_path, metadata, expires_at)
             VALUES (?, ?, ?, 0, '/nicht/vorhanden', '{}'::jsonb, now() + interval '1 day')",
            [$other, \Polder\Db\Database::bytes(random_bytes(32)), 4_000_000_000_000_000],
        );
        $content = random_bytes(100);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => strlen($content),
            'source' => ['originalFilename' => 'a.jpg'], 'meta' => ['mediaType' => 'image', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        $this->assertError($res, 507, 'insufficient_storage');
    }

    public function testPatchIsRejectedWhenSpoolIsFull(): void
    {
        // Offener Upload (angelegt, als noch Platz war); inzwischen ist der Spool voll
        $this->c->set(Spool::class, new Spool(POLDER_TEST_TMP . '/spool', 100, 100));
        $content = random_bytes(5000);
        $id = \Polder\Crypto\Uuid::v4();
        $part = POLDER_TEST_TMP . "/spool/uploads/$id.part";
        file_put_contents($part, '');
        $this->db->exec(
            "INSERT INTO uploads (id, user_id, sha256, size, spool_path, metadata, expires_at)
             VALUES (?, ?, ?, ?, ?, '{}'::jsonb, now() + interval '7 days')",
            [$id, $this->uid, \Polder\Db\Database::bytes(hash('sha256', $content, true)), strlen($content), $part],
        );
        $res = $this->patch($id, $content);
        $this->assertError($res, 507, 'insufficient_storage');
        self::assertSame(0, (int) $this->db->value('SELECT received FROM uploads WHERE id = ?', [$id]));
        self::assertSame(0, filesize($part));
    }

    // ---- Upload-Robustheit ---------------------------------------------------------------

    public function testPatchExtendsExpiry(): void
    {
        [$id, $content] = $this->openUpload();
        $this->db->exec("UPDATE uploads SET expires_at = now() + interval '1 hour' WHERE id = ?", [$id]);
        self::assertSame(204, $this->patch($id, substr($content, 0, 100))->getStatusCode());
        self::assertTrue((bool) $this->db->value("SELECT expires_at > now() + interval '6 days' FROM uploads WHERE id = ?", [$id]));
    }

    public function testCompleteIsAtomicAndCanBeRetriedAfterAFailure(): void
    {
        [$id, $content] = $this->openUpload();
        self::assertSame(204, $this->patch($id, $content)->getStatusCode());
        $part = (string) $this->db->value('SELECT spool_path FROM uploads WHERE id = ?', [$id]);

        // Fehler beim Markieren als „complete“ (z. B. Absturz/DB-Fehler nach dem Anlegen des Mediums)
        $this->db->pdo()->exec("CREATE FUNCTION test_fail_complete() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN IF NEW.state = 'complete' THEN RAISE EXCEPTION 'simulierter Absturz'; END IF; RETURN NEW; END \$\$;
            CREATE TRIGGER test_fail_complete BEFORE UPDATE ON uploads FOR EACH ROW EXECUTE FUNCTION test_fail_complete();");
        $this->assertError($this->request('POST', "/uploads/$id/complete", null, [], $this->token), 500, 'internal');

        // Alles oder nichts: kein Medium, Upload offen, Datei vollständig erhalten
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media'));
        self::assertSame('open', $this->db->value('SELECT state FROM uploads WHERE id = ?', [$id]));
        self::assertSame(strlen($content), filesize($part));
        self::assertSame([], glob(POLDER_TEST_TMP . '/spool/objects/*') ?: []);

        // Erneut abschließen – ohne neuen Upload
        $this->db->pdo()->exec('DROP TRIGGER test_fail_complete ON uploads; DROP FUNCTION test_fail_complete()');
        $res = $this->request('POST', "/uploads/$id/complete", null, [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM media'));
        self::assertSame('complete', $this->db->value('SELECT state FROM uploads WHERE id = ?', [$id]));
        self::assertFileDoesNotExist($part);
        $this->runJobs(['storage.store']);
        self::assertSame('verified', $this->db->value("SELECT state FROM blobs WHERE kind = 'original'"));
    }

    public function testMissingUploadFileIsNeverRecreatedEmpty(): void
    {
        [$id, $content] = $this->openUpload();
        self::assertSame(204, $this->patch($id, substr($content, 0, 1000))->getStatusCode());
        $part = (string) $this->db->value('SELECT spool_path FROM uploads WHERE id = ?', [$id]);
        unlink($part);

        $this->assertError($this->patch($id, substr($content, 1000), 1000), 404, 'not_found');
        self::assertFileDoesNotExist($part);
        self::assertSame('aborted', $this->db->value('SELECT state FROM uploads WHERE id = ?', [$id]));
    }
}
