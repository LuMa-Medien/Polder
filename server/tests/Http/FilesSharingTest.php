<?php

declare(strict_types=1);

namespace Polder\Tests\Http;

use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Notify\Mailer;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\Email;

final class FilesSharingTest extends FilesTestCase
{
    private int $owner;
    private string $ownerToken;
    private int $editor;
    private string $editorToken;
    private int $viewer;
    private string $viewerToken;
    private string $strangerToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->createUser('active', 'owner@example.org');
        $this->db->exec("UPDATE users SET display_name = 'Olga' WHERE id = ?", [$this->owner]);
        $this->ownerToken = $this->login($this->owner);
        $this->editor = $this->createUser('active', 'Edith@Example.org');
        $this->editorToken = $this->login($this->editor);
        $this->viewer = $this->createUser('active', 'viktor@example.org');
        $this->viewerToken = $this->login($this->viewer);
        $this->strangerToken = $this->login($this->createUser('active', 'fremd@example.org'));
    }

    /** Einladung ohne Konto des Empfängers: Mail in der Sprache des Einladenden (users.locale), sonst Englisch. */
    public function testInvitationMailUsesTheInvitersLanguage(): void
    {
        $this->db->exec("UPDATE users SET locale = 'de' WHERE id = ?", [$this->owner]);
        $folder = $this->mkdir($this->ownerToken, 'Familie');
        $res = $this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'irgendwer@example.net', 'role' => 'viewer'], [], $this->ownerToken);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $mail = $this->mails->mails[0];
        self::assertStringContainsString('Einladung zum Ordner „Familie“', (string) $mail->getSubject());
        self::assertStringContainsString('30 Tage', (string) $mail->getTextBody());
        self::assertStringContainsString('lang="de"', (string) $mail->getHtmlBody());
    }

    public function testInvitationMailAndTokenAcceptance(): void
    {
        $folder = $this->mkdir($this->ownerToken, 'Familie');
        $this->uploadFile($this->ownerToken, 'geheim', 'Steuer 2023.pdf', $folder['id']);
        $res = $this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', [
            'email' => 'irgendwer@example.net', 'role' => 'editor', 'message' => 'Schau mal <b>hier</b>',
        ], [], $this->ownerToken);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        $member = $this->json($res);
        self::assertSame('irgendwer@example.net', $member['email']);
        self::assertSame('invited', $member['state']);
        self::assertSame('editor', $member['role']);
        self::assertNull($member['user']);
        self::assertNull($member['acceptedAt']);
        self::assertTrue($member['mailSent']);

        self::assertCount(1, $this->mails->mails);
        $mail = $this->mails->mails[0];
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('irgendwer@example.net', $mail->getTo()[0]->getAddress());
        self::assertSame('cloud@example.org', $mail->getFrom()[0]->getAddress());
        self::assertStringContainsString('“Familie”', (string) $mail->getSubject());
        $text = (string) $mail->getTextBody();
        self::assertStringContainsString('Olga (owner@example.org)', $text);
        // Basis-URL aus PUBLIC_URL, aus der Testkonfiguration
        self::assertStringContainsString('https://polder.example.org/#/invitation/', $text);
        self::assertStringContainsString('30 days', $text);
        self::assertStringContainsString('Schau mal <b>hier</b>', $text);
        self::assertStringNotContainsString('Steuer', $text . $mail->getHtmlBody());
        self::assertStringContainsString('Schau mal &lt;b&gt;hier&lt;/b&gt;', (string) $mail->getHtmlBody());
        $token = $this->lastToken();
        self::assertSame(43, strlen($token));
        // nur der Hash steht in der DB
        self::assertSame(hash('sha256', $token, true), $this->db->value('SELECT token_hash FROM share_members WHERE id = ?', [$member['id']]));
        self::assertSame(0, (int) $this->db->value("SELECT count(*) FROM share_members WHERE token_hash::text LIKE ?", ['%' . $token . '%']));

        // Token gilt unabhängig von der E-Mail-Adresse des Kontos, einmalig
        $res = $this->request('POST', '/invitations/accept-token', ['token' => $token], [], $this->editorToken);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getBody());
        $node = $this->json($res);
        self::assertSame($folder['id'], $node['id']);
        self::assertSame('editor', $node['role']);
        self::assertNull($node['parentId']);
        self::assertTrue($node['shared']);
        self::assertSame($this->owner, $node['ownerId']);
        $this->assertError($this->request('POST', '/invitations/accept-token', ['token' => $token], [], $this->viewerToken), 404, 'not_found');
        $this->assertError($this->request('POST', '/invitations/accept-token', ['token' => 'falsch'], [], $this->viewerToken), 404, 'not_found');

        // Eigentümer sieht das Mitglied
        $members = $this->getJson('/files/nodes/' . $folder['id'] . '/shares', $this->ownerToken)['members'];
        self::assertCount(1, $members);
        self::assertSame('accepted', $members[0]['state']);
        self::assertSame(['id' => $this->editor, 'displayName' => 'Test'], $members[0]['user']);
        self::assertNotNull($members[0]['acceptedAt']);
        // Mitglied darf die Mitgliederliste nicht verwalten
        $this->assertError($this->request('GET', '/files/nodes/' . $folder['id'] . '/shares', null, [], $this->editorToken), 403, 'forbidden');
        $this->assertError($this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'x@example.org', 'role' => 'viewer'], [], $this->editorToken), 403, 'forbidden');
        $this->assertError($this->request('PATCH', '/files/shares/' . $member['id'], ['role' => 'viewer'], [], $this->editorToken), 403, 'forbidden');

        // „Für mich freigegeben“
        $shared = $this->getJson('/files/shared', $this->editorToken)['items'];
        self::assertCount(1, $shared);
        self::assertSame(['id' => $this->owner, 'displayName' => 'Olga', 'email' => 'owner@example.org'], $shared[0]['sharedBy']);
        // eigene Mitgliedschaft (zum Verlassen)
        self::assertSame(['id' => $member['id'], 'role' => 'editor'], $shared[0]['membership']);
        self::assertSame([], $this->getJson('/files/shared', $this->ownerToken)['items']);
    }

    public function testInvitationsByAccountEmailDeclineExpiryAndReinvite(): void
    {
        $folder = $this->mkdir($this->ownerToken, 'Urlaub');
        // Konto-E-Mail ohne Groß-/Kleinschreibung
        $m = $this->json($this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'edith@example.ORG', 'role' => 'viewer'], [], $this->ownerToken));
        $firstToken = $this->lastToken();
        $inv = $this->getJson('/invitations', $this->editorToken)['invitations'];
        self::assertCount(1, $inv);
        self::assertSame('Urlaub', $inv[0]['folderName']);
        self::assertSame('viewer', $inv[0]['role']);
        self::assertSame(['displayName' => 'Olga', 'email' => 'owner@example.org'], $inv[0]['invitedBy']);
        self::assertNotNull($inv[0]['expiresAt']);
        self::assertSame([], $this->getJson('/invitations', $this->viewerToken)['invitations']);
        // fremde Einladung lässt sich nicht annehmen/ablehnen
        $this->assertError($this->request('POST', '/invitations/' . $m['id'] . '/accept', null, [], $this->viewerToken), 404, 'not_found');
        $this->assertError($this->request('POST', '/invitations/' . $m['id'] . '/decline', null, [], $this->viewerToken), 404, 'not_found');

        // erneut einladen = neues Token, neue Mail, dieselbe Einladung; altes Token gilt nicht mehr
        $again = $this->json($this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'EDITH@example.org', 'role' => 'editor'], [], $this->ownerToken));
        self::assertSame($m['id'], $again['id']);
        self::assertSame('editor', $again['role']);
        self::assertCount(2, $this->mails->mails);
        self::assertNotSame($firstToken, $this->lastToken());
        $this->assertError($this->request('POST', '/invitations/accept-token', ['token' => $firstToken], [], $this->editorToken), 404, 'not_found');

        // ablehnen
        self::assertSame(204, $this->request('POST', '/invitations/' . $m['id'] . '/decline', null, [], $this->editorToken)->getStatusCode());
        self::assertSame([], $this->getJson('/invitations', $this->editorToken)['invitations']);
        $this->assertError($this->request('POST', '/invitations/' . $m['id'] . '/accept', null, [], $this->editorToken), 404, 'not_found');
        $this->assertError($this->request('GET', '/files/nodes/' . $folder['id'], null, [], $this->editorToken), 404, 'not_found');
        self::assertSame('declined', $this->getJson('/files/nodes/' . $folder['id'] . '/shares', $this->ownerToken)['members'][0]['state']);

        // neue Einladung nach Ablehnung, Annahme über die Konto-E-Mail
        $m2 = $this->json($this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'edith@example.org', 'role' => 'viewer'], [], $this->ownerToken));
        self::assertNotSame($m['id'], $m2['id']);
        $node = $this->json($this->request('POST', '/invitations/' . $m2['id'] . '/accept', null, [], $this->editorToken));
        self::assertSame('viewer', $node['role']);
        // bereits Mitglied → 409
        $this->assertError($this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'edith@example.org', 'role' => 'editor'], [], $this->ownerToken), 409, 'conflict');

        // abgelaufen (30 Tage)
        $this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'viktor@example.org', 'role' => 'viewer'], [], $this->ownerToken);
        $token = $this->lastToken();
        $this->db->exec("UPDATE share_members SET token_expires_at = now() - interval '1 second' WHERE lower(email) = 'viktor@example.org'");
        self::assertSame([], $this->getJson('/invitations', $this->viewerToken)['invitations']);
        $this->assertError($this->request('POST', '/invitations/accept-token', ['token' => $token], [], $this->viewerToken), 404, 'not_found');

        // Eingaben
        $this->assertError($this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'kein-mail', 'role' => 'viewer'], [], $this->ownerToken), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'a@b.de', 'role' => 'admin'], [], $this->ownerToken), 422, 'validation_failed');
        $this->assertError($this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'OWNER@example.org', 'role' => 'viewer'], [], $this->ownerToken), 422, 'validation_failed');
        $file = $this->uploadFile($this->ownerToken, 'x', 'x.txt');
        $this->assertError($this->request('POST', '/files/nodes/' . $file['id'] . '/shares', ['email' => 'a@b.de', 'role' => 'viewer'], [], $this->ownerToken), 409, 'conflict');
        // eigene Freigabe annehmen geht nicht
        $this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'neu@example.org', 'role' => 'viewer'], [], $this->ownerToken);
        $this->assertError($this->request('POST', '/invitations/accept-token', ['token' => $this->lastToken()], [], $this->ownerToken), 409, 'conflict');
    }

    public function testMailFailureKeepsTheInvitation(): void
    {
        $this->c->set(Mailer::class, new Mailer(Config::fromArray(POLDER_TEST_ENV), new NullLogger()));
        $folder = $this->mkdir($this->ownerToken, 'Ohne Mail');
        $res = $this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'edith@example.org', 'role' => 'viewer'], [], $this->ownerToken);
        self::assertSame(201, $res->getStatusCode());
        self::assertFalse($this->json($res)['mailSent']);
        self::assertCount(1, $this->getJson('/invitations', $this->editorToken)['invitations']);
    }

    public function testInvitationsAreRateLimited(): void
    {
        $folder = $this->mkdir($this->ownerToken, 'Viele');
        $this->db->exec(
            "INSERT INTO audit_log (user_id, event) SELECT ?, 'share_invited' FROM generate_series(1, 50)",
            [$this->owner],
        );
        $res = $this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'edith@example.org', 'role' => 'viewer'], [], $this->ownerToken);
        $this->assertError($res, 429, 'rate_limited');
        self::assertSame('3600', $res->getHeaderLine('Retry-After'));
        self::assertSame([], $this->mails->mails);
    }

    public function testAccessMatrix(): void
    {
        $folder = $this->mkdir($this->ownerToken, 'Geteilt');
        $sub = $this->mkdir($this->ownerToken, 'Sub', $folder['id']);
        $file = $this->uploadFile($this->ownerToken, 'inhalt', 'datei.txt', $sub['id']);
        $outside = $this->uploadFile($this->ownerToken, 'privat', 'privat.txt');
        $this->share($this->ownerToken, $folder['id'], 'edith@example.org', 'editor', $this->editorToken);
        $viewerMember = $this->share($this->ownerToken, $folder['id'], 'viktor@example.org', 'viewer', $this->viewerToken);
        // eingeladen, aber nicht angenommen / abgelehnt
        $pendingToken = $this->login($this->createUser('active', 'pending@example.org'));
        $this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'pending@example.org', 'role' => 'editor'], [], $this->ownerToken);
        $declinedToken = $this->login($this->createUser('active', 'declined@example.org'));
        $d = $this->json($this->request('POST', '/files/nodes/' . $folder['id'] . '/shares', ['email' => 'declined@example.org', 'role' => 'editor'], [], $this->ownerToken));
        $this->request('POST', '/invitations/' . $d['id'] . '/decline', null, [], $declinedToken);

        // lesen: Eigentümer, Editor, Viewer ja; Fremde, offene und abgelehnte Einladungen 404
        foreach ([$this->ownerToken, $this->editorToken, $this->viewerToken] as $t) {
            self::assertSame('inhalt', (string) $this->download($file['id'], $t)->getBody());
            self::assertSame(['datei.txt'], $this->names($sub['id'], $t));
            self::assertSame(200, $this->request('GET', '/files/nodes/' . $folder['id'] . '/zip', null, [], $t)->getStatusCode());
            self::assertCount(1, $this->getJson('/files/nodes/' . $file['id'] . '/versions', $t)['versions']);
        }
        foreach ([$this->strangerToken, $pendingToken, $declinedToken] as $t) {
            $this->assertError($this->download($file['id'], $t), 404, 'not_found');
            $this->assertError($this->request('GET', '/files/folders/' . $sub['id'] . '/children', null, [], $t), 404, 'not_found');
        }
        // nichts außerhalb der Freigabe
        foreach ([$this->editorToken, $this->viewerToken] as $t) {
            $this->assertError($this->request('GET', '/files/nodes/' . $outside['id'], null, [], $t), 404, 'not_found');
        }
        // Rollen und Pfad aus Sicht der Mitglieder
        $list = $this->getJson('/files/folders/' . $sub['id'] . '/children', $this->viewerToken);
        self::assertSame(['Geteilt', 'Sub'], array_column($list['path'], 'name'));
        self::assertSame('viewer', $list['items'][0]['role']);
        self::assertTrue($list['items'][0]['shared']);
        self::assertSame('editor', $this->getJson('/files/nodes/' . $file['id'], $this->editorToken)['role']);
        self::assertSame($sub['id'], $this->getJson('/files/nodes/' . $file['id'], $this->editorToken)['parentId']);
        self::assertTrue($this->getJson('/files/nodes/' . $file['id'], $this->ownerToken)['shared']);
        self::assertFalse($this->getJson('/files/nodes/' . $outside['id'], $this->ownerToken)['shared']);

        // schreiben: Viewer → 403 forbidden
        $this->assertError($this->request('POST', '/files/folders', ['parentId' => $sub['id'], 'name' => 'neu'], [], $this->viewerToken), 403, 'forbidden');
        $this->assertError($this->request('PATCH', '/files/nodes/' . $file['id'], ['name' => 'x.txt'], [], $this->viewerToken), 403, 'forbidden');
        $this->assertError($this->request('DELETE', '/files/nodes/' . $file['id'], null, [], $this->viewerToken), 403, 'forbidden');
        $this->assertError($this->request('POST', '/files/uploads', ['parentId' => $sub['id'], 'name' => 'x', 'sha256' => hash('sha256', 'x'), 'size' => 1], [], $this->viewerToken), 403, 'forbidden');
        $this->assertError($this->request('POST', '/files/nodes/' . $file['id'] . '/versions/' . $file['versionId'] . '/restore', null, [], $this->viewerToken), 403, 'forbidden');

        // Editor: hochladen (Speicher gehört dem Eigentümer), umbenennen, verschieben, löschen
        $up = $this->uploadFile($this->editorToken, 'vom Editor', 'editor.txt', $sub['id']);
        self::assertSame($this->owner, $up['ownerId']);
        self::assertSame('editor', $up['role']);
        self::assertSame($this->owner, (int) $this->db->value('SELECT owner_id FROM file_contents WHERE sha256 = ?', [Database::bytes(hash('sha256', 'vom Editor', true))]));
        self::assertSame($this->editor, (int) $this->db->value('SELECT created_by FROM file_versions WHERE id = ?', [$up['versionId']]));
        $this->json($this->request('PATCH', '/files/nodes/' . $up['id'], ['name' => 'umbenannt.txt', 'parentId' => $folder['id']], [], $this->editorToken));
        self::assertSame(['Sub', 'umbenannt.txt'], $this->names($folder['id'], $this->ownerToken));
        $this->mkdir($this->editorToken, 'Vom Editor', $folder['id']);
        // dedupliziert gegen Inhalte, die der Editor sieht (in der Freigabe) …
        $res = $this->request('POST', '/files/uploads', ['parentId' => $sub['id'], 'name' => 'kopie.txt', 'sha256' => hash('sha256', 'inhalt'), 'size' => 6], [], $this->editorToken);
        self::assertSame('exists', $this->json($res)['status']);
        // … aber nicht gegen private Dateien des Eigentümers: der Hash allein reicht nicht (Inhalt muss übertragen werden)
        $res = $this->request('POST', '/files/uploads', ['parentId' => $sub['id'], 'name' => 'geraten.txt', 'sha256' => hash('sha256', 'privat'), 'size' => 6], [], $this->editorToken);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('upload', $this->json($res)['status']);
        self::assertSame(0, (int) $this->json($res)['offset']);
        $this->request('DELETE', '/uploads/' . $this->json($res)['uploadId'], null, [], $this->editorToken);
        self::assertNotContains('geraten.txt', $this->names($sub['id'], $this->ownerToken));
        // wer den Inhalt überträgt, bekommt die Datei; gespeichert wird er beim Eigentümer trotzdem nur einmal
        $copy = $this->uploadFile($this->editorToken, 'privat', 'geraten.txt', $sub['id']);
        self::assertSame('privat', (string) $this->download($copy['id'], $this->editorToken)->getBody());
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM file_contents WHERE owner_id = ? AND sha256 = ?', [$this->owner, Database::bytes(hash('sha256', 'privat', true))]));
        // danach (Konfliktkopie o. Ä.) ohne erneute Übertragung
        $res = $this->request('POST', '/files/uploads', ['parentId' => $folder['id'], 'name' => 'nochmal.txt', 'sha256' => hash('sha256', 'privat'), 'size' => 6], [], $this->editorToken);
        self::assertSame('exists', $this->json($res)['status']);
        // liegt der Inhalt jetzt sichtbar in der Freigabe, ist er auch dort ohne Übertragung wiederverwendbar
        $res = $this->request('POST', '/files/uploads', ['parentId' => $sub['id'], 'name' => 'kopie2.txt', 'sha256' => hash('sha256', 'privat'), 'size' => 6], [], $this->editorToken);
        self::assertSame('exists', $this->json($res)['status']);
        // in den Papierkorb des Eigentümers
        $t = $this->json($this->request('DELETE', '/files/nodes/' . $up['id'], null, [], $this->editorToken));
        self::assertNotNull($t['trashedAt']);
        $this->assertError($this->request('GET', '/files/nodes/' . $up['id'], null, [], $this->editorToken), 404, 'not_found');
        self::assertSame([], $this->getJson('/files/trash', $this->editorToken)['items']);
        self::assertSame(['umbenannt.txt'], array_column($this->getJson('/files/trash', $this->ownerToken)['items'], 'name'));
        $this->assertError($this->request('POST', '/files/nodes/' . $up['id'] . '/restore', null, [], $this->editorToken), 404, 'not_found');
        $this->assertError($this->request('DELETE', '/files/trash/' . $up['id'], null, [], $this->editorToken), 404, 'not_found');

        // Freigabe-Wurzel selbst ändert/löscht nur der Eigentümer
        $this->assertError($this->request('PATCH', '/files/nodes/' . $folder['id'], ['name' => 'Anders'], [], $this->editorToken), 403, 'forbidden');
        $this->assertError($this->request('DELETE', '/files/nodes/' . $folder['id'], null, [], $this->editorToken), 403, 'forbidden');

        // nicht aus der Freigabe heraus bzw. in fremde Ordner
        $this->assertError($this->request('PATCH', '/files/nodes/' . $file['id'], ['parentId' => null], [], $this->editorToken), 409, 'conflict');
        $mine = $this->mkdir($this->editorToken, 'Eigener Ordner');
        $this->assertError($this->request('PATCH', '/files/nodes/' . $file['id'], ['parentId' => $mine['id']], [], $this->editorToken), 409, 'conflict');
        $this->assertError($this->request('PATCH', '/files/nodes/' . $mine['id'], ['parentId' => $sub['id']], [], $this->editorToken), 409, 'conflict');
        // Eigentümer darf aus der eigenen Freigabe heraus verschieben
        $r = $this->json($this->request('PATCH', '/files/nodes/' . $file['id'], ['parentId' => null], [], $this->ownerToken));
        self::assertNull($r['parentId']);
        $this->assertError($this->download($file['id'], $this->editorToken), 404, 'not_found');

        // Rolle ändern: Viewer wird Editor
        $m = $this->json($this->request('PATCH', '/files/shares/' . $viewerMember, ['role' => 'editor'], [], $this->ownerToken));
        self::assertSame('editor', $m['role']);
        $this->mkdir($this->viewerToken, 'Jetzt erlaubt', $sub['id']);

        // entziehen bzw. verlassen
        self::assertSame(204, $this->request('DELETE', '/files/shares/' . $viewerMember, null, [], $this->ownerToken)->getStatusCode());
        $this->assertError($this->request('GET', '/files/nodes/' . $sub['id'], null, [], $this->viewerToken), 404, 'not_found');
        self::assertSame([], $this->getJson('/files/shared', $this->viewerToken)['items']);
        $this->assertError($this->request('DELETE', '/files/shares/' . $viewerMember, null, [], $this->ownerToken), 404, 'not_found');
        // Mitglied erfährt seine Mitglieds-ID aus „Für mich freigegeben“
        $editorMember = (string) $this->getJson('/files/shared', $this->editorToken)['items'][0]['membership']['id'];
        self::assertSame($editorMember, (string) $this->db->value("SELECT id FROM share_members WHERE user_id = ? AND state = 'accepted'", [$this->editor]));
        $this->assertError($this->request('DELETE', '/files/shares/' . $editorMember, null, [], $this->strangerToken), 404, 'not_found');
        self::assertSame(204, $this->request('DELETE', '/files/shares/' . $editorMember, null, [], $this->editorToken)->getStatusCode());
        $this->assertError($this->request('GET', '/files/nodes/' . $sub['id'], null, [], $this->editorToken), 404, 'not_found');
        self::assertSame(['invited', 'declined'], array_column($this->getJson('/files/nodes/' . $folder['id'] . '/shares', $this->ownerToken)['members'], 'state'));
        // Mitglieder wurden im Audit-Log vermerkt
        self::assertSame(1, (int) $this->db->value("SELECT count(*) FROM audit_log WHERE event = 'share_left'"));
    }

    public function testNoNestedSharesAndSharedTrash(): void
    {
        $a = $this->mkdir($this->ownerToken, 'A');
        $b = $this->mkdir($this->ownerToken, 'B', $a['id']);
        $c = $this->mkdir($this->ownerToken, 'C');
        $this->share($this->ownerToken, $b['id'], 'edith@example.org', 'editor', $this->editorToken);
        // über und unter einer Freigabe keine weitere
        $this->assertError($this->request('POST', '/files/nodes/' . $a['id'] . '/shares', ['email' => 'viktor@example.org', 'role' => 'viewer'], [], $this->ownerToken), 409, 'conflict');
        $inner = $this->mkdir($this->ownerToken, 'Innen', $b['id']);
        $this->assertError($this->request('POST', '/files/nodes/' . $inner['id'] . '/shares', ['email' => 'viktor@example.org', 'role' => 'viewer'], [], $this->ownerToken), 409, 'conflict');
        // freigegebenen Ordner in eine andere Freigabe verschieben → verschachtelt
        $this->share($this->ownerToken, $c['id'], 'viktor@example.org', 'viewer', $this->viewerToken);
        $this->assertError($this->request('PATCH', '/files/nodes/' . $b['id'], ['parentId' => $c['id']], [], $this->ownerToken), 409, 'conflict');
        // Freigabe-Wurzel verschieben (Eigentümer): Freigabe wandert mit
        $r = $this->json($this->request('PATCH', '/files/nodes/' . $b['id'], ['parentId' => null], [], $this->ownerToken));
        self::assertNull($r['parentId']);
        self::assertSame('editor', $this->getJson('/files/nodes/' . $inner['id'], $this->editorToken)['role']);

        // Eigentümer löscht die Freigabe: Mitglieder verlieren den Zugriff, Einladungen verschwinden
        $this->request('POST', '/files/nodes/' . $b['id'] . '/shares', ['email' => 'neu@example.org', 'role' => 'viewer'], [], $this->ownerToken);
        $this->request('DELETE', '/files/nodes/' . $b['id'], null, [], $this->ownerToken);
        $this->assertError($this->request('GET', '/files/nodes/' . $inner['id'], null, [], $this->editorToken), 404, 'not_found');
        self::assertSame([], $this->getJson('/files/shared', $this->editorToken)['items']);
        $this->assertError($this->request('POST', '/invitations/accept-token', ['token' => $this->lastToken()], [], $this->viewerToken), 404, 'not_found');
        // wiederhergestellt: Zugriff wieder da
        $this->request('POST', '/files/nodes/' . $b['id'] . '/restore', null, [], $this->ownerToken);
        self::assertSame('editor', $this->getJson('/files/nodes/' . $inner['id'], $this->editorToken)['role']);
        // endgültig gelöscht: Freigabe weg
        $this->request('DELETE', '/files/nodes/' . $b['id'], null, [], $this->ownerToken);
        $this->request('DELETE', '/files/trash/' . $b['id'], null, [], $this->ownerToken);
        self::assertSame(1, (int) $this->db->value('SELECT count(*) FROM shares'));
        self::assertSame(0, (int) $this->db->value('SELECT count(*) FROM share_members WHERE user_id = ?', [$this->editor]));
    }

    public function testSearchIncludesSharedFolders(): void
    {
        $folder = $this->mkdir($this->ownerToken, 'Gemeinsam');
        $sub = $this->mkdir($this->ownerToken, 'Belege', $folder['id']);
        $this->uploadFile($this->ownerToken, '1', 'Beleg 1.pdf', $sub['id']);
        $this->uploadFile($this->ownerToken, '2', 'Beleg privat.pdf');
        $this->share($this->ownerToken, $folder['id'], 'edith@example.org', 'viewer', $this->editorToken);
        $this->uploadFile($this->editorToken, '3', 'Beleg eigen.pdf');
        $items = $this->getJson('/files/search?q=beleg', $this->editorToken)['items'];
        self::assertSame(['Belege', 'Beleg 1.pdf', 'Beleg eigen.pdf'], array_column($items, 'name'));
        self::assertSame(['/Gemeinsam', '/Gemeinsam/Belege', '/'], array_column($items, 'path'));
        self::assertSame(['viewer', 'viewer', 'owner'], array_column($items, 'role'));
        // Ordner zuerst
        self::assertSame(['Belege', 'Beleg 1.pdf', 'Beleg privat.pdf'], array_column($this->getJson('/files/search?q=beleg', $this->ownerToken)['items'], 'name'));
    }
    /**
     * Ein Mitbearbeiter darf über die Deduplizierung nicht erfahren, ob der Eigentümer irgendwo (auch außerhalb der
     * Freigabe) eine Datei mit einem bestimmten Inhalt hat – und sie sich ohne den Inhalt nicht in die Freigabe holen.
     */
    public function testEditorCannotProbeOrLinkOwnersPrivateContent(): void
    {
        $private = $this->mkdir($this->ownerToken, 'Privat');
        $secret = 'Kontoauszug ' . bin2hex(random_bytes(8));
        $this->uploadFile($this->ownerToken, $secret, 'Auszug.pdf', $private['id']);
        $shared = $this->mkdir($this->ownerToken, 'Gemeinsam');
        $this->share($this->ownerToken, $shared['id'], 'edith@example.org', 'editor', $this->editorToken);

        // nur Hash und Größe: der Server verlangt den Inhalt (wie bei unbekanntem Inhalt) statt „exists“
        $res = $this->request('POST', '/files/uploads', [
            'sha256' => hash('sha256', $secret), 'size' => strlen($secret), 'parentId' => $shared['id'], 'name' => 'geraten.pdf',
        ], [], $this->editorToken);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getBody());
        self::assertSame('upload', $this->json($res)['status']);
        self::assertSame(['Gemeinsam', 'Privat'], $this->names('root', $this->ownerToken));
        self::assertSame([], $this->names($shared['id'], $this->ownerToken));

        // mit dem echten Inhalt klappt es (und der Speicher bleibt dedupliziert)
        $file = $this->uploadFile($this->editorToken, $secret, 'echt.pdf', $shared['id']);
        self::assertSame($secret, (string) $this->download($file['id'], $this->editorToken)->getBody());
        self::assertSame(1, (int) $this->db->value('SELECT count(DISTINCT blob_id) FROM file_versions'));
        // der Eigentümer selbst dedupliziert weiter ohne Übertragung
        $res = $this->request('POST', '/files/uploads', [
            'sha256' => hash('sha256', $secret), 'size' => strlen($secret), 'parentId' => $private['id'], 'name' => 'Kopie.pdf',
        ], [], $this->ownerToken);
        self::assertSame('exists', $this->json($res)['status'] ?? null, (string) $res->getBody());
    }
}
