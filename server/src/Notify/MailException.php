<?php

declare(strict_types=1);

namespace Polder\Notify;

/** Mail nicht versendet (nicht konfiguriert, Adresse ungültig, SMTP-Fehler). */
final class MailException extends \RuntimeException
{
}
