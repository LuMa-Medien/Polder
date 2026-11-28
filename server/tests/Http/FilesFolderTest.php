<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

final class FilesFolderTest extends FilesTestCase
{
    private int $uid;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->uid = $this->createUser();
        $this->token = $this->login($this->uid);
    }

    public function testCreateFolderAndNameConflictsIgnoreCase(): void
    {
        $a = $this->mkdir($this->token, 'Belege');
        self::assertSame('folder', $a['kind']);
        self::assertNull($a['parentId']);
        self::assertSame('owner', $a['role']);
        self::assertSame($this->uid, $a['ownerId']);
        self::assertFalse($a['shared']);
        self::assertSame(0, $a['size']);
        self::assertNull($a['mimeType']);
        self::assertNull($a['backupState']);

        // gleicher Name, andere Schreibweise → 409 name_exists mit existingId
        $res = $this->request('POST', '/files/folders', ['parentId' => null, 'name' => 'BELEGE'], [], $this->token);
        $this->assertError($res, 409, 'name_exists');
        self::assertSame($a['id'], $this->json($res)['error']['existingId']);
        // Umlaute ohne Groß-/Kleinschreibung und unabhängig von der Unicode-Form (NFD → NFC)
        $this->mkdir($this->token, 'Ärger');
        $this->assertError($this->request('POST', '/files/folders', ['name' => 'ärger'], [], $this->token), 409, 'name_exists');
        $this->assertError($this->request('POST', '/files/folders', ['name' => "A\u{0308}rger"], [], $this->token), 409, 'name_exists');

        // reuse: vorhandenen Ordner liefern (200), rename: „Belege (2)“
        $res = $this->request('POST', '/files/folders', ['name' => 'belege', 'onConflict' => 'reuse'], [], $this->token);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame($a['id'], $this->json($res)['id']);
        $res = $this->request('POST', '/files/folders', ['name' => 'Belege', 'onConflict' => 'rename'], [], $this->token);
        self::assertSame(201, $res->getStatusCode());
        self::assertSame('Belege (2)', $this->json($res)['name']);

        // reuse trifft auf eine Datei → 409
        $this->uploadFile($this->token, 'x', 'Notiz.txt');
        $this->assertError($this->request('POST', '/files/folders', ['name' => 'notiz.TXT', 'onConflict' => 'reuse'], [], $this->token), 409, 'name_exists');
    }

    public function testInvalidNames(): void
    {
        foreach (['', '.', '..', 'a/b', 'a\\b', "a\x01b", "tab\tname", str_repeat('ä', 128)] as $bad) {
            $res = $this->request('POST', '/files/folders', ['name' => $bad], [], $this->token);
            $this->assertError($res, 422, 'validation_failed');
            self::assertArrayHasKey('name', $this->json($res)['error']['fields']);
        }
        // 255 Byte sind erlaubt
        $ok = str_repeat('a', 255);
        self::assertSame($ok, $this->mkdir($this->token, $ok)['name']);
        $this->assertError($this->request('POST', '/files/folders', ['name' => 3], [], $this->token), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/files/folders', ['name' => 'x', 'parentId' => 'nope'], [], $this->token), 422, 'validation_failed');
    }

    public function testEnsureResolveChildrenAndPath(): void
    {
        $res = $this->request('POST', '/files/folders/ensure', ['parentId' => null, 'path' => 'Geräte/Galaxy S24/Download'], [], $this->token);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $download = $this->json($res);
        self::assertSame('Download', $download['name']);
        // erneut: dieselben Ordner, nichts Neues; Groß-/Kleinschreibung egal
        $again = $this->json($this->request('POST', '/files/folders/ensure', ['path' => '/geräte//galaxy s24/download/'], [], $this->token));
        self::assertSame($download['id'], $again['id']);
        self::assertSame(3, (int) $this->db->value('SELECT count(*) FROM file_nodes'));

        $resolved = $this->getJson('/files/resolve?path=' . rawurlencode('/Geräte/Galaxy S24'), $this->token);
        self::assertSame('Galaxy S24', $resolved['name']);
        $this->getJson('/files/resolve?path=' . rawurlencode('/Geräte/fehlt'), $this->token, 404);
        $this->getJson('/files/resolve?path=/', $this->token, 404);

        // Pfadteil ist eine Datei → 409
        $this->uploadFile($this->token, 'abc', 'Datei', $resolved['id']);
        $this->assertError($this->request('POST', '/files/folders/ensure', ['path' => 'Geräte/Galaxy S24/Datei/x'], [], $this->token), 409, 'name_exists');

        $list = $this->getJson('/files/folders/' . $resolved['id'] . '/children', $this->token);
        self::assertSame('Galaxy S24', $list['folder']['name']);
        self::assertSame(['Geräte', 'Galaxy S24'], array_column($list['path'], 'name'));
        // Ordner vor Dateien
        self::assertSame(['Download', 'Datei'], array_column($list['items'], 'name'));
        self::assertSame(0, $list['items'][0]['childCount']);
        self::assertNull($list['items'][1]['childCount']);
        self::assertNull($list['nextCursor']);

        $root = $this->getJson('/files/folders/root/children', $this->token);
        self::assertNull($root['folder']);
        self::assertSame([], $root['path']);
        self::assertSame(1, $root['items'][0]['childCount']);
        // Datei ist kein Ordner
        $file = $this->getJson('/files/resolve?path=' . rawurlencode('Geräte/Galaxy S24/Datei'), $this->token);
        $this->assertError($this->request('GET', '/files/folders/' . $file['id'] . '/children', null, [], $this->token), 409, 'conflict');
    }

    public function testChildrenSortingAndCursor(): void
    {
        $dir = $this->mkdir($this->token, 'Liste');
        $this->mkdir($this->token, 'zOrdner', $dir['id']);
        $this->mkdir($this->token, 'aOrdner', $dir['id']);
        foreach (['b.txt' => 'bb', 'A.txt' => 'aaaa', 'c.txt' => 'c'] as $name => $content) {
            $this->uploadFile($this->token, $content, $name, $dir['id']);
        }
        $base = '/files/folders/' . $dir['id'] . '/children';
        self::assertSame(['aOrdner', 'zOrdner', 'A.txt', 'b.txt', 'c.txt'], array_column($this->getJson($base, $this->token)['items'], 'name'));
        self::assertSame(['zOrdner', 'aOrdner', 'c.txt', 'b.txt', 'A.txt'], array_column($this->getJson("$base?order=desc", $this->token)['items'], 'name'));
        // Ordner (Größe 0) bleiben vorn, Dateien nach Größe
        self::assertSame(['c.txt', 'b.txt', 'A.txt'], array_slice(array_column($this->getJson("$base?sort=size", $this->token)['items'], 'name'), 2));

        // seitenweise, in beiden Richtungen
        foreach (['asc', 'desc'] as $order) {
            foreach (['name', 'size', 'modified'] as $sort) {
                $all = array_column($this->getJson("$base?sort=$sort&order=$order", $this->token)['items'], 'id');
                $seen = [];
                $cursor = null;
                do {
                    $page = $this->getJson("$base?sort=$sort&order=$order&limit=2" . ($cursor === null ? '' : '&cursor=' . $cursor), $this->token);
                    $seen = array_merge($seen, array_column($page['items'], 'id'));
                    $cursor = $page['nextCursor'];
                } while ($cursor !== null);
                self::assertSame($all, $seen, "$sort $order");
            }
        }
        $this->assertError($this->request('GET', "$base?cursor=kaputt", null, [], $this->token), 400, 'bad_request');
        $this->assertError($this->request('GET', "$base?sort=farbe", null, [], $this->token), 400, 'bad_request');
    }

    public function testRenameAndMoveWithCyclePrevention(): void
    {
        $a = $this->mkdir($this->token, 'A');
        $b = $this->mkdir($this->token, 'B', $a['id']);
        $c = $this->mkdir($this->token, 'C', $b['id']);
        $file = $this->uploadFile($this->token, 'hallo', 'hallo.txt', $a['id']);

        // Umbenennen, auch nur die Schreibweise
        $r = $this->json($this->request('PATCH', '/files/nodes/' . $file['id'], ['name' => 'Hallo.TXT'], [], $this->token));
        self::assertSame('Hallo.TXT', $r['name']);
        self::assertSame($a['id'], $r['parentId']);

        // Zyklen: in sich selbst, in Unterordner
        $this->assertError($this->request('PATCH', '/files/nodes/' . $a['id'], ['parentId' => $a['id']], [], $this->token), 409, 'conflict');
        $this->assertError($this->request('PATCH', '/files/nodes/' . $a['id'], ['parentId' => $c['id']], [], $this->token), 409, 'conflict');

        // Verschieben in die Wurzel und zurück
        $r = $this->json($this->request('PATCH', '/files/nodes/' . $c['id'], ['parentId' => null], [], $this->token));
        self::assertNull($r['parentId']);
        $r = $this->json($this->request('PATCH', '/files/nodes/' . $c['id'], ['parentId' => $b['id'], 'name' => 'C2'], [], $this->token));
        self::assertSame($b['id'], $r['parentId']);
        self::assertSame('C2', $r['name']);

        // Namenskonflikt am Ziel: fail (Standard) bzw. rename
        $this->uploadFile($this->token, 'andere', 'hallo.txt', $b['id']);
        $res = $this->request('PATCH', '/files/nodes/' . $file['id'], ['parentId' => $b['id']], [], $this->token);
        $this->assertError($res, 409, 'name_exists');
        $r = $this->json($this->request('PATCH', '/files/nodes/' . $file['id'], ['parentId' => $b['id'], 'onConflict' => 'rename'], [], $this->token));
        self::assertSame('Hallo (2).TXT', $r['name']);

        // Ziel ist eine Datei bzw. unbekannt
        $this->assertError($this->request('PATCH', '/files/nodes/' . $c['id'], ['parentId' => $file['id']], [], $this->token), 409, 'conflict');
        $this->assertError($this->request('PATCH', '/files/nodes/' . $c['id'], ['parentId' => '00000000-0000-4000-8000-000000000000'], [], $this->token), 404, 'not_found');
        $this->assertError($this->request('PATCH', '/files/nodes/' . $c['id'], ['name' => '..'], [], $this->token), 422, 'validation_failed');
    }

    public function testForeignNodesAreNotFound(): void
    {
        $other = $this->login($this->createUser('active', 'b@example.org'));
        $dir = $this->mkdir($this->token, 'Privat');
        $file = $this->uploadFile($this->token, 'geheim', 'geheim.txt', $dir['id']);
        foreach ([
            ['GET', '/files/nodes/' . $file['id'], null],
            ['GET', '/files/nodes/' . $file['id'] . '/content', null],
            ['GET', '/files/nodes/' . $file['id'] . '/versions', null],
            ['GET', '/files/folders/' . $dir['id'] . '/children', null],
            ['GET', '/files/nodes/' . $dir['id'] . '/zip', null],
            ['PATCH', '/files/nodes/' . $file['id'], ['name' => 'x']],
            ['DELETE', '/files/nodes/' . $file['id'], null],
            ['POST', '/files/nodes/' . $file['id'] . '/restore', null],
            ['DELETE', '/files/trash/' . $file['id'], null],
            ['GET', '/files/nodes/' . $dir['id'] . '/shares', null],
            ['POST', '/files/nodes/' . $dir['id'] . '/shares', ['email' => 'c@example.org', 'role' => 'viewer']],
            ['POST', '/files/folders', ['parentId' => $dir['id'], 'name' => 'x']],
            ['POST', '/files/uploads', ['parentId' => $dir['id'], 'name' => 'x', 'sha256' => hash('sha256', 'x'), 'size' => 1]],
            ['POST', '/files/zip', ['ids' => [$file['id']]]],
        ] as [$method, $path, $body]) {
            $this->assertError($this->request($method, $path, $body, [], $other), 404, 'not_found');
        }
        // fremde Knoten tauchen weder in der Suche noch in der eigenen Wurzel auf
        self::assertSame([], $this->getJson('/files/search?q=geheim', $other)['items']);
        self::assertSame([], $this->getJson('/files/folders/root/children', $other)['items']);
        // in fremde Ordner verschieben geht nicht
        $mine = $this->mkdir($other, 'Meins');
        $this->assertError($this->request('PATCH', '/files/nodes/' . $mine['id'], ['parentId' => $dir['id']], [], $other), 404, 'not_found');
    }

    public function testSearchAndUsage(): void
    {
        $dir = $this->mkdir($this->token, 'Rechnungen 2023');
        $this->uploadFile($this->token, '1', 'Rechnung_Strom.pdf', $dir['id']);
        $this->uploadFile($this->token, '22', 'rechnung 100%.pdf');
        $this->uploadFile($this->token, '333', 'Foto.jpg');
        $items = $this->getJson('/files/search?q=' . rawurlencode('RECHNUNG'), $this->token)['items'];
        self::assertSame(['Rechnungen 2023', 'rechnung 100%.pdf', 'Rechnung_Strom.pdf'], array_column($items, 'name'));
        self::assertSame(['/', '/', '/Rechnungen 2023'], array_column($items, 'path'));
        // % und _ sind keine Platzhalter
        self::assertSame(['rechnung 100%.pdf'], array_column($this->getJson('/files/search?q=' . rawurlencode('100%'), $this->token)['items'], 'name'));
        self::assertSame(['Rechnung_Strom.pdf'], array_column($this->getJson('/files/search?q=_', $this->token)['items'], 'name'));
        $this->assertError($this->request('GET', '/files/search', null, [], $this->token), 400, 'bad_request');

        $usage = $this->getJson('/files/usage', $this->token);
        self::assertSame(['count' => 3, 'bytes' => 6], $usage['files']);
        self::assertSame(['count' => 0, 'bytes' => 0], $usage['trash']);
        self::assertSame(['bytes' => 0], $usage['versions']);
    }
}
