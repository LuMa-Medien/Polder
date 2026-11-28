<?php

declare(strict_types=1);

namespace Polder\Tests\Support;

use Polder\Notify\UserNotifier;

/** Test-Ersatz: merkt sich Pushes an einzelne Konten. */
final class RecordingUserNotifier implements UserNotifier
{
    /** @var list<array{user: int, type: string, title: string, body: string, data: array<string, string>}> */
    public array $sent = [];

    public function notifyUser(int $userId, string $type, string $title, string $body, array $data = []): int
    {
        $this->sent[] = ['user' => $userId, 'type' => $type, 'title' => \Polder\I18n\Translator::render($title, 'en'), 'body' => \Polder\I18n\Translator::render($body, 'en'), 'data' => $data];
        return 1;
    }

    /** @return list<string> */
    public function bodies(): array
    {
        return array_map(fn (array $s): string => $s['body'], $this->sent);
    }
}
