<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Files\FileContentStore;
use Polder\Files\FileService;
use Polder\Jobs\JobQueue;
use Polder\Storage\StorageBox;

final class FilesTrashTest extends FilesTestCase
{
    private int $uid;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->token = $this->login($this->uid);
    }

    public function testTrashFolderRestoreAndInheritance(): void
    {
        $dir = $this->mkdir($this->token, 'Projekt');
        $sub = $this->mkdir($this->token, 'Unterordner', $dir['id']);
        $a = $this->uploadFile($this->token, 'a', 'a.txt', $sub['id']);
        $b = $this->uploadFile($this->token, 'b', 'b.txt', $dir['id']);

        // b vorher einzeln gelöscht: bleibt ein eigener Eintrag
        $this->request('DELETE', '/files/nodes/' . $b['id'], null, [], $this->token);
        $res = $this->request('DELETE', '/files/nodes/' . $dir['id'], null, [], $this->token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $trashed = $this->json($res);
        self::assertNotNull($trashed['trashedAt']);
        $expected = (new \DateTimeImmutable($trashed['trashedAt']))->modify('+30 days')->format('Y-m-d\TH:i:s\Z');
        self::assertSame($expected, $trashed['purgeAt']);
        // Kinder erben trashed_at, nur die Wurzeln stehen im Papierkorb
        self::assertNotNull($this->getJson('/files/nodes/' . $a['id'], $this->token)['trashedAt']);
        self::assertSame([], $this->getJson('/files/folders/root/children', $this->token)['items']);
        $trash = $this->getJson('/files/trash', $this->token);
        self::assertSame(['Projekt', 'b.txt'], array_column($trash['items'], 'name'));
        self::assertSame(2, $trash['items'][0]['childCount']);
        // erneut löschen ändert nichts; Umbenennen im Papierkorb nicht möglich
        self::assertSame(200, $this->request('DELETE', '/files/nodes/' . $dir['id'], null, [], $this->token)->getStatusCode());
        $this->assertError($this->request('PATCH', '/files/nodes/' . $a['id'], ['name' => 'x'], [], $this->token), 409, 'conflict');
        // Inhalt eines gelöschten Ordners sieht der Eigentümer weiter, ohne Papierkorb-Filter
        self::assertSame(['Unterordner', 'b.txt'], $this->names($dir['id'], $this->token));
        // im Papierkorb: neuer Ordner gleichen Namens erlaubt
        $this->mkdir($this->token, 'Projekt');
        // Kinder einzeln nicht wiederherstellbar
        $this->assertError($this->request('POST', '/files/nodes/' . $a['id'] . '/restore', null, [], $this->token), 409, 'conflict');

        // Wiederherstellen mit Namenskonflikt: fail → 409, Standard → „Projekt (2)“
        $this->assertError($this->request('POST', '/files/nodes/' . $dir['id'] . '/restore', ['onConflict' => 'fail'], [], $this->token), 409, 'name_exists');
        $r = $this->json($this->request('POST', '/files/nodes/' . $dir['id'] . '/restore', null, [], $this->token));
        self::assertSame('Projekt (2)', $r['name']);
        self::assertNull($r['trashedAt']);
        self::assertNull($this->getJson('/files/nodes/' . $a['id'], $this->token)['trashedAt']);
        // b.txt war vorher einzeln gelöscht und bleibt im Papierkorb
        self::assertSame(['Unterordner'], $this->names($dir['id'], $this->token));
        self::assertSame(['b.txt'], array_column($this->getJson('/files/trash', $this->token)['items'], 'name'));
        $this->assertError($this->request('POST', '/files/nodes/' . $a['id'] . '/restore', null, [], $this->token), 409, 'conflict');

        // Elternordner selbst im Papierkorb → Wiederherstellen in die Wurzel
        $this->request('DELETE', '/files/nodes/' . $sub['id'], null, [], $this->token);
        $this->request('DELETE', '/files/nodes/' . $dir['id'], null, [], $this->token);
        $r = $this->json($this->request('POST', '/files/nodes/' . $sub['id'] . '/restore', null, [], $this->token));
        self::assertNull($r['parentId']);
        self::assertSame(['a.txt'], $this->names($sub['id'], $this->token));
        $usage = $this->getJson('/files/usage', $this->token);
        self::assertSame(['count' => 1, 'bytes' => 1], $usage['files']);
        self::assertSame(['count' => 1, 'bytes' => 1], $usage['trash']);
    }

    public function testPurgeAndEmptyTrashDeleteOnlyUnreferencedBlobs(): void
    {
        $shared = random_bytes(4000);
        $a = $this->uploadFile($this->token, $shared, 'a.bin');
        $b = $this->uploadFile($this->token, $shared, 'b.bin');
        $dir = $this->mkdir($this->token, 'Ordner');
        $c = $this->uploadFile($this->token, random_bytes(100), 'c.bin', $dir['id']);
        $this->runJobs(['storage.store']);
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file'"));

        // endgültig nur aus dem Papierkorb und nur Wurzeln
        $this->assertError($this->request('DELETE', '/files/trash/' . $a['id'], null, [], $this->token), 409, 'conflict');
        $this->request('DELETE', '/files/nodes/' . $a['id'], null, [], $this->token);
        self::assertSame(204, $this->request('DELETE', '/files/trash/' . $a['id'], null, [], $this->token)->getStatusCode());
        $this->assertError($this->request('GET', '/files/nodes/' . $a['id'], null, [], $this->token), 404, 'not_found');
        // b nutzt denselben Blob: bleibt
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM blobs WHERE state = 'deleting'"));
        self::assertSame($shared, (string) $this->download($b['id'], $this->token)->getBody());

        $this->request('DELETE', '/files/nodes/' . $b['id'], null, [], $this->token);
        $this->request('DELETE', '/files/nodes/' . $dir['id'], null, [], $this->token);
        $this->assertError($this->request('DELETE', '/files/trash/' . $c['id'], null, [], $this->token), 409, 'conflict');
        self::assertSame(204, $this->request('POST', '/files/trash/empty', null, [], $this->token)->getStatusCode());
        self::assertSame([], $this->getJson('/files/trash', $this->token)['items']);
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM file_nodes'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM file_contents'));
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM blobs WHERE state = 'deleting'"));
        self::assertSame(3, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'file_purged'"));
        $keys = array_column($this->db->all("SELECT storage_key FROM blobs WHERE kind = 'file'"), 'storage_key');
        $this->runJobs(['storage.delete']);
        self::assertSame(2, (int) $this->db->value("SELECT count(*) FROM blobs WHERE state = 'deleted'"));
        foreach ($keys as $key) {
            self::assertFileDoesNotExist($this->c->get(StorageBox::class)->pathFor((string) $key));
        }
        // dieselbe Datei erneut: neuer Blob statt des gelöschten
        $res = $this->request('POST', '/files/uploads', ['sha256' => hash('sha256', $shared), 'size' => 4000, 'name' => 'a.bin'], [], $this->token);
        self::assertSame(201, $res->getStatusCode());
    }

    public function testLargeTrashIsEmptiedInTheBackground(): void
    {
        for ($i = 0; $i < FileService::EMPTY_INLINE_MAX + 3; $i++) {
            $n = $this->mkdir($this->token, "d$i");
            $this->request('DELETE', '/files/nodes/' . $n['id'], null, [], $this->token);
        }
        $this->request('POST', '/files/trash/empty', null, [], $this->token);
        self::assertSame(3, (int) $this->db->value('SELECT count(*) FROM file_nodes'));
        self::assertSame(['files.trash_empty'], $this->runJobs(['files.trash_empty']));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM file_nodes'));
    }

    public function testRetentionAndVersionCleanup(): void
    {
        $old = $this->uploadFile($this->token, 'alt', 'alt.txt');
        $new = $this->uploadFile($this->token, 'neu', 'neu.txt');
        $this->request('DELETE', '/files/nodes/' . $old['id'], null, [], $this->token);
        $this->request('DELETE', '/files/nodes/' . $new['id'], null, [], $this->token);
        $this->db->exec("UPDATE file_nodes SET trashed_at = now() - interval '31 days' WHERE id = ?", [$old['id']]);

        // Versionen: 103 Fassungen (100 bleiben), eine alte Version (> 30 Tage)
        $v = $this->uploadFile($this->token, 'v0', 'versionen.txt');
        for ($i = 1; $i <= 102; $i++) {
            $this->uploadFile($this->token, "v$i", 'versionen.txt');
        }
        $aged = $this->uploadFile($this->token, 'wenig', 'wenig.txt');
        $this->uploadFile($this->token, 'wenig 2', 'wenig.txt');
        $this->db->exec("UPDATE file_versions SET created_at = now() - interval '40 days' WHERE id = ?", [$aged['versionId']]);
        // die aktuelle Version bleibt immer, auch wenn sie alt ist
        $this->db->exec("UPDATE file_versions SET created_at = now() - interval '400 days' WHERE node_id = ?", [$new['id']]);

        $this->c->get(JobQueue::class)->enqueue('maintenance', 'files.cleanup');
        self::assertSame(['files.cleanup'], $this->runJobs(['files.cleanup']));
        $this->assertError($this->request('GET', '/files/nodes/' . $old['id'], null, [], $this->token), 404, 'not_found');
        self::assertNotNull($this->getJson('/files/nodes/' . $new['id'], $this->token)['trashedAt']);
        self::assertSame(100, (int) $this->db->value('SELECT count(*) FROM file_versions WHERE node_id = ?', [$v['id']]));
        self::assertSame('v102', (string) $this->download($v['id'], $this->token)->getBody());
        $kept = $this->getJson('/files/nodes/' . $v['id'] . '/versions', $this->token)['versions'];
        self::assertSame(hash('sha256', 'v3'), $kept[99]['sha256']);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM file_versions WHERE node_id = ?', [$aged['id']]));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM file_versions WHERE node_id = ?', [$new['id']]));
        // Blobs der entfernten Versionen (v0, v1, v2, „wenig“, „alt“) werden gelöscht
        self::assertSame(5, (int) $this->db->value("SELECT count(*) FROM blobs WHERE kind = 'file' AND state = 'deleting'"));
        self::assertSame(0, (int) $this->db->value(
            "SELECT count(*) FROM file_contents c JOIN blobs b ON b.id = c.blob_id WHERE b.state = 'deleting'",
        ));
    }

    public function testBlobCollectionRespectsReferencesAndLocks(): void
    {
        $content = random_bytes(500);
        $a = $this->uploadFile($this->token, $content, 'a.bin');
        $blob = (string) $this->db->value("SELECT id FROM blobs WHERE kind = 'file'");
        $store = $this->c->get(FileContentStore::class);
        // referenziert → bleibt
        self::assertSame(0, $store->collect([$blob]));
        self::assertSame(0, $store->collectUnreferenced());
        // Version weg, Inhalt bleibt im Index → wird aufgeräumt
        $this->db->exec('UPDATE file_nodes SET current_version_id = NULL, kind = \'folder\' WHERE id = ?', [$a['id']]);
        $this->db->exec('DELETE FROM file_versions WHERE node_id = ?', [$a['id']]);
        self::assertSame(1, $store->collectUnreferenced());
        self::assertSame('deleting', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blob]));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM file_contents'));
        self::assertSame(0, $store->collect([$blob]));
        // Blob ohne Inhalt/Version (Abbruch): erst nach einer Stunde
        $this->uploadFile($this->token, 'neu', 'neu.bin');
        $orphan = (string) $this->db->value("SELECT blob_id FROM file_contents");
        $this->db->exec('DELETE FROM file_nodes WHERE name = ?', ['neu.bin']);
        $this->db->exec('DELETE FROM file_contents');
        self::assertSame(0, $store->collectUnreferenced());
        $this->db->exec("UPDATE blobs SET created_at = now() - interval '2 hours' WHERE id = ?", [$orphan]);
        self::assertSame(1, $store->collectUnreferenced());
        // Löschjob räumt auch einen inzwischen anders markierten, unreferenzierten Datei-Blob ab
        $this->db->exec("UPDATE blobs SET state = 'failed' WHERE id = ?", [$orphan]);
        $this->runJobs(['storage.delete']);
        self::assertSame('deleted', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$orphan]));
    }

    public function testCollectionWaitsForAParallelDedupeUpload(): void
    {
        $content = random_bytes(600);
        $a = $this->uploadFile($this->token, $content, 'a.bin');
        $blob = (string) $this->db->value("SELECT id FROM blobs WHERE kind = 'file'");
        $this->request('DELETE', '/files/nodes/' . $a['id'], null, [], $this->token);
        // Version entfernen, ohne aufzuräumen (wie mitten im endgültigen Löschen)
        $this->db->exec('DELETE FROM file_nodes WHERE id = ?', [$a['id']]);

        // Parallel ordnet ein Upload denselben Inhalt ein (hält die Sperre Eigentümer + SHA-256)
        $other = new \PDO(POLDER_TEST_ENV['DB_DSN'], POLDER_TEST_ENV['DB_USER'], POLDER_TEST_ENV['DB_PASSWORD'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $other->beginTransaction();
        $other->prepare('SELECT pg_advisory_xact_lock(hashtext(?), hashtext(?))')->execute(['polder-file:' . $this->uid, hash('sha256', $content)]);
        $this->db->pdo()->exec("SET lock_timeout = '300ms'");
        try {
            // collect() wartet und gibt auf (wird beim täglichen Lauf nachgeholt) – nichts gelöscht
            self::assertSame(0, $this->c->get(FileContentStore::class)->collect([$blob]));
        } finally {
            $this->db->pdo()->exec('RESET lock_timeout');
        }
        self::assertSame('spooled', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blob]));
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM file_contents'));
        $other->rollBack();
        $other = null;

        // Upload gewinnt das Rennen: Inhalt wieder referenziert → bleibt
        $res = $this->request('POST', '/files/uploads', ['sha256' => hash('sha256', $content), 'size' => 600, 'name' => 'b.bin'], [], $this->token);
        self::assertSame('exists', $this->json($res)['status']);
        self::assertSame(0, $this->c->get(FileContentStore::class)->collect([$blob]));
        self::assertSame('spooled', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$blob]));
    }

    public function testFailedBlobIsRepairedByTheSameContent(): void
    {
        $content = random_bytes(800);
        $a = $this->uploadFile($this->token, $content, 'a.bin');
        $this->runJobs(['storage.store']);
        $old = (string) $this->db->value("SELECT id FROM blobs WHERE kind = 'file'");
        $this->db->exec("UPDATE blobs SET state = 'failed' WHERE id = ?", [$old]);
        self::assertSame('failed', $this->getJson('/files/nodes/' . $a['id'], $this->token)['backupState']);
        // derselbe Inhalt kommt erneut: hochladen statt „exists“, danach neuer Blob für alle Versionen
        $res = $this->uploadFileRaw($this->token, $content, 'kopie.bin');
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $new = (string) $this->db->value('SELECT blob_id FROM file_contents');
        self::assertNotSame($old, $new);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM file_versions WHERE blob_id = ?', [$new]));
        self::assertSame('deleting', $this->db->value('SELECT state FROM blobs WHERE id = ?', [$old]));
        self::assertSame('pending', $this->getJson('/files/nodes/' . $a['id'], $this->token)['backupState']);
        $this->runJobs(['storage.store', 'storage.delete']);
        self::assertSame('verified', $this->getJson('/files/nodes/' . $a['id'], $this->token)['backupState']);
        self::assertSame($content, (string) $this->download($a['id'], $this->token)->getBody());
    }
}
