<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Storage\StorageBox;
use Polder\Storage\StorageScrubHandler;

/**
 * Review-Befunde 4 (Sicherungsstatus im Feed) und 8 (Feed überspringt nichts bei parallelen Transaktionen).
 */
final class SyncConsistencyTest extends HttpTestCase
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
        parent::tearDown();
    }

    private function connection(): \PDO
    {
        $pdo = new \PDO(POLDER_TEST_ENV['DB_DSN'], POLDER_TEST_ENV['DB_USER'], POLDER_TEST_ENV['DB_PASSWORD'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->extra[] = $pdo;
        return $pdo;
    }

    /** @return array<string, mixed> */
    private function feed(string $cursor): array
    {
        return $this->json($this->request('GET', '/sync/changes?cursor=' . rawurlencode($cursor), null, [], $this->token));
    }

    public function testBackupStateChangesAppearInFeed(): void
    {
        $m = $this->uploadViaApi($this->token, random_bytes(2000), 'a.jpg');
        $this->runJobs(['media.extract']);
        $cursor = $this->feed('')['cursor'];
        self::assertSame([], $this->feed($cursor)['media']);

        // Speichern + Prüfen → „verified“ muss als Änderung des Mediums ankommen
        $this->runJobs(['storage.store']);
        $feed = $this->feed($cursor);
        self::assertSame([$m], array_column($feed['media'], 'id'));
        self::assertSame('verified', self::backupState($feed, $m));

        // Scrubbing findet einen Defekt → „failed“ (backupState fällt zurück) ebenfalls im Feed
        $cursor = $feed['cursor'];
        $key = (string) $this->db->value('SELECT b.storage_key FROM blobs b JOIN media m ON m.original_blob_id = b.id WHERE m.id = ?', [$m]);
        $path = $this->c->get(StorageBox::class)->pathFor($key);
        $data = (string) file_get_contents($path);
        $data[strlen($data) - 3] = chr(ord($data[strlen($data) - 3]) ^ 0xFF);
        file_put_contents($path, $data);
        $this->db->exec('UPDATE blobs SET last_scrubbed_at = NULL');
        $this->c->get(StorageScrubHandler::class)->handle([]);
        $feed = $this->feed($cursor);
        self::assertSame([$m], array_column($feed['media'], 'id'));
        self::assertSame('failed', self::backupState($feed, $m));
    }

    /** @param array<string, mixed> $feed */
    private static function backupState(array $feed, string $mediaId): ?string
    {
        foreach ((array) $feed['media'] as $m) {
            if (is_array($m) && ($m['id'] ?? null) === $mediaId) {
                return is_string($m['backupState'] ?? null) ? $m['backupState'] : null;
            }
        }
        return null;
    }

    public function testFeedSkipsNothingWhenTransactionsCommitOutOfOrder(): void
    {
        $a = $this->uploadViaApi($this->token, random_bytes(300), 'a.jpg');
        $b = $this->uploadViaApi($this->token, random_bytes(301), 'b.jpg');
        $c = $this->uploadViaApi($this->token, random_bytes(302), 'c.jpg');
        $cursor = $this->feed('')['cursor'];
        $seen = [];

        // Fall 1: ältere Transaktion (kleinere txid) schreibt ihren Eintrag NACH einer jüngeren,
        // die noch offen ist, und committet zuerst.
        $connA = $this->connection();
        $connB = $this->connection();
        $connA->beginTransaction();
        $connA->query('SELECT pg_current_xact_id()'); // txid früh vergeben (wie Ingest: erst blobs, dann media)
        $connB->beginTransaction();
        $connB->prepare('UPDATE media SET is_favorite = true WHERE id = ?')->execute([$b]); // kleinere seq, offen
        $connA->prepare('UPDATE media SET is_favorite = true WHERE id = ?')->execute([$a]); // größere seq
        $connA->commit();

        $feed = $this->feed($cursor);
        foreach ($feed['media'] as $m) {
            $seen[$m['id']] = $m['isFavorite'];
        }
        $cursor = $feed['cursor'];
        $connB->commit();

        // Fall 2: offene Transaktion mit kleiner seq, danach committet eine jüngere mit größerer seq
        $connC = $this->connection();
        $connC->beginTransaction();
        $connC->prepare('UPDATE media SET is_favorite = true WHERE id = ?')->execute([$c]);
        $this->request('PATCH', "/media/$a", ['description' => 'neu'], [], $this->token);
        $feed = $this->feed($cursor);
        foreach ($feed['media'] as $m) {
            $seen[$m['id']] = $m['isFavorite'];
        }
        $cursor = $feed['cursor'];
        $connC->commit();

        for ($i = 0; $i < 3; $i++) {
            $feed = $this->feed($cursor);
            foreach ($feed['media'] as $m) {
                $seen[$m['id']] = $m['isFavorite'];
            }
            $cursor = $feed['cursor'];
        }
        self::assertTrue($seen[$a] ?? false, 'Änderung an a fehlt');
        self::assertTrue($seen[$b] ?? false, 'Änderung an b wurde übersprungen');
        self::assertTrue($seen[$c] ?? false, 'Änderung an c wurde übersprungen');
    }

    public function testStateCursorAndLegacyCursor(): void
    {
        $a = $this->uploadViaApi($this->token, random_bytes(300), 'a.jpg');
        $state = $this->json($this->request('GET', '/sync/state', null, [], $this->token));
        self::assertMatchesRegularExpression('/^\d+-0$/', $state['cursor']);
        self::assertSame([], $this->feed($state['cursor'])['media']);
        $this->request('PATCH', "/media/$a", ['isFavorite' => true], [], $this->token);
        self::assertSame([$a], array_column($this->feed($state['cursor'])['media'], 'id'));

        // alter, rein numerischer Cursor (seq) wird weiter verstanden
        $maxSeq = (int) $this->db->value('SELECT max(seq) FROM changes');
        self::assertSame([], $this->feed((string) $maxSeq)['media']);
        self::assertSame([$a], array_column($this->feed((string) ($maxSeq - 1))['media'], 'id'));
        $this->assertError($this->request('GET', '/sync/changes?cursor=abc', null, [], $this->token), 400, 'bad_request');
    }
}
