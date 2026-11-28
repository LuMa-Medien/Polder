<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

/**
 * Limits für Dateien, Freigaben und Fotos (docs/API.md „Rechte, Rollen und Limits“): nur Neues wird blockiert, was schon
 * über dem Limit liegt, bleibt; Limits sind je Konto überschreibbar und zählen nur für den Eigentümer.
 */
final class AccessLimitsFilesTest extends FilesTestCase
{
    private int $user;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->createUser('active', 'u@example.org');
        $this->token = $this->login($this->user);
    }

    /** @param array<string, int|null> $limits */
    private function limits(array $limits): void
    {
        $this->db->exec('UPDATE users SET limit_overrides = ?::jsonb WHERE id = ?', [json_encode((object) $limits), $this->user]);
    }

    private function assertLimit(\Psr\Http\Message\ResponseInterface $res, string $limit, int $value): void
    {
        $this->assertError($res, 409, 'limit_reached');
        $e = $this->json($res)['error'];
        self::assertSame($limit, $e['limit']);
        self::assertSame($value, $e['value']);
        self::assertIsInt($e['used']);
    }

    public function testDriveStorageLimitBlocksOnlyNewUploads(): void
    {
        $first = $this->uploadFile($this->token, str_repeat('a', 600), 'eins.bin');
        self::assertSame('eins.bin', $first['name']);
        $this->limits(['storageDriveBytes' => 1000]);
        // 600 + 300 passt, 600 + 500 nicht
        $this->uploadFile($this->token, str_repeat('b', 300), 'zwei.bin');
        $res = $this->uploadFileRaw($this->token, str_repeat('c', 500), 'drei.bin');
        $this->assertLimit($res, 'storageDriveBytes', 1000);
        self::assertGreaterThanOrEqual(900, $this->json($res)['error']['used']);
        // Limit unter die Belegung senken: vorhandene Dateien bleiben les- und löschbar, jede neue Datei ist blockiert
        $this->limits(['storageDriveBytes' => 100]);
        self::assertSame(200, $this->request('GET', '/files/folders/root/children', null, [], $this->token)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/files/nodes/' . $first['id'] . '/content', null, [], $this->token)->getStatusCode());
        $this->assertLimit($this->uploadFileRaw($this->token, 'x', 'klein.bin'), 'storageDriveBytes', 100);
        // /me zeigt Nutzung über dem Limit
        $me = $this->json($this->request('GET', '/me', null, [], $this->token));
        self::assertGreaterThan(100, $me['limits']['storageDriveBytes']['used']);
        self::assertSame(100, $me['limits']['storageDriveBytes']['limit']);
        // null = unbegrenzt hebt die Sperre auf
        $this->limits(['storageDriveBytes' => null]);
        $this->uploadFile($this->token, str_repeat('d', 5000), 'gross.bin');
    }

    public function testShareLimitCountsMembersAndInvitations(): void
    {
        $folder = $this->mkdir($this->token, 'Familie');
        $this->limits(['shares' => 1]);
        $res = $this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'a@example.org', 'role' => 'viewer'], [], $this->token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $res = $this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'b@example.org', 'role' => 'viewer'], [], $this->token);
        $this->assertLimit($res, 'shares', 1);
        self::assertSame(1, $this->json($res)['error']['used']);
        // Entfernen der Einladung schafft Platz
        $members = $this->json($this->request('GET', '/files/nodes/' . $folder['id'] . '/shares', null, [], $this->token))['members'];
        self::assertSame(204, $this->request('DELETE', '/files/shares/' . $members[0]['id'], null, [], $this->token)->getStatusCode());
        self::assertSame(201, $this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'b@example.org', 'role' => 'viewer'], [], $this->token)->getStatusCode());
        // Limit 0: keine neue Einladung, die bestehende bleibt
        $this->limits(['shares' => 0]);
        $this->assertLimit($this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'c@example.org', 'role' => 'viewer'], [], $this->token), 'shares', 0);
        self::assertCount(1, $this->json($this->request('GET', '/files/nodes/' . $folder['id'] . '/shares', null, [], $this->token))['members']);
    }

    public function testPhotoStorageLimit(): void
    {
        $content = str_repeat('j', 2000);
        $this->uploadViaApi($this->token, $content, 'IMG_1.jpg');
        $this->limits(['storagePhotosBytes' => 2500]);
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', 'zweites-bild'), 'size' => 1000,
            'source' => ['originalFilename' => 'IMG_2.jpg', 'relativePath' => 'DCIM/Camera/', 'bucketDisplayName' => 'Camera'],
            'meta' => ['mediaType' => 'image', 'mimeType' => 'image/jpeg', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        $this->assertLimit($res, 'storagePhotosBytes', 2500);
        // dieselbe Datei erneut (existiert schon) ist kein neuer Speicher
        $res = $this->request('POST', '/uploads', [
            'sha256' => hash('sha256', $content), 'size' => 2000,
            'source' => ['originalFilename' => 'IMG_1.jpg', 'relativePath' => 'DCIM/Camera/', 'bucketDisplayName' => 'Camera'],
            'meta' => ['mediaType' => 'image', 'mimeType' => 'image/jpeg', 'takenAt' => '2024-05-01T08:00:00Z'],
        ], [], $this->token);
        self::assertSame('exists', $this->json($res)['status']);
        // Bestand über dem Limit bleibt sichtbar
        $this->limits(['storagePhotosBytes' => 10]);
        self::assertCount(1, $this->json($this->request('GET', '/media', null, [], $this->token))['items']);
        $me = $this->json($this->request('GET', '/me', null, [], $this->token));
        self::assertSame(2000, $me['limits']['storagePhotosBytes']['used']);
    }

    public function testLimitsApplyToTheOwnerAccountOnly(): void
    {
        $other = $this->login($this->createUser('active', 'o@example.org'));
        $this->limits(['storageDriveBytes' => 1]);
        $this->assertLimit($this->uploadFileRaw($this->token, 'zwei', 'a.bin'), 'storageDriveBytes', 1);
        $this->uploadFile($other, 'zwei', 'a.bin');
    }
}
