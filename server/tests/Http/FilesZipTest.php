<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

final class FilesZipTest extends FilesTestCase
{
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = $this->login($this->createUser());
    }

    /** @return array<string, string> Name → Inhalt aller Dateien des Archivs (Ordner mit Inhalt „<dir>“) */
    private function unzip(string $data): array
    {
        $path = POLDER_TEST_TMP . '/test-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($path, $data);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CHECKCONS) === true, 'ZIP lässt sich nicht öffnen');
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            self::assertIsArray($stat);
            $name = (string) $stat['name'];
            self::assertSame(\ZipArchive::CM_STORE, $stat['comp_method']);
            $out[$name] = str_ends_with($name, '/') ? '<dir>' : (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);
        return $out;
    }

    public function testFolderZipWithUmlautsEmptyFilesAndNoTrash(): void
    {
        $root = $this->mkdir($this->token, 'Übersicht');
        $sub = $this->mkdir($this->token, 'Öffentlich & privat', $root['id']);
        $this->mkdir($this->token, 'Leer', $root['id']);
        $big = random_bytes(2_300_000);
        $this->uploadFile($this->token, $big, 'groß.bin', $root['id']);
        $this->uploadFile($this->token, '', 'leer.txt', $sub['id']);
        $this->uploadFile($this->token, 'Grüße', 'Grüße – „ok“.txt', $sub['id']);
        $gone = $this->uploadFile($this->token, 'weg', 'gelöscht.txt', $sub['id']);
        $this->request('DELETE', '/files/nodes/' . $gone['id'], null, [], $this->token);
        // Teil wird erst gesichert (Box), Rest liegt im Spool
        $this->runJobs(['storage.store']);
        $this->uploadFile($this->token, 'frisch', 'neu.txt', $root['id']);

        $res = $this->request('GET', '/files/nodes/' . $root['id'] . '/zip', null, [], $this->token);
        // (Body nicht als Meldung auswerten: der Stream lässt sich nur einmal lesen)
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('application/zip', $res->getHeaderLine('Content-Type'));
        self::assertSame("attachment; filename*=UTF-8''" . rawurlencode('Übersicht.zip'), $res->getHeaderLine('Content-Disposition'));
        $data = $res->getBody()->getContents();
        self::assertSame((int) $res->getHeaderLine('Content-Length'), strlen($data));
        self::assertSame([
            'Übersicht/' => '<dir>',
            'Übersicht/Leer/' => '<dir>',
            'Übersicht/groß.bin' => $big,
            'Übersicht/neu.txt' => 'frisch',
            'Übersicht/Öffentlich & privat/' => '<dir>',
            'Übersicht/Öffentlich & privat/Grüße – „ok“.txt' => 'Grüße',
            'Übersicht/Öffentlich & privat/leer.txt' => '',
        ], $this->unzip($data));

        // mehrere Knoten desselben Ordners
        $items = $this->getJson('/files/folders/' . $root['id'] . '/children', $this->token)['items'];
        $ids = array_column(array_filter($items, fn (array $n): bool => in_array($n['name'], ['Leer', 'neu.txt', 'groß.bin'], true)), 'id');
        $res = $this->request('POST', '/files/zip', ['ids' => $ids], [], $this->token);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame("attachment; filename*=UTF-8''" . rawurlencode('Übersicht.zip'), $res->getHeaderLine('Content-Disposition'));
        self::assertSame(['Leer/' => '<dir>', 'groß.bin' => $big, 'neu.txt' => 'frisch'], $this->unzip((string) $res->getBody()));

        // verschiedene Ordner bzw. leere Liste → 422
        $this->assertError($this->request('POST', '/files/zip', ['ids' => [$root['id'], $sub['id']]], [], $this->token), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/files/zip', ['ids' => []], [], $this->token), 422, 'validation_failed');
        // Wurzelknoten: Name „Dateien.zip“
        $res = $this->request('POST', '/files/zip', ['ids' => [$root['id']]], [], $this->token);
        self::assertSame("attachment; filename*=UTF-8''Dateien.zip", $res->getHeaderLine('Content-Disposition'));
        // Papierkorb-Inhalte nicht als ZIP
        $this->assertError($this->request('GET', '/files/nodes/' . $gone['id'] . '/zip', null, [], $this->token), 409, 'conflict');

        // Box weg und Inhalt nur dort → 503 vor dem ersten Byte
        file_put_contents(POLDER_TEST_TMP . '/storage.state', 'down 1 3');
        $this->assertError($this->request('GET', '/files/nodes/' . $root['id'] . '/zip', null, [], $this->token), 503, 'storage_unavailable');
        unlink(POLDER_TEST_TMP . '/storage.state');
    }
}
