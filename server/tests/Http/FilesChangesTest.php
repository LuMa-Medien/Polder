<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

final class FilesChangesTest extends FilesTestCase
{
    private string $ownerToken;
    private string $memberToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ownerToken = $this->login($this->createUser('active', 'owner@example.org'));
        $this->memberToken = $this->login($this->createUser('active', 'member@example.org'));
    }

    /**
     * Feed ab $cursor vollständig lesen (seitenweise).
     *
     * @phpstan-impure
     * @return array{cursor: string, nodes: array<string, array<string, mixed>>, deleted: list<string>}
     */
    private function feed(string $token, string $cursor): array
    {
        $nodes = [];
        $deleted = [];
        do {
            $page = $this->getJson('/files/changes?limit=3&cursor=' . $cursor, $token);
            foreach ($page['nodes'] as $n) {
                $nodes[$n['id']] = $n;
                $deleted = array_values(array_diff($deleted, [$n['id']]));
            }
            foreach ($page['deleted'] as $id) {
                unset($nodes[$id]);
                $deleted[] = $id;
            }
            $cursor = $page['cursor'];
        } while ($page['hasMore']);
        return ['cursor' => $cursor, 'nodes' => $nodes, 'deleted' => array_values(array_unique($deleted))];
    }

    public function testFeedForOwnerAndMember(): void
    {
        $start = $this->getJson('/files/changes', $this->ownerToken);
        self::assertSame([], $start['nodes']);
        self::assertSame([], $start['deleted']);
        self::assertFalse($start['hasMore']);
        $ownerCursor = $start['cursor'];
        $memberCursor = $this->getJson('/files/changes', $this->memberToken)['cursor'];

        $shared = $this->mkdir($this->ownerToken, 'Geteilt');
        $sub = $this->mkdir($this->ownerToken, 'Sub', $shared['id']);
        $file = $this->uploadFile($this->ownerToken, 'eins', 'eins.txt', $sub['id']);
        $private = $this->uploadFile($this->ownerToken, 'privat', 'privat.txt');

        $f = $this->feed($this->ownerToken, $ownerCursor);
        $ownerCursor = $f['cursor'];
        self::assertEqualsCanonicalizing([$shared['id'], $sub['id'], $file['id'], $private['id']], array_keys($f['nodes']));
        self::assertSame([], $this->feed($this->memberToken, $memberCursor)['nodes']);

        // Annahme: alle Knoten der Freigabe erscheinen beim Mitglied, nichts außerhalb
        $this->share($this->ownerToken, $shared['id'], 'member@example.org', 'editor', $this->memberToken);
        $f = $this->feed($this->memberToken, $memberCursor);
        $memberCursor = $f['cursor'];
        self::assertEqualsCanonicalizing([$shared['id'], $sub['id'], $file['id']], array_keys($f['nodes']));
        self::assertNull($f['nodes'][(string) $shared['id']]['parentId']);
        self::assertSame('editor', $f['nodes'][(string) $file['id']]['role']);
        // Eigentümer: „shared“ des Ordners hat sich geändert
        $f = $this->feed($this->ownerToken, $ownerCursor);
        $ownerCursor = $f['cursor'];
        self::assertTrue($f['nodes'][(string) $shared['id']]['shared']);

        // Änderung durch das Mitglied (neue Version) → Eigentümer und Mitglied
        $v2 = $this->uploadFile($this->memberToken, 'zwei', 'eins.txt', $sub['id']);
        foreach ([$this->ownerToken => &$ownerCursor, $this->memberToken => &$memberCursor] as $t => &$c) {
            $f = $this->feed($t, $c);
            $c = $f['cursor'];
            self::assertSame($v2['versionId'], $f['nodes'][(string) $file['id']]['versionId']);
        }
        unset($c);

        // Papierkorb: Eigentümer sieht trashedAt, Mitglied „deleted“ (für ihn nicht mehr sichtbar)
        $this->request('DELETE', '/files/nodes/' . $sub['id'], null, [], $this->memberToken);
        $f = $this->feed($this->ownerToken, $ownerCursor);
        $ownerCursor = $f['cursor'];
        self::assertNotNull($f['nodes'][(string) $sub['id']]['trashedAt']);
        self::assertNotNull($f['nodes'][(string) $file['id']]['trashedAt']);
        $f = $this->feed($this->memberToken, $memberCursor);
        $memberCursor = $f['cursor'];
        self::assertEqualsCanonicalizing([$sub['id'], $file['id']], $f['deleted']);
        // wiederhergestellt: wieder da
        $this->request('POST', '/files/nodes/' . $sub['id'] . '/restore', null, [], $this->ownerToken);
        $f = $this->feed($this->memberToken, $memberCursor);
        $memberCursor = $f['cursor'];
        self::assertEqualsCanonicalizing([$sub['id'], $file['id']], array_keys($f['nodes']));

        // Eigentümer verschiebt aus der Freigabe heraus → Mitglied: Teilbaum gelöscht
        $this->request('PATCH', '/files/nodes/' . $sub['id'], ['parentId' => null], [], $this->ownerToken);
        $f = $this->feed($this->memberToken, $memberCursor);
        $memberCursor = $f['cursor'];
        self::assertEqualsCanonicalizing([$sub['id'], $file['id']], $f['deleted']);
        // … und wieder hinein
        $this->request('PATCH', '/files/nodes/' . $sub['id'], ['parentId' => $shared['id']], [], $this->ownerToken);
        $f = $this->feed($this->memberToken, $memberCursor);
        $memberCursor = $f['cursor'];
        self::assertEqualsCanonicalizing([$sub['id'], $file['id']], array_keys($f['nodes']));

        // Sicherungsstatus wechselt → Änderung für beide
        $this->runJobs(['storage.store']);
        $f = $this->feed($this->memberToken, $memberCursor);
        $memberCursor = $f['cursor'];
        self::assertSame('verified', $f['nodes'][(string) $file['id']]['backupState']);

        // Entzug: alles weg
        $memberId = (string) $this->db->value("SELECT id FROM share_members WHERE state = 'accepted'");
        $this->request('DELETE', '/files/shares/' . $memberId, null, [], $this->ownerToken);
        $f = $this->feed($this->memberToken, $memberCursor);
        $memberCursor = $f['cursor'];
        self::assertEqualsCanonicalizing([$shared['id'], $sub['id'], $file['id']], $f['deleted']);
        self::assertSame([], $f['nodes']);

        // endgültiges Löschen beim Eigentümer
        $this->request('DELETE', '/files/nodes/' . $private['id'], null, [], $this->ownerToken);
        $this->request('DELETE', '/files/trash/' . $private['id'], null, [], $this->ownerToken);
        $f = $this->feed($this->ownerToken, $ownerCursor);
        self::assertContains($private['id'], $f['deleted']);

        // Dateien erscheinen nicht im Medien-Feed
        $media = $this->getJson('/sync/changes?cursor=0-0', $this->ownerToken);
        self::assertSame([], $media['media']);
        self::assertSame([], $media['deletedMedia']);
    }

    public function testCursorErrors(): void
    {
        $this->assertError($this->request('GET', '/files/changes?cursor=999999999999-0', null, [], $this->ownerToken), 409, 'cursor_invalid');
        $this->assertError($this->request('GET', '/files/changes?cursor=abc', null, [], $this->ownerToken), 400, 'bad_request');
        // 0-0 liefert die gesamte Geschichte
        $dir = $this->mkdir($this->ownerToken, 'x');
        self::assertSame([$dir['id']], array_column($this->getJson('/files/changes?cursor=0-0', $this->ownerToken)['nodes'], 'id'));
    }
}
