<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Cli\Application;
use Polder\Cli\Output;
use Polder\Storage\RecoveryScanner;
use Polder\Tests\Http\HttpTestCase;
use Polder\Tests\Http\MediaFlowTest;

final class RecoveryTest extends HttpTestCase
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

    public function testLibraryIsRecoveredFromStorageBoxWithoutDatabase(): void
    {
        // Box-Verzeichnis ist je Testlauf gemeinsam: Reste anderer Tests entfernen
        exec('rm -rf ' . escapeshellarg(POLDER_TEST_TMP . '/box/polder/data') . '/*');
        $uid = $this->createUser('active', 'anna@example.org');
        $sub = (string) $this->db->value('SELECT google_sub FROM users WHERE id = ?', [$uid]);
        $token = $this->login($uid);
        $c1 = random_bytes(3000);
        $c2 = random_bytes(4000);
        $m1 = $this->uploadViaApi($token, $c1, 'IMG_1.jpg', ['takenAt' => '2023-08-01T10:00:00Z', 'takenAtOffsetMin' => 120, 'latitude' => 47.5, 'longitude' => 9.7]);
        $m2 = $this->uploadViaApi($token, $c2, 'VID_2.mp4', ['mediaType' => 'video', 'mimeType' => 'video/mp4', 'takenAt' => '2023-08-02T10:00:00Z']);
        $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $c1), 'size' => strlen($c1),
            'source' => ['originalFilename' => 'IMG-WA0001.jpg', 'relativePath' => 'WhatsApp/Media/'],
        ], [], $token);
        $thumb = MediaFlowTest::webp(40, 30);
        $this->request('PUT', "/media/$m1/previews/thumb", $thumb, ['Content-Type' => 'image/webp'], $token);
        $this->runJobs(['packs.build']);
        $this->runJobs(['storage.store']);
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM blobs WHERE state <> 'verified'"));

        // Probelauf ändert nichts
        $dry = $this->c->get(RecoveryScanner::class)->scan(true);
        self::assertSame(['files' => 3, 'originals' => 0, 'originals_existing' => 2, 'packs_existing' => 1], array_intersect_key($dry, ['files' => 1, 'originals' => 1, 'originals_existing' => 1, 'packs_existing' => 1]));

        // Datenbank verloren
        $this->db->pdo()->exec("DO \$\$ DECLARE r record; BEGIN
            FOR r IN SELECT tablename FROM pg_tables WHERE schemaname = 'public'
                AND tablename NOT IN ('schema_migrations', 'source_rules') LOOP
                EXECUTE 'TRUNCATE TABLE ' || quote_ident(r.tablename) || ' RESTART IDENTITY CASCADE';
            END LOOP; END \$\$;");

        $dry = $this->c->get(RecoveryScanner::class)->scan(true);
        self::assertSame(2, $dry['originals']);
        self::assertSame(1, $dry['users_created']);
        self::assertSame(1, $dry['packs']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM media'));

        $mem = fopen('php://memory', 'w+');
        self::assertNotFalse($mem);
        $code = $this->c->get(Application::class)->run(['polder', 'recover:scan'], new Output($mem, $mem));
        self::assertSame(0, $code);
        rewind($mem);
        self::assertStringContainsString('Originale wiederhergestellt: 2', (string) stream_get_contents($mem));

        $user = $this->db->one('SELECT * FROM users');
        self::assertSame($sub, $user['google_sub']);
        self::assertSame('blocked', $user['status']);
        self::assertSame('anna@example.org', $user['email']);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM media'));
        self::assertSame(3, (int) $this->db->value("SELECT count(*) FROM blobs WHERE state = 'verified'"));
        $m = $this->db->one("SELECT *, encode(sha256, 'hex') AS h FROM media WHERE id = ?", [$m1]);
        self::assertSame(hash('sha256', $c1), $m['h']);
        self::assertSame(120, $m['taken_at_offset_min']);
        self::assertEqualsWithDelta(47.5, (float) $m['latitude'], 0.0001);
        self::assertSame('jpg', $m['file_ext']);
        $sources = $this->db->all('SELECT original_filename, is_primary FROM media_sources WHERE media_id = ? ORDER BY is_primary DESC, original_filename', [$m1]);
        self::assertSame([['original_filename' => 'IMG_1.jpg', 'is_primary' => true], ['original_filename' => 'IMG-WA0001.jpg', 'is_primary' => false]], $sources);
        self::assertSame('video', $this->db->value('SELECT media_type FROM media WHERE id = ?', [$m2]));
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM preview_packs WHERE state = 'active'"));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM previews'));

        // Freischalten und alles wieder abrufbar
        $this->db->exec("UPDATE users SET status = 'active'");
        $token = $this->login((int) $user['id']);
        self::assertSame($c1, (string) $this->request('GET', "/media/$m1/original", null, [], $token)->getBody());
        self::assertSame($thumb, (string) $this->request('GET', "/media/$m1/previews/thumb", null, [], $token)->getBody());
        self::assertSame($c2, (string) $this->request('GET', "/media/$m2/original", null, [], $token)->getBody());
        $list = $this->json($this->request('GET', '/media', null, [], $token));
        self::assertCount(2, $list['items']);
        self::assertSame('verified', $list['items'][0]['backupState']);

        // zweiter Lauf: alles schon vorhanden
        $again = $this->c->get(RecoveryScanner::class)->scan(false);
        self::assertSame(0, $again['originals']);
        self::assertSame(2, $again['originals_existing']);
        self::assertSame(1, $again['packs_existing']);
        self::assertSame([], $again['errors']);
    }
}
