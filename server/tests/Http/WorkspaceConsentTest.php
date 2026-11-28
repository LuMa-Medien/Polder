<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Notify\UserNotifier;
use Polder\Tests\Support\RecordingUserNotifier;
use Psr\Http\Message\ResponseInterface;

/** Urhebernennung und Nutzungsrechte bei Workspace-Link-Uploads (docs/API.md „Urhebernennung und Nutzungsrechte“). */
final class WorkspaceConsentTest extends FilesTestCase
{
    private const TEXT = "Ich räume Test ein einfaches Nutzungsrecht ein.\nFür eigene Kanäle und Veröffentlichungen.";

    protected function setUp(): void
    {
        parent::setUp();
        $this->c->set(UserNotifier::class, new RecordingUserNotifier());
    }

    // --- Hilfen ----------------------------------------------------------------------------------

    /** @return array<string, mixed> Workspace */
    private function workspace(string $token, ?string $folderId = null, string $name = 'Fotos'): array
    {
        $res = $this->request('POST', '/workspaces', ['name' => $name, 'folderId' => $folderId], [], $token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /**
     * @param array<string, mixed> $opts
     * @return array<string, mixed> WorkspaceLink + „token“
     */
    private function link(string $token, string $workspaceId, array $opts = []): array
    {
        $res = $this->request('POST', "/workspaces/$workspaceId/links", $opts + [
            'label' => 'Community', 'canUpload' => true, 'canView' => false,
            'attributionEnabled' => true, 'usageRights' => ['enabled' => true, 'text' => self::TEXT],
        ], [], $token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $link = $this->json($res);
        self::assertSame(1, preg_match('~/#/w/(lws_[A-Za-z0-9_-]{43})$~', (string) $link['url'], $m));
        $link['token'] = $m[1];
        return $link;
    }

    /**
     * @param array<mixed>|string|null $body
     * @param array<string, string> $headers
     */
    private function pub(string $method, string $path, string $linkToken, array|string|null $body = null, array $headers = []): ResponseInterface
    {
        return $this->request($method, '/public/workspace' . $path, $body, $headers + ['X-Workspace-Token' => $linkToken]);
    }

    /** @param array<string, mixed> $extra */
    private function linkUpload(string $linkToken, string $content, string $name, array $extra = []): ResponseInterface
    {
        $res = $this->pub('POST', '/uploads', $linkToken, $extra + ['name' => $name, 'size' => strlen($content), 'sha256' => hash('sha256', $content)]);
        if ($res->getStatusCode() !== 201) {
            return $res;
        }
        $id = (string) $this->json($res)['uploadId'];
        $patch = $this->pub('PATCH', "/uploads/$id", $linkToken, $content, ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream']);
        self::assertSame(204, $patch->getStatusCode(), (string) $patch->getBody());
        return $this->pub('POST', "/uploads/$id/complete", $linkToken);
    }

    /** @param array<string, mixed> $extra */
    private function okUpload(string $linkToken, string $content, string $name, array $extra = []): void
    {
        $res = $this->linkUpload($linkToken, $content, $name, $extra + ['usageRightsAccepted' => hash('sha256', self::TEXT)]);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
    }

    /** @return array<string, string> Feld → Meldung eines 422 */
    private function fields(ResponseInterface $res): array
    {
        self::assertSame(422, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res)['error']['fields'] ?? [];
    }

    /** @return array<string, mixed> FileNode nach Name im Ordner (Sicht von $token) */
    private function child(string $folderId, string $name, string $token): array
    {
        foreach ($this->getJson("/files/folders/$folderId/children", $token)['items'] as $n) {
            if ($n['name'] === $name) {
                return $n;
            }
        }
        self::fail("$name fehlt");
    }

    /** @return array<string, string> Name → Inhalt */
    private function unzip(ResponseInterface $res): array
    {
        self::assertSame(200, $res->getStatusCode());
        $data = $res->getBody()->getContents();
        self::assertSame((string) strlen($data), $res->getHeaderLine('Content-Length'));
        $path = POLDER_TEST_TMP . '/consent-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($path, $data);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::CHECKCONS) === true, 'ZIP lässt sich nicht öffnen');
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $out[$name] = str_ends_with($name, '/') ? '<dir>' : (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);
        return $out;
    }

    /** @return list<list<string>> Zeilen einer CSV (ohne BOM) */
    private static function csv(string $data): array
    {
        self::assertStringStartsWith("\u{FEFF}", $data);
        $rows = [];
        $fh = fopen('php://memory', 'r+');
        self::assertIsResource($fh);
        fwrite($fh, substr($data, 3));
        rewind($fh);
        while (($row = fgetcsv($fh, null, ';', '"', '')) !== false) {
            $rows[] = array_map('strval', $row);
        }
        fclose($fh);
        return $rows;
    }

    // --- Verwaltung -------------------------------------------------------------------------------

    public function testLinkSettingsValidationAndTextChange(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        $base = ['label' => 'L', 'canUpload' => true, 'canView' => false];
        $post = fn (array $b): ResponseInterface => $this->request('POST', '/workspaces/' . $ws['id'] . '/links', $b + $base, [], $owner);

        self::assertArrayHasKey('usageRights.text', $this->fields($post(['usageRights' => ['enabled' => true]])));
        self::assertArrayHasKey('usageRights.text', $this->fields($post(['usageRights' => ['enabled' => true, 'text' => 'zu kurz']])));
        self::assertArrayHasKey('usageRights.text', $this->fields($post(['usageRights' => ['enabled' => true, 'text' => str_repeat('x', 4001)]])));
        self::assertArrayHasKey('usageRights.text', $this->fields($post(['usageRights' => ['enabled' => true, 'text' => 'Ein Text mit <b>HTML</b> darin, lang genug.']])));
        self::assertArrayHasKey('usageRights.text', $this->fields($post(['usageRights' => ['enabled' => true, 'text' => "Steuerzeichen \x07 im Text, lang genug."]])));
        self::assertArrayHasKey('attributionEnabled', $this->fields($post(['attributionEnabled' => 'ja'])));
        self::assertArrayHasKey('usageRights', $this->fields($post(['usageRights' => true])));

        // Standard: alles aus
        $res = $post([]);
        self::assertSame(201, $res->getStatusCode());
        $plain = $this->json($res);
        self::assertFalse($plain['attributionEnabled']);
        self::assertSame(['enabled' => false, 'text' => null], $plain['usageRights']);

        // Text wird gespeichert (CRLF → LF, Rand ohne Leerraum), Vorgabetext wird nicht erzwungen
        $res = $post(['attributionEnabled' => true, 'usageRights' => ['enabled' => true, 'text' => "  Zeile eins ist hier.\r\nZeile zwei.  "]]);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $link = $this->json($res);
        self::assertTrue($link['attributionEnabled']);
        self::assertSame(['enabled' => true, 'text' => "Zeile eins ist hier.\nZeile zwei."], $link['usageRights']);

        $patch = fn (array $b): ResponseInterface => $this->request('PATCH', '/workspace-links/' . $link['id'], $b, [], $owner);
        // Ausschalten behält den Text, Einschalten ohne neuen Text nutzt ihn wieder
        self::assertSame(['enabled' => false, 'text' => "Zeile eins ist hier.\nZeile zwei."], $this->json($patch(['usageRights' => ['enabled' => false]]))['usageRights']);
        self::assertTrue($this->json($patch(['usageRights' => ['enabled' => true]]))['usageRights']['enabled']);
        // Text entfernen nur, wenn ausgeschaltet
        self::assertArrayHasKey('usageRights.text', $this->fields($patch(['usageRights' => ['text' => null]])));
        $res = $patch(['attributionEnabled' => false, 'usageRights' => ['enabled' => false, 'text' => null]]);
        self::assertSame(['enabled' => false, 'text' => null], $this->json($res)['usageRights']);
        self::assertFalse($this->json($res)['attributionEnabled']);
        // andere Felder lassen die Einstellungen in Ruhe
        $this->json($patch(['usageRights' => ['enabled' => true, 'text' => self::TEXT]]));
        self::assertSame(['enabled' => true, 'text' => self::TEXT], $this->json($patch(['label' => 'Neu']))['usageRights']);
        self::assertSame(self::TEXT, $this->getJson('/workspaces/' . $ws['id'], $owner)['links'][0]['usageRights']['text']);
    }

    // --- Öffentliche Seite und Upload ------------------------------------------------------------

    public function testUploadRequiresMatchingConfirmation(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        $link = $this->link($owner, $ws['id']);
        $t = $link['token'];
        $id = hash('sha256', self::TEXT);

        $info = $this->json($this->pub('GET', '', $t));
        self::assertTrue($info['attributionEnabled']);
        self::assertSame(['enabled' => true, 'text' => self::TEXT, 'textId' => $id], $info['usageRights']);

        // ohne, mit falscher und mit veralteter Bestätigung → 422
        self::assertArrayHasKey('usageRightsAccepted', $this->fields($this->linkUpload($t, 'a', 'a.txt')));
        self::assertArrayHasKey('usageRightsAccepted', $this->fields($this->linkUpload($t, 'a', 'a.txt', ['usageRightsAccepted' => str_repeat('0', 64)])));
        self::assertArrayHasKey('usageRightsAccepted', $this->fields($this->linkUpload($t, 'a', 'a.txt', ['usageRightsAccepted' => true])));
        $this->okUpload($t, 'a', 'a.txt');
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM uploads WHERE state = 'open'"));

        // Textänderung gilt für künftige Uploads: alte Bestätigung passt nicht mehr
        $new = self::TEXT . ' Neu gefasst.';
        $this->request('PATCH', '/workspace-links/' . $link['id'], ['usageRights' => ['text' => $new]], [], $owner);
        self::assertSame(hash('sha256', $new), $this->json($this->pub('GET', '', $t))['usageRights']['textId']);
        $res = $this->linkUpload($t, 'b', 'b.txt', ['usageRightsAccepted' => $id]);
        self::assertStringContainsString('has changed', $this->fields($res)['usageRightsAccepted']);
        self::assertSame(201, $this->linkUpload($t, 'b', 'b.txt', ['usageRightsAccepted' => strtoupper(hash('sha256', $new))])->getStatusCode());

        // Nachweis behält den Text der Bestätigung
        $folder = (string) $ws['folder']['id'];
        $a = $this->child($folder, 'a.txt', $owner);
        $b = $this->child($folder, 'b.txt', $owner);
        self::assertSame(self::TEXT, $this->getJson('/files/nodes/' . $a['id'] . '/workspace-upload', $owner)['usageRights']['text']);
        self::assertSame($new, $this->getJson('/files/nodes/' . $b['id'] . '/workspace-upload', $owner)['usageRights']['text']);
        self::assertSame(2, (int) $this->db->value('SELECT count(*) FROM workspace_consent_texts'));

        // ohne Nutzungsrecht: Bestätigung wird ignoriert
        $free = $this->link($owner, $ws['id'], ['attributionEnabled' => false, 'usageRights' => ['enabled' => false]]);
        $info = $this->json($this->pub('GET', '', $free['token']));
        self::assertFalse($info['attributionEnabled']);
        self::assertSame(['enabled' => false, 'text' => null, 'textId' => null], $info['usageRights']);
        self::assertSame(201, $this->linkUpload($free['token'], 'c', 'c.txt', ['usageRightsAccepted' => 'egal', 'attribution' => ['instagram' => 'x y']])->getStatusCode());
        $c = $this->child($folder, 'c.txt', $owner);
        self::assertNull($c['workspaceUpload']['attribution']);
        self::assertSame(['accepted' => false, 'textId' => null], $c['workspaceUpload']['usageRights']);

        // Nur-Ansehen-Link: keine Angaben zum Hochladen
        $view = $this->link($owner, $ws['id'], ['canUpload' => false, 'canView' => true]);
        $info = $this->json($this->pub('GET', '', $view['token']));
        self::assertSame(['enabled' => false, 'text' => null, 'textId' => null], $info['usageRights']);
        self::assertFalse($info['attributionEnabled']);
    }

    public function testAttributionValidation(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        $t = $this->link($owner, $ws['id'])['token'];
        $ok = ['usageRightsAccepted' => hash('sha256', self::TEXT)];
        $up = fn (array $a, ?string $name = null): ResponseInterface => $this->linkUpload($t, 'x', 'x.txt', $ok + ['attribution' => $a, 'uploaderName' => $name]);

        self::assertArrayHasKey('attribution.instagram', $this->fields($up(['instagram' => 'max mtb'])));
        self::assertArrayHasKey('attribution.instagram', $this->fields($up(['instagram' => str_repeat('a', 31)])));
        self::assertArrayHasKey('attribution.tiktok', $this->fields($up(['tiktok' => 'x'])));
        self::assertArrayHasKey('attribution.tiktok', $this->fields($up(['tiktok' => 'ä_ö'])));
        self::assertArrayHasKey('attribution.other', $this->fields($up(['other' => str_repeat('b', 51)])));
        self::assertArrayHasKey('attribution.other', $this->fields($up(['other' => "Max\tMuster"])));
        self::assertArrayHasKey('attribution.creditRequired', $this->fields($up(['creditRequired' => 'ja'])));
        self::assertArrayHasKey('attribution', $this->fields($this->linkUpload($t, 'x', 'x.txt', $ok + ['attribution' => 'max'])));
        // Urhebernennung verlangt Name oder mindestens einen Benutzernamen
        self::assertArrayHasKey('attribution.creditRequired', $this->fields($up(['creditRequired' => true, 'instagram' => '@', 'tiktok' => ' '])));
        self::assertSame(201, $up(['creditRequired' => true], 'Max Muster')->getStatusCode());

        $res = $this->linkUpload($t, 'y', 'y.txt', $ok + ['uploaderName' => 'Max', 'attribution' => [
            'creditRequired' => true, 'instagram' => '@max.mtb', 'tiktok' => ' @max_rides ', 'other' => 'Max Muster',
        ]]);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $y = $this->child((string) $ws['folder']['id'], 'y.txt', $owner);
        self::assertSame(['creditRequired' => true, 'instagram' => 'max.mtb', 'tiktok' => 'max_rides', 'other' => 'Max Muster'], $y['workspaceUpload']['attribution']);
        $x = $this->child((string) $ws['folder']['id'], 'x.txt', $owner);
        self::assertSame(['creditRequired' => true, 'instagram' => null, 'tiktok' => null, 'other' => null], $x['workspaceUpload']['attribution']);
        self::assertSame('Max Muster', $x['workspaceUpload']['uploaderName']);
    }

    // --- Nachweis ---------------------------------------------------------------------------------

    public function testProofVisibilityRightsAndPurge(): void
    {
        $ownerId = $this->createUser('active', 'owner@example.org');
        $owner = $this->login($ownerId);
        $member = $this->login($this->createUser('active', 'member@example.org'));
        $stranger = $this->login($this->createUser('active', 'fremd@example.org'));
        $target = $this->mkdir($owner, 'Community');
        $ws = $this->workspace($owner, $target['id']);
        $link = $this->link($owner, $ws['id'], ['canView' => true]);
        $this->okUpload($link['token'], 'foto', 'foto.jpg', ['uploaderName' => 'Erika', 'attribution' => ['creditRequired' => true, 'instagram' => 'erika']]);
        $this->okUpload($link['token'], 'ohne', 'ohne.jpg');
        $own = $this->uploadFile($owner, 'eigen', 'eigen.jpg', $target['id']);
        self::assertNull($own['workspaceUpload']);

        $node = $this->child($target['id'], 'foto.jpg', $owner);
        $wu = $node['workspaceUpload'];
        self::assertSame($ws['id'], $wu['workspaceId']);
        self::assertSame($link['id'], $wu['linkId']);
        self::assertSame('Community', $wu['linkLabel']);
        self::assertSame('Erika', $wu['uploaderName']);
        self::assertSame(['accepted' => true, 'textId' => hash('sha256', self::TEXT)], $wu['usageRights']);
        self::assertEqualsWithDelta(time(), strtotime((string) $wu['at']), 30);
        self::assertSame($wu, $this->getJson('/files/nodes/' . $node['id'], $owner)['workspaceUpload']);
        $detail = $this->getJson('/files/nodes/' . $node['id'] . '/workspace-upload', $owner);
        self::assertSame(self::TEXT, $detail['usageRights']['text']);
        self::assertSame($wu['attribution'], $detail['attribution']);
        // „ohne“: kein Name, keine Urhebernennung, aber bestätigtes Nutzungsrecht
        $ohne = $this->child($target['id'], 'ohne.jpg', $owner)['workspaceUpload'];
        self::assertNull($ohne['uploaderName']);
        self::assertNull($ohne['attribution']);
        self::assertTrue($ohne['usageRights']['accepted']);

        // Mitglied einer Freigabe sieht den Nachweis, Fremde nicht (404); Datei ohne Nachweis → 404
        $this->share($owner, $target['id'], 'member@example.org', 'viewer', $member);
        self::assertSame($wu, $this->child($target['id'], 'foto.jpg', $member)['workspaceUpload']);
        self::assertSame(self::TEXT, $this->getJson('/files/nodes/' . $node['id'] . '/workspace-upload', $member)['usageRights']['text']);
        $this->assertError($this->request('GET', '/files/nodes/' . $node['id'] . '/workspace-upload', null, [], $stranger), 404, 'not_found');
        $this->assertError($this->request('GET', '/files/nodes/' . $own['id'] . '/workspace-upload', null, [], $owner), 404, 'not_found');
        $this->assertError($this->request('GET', '/workspaces/' . $ws['id'] . '/uploads.csv', null, [], $stranger), 404, 'not_found');
        $this->assertError($this->request('GET', '/workspaces/' . $ws['id'] . '/uploads.csv', null, [], $member), 404, 'not_found');

        // Gäste über den Link: nur die Urhebernennung, nie Nutzungsrecht oder Nachweis
        $items = $this->json($this->pub('GET', '/folders/root/children', $link['token']))['items'];
        $byName = array_column($items, null, 'name');
        self::assertSame(['creditRequired' => true, 'uploaderName' => 'Erika', 'instagram' => 'erika', 'tiktok' => null, 'other' => null], $byName['foto.jpg']['attribution']);
        self::assertNull($byName['ohne.jpg']['attribution']);
        self::assertNull($byName['eigen.jpg']['attribution']);
        $raw = (string) $this->pub('GET', '/folders/root/children', $link['token'])->getBody();
        self::assertStringNotContainsString('usageRights', $raw);
        self::assertStringNotContainsString('workspaceUpload', $raw);
        self::assertStringNotContainsString('Nutzungsrecht', $raw);

        // Papierkorb: nur der Eigentümer sieht den Nachweis noch; endgültiges Löschen entfernt ihn
        self::assertSame(200, $this->request('DELETE', '/files/nodes/' . $node['id'], null, [], $owner)->getStatusCode());
        self::assertSame(self::TEXT, $this->getJson('/files/nodes/' . $node['id'] . '/workspace-upload', $owner)['usageRights']['text']);
        $this->assertError($this->request('GET', '/files/nodes/' . $node['id'] . '/workspace-upload', null, [], $member), 404, 'not_found');
        self::assertNotNull($this->getJson('/files/trash', $owner)['items'][0]['workspaceUpload']);
        self::assertSame(204, $this->request('DELETE', '/files/trash/' . $node['id'], null, [], $owner)->getStatusCode());
        $this->assertError($this->request('GET', '/files/nodes/' . $node['id'] . '/workspace-upload', null, [], $owner), 404, 'not_found');
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM file_workspace_uploads WHERE owner_id = ?', [$ownerId]));

        // Nachweis überlebt das Löschen des Workspace
        self::assertSame(204, $this->request('DELETE', '/workspaces/' . $ws['id'], null, [], $owner)->getStatusCode());
        self::assertSame($ws['id'], $this->child($target['id'], 'ohne.jpg', $owner)['workspaceUpload']['workspaceId']);
    }

    public function testActivityShowsAttributionAndConsent(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        $link = $this->link($owner, $ws['id'], ['canView' => true]);
        $this->okUpload($link['token'], 'a', 'a.jpg', ['attribution' => ['instagram' => 'max']]);
        $this->pub('POST', '/nodes/root/download', $link['token']);
        $items = $this->getJson('/workspaces/' . $ws['id'] . '/activity', $owner)['items'];
        self::assertSame(['zip', 'upload'], array_column($items, 'action'));
        self::assertArrayNotHasKey('usageRightsAccepted', $items[0]);
        self::assertTrue($items[1]['usageRightsAccepted']);
        self::assertSame(['creditRequired' => false, 'instagram' => 'max', 'tiktok' => null, 'other' => null], $items[1]['attribution']);
    }

    // --- CSV und ZIP ------------------------------------------------------------------------------

    public function testUploadsCsvWithInjectionProtection(): void
    {
        $owner = $this->login($this->createUser());
        $target = $this->mkdir($owner, 'Ziel');
        $ws = $this->workspace($owner, $target['id']);
        $t = $this->link($owner, $ws['id'])['token'];
        $this->okUpload($t, 'eins', 'eins.jpg', ['uploaderName' => '=HYPERLINK("http://x")', 'attribution' => ['creditRequired' => true, 'other' => '-2+3', 'tiktok' => 'max.rides']]);
        $res = $this->pub('POST', '/uploads', $t, ['name' => 'zwei.mp4', 'relativePath' => 'Tour; 2026', 'size' => 4, 'sha256' => hash('sha256', 'zwei'), 'usageRightsAccepted' => hash('sha256', self::TEXT)]);
        $id = (string) $this->json($res)['uploadId'];
        $this->pub('PATCH', "/uploads/$id", $t, 'zwei', ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream']);
        self::assertSame(201, $this->pub('POST', "/uploads/$id/complete", $t)->getStatusCode());
        $this->okUpload($t, 'drei', 'drei.jpg');
        self::assertSame(200, $this->request('DELETE', '/files/nodes/' . $this->child($target['id'], 'drei.jpg', $owner)['id'], null, [], $owner)->getStatusCode());

        $res = $this->request('GET', '/workspaces/' . $ws['id'] . '/uploads.csv', null, [], $owner);
        // (Body nicht als Meldung auswerten: der Stream lässt sich nur einmal lesen)
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('text/csv; charset=utf-8', $res->getHeaderLine('Content-Type'));
        self::assertStringStartsWith('attachment;', $res->getHeaderLine('Content-Disposition'));
        $body = $res->getBody()->getContents();
        $rows = self::csv($body);
        self::assertSame(['Zeitpunkt', 'Pfad', 'Dateiname', 'Größe', 'Link', 'Name', 'Urhebernennung', 'Instagram', 'TikTok', 'Weitere Plattform', 'Nutzungsrecht bestätigt', 'Text-ID'], $rows[0]);
        self::assertCount(3, $rows, 'Datei im Papierkorb fehlt');
        $one = $rows[1];
        self::assertSame(['/Ziel', 'eins.jpg', '4', 'Community', "'=HYPERLINK(\"http://x\")", 'ja', '', 'max.rides', "'-2+3", 'ja', hash('sha256', self::TEXT)], array_slice($one, 1));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $one[0]);
        self::assertSame(['/Ziel/Tour; 2026', 'zwei.mp4', '4', 'Community', '', 'nein', '', '', '', 'ja'], array_slice($rows[2], 1, 10));
        self::assertStringContainsString("\r\n", $body);
    }

    public function testZipContainsAttributionCsv(): void
    {
        $owner = $this->login($this->createUser());
        $target = $this->mkdir($owner, 'Ziel');
        $ws = $this->workspace($owner, $target['id']);
        $link = $this->link($owner, $ws['id'], ['canView' => true]);
        $t = $link['token'];
        $this->okUpload($t, 'eins', 'eins.jpg', ['uploaderName' => '@Max', 'attribution' => ['creditRequired' => true, 'instagram' => 'max.mtb']]);
        $res = $this->pub('POST', '/uploads', $t, ['name' => 'tief.jpg', 'relativePath' => 'Sub', 'size' => 4, 'sha256' => hash('sha256', 'tief'), 'usageRightsAccepted' => hash('sha256', self::TEXT)]);
        $id = (string) $this->json($res)['uploadId'];
        $this->pub('PATCH', "/uploads/$id", $t, 'tief', ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream']);
        self::assertSame(201, $this->pub('POST', "/uploads/$id/complete", $t)->getStatusCode());
        $this->uploadFile($owner, 'eigen', 'eigen.txt', $target['id']);

        // Ordner-ZIP des Eigentümers: Pfade relativ zum ZIP
        $files = $this->unzip($this->request('GET', '/files/nodes/' . $target['id'] . '/zip', null, [], $owner));
        self::assertSame(['Ziel/', 'Ziel/Sub/', 'Ziel/Sub/tief.jpg', 'Ziel/eigen.txt', 'Ziel/eins.jpg', 'Urheber und Nutzungsrechte.csv', 'Nutzungsrechte.txt'], array_keys($files));
        $rows = self::csv($files['Urheber und Nutzungsrechte.csv']);
        self::assertCount(3, $rows);
        self::assertSame(['Ziel/Sub', 'tief.jpg', '4', 'Community', '', 'nein'], array_slice($rows[1], 1, 6));
        self::assertSame(['Ziel', 'eins.jpg', '4', 'Community', "'@Max", 'ja', 'max.mtb'], array_slice($rows[2], 1, 7));
        $txt = $files['Nutzungsrechte.txt'];
        self::assertStringContainsString('Text-ID: ' . hash('sha256', self::TEXT), $txt);
        self::assertStringContainsString(str_replace("\n", "\r\n", self::TEXT), $txt);

        // ZIP über den Ansehen-Link (ganzer Zielordner) hat die Beilage ebenso
        $url = substr((string) $this->json($this->pub('POST', '/nodes/root/download', $t))['url'], strlen('/api/v1'));
        $files = $this->unzip($this->request('GET', $url));
        self::assertArrayHasKey('Urheber und Nutzungsrechte.csv', $files);
        self::assertArrayHasKey('Nutzungsrechte.txt', $files);

        // Ohne Link-Uploads: keine Beilage
        $sub = $this->child($target['id'], 'Sub', $owner);
        $plain = $this->mkdir($owner, 'Privat');
        $this->uploadFile($owner, 'p', 'p.txt', $plain['id']);
        self::assertSame(['Privat/', 'Privat/p.txt'], array_keys($this->unzip($this->request('GET', '/files/nodes/' . $plain['id'] . '/zip', null, [], $owner))));

        // Namenskonflikt mit einer echten Datei auf oberster Ebene → „(2)“; ohne bestätigten Text kein .txt
        $free = $this->link($owner, $ws['id'], ['label' => 'Frei', 'attributionEnabled' => true, 'usageRights' => ['enabled' => false]]);
        $this->linkUpload($free['token'], 'frei', 'frei.jpg', ['relativePath' => 'Frei', 'attribution' => ['other' => 'Bm']]);
        $freeDir = $this->child($target['id'], 'Frei', $owner);
        $clash = $this->uploadFile($owner, 'echt', 'Urheber und Nutzungsrechte.csv', $target['id']);
        $files = $this->unzip($this->request('POST', '/files/zip', ['ids' => [$freeDir['id'], $clash['id']]], [], $owner));
        self::assertSame(['Frei/', 'Frei/frei.jpg', 'Urheber und Nutzungsrechte.csv', 'Urheber und Nutzungsrechte (2).csv'], array_keys($files));
        self::assertSame('echt', $files['Urheber und Nutzungsrechte.csv']);
        $rows = self::csv($files['Urheber und Nutzungsrechte (2).csv']);
        self::assertSame(['Frei', 'frei.jpg', '4', 'Frei', '', 'nein', '', '', 'Bm', 'nein', ''], array_slice($rows[1], 1));
        // Einzelordner „Sub“ enthält nur seine Datei
        $rows = self::csv($this->unzip($this->request('GET', '/files/nodes/' . $sub['id'] . '/zip', null, [], $owner))['Urheber und Nutzungsrechte.csv']);
        self::assertSame([['Sub', 'tief.jpg']], array_map(fn (array $r): array => array_slice($r, 1, 2), array_slice($rows, 1)));
    }
}
