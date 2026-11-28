<?php

declare(strict_types=1);

namespace Polder\Tests\Support;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/** Test-Ersatz: merkt sich gesendete Mails. */
final class RecordingMailer implements MailerInterface
{
    /** @var list<RawMessage> */
    public array $mails = [];

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        $this->mails[] = $message;
    }
}
