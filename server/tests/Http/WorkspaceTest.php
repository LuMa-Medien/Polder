<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Cli\Application;
use Polder\Cli\Output;
use Polder\Crypto\KeyRing;
use Polder\Maintenance\MaintenanceCleanupHandler;
use Polder\Notify\UserNotifier;
use Polder\Storage\KeyRotator;
use Polder\Tests\Support\RecordingUserNotifier;
use Polder\Workspace\WorkspaceTokens;
use Psr\Http\Message\ResponseInterface;

/** Workspaces: Verwaltung und öffentliche Links (docs/API.md „Workspaces“). */
final class WorkspaceTest extends FilesTestCase
{
    private RecordingUserNotifier $push;

    protected function setUp(): void
    {
        parent::setUp();
        $this->push = new RecordingUserNotifier();
        $this->c->set(UserNotifier::class, $this->push);
    }

    // --- Hilfen ----------------------------------------------------------------------------------

    /** @return array<string, mixed> Workspace */
    private function workspace(string $token, string $name = 'Hochzeit Anna & Ben', ?string $folderId = null): array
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
        $res = $this->request('POST', "/workspaces/$workspaceId/links", $opts + ['label' => 'Gäste', 'canUpload' => true, 'canView' => false], [], $token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $link = $this->json($res);
        self::assertSame(1, preg_match('~/#/w/(lws_[A-Za-z0-9_-]{43})$~', (string) $link['url'], $m), (string) $link['url']);
        $link['token'] = $m[1];
        return $link;
    }

    /**
     * Öffentliche Anfrage mit X-Workspace-Token (und ggf. Sitzung).
     *
     * @param array<mixed>|string|null $body
     * @param array<string, string> $headers
     */
    private function pub(string $method, string $path, string $linkToken, array|string|null $body = null, ?string $session = null, array $headers = []): ResponseInterface
    {
        $headers['X-Workspace-Token'] = $linkToken;
        if ($session !== null) {
            $headers['X-Workspace-Session'] = $session;
        }
        return $this->request($method, '/public/workspace' . $path, $body, $headers);
    }

