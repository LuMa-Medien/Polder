<?php

declare(strict_types=1);

namespace Polder\Tests\Backup;

/**
 * Ein (gestohlenes) Agent-Token betrifft nur sein Gerät: Es darf die Datei-Synchronisation und die Geräte-Endpunkte
 * nutzen, die polder-agent braucht, aber keine Nutzer-Endpunkte (Fotos, Sitzungen, Freigaben, endgültiges Löschen).
 */
final class AgentScopeTest extends BackupTestCase
{
    public function testAgentTokenCannotUseUserEndpoints(): void
    {
        $user = $this->createUser();
        $web = $this->login($user, 'Browser');
        $agent = $this->pairAgent($web);
        $other = $this->pairAgent($web, 'Server', 'server');
        $mediaId = $this->uploadViaApi($web, random_bytes(2000));
        $folder = $this->json($this->request('POST', '/files/folders', ['name' => 'Geteilt'], [], $web))['id'];
        $webSession = $this->json($this->request('GET', '/sessions', null, [], $web))['sessions'][0]['id'];
        $otherSession = (string) $this->db->value('SELECT session_id FROM devices WHERE id = ?', [$other['device']]);
        $any = '00000000-0000-4000-8000-000000000000';

        $denied = [
            ['GET', '/sessions', null],
            ['DELETE', '/sessions/' . $webSession, null],
            ['DELETE', '/sessions/' . $otherSession, null],
            ['PUT', '/sessions/current/fcm-token', ['token' => 'x']],
            ['GET', '/media', null],
            ['GET', '/media/' . $mediaId . '/original', null],
            ['DELETE', '/media/' . $mediaId, null],
            ['POST', '/trash/empty', null],
            ['DELETE', '/trash/' . $mediaId, null],
            ['POST', '/uploads', ['sha256' => str_repeat('a', 64), 'size' => 1]],
            ['GET', '/sync/changes', null],
            ['GET', '/admin/storage', null],
            ['POST', '/files/nodes/' . $folder . '/shares', ['email' => 'fremd@example.org', 'role' => 'editor']],
            ['GET', '/files/nodes/' . $folder . '/shares', null],
            ['POST', '/invitations/accept-token', ['token' => 'abc']],
            ['POST', '/files/trash/empty', null],
            ['DELETE', '/files/trash/' . $folder, null],
            ['GET', '/devices/' . $other['device'] . '/runs', null],
            ['POST', '/backup/unlock', ['password' => 'geheim-geheim-123']],
            ['GET', '/devices/pair/ABCD-2345', null],
            ['GET', '/files/nodes/' . $any . '/zip', null],
        ];
        foreach ($denied as [$method, $path, $body]) {
            $res = $this->request($method, $path, $body, [], $agent['token']);
            self::assertSame(403, $res->getStatusCode(), "$method $path: " . $res->getBody());
            self::assertSame('forbidden', $this->json($res)['error']['code'] ?? null, "$method $path");
        }

        // nichts davon hat gewirkt
        self::assertSame(200, $this->request('GET', '/me', null, [], $web)->getStatusCode());
        self::assertNull($this->db->value('SELECT revoked_at FROM sessions WHERE id = ?', [$otherSession]));
        self::assertNull($this->db->value('SELECT trashed_at FROM media WHERE id = ?', [$mediaId]));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM share_members'));
    }

    public function testAgentTokenKeepsWhatPolderAgentNeeds(): void
    {
        $user = $this->createUser();
        $web = $this->login($user, 'Browser');
        $agent = $this->pairAgent($web);
        $t = $agent['token'];

        self::assertSame(200, $this->request('GET', '/me', null, [], $t)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/devices', null, [], $t)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/devices/' . $agent['device'], null, [], $t)->getStatusCode());
        $res = $this->request('PATCH', '/devices/' . $agent['device'], ['settings' => ['syncFolders' => []]], [], $t);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());

        // Datei-Synchronisation: Ordner, Liste, Änderungen, Hochladen, Inhalt, Papierkorb
        $res = $this->request('POST', '/files/folders/ensure', ['path' => 'Sync/PC'], [], $t);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $folder = (string) $this->json($res)['id'];
        self::assertSame(200, $this->request('GET', '/files/folders/' . $folder . '/children', null, [], $t)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/files/changes', null, [], $t)->getStatusCode());
        $content = 'Hallo Sync';
        $res = $this->request('POST', '/files/uploads', [
            'parentId' => $folder, 'name' => 'a.txt', 'size' => strlen($content), 'sha256' => hash('sha256', $content),
        ], [], $t);
        self::assertContains($res->getStatusCode(), [200, 201], (string) $res->getBody());
        $up = $this->json($res);
        if (isset($up['uploadId'])) {
            $res = $this->request('PATCH', '/uploads/' . $up['uploadId'], $content, ['Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream'], $t);
            self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
            self::assertSame(200, $this->request('HEAD', '/uploads/' . $up['uploadId'], null, [], $t)->getStatusCode());
            $res = $this->request('POST', '/uploads/' . $up['uploadId'] . '/complete', [], [], $t);
            self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
            $fileId = (string) $this->json($res)['file']['id'];
        } else {
            $fileId = (string) $up['file']['id'];
        }
        $res = $this->request('GET', '/files/nodes/' . $fileId . '/content', null, [], $t);
        self::assertSame(200, $res->getStatusCode());
        self::assertSame(200, $this->request('GET', '/files/nodes/' . $fileId, null, [], $t)->getStatusCode());
        $res = $this->request('DELETE', '/files/nodes/' . $fileId, null, [], $t);
        self::assertContains($res->getStatusCode(), [200, 204], (string) $res->getBody());

        // Agent-Endpunkte und Abmelden bleiben
        self::assertSame(200, $this->request('GET', '/agent/config', null, [], $t)->getStatusCode());
        self::assertSame(204, $this->request('POST', '/auth/logout', null, [], $t)->getStatusCode());
        self::assertSame(401, $this->request('GET', '/me', null, [], $t)->getStatusCode());
    }

    public function testRevokedDeviceSessionStaysRestricted(): void
    {
        // Eine (theoretisch noch gültige) Sitzung eines entfernten Geräts bekommt keine Nutzerrechte zurück
        $user = $this->createUser();
        $web = $this->login($user, 'Browser');
        $agent = $this->pairAgent($web);
        $this->db->exec('UPDATE devices SET revoked_at = now() WHERE id = ?', [$agent['device']]);
        $res = $this->request('GET', '/sessions', null, [], $agent['token']);
        self::assertSame(403, $res->getStatusCode(), (string) $res->getBody());
    }
}
