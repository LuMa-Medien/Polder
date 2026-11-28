<?php

declare(strict_types=1);

namespace Polder\Tests\Integration;

use Polder\Config\Config;
use Polder\Notify\MailException;
use Polder\Notify\Mailer;
use Polder\Tests\Support\RecordingMailer;
use Polder\Tests\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class MailerTest extends TestCase
{
    public function testSendsTextAndHtml(): void
    {
        $rec = new RecordingMailer();
        $mailer = new Mailer(Config::fromArray(POLDER_TEST_ENV + ['MAIL_FROM' => 'cloud@example.org']), new NullLogger(), $rec);
        self::assertTrue($mailer->isConfigured());
        $mailer->send('a@example.org', 'Betreff ä', "Text\n", '<p>HTML</p>');
        $mail = $rec->mails[0];
        self::assertInstanceOf(Email::class, $mail);
        self::assertSame('a@example.org', $mail->getTo()[0]->getAddress());
        self::assertSame('Polder', $mail->getFrom()[0]->getName());
        self::assertSame('Betreff ä', $mail->getSubject());
        self::assertSame("Text\n", $mail->getTextBody());
        self::assertSame('<p>HTML</p>', $mail->getHtmlBody());
    }

    public function testNotConfiguredOrFailingTransportThrows(): void
    {
        $mailer = new Mailer(Config::fromArray(POLDER_TEST_ENV), new NullLogger());
        self::assertFalse($mailer->isConfigured());
        try {
            $mailer->send('a@example.org', 'x', 'y');
            self::fail('MailException erwartet');
        } catch (MailException) {
        }
        // SMTP_DSN null://null (Symfony): wird „versendet“ ohne Netz
        $null = new Mailer(Config::fromArray(POLDER_TEST_ENV + ['MAIL_FROM' => 'c@example.org', 'SMTP_DSN' => 'null://null']), new NullLogger());
        self::assertTrue($null->isConfigured());
        $null->send('a@example.org', 'x', 'y');

        $failing = new class () implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw new \RuntimeException('SMTP weg');
            }
        };
        $mailer = new Mailer(Config::fromArray(POLDER_TEST_ENV + ['MAIL_FROM' => 'c@example.org']), new NullLogger(), $failing);
        $this->expectException(MailException::class);
        $mailer->send('a@example.org', 'x', 'y');
    }

    public function testContainerBuildsMailerAndInvitationUsesPublicUrl(): void
    {
        self::assertInstanceOf(Mailer::class, $this->c->get(Mailer::class));
        $rec = new RecordingMailer();
        $config = Config::fromArray(['MAIL_FROM' => 'c@example.org', 'PUBLIC_URL' => 'https://test.example.org/'] + POLDER_TEST_ENV);
        $this->c->set(Config::class, $config);
        $this->c->set(Mailer::class, new Mailer($config, new NullLogger(), $rec));
        $owner = $this->createUser('active', 'o@example.org');
        $folder = (string) $this->db->value("INSERT INTO file_nodes (owner_id, name, kind) VALUES (?, 'F', 'folder') RETURNING id", [$owner]);
        $this->c->get(\Polder\Files\ShareService::class)->invite($owner, $folder, 'x@example.org', 'viewer', null);
        $mail = $rec->mails[0];
        self::assertInstanceOf(Email::class, $mail);
        self::assertMatchesRegularExpression('~https://test\.example\.org/#/invitation/[A-Za-z0-9_-]{43}\n~', (string) $mail->getTextBody());
    }
}