    /**
     * Über einen Link hochladen (anlegen, ein Stück, abschließen). Liefert die letzte Antwort.
     *
     * @param array<string, mixed> $extra
     */
    private function linkUpload(string $linkToken, string $content, string $name, ?string $relativePath = null, array $extra = [], ?string $session = null): ResponseInterface
    {
        $res = $this->pub('POST', '/uploads', $linkToken, $extra + [
            'name' => $name,
            'relativePath' => $relativePath,
            'size' => strlen($content),
            'sha256' => hash('sha256', $content),
            'modifiedAt' => '2024-05-01T08:00:00Z',
            'mimeType' => 'text/plain',
        ], $session);
        if ($res->getStatusCode() !== 201) {
            return $res;
        }
        $id = (string) $this->json($res)['uploadId'];
        if ($content !== '') {
            $patch = $this->pub('PATCH', "/uploads/$id", $linkToken, $content, $session, ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream']);
            self::assertSame(204, $patch->getStatusCode(), (string) $patch->getBody());
        }
        return $this->pub('POST', "/uploads/$id/complete", $linkToken, null, $session);
    }

    private function openLinkUpload(string $linkToken, string $content, string $name): string
    {
        $res = $this->pub('POST', '/uploads', $linkToken, ['name' => $name, 'size' => strlen($content), 'sha256' => hash('sha256', $content)]);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        return (string) $this->json($res)['uploadId'];
    }

    /** @return list<string> Namen im Ordner (Sicht des Eigentümers) */
    private function ownerNames(string $folderId, string $token): array
    {
        return $this->names($folderId, $token);
    }

    // --- Verwaltung -------------------------------------------------------------------------------

    public function testCreateListGetPatchWithDefaultFolder(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        self::assertSame('Hochzeit Anna & Ben', $ws['name']);
        self::assertSame('/Workspaces/Hochzeit Anna & Ben', $ws['folder']['path']);
        self::assertSame(0, $ws['activeLinks']);
        // gleicher Name: „Workspaces“ wird wiederverwendet, Unterordner „… (2)“
        $ws2 = $this->workspace($owner);
        self::assertSame('/Workspaces/Hochzeit Anna & Ben (2)', $ws2['folder']['path']);
        self::assertSame(['Workspaces'], $this->names('root', $owner));
        // Schrägstriche im Namen werden für den Ordner ersetzt
        $ws3 = $this->workspace($owner, 'A/B');
        self::assertSame('/Workspaces/A-B', $ws3['folder']['path']);

        $list = $this->getJson('/workspaces', $owner)['workspaces'];
        self::assertSame([$ws3['id'], $ws2['id'], $ws['id']], array_column($list, 'id'));

        $res = $this->request('PATCH', '/workspaces/' . $ws['id'], ['name' => 'Neu'], [], $owner);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('Neu', $this->json($res)['name']);
        // Umbenennen ändert den Ordnernamen nicht
        self::assertSame('/Workspaces/Hochzeit Anna & Ben', $this->json($res)['folder']['path']);

        $own = $this->mkdir($owner, 'Eigener Ordner');
        $res = $this->request('PATCH', '/workspaces/' . $ws['id'], ['folderId' => $own['id']], [], $owner);
        self::assertSame($own['id'], $this->json($res)['folder']['id']);
        // derselbe Ordner darf zu mehreren Workspaces gehören
        self::assertSame($own['id'], $this->workspace($owner, 'Zweiter', $own['id'])['folder']['id']);

        self::assertSame(422, $this->request('POST', '/workspaces', ['name' => ''], [], $owner)->getStatusCode());
        self::assertSame(422, $this->request('POST', '/workspaces', ['name' => str_repeat('x', 101)], [], $owner)->getStatusCode());
        self::assertSame(422, $this->request('POST', '/workspaces', ['name' => "a\x07b"], [], $owner)->getStatusCode());
        self::assertSame(422, $this->request('PATCH', '/workspaces/' . $ws['id'], ['folderId' => null], [], $owner)->getStatusCode());
    }

    public function testFolderRulesForeignIdsAndAgent(): void
    {
        $ownerId = $this->createUser();
        $owner = $this->login($ownerId);
        $otherId = $this->createUser('active', 'other@example.org');
        $other = $this->login($otherId);
        $ws = $this->workspace($owner);
        $link = $this->link($owner, $ws['id']);

        // fremde IDs → 404, ohne Unterschied
        foreach ([
            ['GET', '/workspaces/' . $ws['id'], null],
            ['PATCH', '/workspaces/' . $ws['id'], ['name' => 'x']],
            ['DELETE', '/workspaces/' . $ws['id'], null],
            ['GET', '/workspaces/' . $ws['id'] . '/activity', null],
            ['POST', '/workspaces/' . $ws['id'] . '/links', ['label' => 'x', 'canUpload' => true, 'canView' => true]],
            ['PATCH', '/workspace-links/' . $link['id'], ['label' => 'x']],
            ['DELETE', '/workspace-links/' . $link['id'], null],
        ] as [$method, $path, $body]) {
            $this->assertError($this->request($method, $path, $body, [], $other), 404, 'not_found');
        }
        self::assertSame([], $this->getJson('/workspaces', $other)['workspaces']);

        // Zielordner: fremd, Datei, Papierkorb, nur als Mitglied sichtbar
        $foreign = $this->mkdir($other, 'Fremd');
        $this->assertError($this->request('POST', '/workspaces', ['name' => 'x', 'folderId' => $foreign['id']], [], $owner), 404, 'not_found');
        $file = $this->uploadFile($owner, 'inhalt', 'datei.txt');
        $this->assertError($this->request('POST', '/workspaces', ['name' => 'x', 'folderId' => $file['id']], [], $owner), 409, 'conflict');
        $trashed = $this->mkdir($owner, 'Weg');
        $this->request('DELETE', '/files/nodes/' . $trashed['id'], null, [], $owner);
        $this->assertError($this->request('POST', '/workspaces', ['name' => 'x', 'folderId' => $trashed['id']], [], $owner), 409, 'conflict');
        $shared = $this->mkdir($other, 'Geteilt');
        $this->share($other, $shared['id'], 'test@example.org', 'editor', $owner);
        $this->assertError($this->request('POST', '/workspaces', ['name' => 'x', 'folderId' => $shared['id']], [], $owner), 404, 'not_found');

        // Agent-Token → 403
        $session = (string) $this->db->value('SELECT id FROM sessions WHERE user_id = ? ORDER BY created_at DESC LIMIT 1', [$ownerId]);
        $agentToken = $this->login($ownerId, 'PC');
        $agentSession = (string) $this->db->value('SELECT id FROM sessions WHERE user_id = ? AND id <> ? ORDER BY created_at DESC LIMIT 1', [$ownerId, $session]);
        $this->db->exec("INSERT INTO devices (user_id, session_id, name, platform, kind, settings) VALUES (?, ?, 'PC', 'windows', 'desktop', '{}')", [$ownerId, $agentSession]);
        $this->assertError($this->request('GET', '/workspaces', null, [], $agentToken), 403, 'forbidden');
        $this->assertError($this->request('POST', '/workspaces/' . $ws['id'] . '/links', ['label' => 'x', 'canUpload' => true, 'canView' => true], [], $agentToken), 403, 'forbidden');

        // Obergrenze 100 Workspaces
        $this->db->exec("INSERT INTO workspaces (owner_id, name) SELECT ?, 'w' || g FROM generate_series(1, 99) g", [$ownerId]);
        $this->assertError($this->request('POST', '/workspaces', ['name' => 'zu viel'], [], $owner), 409, 'conflict');
    }

    public function testLinkValidationAndUrlStaysRetrievable(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        $path = '/workspaces/' . $ws['id'] . '/links';
        $this->assertError($this->request('POST', $path, ['label' => 'x', 'canUpload' => false, 'canView' => false], [], $owner), 422, 'validation_failed');
        $this->assertError($this->request('POST', $path, ['label' => '', 'canUpload' => true, 'canView' => false], [], $owner), 422, 'validation_failed');
        $this->assertError($this->request('POST', $path, ['label' => 'x', 'canUpload' => true, 'canView' => false, 'password' => 'kurz'], [], $owner), 422, 'validation_failed');
        $this->assertError($this->request('POST', $path, ['label' => 'x', 'canUpload' => true, 'canView' => false, 'expiresAt' => '2020-01-01T00:00:00Z'], [], $owner), 422, 'validation_failed');
        $this->assertError($this->request('POST', $path, ['label' => 'x', 'canUpload' => true, 'canView' => false, 'maxFileBytes' => 1000], [], $owner), 422, 'validation_failed');
        $this->assertError($this->request('POST', $path, ['label' => 'x', 'canUpload' => true, 'canView' => false, 'maxFileBytes' => 60 * 1024 ** 3], [], $owner), 422, 'validation_failed');

        $link = $this->link($owner, $ws['id'], ['password' => 'geheim-123', 'expiresAt' => '2099-01-01T00:00:00Z']);
        self::assertSame(5368709120, $link['maxFileBytes']);
        self::assertTrue($link['passwordProtected']);
        self::assertSame('2099-01-01T00:00:00Z', $link['expiresAt']);
        self::assertArrayNotHasKey('password', $link);
        // in der DB: nur Hash und verschlüsseltes Token, Passwort als Argon2id
        $row = $this->db->one('SELECT token_hash, token_sealed, password_hash FROM workspace_links WHERE id = ?', [$link['id']]);
        self::assertNotNull($row);
        self::assertSame(hash('sha256', $link['token'], true), $row['token_hash']);
        self::assertStringNotContainsString($link['token'], (string) $row['token_sealed']);
        self::assertStringStartsWith('$argon2id$', (string) $row['password_hash']);

        $again = $this->getJson('/workspaces/' . $ws['id'], $owner);
        self::assertSame($link['url'], $again['links'][0]['url']);
        self::assertSame(1, $again['activeLinks']);

        // PATCH: nur aktive Links, mindestens ein Recht
        $res = $this->request('PATCH', '/workspace-links/' . $link['id'], ['label' => 'Familie', 'canView' => true, 'maxFileBytes' => 2 * 1024 ** 2, 'expiresAt' => null], [], $owner);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $patched = $this->json($res);
        self::assertSame(['Familie', true, 2097152, null], [$patched['label'], $patched['canView'], $patched['maxFileBytes'], $patched['expiresAt']]);
        $this->assertError($this->request('PATCH', '/workspace-links/' . $link['id'], ['canUpload' => false, 'canView' => false], [], $owner), 422, 'validation_failed');
        // Widerruf; schon widerrufen → ebenfalls 204
        $first = $this->request('DELETE', '/workspace-links/' . $link['id'], null, [], $owner)->getStatusCode();
        $second = $this->request('DELETE', '/workspace-links/' . $link['id'], null, [], $owner)->getStatusCode();
        self::assertSame([204, 204], [$first, $second]);
        $this->assertError($this->request('PATCH', '/workspace-links/' . $link['id'], ['label' => 'x'], [], $owner), 409, 'conflict');
        // widerrufene Links danach
        $active = $this->link($owner, $ws['id'], ['label' => 'Neu']);
        $links = $this->getJson('/workspaces/' . $ws['id'], $owner)['links'];
        self::assertSame([$active['id'], $link['id']], array_column($links, 'id'));
        self::assertNotNull($links[1]['revokedAt']);
    }

    public function testTokensSurviveKeyRotation(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        $link = $this->link($owner, $ws['id']);
        $created = !is_file(POLDER_TEST_TMP . '/keys/kek-2');
        if ($created) {
            KeyRing::generate(POLDER_TEST_TMP . '/keys', 2);
        }
        try {
            self::assertSame(1, $this->c->get(KeyRotator::class)->rotate(2)['workspaceTokens']);
            self::assertSame(2, (int) $this->db->value('SELECT kek_version FROM workspace_links WHERE id = ?', [$link['id']]));
            self::assertSame($link['url'], $this->getJson('/workspaces/' . $ws['id'], $owner)['links'][0]['url']);
            self::assertSame(200, $this->pub('GET', '', $link['token'])->getStatusCode());
        } finally {
            if ($created) {
                @unlink(POLDER_TEST_TMP . '/keys/kek-2');
            }
        }
    }

    // --- Öffentlicher Zugriff -------------------------------------------------------------------

    public function testPublicInfoWithoutAccountAndInvalidLinks(): void
    {
        $ownerId = $this->createUser();
        $owner = $this->login($ownerId);
        $ws = $this->workspace($owner);
        $link = $this->link($owner, $ws['id'], ['canView' => true]);

        // ohne Token, falsches Token, Bearer statt Link-Token → 404
        $this->assertError($this->request('GET', '/public/workspace'), 404, 'not_found');
        $this->assertError($this->pub('GET', '', 'lws_' . str_repeat('A', 43)), 404, 'not_found');
        $this->assertError($this->request('GET', '/public/workspace', null, [], $owner), 404, 'not_found');

        $res = $this->pub('GET', '', $link['token']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('noindex', $res->getHeaderLine('X-Robots-Tag'));
        self::assertSame([
            'name' => 'Hochzeit Anna & Ben', 'ownerName' => 'Test', 'canUpload' => true, 'canView' => true,
            'passwordRequired' => false, 'unlocked' => true, 'expiresAt' => null, 'maxFileBytes' => 5368709120,
            'attributionEnabled' => false, 'usageRights' => ['enabled' => false, 'text' => null, 'textId' => null],
        ], $this->json($res));

        // abgelaufen
        $this->db->exec("UPDATE workspace_links SET expires_at = now() - interval '1 second' WHERE id = ?", [$link['id']]);
        $this->assertError($this->pub('GET', '', $link['token']), 404, 'not_found');
        $this->db->exec('UPDATE workspace_links SET expires_at = NULL WHERE id = ?', [$link['id']]);
        // Zielordner im Papierkorb (auch über einen Vorfahren)
        $workspacesFolder = (string) $this->db->value("SELECT id FROM file_nodes WHERE name = 'Workspaces'");
        $this->request('DELETE', "/files/nodes/$workspacesFolder", null, [], $owner);
        $this->assertError($this->pub('GET', '', $link['token']), 404, 'not_found');
        $this->request('POST', "/files/nodes/$workspacesFolder/restore", [], [], $owner);
        self::assertSame(200, $this->pub('GET', '', $link['token'])->getStatusCode());
        // Konto gesperrt
        $this->db->exec("UPDATE users SET status = 'blocked' WHERE id = ?", [$ownerId]);
        $this->assertError($this->pub('GET', '', $link['token']), 404, 'not_found');
        $this->db->exec("UPDATE users SET status = 'active' WHERE id = ?", [$ownerId]);
        // Ordner endgültig gelöscht: Workspace zeigt folder null, Link ungültig
        $this->db->exec('UPDATE workspaces SET folder_id = NULL WHERE id = ?', [$ws['id']]);
        $this->assertError($this->pub('GET', '', $link['token']), 404, 'not_found');
        self::assertNull($this->getJson('/workspaces/' . $ws['id'], $owner)['folder']);
        $this->assertError($this->request('POST', '/workspaces/' . $ws['id'] . '/links', ['label' => 'x', 'canUpload' => true, 'canView' => true], [], $owner), 409, 'conflict');
    }

    public function testFolderPurgeSetsFolderNull(): void
    {
        $owner = $this->login($this->createUser());
        $folder = $this->mkdir($owner, 'Ziel');
        $ws = $this->workspace($owner, 'W', $folder['id']);
        $link = $this->link($owner, $ws['id']);
        $this->request('DELETE', '/files/nodes/' . $folder['id'], null, [], $owner);
        self::assertSame(204, $this->request('DELETE', '/files/trash/' . $folder['id'], null, [], $owner)->getStatusCode());
        self::assertNull($this->getJson('/workspaces/' . $ws['id'], $owner)['folder']);
        $this->assertError($this->pub('GET', '', $link['token']), 404, 'not_found');
    }

    public function testViewOnlySubtreeWithoutTrash(): void
    {
        $owner = $this->login($this->createUser());
        $other = $this->login($this->createUser('active', 'other@example.org'));
        $target = $this->mkdir($owner, 'Ziel');
        $sub = $this->mkdir($owner, 'Sub', $target['id']);
        $inner = $this->uploadFile($owner, 'innen', 'innen.txt', $sub['id']);
        $a = $this->uploadFile($owner, 'aaa', 'a.txt', $target['id']);
        $gone = $this->uploadFile($owner, 'weg', 'weg.txt', $target['id']);
        $this->request('DELETE', '/files/nodes/' . $gone['id'], null, [], $owner);
        $outside = $this->mkdir($owner, 'Draußen');
        $secret = $this->uploadFile($owner, 'geheim', 'geheim.txt', $outside['id']);
        $foreign = $this->uploadFile($other, 'fremd', 'fremd.txt');
        $ws = $this->workspace($owner, 'W', $target['id']);
        $link = $this->link($owner, $ws['id'], ['canUpload' => false, 'canView' => true]);
        $t = $link['token'];

        $root = $this->json($this->pub('GET', '/folders/root/children', $t));
        self::assertSame([], $root['path']);
        self::assertSame(['Sub', 'a.txt'], array_column($root['items'], 'name'));
        self::assertSame(['id', 'kind', 'name', 'size', 'mimeType', 'modifiedAt', 'childCount', 'attribution', 'preview'], array_keys($root['items'][0]));
        self::assertSame(1, $root['items'][0]['childCount']);
        $subList = $this->json($this->pub('GET', '/folders/' . $sub['id'] . '/children', $t));
        self::assertSame([['id' => $sub['id'], 'name' => 'Sub']], $subList['path']);
        self::assertSame(['innen.txt'], array_column($subList['items'], 'name'));
        // Zielordner selbst per ID = root
        self::assertSame(['Sub', 'a.txt'], array_column($this->json($this->pub('GET', '/folders/' . $target['id'] . '/children', $t))['items'], 'name'));

        // außerhalb, Elternordner, fremd, Papierkorb, Datei statt Ordner, Unsinn → 404
        foreach ([$outside['id'], $secret['id'], $foreign['id'], $gone['id'], $a['id'], '00000000-0000-0000-0000-000000000000', 'nicht-uuid'] as $id) {
            $this->assertError($this->pub('GET', "/folders/$id/children", $t), 404, 'not_found');
        }
        foreach ([$outside['id'], $secret['id'], $foreign['id'], $gone['id']] as $id) {
            $this->assertError($this->pub('POST', "/nodes/$id/download", $t), 404, 'not_found');
        }
        // Teilbaum verlassen durch Verschieben: danach unsichtbar
        $this->request('PATCH', '/files/nodes/' . $inner['id'], ['parentId' => $outside['id']], [], $owner);
        self::assertSame([], $this->json($this->pub('GET', '/folders/' . $sub['id'] . '/children', $t))['items']);
        $this->assertError($this->pub('POST', '/nodes/' . $inner['id'] . '/download', $t), 404, 'not_found');
        // Unterordner im Papierkorb: weder Liste noch Inhalt
        $this->request('PATCH', '/files/nodes/' . $inner['id'], ['parentId' => $sub['id']], [], $owner);
        $this->request('DELETE', '/files/nodes/' . $sub['id'], null, [], $owner);
        $this->assertError($this->pub('GET', '/folders/' . $sub['id'] . '/children', $t), 404, 'not_found');
        $this->assertError($this->pub('POST', '/nodes/' . $inner['id'] . '/download', $t), 404, 'not_found');

        // Ansehen-Link darf nicht hochladen
        $this->assertError($this->linkUpload($t, 'x', 'x.txt'), 403, 'forbidden');
    }

    public function testUploadOnlySeesNothing(): void
    {
        $owner = $this->login($this->createUser());
        $target = $this->mkdir($owner, 'Ziel');
        $existing = $this->uploadFile($owner, 'alt', 'a.txt', $target['id']);
        $ws = $this->workspace($owner, 'W', $target['id']);
        $t = $this->link($owner, $ws['id'])['token'];
        $info = $this->json($this->pub('GET', '', $t));
        self::assertFalse($info['canView']);

        // Liste/Download/Vorschau: immer 403, egal ob der Knoten existiert oder nicht
        $responses = [];
        foreach ([$existing['id'], '00000000-0000-0000-0000-000000000000', 'root'] as $id) {
            foreach ([['GET', "/folders/$id/children"], ['POST', "/nodes/$id/download"], ['GET', "/nodes/$id/thumb"]] as [$m, $p]) {
                $res = $this->pub($m, $p, $t);
                $this->assertError($res, 403, 'forbidden');
                $responses[$p === "/folders/$id/children" ? 'c' : ($m === 'POST' ? 'd' : 't')][] = (string) $res->getBody();
            }
        }
        foreach ($responses as $bodies) {
            self::assertCount(1, array_unique($bodies));
        }

        // Upload mit vorhandenem Namen: Antwort wie bei einem freien Namen, Eigentümer bekommt „a (2).txt“
        $open1 = $this->pub('POST', '/uploads', $t, ['name' => 'a.txt', 'size' => 3, 'sha256' => hash('sha256', 'neu')]);
        $open2 = $this->pub('POST', '/uploads', $t, ['name' => 'frei.txt', 'size' => 3, 'sha256' => hash('sha256', 'neu')]);
        self::assertSame(array_keys($this->json($open1)), array_keys($this->json($open2)));
        self::assertSame($this->json($open1)['offset'], $this->json($open2)['offset']);
        $res = $this->linkUpload($t, 'neu', 'a.txt');
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(['name' => 'a.txt', 'size' => 3], $this->json($res));
        self::assertEqualsCanonicalizing(['a (2).txt', 'a.txt'], $this->ownerNames($target['id'], $owner));
    }

    public function testUploadsNeverOverwriteAndCreateFoldersSafely(): void
    {
        $owner = $this->login($this->createUser());
        $target = $this->mkdir($owner, 'Ziel');
        $existing = $this->uploadFile($owner, 'alt', 'Foto.jpg', $target['id']);
        $this->mkdir($owner, 'Vorhanden', $target['id']);
        $this->uploadFile($owner, 'datei', 'Belegt', $target['id']);
        $ws = $this->workspace($owner, 'W', $target['id']);
        $link = $this->link($owner, $ws['id'], ['canView' => true, 'label' => 'Gäste']);
        $t = $link['token'];

        // gleicher Name → „(2)“, nie eine neue Version; der Hochladende (mit Ansehen-Recht) erfährt den echten Namen
        $res = $this->linkUpload($t, 'neu', 'Foto.jpg', null, ['uploaderName' => 'Anna']);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame(['name' => 'Foto (2).jpg', 'size' => 3], $this->json($res));
        self::assertCount(1, $this->getJson('/files/nodes/' . $existing['id'] . '/versions', $owner)['versions']);
        // gleicher Inhalt wie vorhanden: trotzdem übertragen (keine „exists“-Abkürzung), wieder „(3)“
        $open = $this->pub('POST', '/uploads', $t, ['name' => 'Foto.jpg', 'size' => 3, 'sha256' => hash('sha256', 'alt')]);
        self::assertSame(201, $open->getStatusCode());
        self::assertArrayNotHasKey('status', $this->json($open));
        self::assertSame(0, $this->json($open)['offset']);
        self::assertSame('Foto (3).jpg', $this->json($this->linkUpload($t, 'alt', 'Foto.jpg'))['name']);
        // intern derselbe Blob
        self::assertSame(1, (int) $this->db->value("SELECT count(DISTINCT v.blob_id) FROM file_versions v JOIN file_nodes n ON n.id = v.node_id WHERE n.name IN ('Foto.jpg', 'Foto (3).jpg')"));

        $node = $this->db->one("SELECT n.origin, n.created_by, v.created_by AS v_by, v.device_name, v.session_id FROM file_nodes n JOIN file_versions v ON v.id = n.current_version_id WHERE n.name = 'Foto (2).jpg'");
        self::assertNotNull($node);
        $ownerId = (int) $this->db->value('SELECT owner_id FROM file_nodes WHERE id = ?', [$target['id']]);
        self::assertSame(['workspace', $ownerId, $ownerId, 'Workspace-Link: Gäste – Anna', null], [$node['origin'], (int) $node['created_by'], (int) $node['v_by'], $node['device_name'], $node['session_id']]);

        // Unterordner: anlegen, wiederverwenden, Datei mit gleichem Namen → „Belegt (2)“
        self::assertSame(201, $this->linkUpload($t, 'x1', 'x.txt', 'Neu/Tief')->getStatusCode());
        self::assertSame(201, $this->linkUpload($t, 'x2', 'y.txt', 'neu/tief')->getStatusCode());
        self::assertSame(201, $this->linkUpload($t, 'x3', 'z.txt', 'Vorhanden')->getStatusCode());
        self::assertSame(201, $this->linkUpload($t, 'x4', 'w.txt', 'Belegt\\Unten')->getStatusCode());
        self::assertEqualsCanonicalizing(
            ['Belegt (2)', 'Neu', 'Vorhanden', 'Belegt', 'Foto (2).jpg', 'Foto (3).jpg', 'Foto.jpg'],
            $this->ownerNames($target['id'], $owner),
        );
        $neu = (string) $this->db->value("SELECT id FROM file_nodes WHERE name = 'Neu'");
        $tief = (string) $this->db->value("SELECT id FROM file_nodes WHERE name = 'Tief' AND parent_id = ?", [$neu]);
        self::assertSame(['x.txt', 'y.txt'], $this->names($tief, $owner));
        self::assertSame('workspace', $this->db->value('SELECT origin FROM file_nodes WHERE id = ?', [$neu]));

        // Pfadmanipulation und Tiefe
        foreach (['../x', 'a/./b', 'a/..', str_repeat('a/', 11)] as $bad) {
            $this->assertError($this->pub('POST', '/uploads', $t, ['name' => 'f.txt', 'relativePath' => $bad, 'size' => 1, 'sha256' => hash('sha256', 'f')]), 422, 'validation_failed');
        }
        self::assertSame(201, $this->pub('POST', '/uploads', $t, ['name' => 'f.txt', 'relativePath' => str_repeat('a/', 10), 'size' => 1, 'sha256' => hash('sha256', 'f')])->getStatusCode());
        foreach (['../f.txt', 'a/b.txt', '..', "x\x01y"] as $bad) {
            $this->assertError($this->pub('POST', '/uploads', $t, ['name' => $bad, 'size' => 1, 'sha256' => hash('sha256', 'f')]), 422, 'validation_failed');
        }
        // 0 Byte
        $res = $this->linkUpload($t, '', 'leer.txt');
        self::assertSame(['name' => 'leer.txt', 'size' => 0], $this->json($res));

        $l = $this->getJson('/workspaces/' . $ws['id'], $owner)['links'][0];
        self::assertSame(7, $l['uploadCount']);
        self::assertSame(3 + 3 + 2 * 4, $l['uploadBytes']);
        self::assertNotNull($l['lastUsedAt']);
    }

    public function testUploadsBoundToLinkAndRevocationIsImmediate(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        $a = $this->link($owner, $ws['id'], ['label' => 'A']);
        $b = $this->link($owner, $ws['id'], ['label' => 'B']);
        $id = $this->openLinkUpload($a['token'], 'inhalt', 'f.txt');

        // anderer Link, Eigentümer über /uploads, ohne Token → 404
        $this->assertError($this->pub('GET', "/uploads/$id", $b['token']), 404, 'not_found');
        self::assertSame(404, $this->pub('HEAD', "/uploads/$id", $b['token'])->getStatusCode());
        $this->assertError($this->pub('PATCH', "/uploads/$id", $b['token'], 'inhalt', null, ['Upload-Offset' => '0']), 404, 'not_found');
        $this->assertError($this->pub('POST', "/uploads/$id/complete", $b['token']), 404, 'not_found');
        $this->assertError($this->request('GET', "/uploads/$id", null, [], $owner), 404, 'not_found');
        $this->assertError($this->request('PATCH', "/uploads/$id", 'inhalt', ['Upload-Offset' => '0'], $owner), 404, 'not_found');
        $this->assertError($this->request('POST', "/uploads/$id/complete", null, [], $owner), 404, 'not_found');
        $this->assertError($this->request('PATCH', "/public/workspace/uploads/$id", 'inhalt', ['Upload-Offset' => '0']), 404, 'not_found');

        $res = $this->pub('PATCH', "/uploads/$id", $a['token'], 'inh', null, ['Upload-Offset' => '0']);
        self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
        $status = $this->pub('GET', "/uploads/$id", $a['token']);
        self::assertSame(3, $this->json($status)['offset']);
        // erneuter Aufruf mit gleichem Inhalt und Ziel über denselben Link setzt fort
        $again = $this->pub('POST', '/uploads', $a['token'], ['name' => 'f.txt', 'size' => 6, 'sha256' => hash('sha256', 'inhalt')]);
        self::assertSame([$id, 3], [$this->json($again)['uploadId'], $this->json($again)['offset']]);
        // … über einen anderen Link nicht
        self::assertNotSame($id, $this->openLinkUpload($b['token'], 'inhalt', 'f.txt'));

        // Widerruf: sofort, auch für den offenen Upload
        $spool = (string) $this->db->value('SELECT spool_path FROM uploads WHERE id = ?', [$id]);
        self::assertFileExists($spool);
        self::assertSame(204, $this->request('DELETE', '/workspace-links/' . $a['id'], null, [], $owner)->getStatusCode());
        self::assertSame('aborted', $this->db->value('SELECT state FROM uploads WHERE id = ?', [$id]));
        self::assertFileDoesNotExist($spool);
        $this->assertError($this->pub('PATCH', "/uploads/$id", $a['token'], 'alt', null, ['Upload-Offset' => '3']), 404, 'not_found');
        $this->assertError($this->pub('POST', "/uploads/$id/complete", $a['token']), 404, 'not_found');
        $this->assertError($this->pub('GET', '', $a['token']), 404, 'not_found');
        self::assertSame(200, $this->pub('GET', '', $b['token'])->getStatusCode());
    }

    public function testRevokeWinsAgainstCompleteInTransaction(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        $a = $this->link($owner, $ws['id']);
        $id = $this->openLinkUpload($a['token'], 'abc', 'f.txt');
        self::assertSame(204, $this->pub('PATCH', "/uploads/$id", $a['token'], 'abc', null, ['Upload-Offset' => '0'])->getStatusCode());
        // Link verliert das Recht zum Hochladen nach der Prüfung durch die Middleware: Abschluss prüft erneut
        $ctx = $this->c->get(\Polder\Workspace\WorkspaceAccess::class)->lookup($a['token']);
        self::assertNotNull($ctx);
        $this->db->exec('UPDATE workspace_links SET can_upload = false, can_view = true WHERE id = ?', [$a['id']]);
        try {
            $this->c->get(\Polder\Workspace\WorkspacePublic::class)->complete($ctx, $id);
            self::fail('404 erwartet');
        } catch (\Polder\Http\ApiException $e) {
            self::assertSame(404, $e->status);
        }
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM file_nodes WHERE name = 'f.txt'"));
    }

    public function testLimits(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        $link = $this->link($owner, $ws['id'], ['maxFileBytes' => 1048576]);
        $t = $link['token'];
        $this->assertError($this->pub('POST', '/uploads', $t, ['name' => 'gross.bin', 'size' => 1048577, 'sha256' => str_repeat('a', 64)]), 413, 'payload_too_large');
        $this->assertError($this->pub('POST', '/uploads', $t, ['name' => 'riesig.bin', 'size' => 200 * 1024 ** 3, 'sha256' => str_repeat('a', 64)]), 413, 'payload_too_large');
        $this->assertError($this->pub('POST', '/uploads', $t, ['name' => 'minus.bin', 'size' => -1, 'sha256' => str_repeat('a', 64)]), 422, 'validation_failed');
        self::assertSame(201, $this->pub('POST', '/uploads', $t, ['name' => 'ok.bin', 'size' => 1048576, 'sha256' => str_repeat('a', 64)])->getStatusCode());
        $this->assertError($this->pub('POST', '/uploads', $t, ['name' => 'leer', 'size' => 0, 'sha256' => str_repeat('a', 64)]), 422, 'validation_failed');

        // Tagesgrenzen: 2000 Dateien bzw. 200 GiB in 24 h (offene Uploads zählen mit)
        $this->db->exec(
            "INSERT INTO workspace_activity (workspace_id, link_id, action, name, size) SELECT ?, ?, 'upload', 'x', 1 FROM generate_series(1, 1998)",
            [$ws['id'], $link['id']],
        );
        self::assertSame(201, $this->pub('POST', '/uploads', $t, ['name' => 'b.bin', 'size' => 1, 'sha256' => str_repeat('b', 64)])->getStatusCode());
        $res = $this->pub('POST', '/uploads', $t, ['name' => 'c.bin', 'size' => 1, 'sha256' => str_repeat('c', 64)]);
        $this->assertError($res, 429, 'rate_limited');
        self::assertNotSame('', $res->getHeaderLine('Retry-After'));
        // Fortsetzen eines offenen Uploads zählt nicht doppelt
        self::assertSame(201, $this->pub('POST', '/uploads', $t, ['name' => 'b.bin', 'size' => 1, 'sha256' => str_repeat('b', 64)])->getStatusCode());
        // älter als 24 h zählt nicht
        $this->db->exec("UPDATE workspace_activity SET at = now() - interval '25 hours'");
        self::assertSame(201, $this->pub('POST', '/uploads', $t, ['name' => 'c.bin', 'size' => 1, 'sha256' => str_repeat('c', 64)])->getStatusCode());
        $this->db->exec(
            "INSERT INTO workspace_activity (workspace_id, link_id, action, name, size) VALUES (?, ?, 'upload', 'riesig', 214748364800 - 1048576 - 2)",
            [$ws['id'], $link['id']],
        );
        $this->assertError($this->pub('POST', '/uploads', $t, ['name' => 'd.bin', 'size' => 1, 'sha256' => str_repeat('d', 64)]), 429, 'rate_limited');
    }

    public function testPasswordSessionsAndFailureLimit(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        $this->uploadFile($owner, 'inhalt', 'a.txt', $ws['folder']['id']);
        $link = $this->link($owner, $ws['id'], ['canView' => true, 'password' => 'richtig-123']);
        $t = $link['token'];

        self::assertSame(['name' => 'Hochzeit Anna & Ben', 'passwordRequired' => true, 'unlocked' => false], $this->json($this->pub('GET', '', $t)));
        $res = $this->pub('GET', '/folders/root/children', $t);
        $this->assertError($res, 401, 'unauthorized');
        self::assertTrue($this->json($res)['error']['passwordRequired']);
        $this->assertError($this->pub('POST', '/uploads', $t, ['name' => 'f', 'size' => 1, 'sha256' => str_repeat('a', 64)]), 401, 'unauthorized');
        $this->assertError($this->pub('GET', '/folders/root/children', $t, null, 'lwss_' . str_repeat('A', 43)), 401, 'unauthorized');

        $this->assertError($this->pub('POST', '/unlock', $t, ['password' => 'falsch-123']), 403, 'forbidden');
        $res = $this->pub('POST', '/unlock', $t, ['password' => 'richtig-123']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $session = (string) $this->json($res)['session'];
        self::assertMatchesRegularExpression('/^lwss_[A-Za-z0-9_-]{43}$/', $session);
        $expires = strtotime((string) $this->json($res)['expiresAt']);
        self::assertEqualsWithDelta(time() + 12 * 3600, $expires, 60);
        self::assertTrue($this->json($this->pub('GET', '', $t, null, $session))['unlocked']);
        self::assertSame(['a.txt'], array_column($this->json($this->pub('GET', '/folders/root/children', $t, null, $session))['items'], 'name'));
        self::assertSame(201, $this->linkUpload($t, 'neu', 'b.txt', null, [], $session)->getStatusCode());
        // Sitzung gehört zu genau diesem Link
        $other = $this->link($owner, $ws['id'], ['canView' => true, 'password' => 'richtig-123']);
        $this->assertError($this->pub('GET', '/folders/root/children', $other['token'], null, $session), 401, 'unauthorized');
        // Sitzung abgelaufen
        $this->db->exec("UPDATE workspace_sessions SET expires_at = now() - interval '1 second'");
        $this->assertError($this->pub('GET', '/folders/root/children', $t, null, $session), 401, 'unauthorized');
        $this->db->exec("UPDATE workspace_sessions SET expires_at = now() + interval '1 hour'");

        // Passwortwechsel beendet Sitzungen und signierte URLs
        $url = (string) $this->json($this->pub('POST', '/nodes/root/download', $t, null, $session))['url'];
        self::assertSame(200, $this->request('GET', substr($url, strlen('/api/v1')))->getStatusCode());
        self::assertSame(200, $this->request('PATCH', '/workspace-links/' . $link['id'], ['password' => 'neues-passwort'], [], $owner)->getStatusCode());
        $this->assertError($this->pub('GET', '/folders/root/children', $t, null, $session), 401, 'unauthorized');
        $this->assertError($this->request('GET', substr($url, strlen('/api/v1'))), 404, 'not_found');
        // Passwortschutz entfernen: offen ohne Sitzung
        $res = $this->request('PATCH', '/workspace-links/' . $link['id'], ['password' => null], [], $owner);
        self::assertFalse($this->json($res)['passwordProtected']);
        self::assertSame(200, $this->pub('GET', '/folders/root/children', $t)->getStatusCode());
        $this->assertError($this->pub('POST', '/unlock', $t, ['password' => 'egal-egal']), 409, 'conflict');

        // Fehlversuchsgrenze: 10 je Link und IP in 15 min, danach 429 – auch mit richtigem Passwort
        $this->request('PATCH', '/workspace-links/' . $link['id'], ['password' => 'richtig-123'], [], $owner);
        $this->db->exec('DELETE FROM workspace_unlock_failures');
        for ($i = 0; $i < 10; $i++) {
            $this->assertError($this->pub('POST', '/unlock', $t, ['password' => 'falsch-' . $i]), 403, 'forbidden');
        }
        // in der DB nur ein HMAC der IP
        self::assertSame(32, strlen((string) $this->db->value('SELECT ip_key FROM workspace_unlock_failures LIMIT 1')));
        $res = $this->pub('POST', '/unlock', $t, ['password' => 'richtig-123']);
        $this->assertError($res, 429, 'rate_limited');
        self::assertGreaterThan(0, (int) $res->getHeaderLine('Retry-After'));
        // anderer Link ist davon unabhängig
        self::assertSame(200, $this->pub('POST', '/unlock', $other['token'], ['password' => 'richtig-123'])->getStatusCode());
        // nach Ablauf des Fensters wieder möglich
        $this->db->exec("UPDATE workspace_unlock_failures SET at = now() - interval '16 minutes'");
        self::assertSame(200, $this->pub('POST', '/unlock', $t, ['password' => 'richtig-123'])->getStatusCode());
        // Fehlversuche in der Aktivität, ohne IP
        $failed = array_values(array_filter($this->getJson('/workspaces/' . $ws['id'] . '/activity', $owner)['items'], fn (array $i): bool => $i['action'] === 'unlock_failed'));
        self::assertCount(11, $failed);
        self::assertSame(['at', 'linkId', 'linkLabel', 'action', 'name', 'size', 'uploaderName'], array_keys($failed[0]));
    }

    public function testSignedDownloads(): void
    {
        $owner = $this->login($this->createUser());
        $target = $this->mkdir($owner, 'Ziel');
        $content = random_bytes(5000);
        $file = $this->uploadFile($owner, $content, 'bild.jpg', $target['id'], ['mimeType' => 'image/jpeg']);
        $text = $this->uploadFile($owner, 'hallo', 'text.txt', $target['id']);
        $sub = $this->mkdir($owner, 'Sub', $target['id']);
        $this->uploadFile($owner, 'innen', 'innen.txt', $sub['id']);
        $ws = $this->workspace($owner, 'W', $target['id']);
        $link = $this->link($owner, $ws['id'], ['canView' => true, 'canUpload' => false]);
        $t = $link['token'];

        $res = $this->pub('POST', '/nodes/' . $file['id'] . '/download', $t);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $d = $this->json($res);
        self::assertMatchesRegularExpression('~^/api/v1/public/workspace/dl/[A-Za-z0-9_-]{104}$~', $d['url']);
        self::assertEqualsWithDelta(time() + 600, strtotime((string) $d['expiresAt']), 5);
        $path = substr((string) $d['url'], strlen('/api/v1'));

        // ohne Header
        $res = $this->request('GET', $path);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame($content, (string) $res->getBody());
        self::assertSame('"' . hash('sha256', $content) . '"', $res->getHeaderLine('ETag'));
        self::assertStringStartsWith('attachment;', $res->getHeaderLine('Content-Disposition'));
        self::assertSame("default-src 'none'; sandbox", $res->getHeaderLine('Content-Security-Policy'));
        self::assertSame('no-store', $res->getHeaderLine('Cache-Control'));
        $res = $this->request('GET', $path, null, ['Range' => 'bytes=10-19']);
        self::assertSame(206, $res->getStatusCode());
        self::assertSame(substr($content, 10, 10), (string) $res->getBody());
        self::assertSame(304, $this->request('GET', $path, null, ['If-None-Match' => '"' . hash('sha256', $content) . '"'])->getStatusCode());
        // Vorschau im Browser nur für Bilder/Videos/PDF
        self::assertStringStartsWith('inline;', $this->request('GET', $path . '?inline=1')->getHeaderLine('Content-Disposition'));
        $textUrl = substr((string) $this->json($this->pub('POST', '/nodes/' . $text['id'] . '/download', $t))['url'], strlen('/api/v1'));
        self::assertStringStartsWith('attachment;', $this->request('GET', $textUrl . '?inline=1')->getHeaderLine('Content-Disposition'));

        // Manipulation: jedes veränderte Zeichen → 404
        $sig = substr($path, strlen('/public/workspace/dl/'));
        foreach ([0, 20, 50, 103] as $pos) {
            $bad = $sig;
            $bad[$pos] = $bad[$pos] === 'A' ? 'B' : 'A';
            $this->assertError($this->request('GET', '/public/workspace/dl/' . $bad), 404, 'not_found');
        }
        $this->assertError($this->request('GET', '/public/workspace/dl/' . substr($sig, 0, 100)), 404, 'not_found');
        // andere Knoten-ID mit gültiger Signatur eines anderen Links/Knotens geht nicht: selbst signieren außerhalb des Teilbaums
        $tokens = $this->c->get(WorkspaceTokens::class);
        $outside = $this->uploadFile($owner, 'draußen', 'draussen.txt');
        $forged = $tokens->signDownload($link['id'], $outside['id'], time() + 600, 0);
        $this->assertError($this->request('GET', '/public/workspace/dl/' . $forged), 404, 'not_found');
        // abgelaufen
        $expired = $tokens->signDownload($link['id'], $file['id'], time() - 1, 0);
        $this->assertError($this->request('GET', '/public/workspace/dl/' . $expired), 404, 'not_found');
        // Ordner und root als ZIP
        $zipUrl = substr((string) $this->json($this->pub('POST', '/nodes/root/download', $t))['url'], strlen('/api/v1'));
        $res = $this->request('GET', $zipUrl);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('application/zip', $res->getHeaderLine('Content-Type'));
        $zipFile = POLDER_TEST_TMP . '/ws.zip';
        file_put_contents($zipFile, (string) $res->getBody());
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipFile) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        sort($names);
        self::assertSame(['Ziel/', 'Ziel/Sub/', 'Ziel/Sub/innen.txt', 'Ziel/bild.jpg', 'Ziel/text.txt'], $names);
        $subZip = substr((string) $this->json($this->pub('POST', '/nodes/' . $sub['id'] . '/download', $t))['url'], strlen('/api/v1'));
        self::assertSame(200, $this->request('GET', $subZip)->getStatusCode());

        // Ansehen-Recht entzogen bzw. Widerruf → 404
        $this->request('PATCH', '/workspace-links/' . $link['id'], ['canView' => false, 'canUpload' => true], [], $owner);
        $this->assertError($this->request('GET', $path), 404, 'not_found');
        $this->request('PATCH', '/workspace-links/' . $link['id'], ['canView' => true], [], $owner);
        self::assertSame(200, $this->request('GET', $path)->getStatusCode());
        $this->request('DELETE', '/workspace-links/' . $link['id'], null, [], $owner);
        $this->assertError($this->request('GET', $path), 404, 'not_found');
        $this->assertError($this->request('GET', $zipUrl), 404, 'not_found');
    }

    public function testActivityPushAndRetention(): void
    {
        $ownerId = $this->createUser();
        $owner = $this->login($ownerId);
        $ws = $this->workspace($owner, 'Hochzeit');
        $link = $this->link($owner, $ws['id'], ['canView' => true, 'label' => 'Gäste']);
        $t = $link['token'];

        self::assertSame(201, $this->linkUpload($t, 'eins', 'eins.txt', null, ['uploaderName' => '  Anna  '])->getStatusCode());
        self::assertSame(['1 file uploaded via ‘Hochzeit’'], $this->push->bodies());
        self::assertSame($ownerId, $this->push->sent[0]['user']);
        self::assertSame(['workspaceId' => $ws['id']], $this->push->sent[0]['data']);
        // innerhalb von 10 min: gesammelt, Job für das Ende des Fensters
        self::assertSame(201, $this->linkUpload($t, 'zwei', 'zwei.txt')->getStatusCode());
        self::assertSame(201, $this->linkUpload($t, 'drei', 'drei.txt')->getStatusCode());
        self::assertCount(1, $this->push->sent);
        $job = $this->db->one("SELECT payload, run_after > now() + interval '9 minutes' AS later FROM jobs WHERE type = 'workspace.notify' AND state = 'queued'");
        self::assertNotNull($job);
        self::assertTrue($job['later']);
        // zu früh ausgeführt: verschoben, nichts gesendet
        self::assertSame(['workspace.notify:retry'], $this->runJobs(['workspace.notify']));
        self::assertCount(1, $this->push->sent);
        $this->db->exec("UPDATE workspaces SET notified_at = now() - interval '11 minutes'");
        $this->db->exec("UPDATE jobs SET state = 'queued' WHERE type = 'workspace.notify'");
        self::assertSame(['workspace.notify'], $this->runJobs(['workspace.notify']));
        self::assertSame(['1 file uploaded via ‘Hochzeit’', '2 files uploaded via ‘Hochzeit’'], $this->push->bodies());

        $file = (string) $this->db->value("SELECT id FROM file_nodes WHERE name = 'eins.txt'");
        $this->pub('POST', "/nodes/$file/download", $t);
        $this->pub('POST', "/nodes/$file/download", $t); // gleiches innerhalb von 10 min nur einmal
        $this->pub('POST', '/nodes/root/download', $t);
        $items = $this->getJson('/workspaces/' . $ws['id'] . '/activity', $owner)['items'];
        self::assertSame(['zip', 'download', 'upload', 'upload', 'upload'], array_column($items, 'action'));
        self::assertSame(['Gäste'], array_values(array_unique(array_column($items, 'linkLabel'))));
        self::assertSame(['name' => 'eins.txt', 'size' => 4, 'uploaderName' => 'Anna'], array_intersect_key($items[4], ['name' => 0, 'size' => 0, 'uploaderName' => 0]));
        self::assertSame(2, count($this->getJson('/workspaces/' . $ws['id'] . '/activity?limit=2', $owner)['items']));
        $columns = array_column($this->db->all("SELECT column_name FROM information_schema.columns WHERE table_name = 'workspace_activity'"), 'column_name');
        self::assertSame([], array_values(array_filter($columns, fn (string $c): bool => str_contains($c, 'ip'))));

        // Aufräumen: älter als 90 Tage
        $this->db->exec("UPDATE workspace_activity SET at = now() - interval '91 days' WHERE action = 'zip'");
        $this->c->get(MaintenanceCleanupHandler::class)->handle([]);
        self::assertSame(4, (int) $this->db->value('SELECT count(*) FROM workspace_activity'));
    }

    public function testDeleteWorkspaceKeepsFolderAndRevokesLinks(): void
    {
        $owner = $this->login($this->createUser());
        $ws = $this->workspace($owner);
        $link = $this->link($owner, $ws['id'], ['canView' => true]);
        self::assertSame(201, $this->linkUpload($link['token'], 'x', 'x.txt')->getStatusCode());
        $open = $this->openLinkUpload($link['token'], 'offen', 'o.txt');
        $url = substr((string) $this->json($this->pub('POST', '/nodes/root/download', $link['token']))['url'], strlen('/api/v1'));

        self::assertSame(204, $this->request('DELETE', '/workspaces/' . $ws['id'], null, [], $owner)->getStatusCode());
        $this->assertError($this->request('GET', '/workspaces/' . $ws['id'], null, [], $owner), 404, 'not_found');
        $this->assertError($this->pub('GET', '', $link['token']), 404, 'not_found');
        $this->assertError($this->request('GET', $url), 404, 'not_found');
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM uploads WHERE id = ? AND state = 'open'", [$open]));
        self::assertSame(['x.txt'], $this->names($ws['folder']['id'], $owner));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM workspace_links'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM workspace_activity'));
    }

