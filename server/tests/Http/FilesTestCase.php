<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Config\Config;
use Polder\Notify\Mailer;
use Polder\Tests\Support\RecordingMailer;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\NullLogger;

/** Hilfen für Tests rund um Dateien und Freigaben. */
abstract class FilesTestCase extends HttpTestCase
{
    protected RecordingMailer $mails;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mails = new RecordingMailer();
        $this->c->set(Mailer::class, new Mailer(
            Config::fromArray(POLDER_TEST_ENV + ['MAIL_FROM' => 'cloud@example.org']),
            new NullLogger(),
            $this->mails,
        ));
    }

    /** @return array<string, mixed> FileNode */
    protected function mkdir(string $token, string $name, ?string $parentId = null): array
    {
        $res = $this->request('POST', '/files/folders', ['parentId' => $parentId, 'name' => $name], [], $token);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /**
     * POST /files/uploads (+ PATCH + complete, falls nötig). Liefert die letzte Antwort.
     *
     * @param array<string, mixed> $extra
     */
    protected function uploadFileRaw(string $token, string $content, string $name, ?string $parentId = null, array $extra = []): ResponseInterface
    {
        $res = $this->request('POST', '/files/uploads', $extra + [
            'sha256' => hash('sha256', $content),
            'size' => strlen($content),
            'parentId' => $parentId,
            'name' => $name,
            'modifiedAt' => '2024-05-01T08:00:00Z',
        ], [], $token);
        if ($res->getStatusCode() !== 201) {
            return $res;
        }
        $id = (string) $this->json($res)['uploadId'];
        $offset = (int) $this->json($res)['offset'];
        $res = $this->request('PATCH', "/uploads/$id", substr($content, $offset), ['Upload-Offset' => (string) $offset, 'Content-Type' => 'application/offset+octet-stream'], $token);
        self::assertSame(204, $res->getStatusCode(), (string) $res->getBody());
        return $this->request('POST', "/uploads/$id/complete", null, [], $token);
    }

    /**
     * Wie uploadFileRaw, erwartet Erfolg und liefert den FileNode.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    protected function uploadFile(string $token, string $content, string $name, ?string $parentId = null, array $extra = []): array
    {
        $res = $this->uploadFileRaw($token, $content, $name, $parentId, $extra);
        self::assertContains($res->getStatusCode(), [200, 201], (string) $res->getBody());
        $data = $this->json($res);
        self::assertIsArray($data['file'] ?? null, (string) $res->getBody());
        return $data['file'];
    }

    /** @return array<string, mixed> */
    protected function getJson(string $path, string $token, int $status = 200): array
    {
        $res = $this->request('GET', $path, null, [], $token);
        self::assertSame($status, $res->getStatusCode(), (string) $res->getBody());
        return $this->json($res);
    }

    /** @param array<string, string> $headers */
    protected function download(string $nodeId, string $token, array $headers = []): ResponseInterface
    {
        return $this->request('GET', "/files/nodes/$nodeId/content", null, $headers, $token);
    }

    /**
     * Freigabe anlegen und per Token annehmen. Liefert die Mitglieds-ID.
     */
    protected function share(string $ownerToken, string $folderId, string $email, string $role, string $memberToken): string
    {
        $res = $this->request('POST', "/files/nodes/$folderId/shares", ['email' => $email, 'role' => $role], [], $ownerToken);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $memberId = (string) $this->json($res)['id'];
        $res = $this->request('POST', '/invitations/accept-token', ['token' => $this->lastToken()], [], $memberToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        return $memberId;
    }

    /** Token aus der zuletzt versendeten Einladungs-Mail. */
    protected function lastToken(): string
    {
        $mail = end($this->mails->mails);
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $mail);
        self::assertSame(1, preg_match('~/#/invitation/([A-Za-z0-9_-]+)~', (string) $mail->getTextBody(), $m));
        return $m[1];
    }

    /**
     * Namen im Ordner (eigene Wurzel: „root“).
     *
     * @return list<string>
     */
    protected function names(string $folder, string $token): array
    {
        return array_column($this->getJson("/files/folders/$folder/children", $token)['items'], 'name');
    }
}