    public function testCliListAndRevoke(): void
    {
        $ownerId = $this->createUser();
        $owner = $this->login($ownerId);
        $ws = $this->workspace($owner, 'Kunden');
        $link = $this->link($owner, $ws['id'], ['label' => 'Upload Kunde']);
        $id = $this->openLinkUpload($link['token'], 'offen', 'o.txt');

        [$code, $out] = $this->cli(['workspace:list', '--user=' . $ownerId]);
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Kunden', $out);
        self::assertStringContainsString('Upload Kunde', $out);
        self::assertStringContainsString('aktiv', $out);
        self::assertStringNotContainsString($link['token'], $out);
        self::assertSame(2, $this->cli(['workspace:link', 'revoke', 'kaputt'])[0]);
        self::assertSame(1, $this->cli(['workspace:link', 'revoke', '00000000-0000-0000-0000-000000000000'])[0]);
        [$code, $out] = $this->cli(['workspace:link', 'revoke', $link['id']]);
        self::assertSame(0, $code, $out);
        $this->assertError($this->pub('GET', '', $link['token']), 404, 'not_found');
        self::assertSame('aborted', $this->db->value('SELECT state FROM uploads WHERE id = ?', [$id]));
        self::assertStringContainsString('widerrufen', $this->cli(['workspace:list'])[1]);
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
}
