<?php

declare(strict_types=1);

namespace Polder\Tests\Support;

use Polder\I18n\Translator;
use Polder\Notify\Notifier;

/** Test-Ersatz: merkt sich gesendete Benachrichtigungen. */
final class RecordingNotifier implements Notifier
{
    /** @var list<array{level: string, title: string, body: string, dedupe: ?string}> */
    public array $sent = [];

    public function send(string $level, string $title, string $body, ?string $dedupeKey = null, int $dedupeSeconds = 3600): void
    {
        $this->sent[] = [
            'level' => $level,
            // Texte tragen Übersetzungsmarker; Tests vergleichen die englische Darstellung
            'title' => Translator::render($title, 'en'),
            'body' => Translator::render($body, 'en'),
            'dedupe' => $dedupeKey,
        ];
    }

    /** @return list<string> */
    public function titles(): array
    {
        return array_map(fn (array $s): string => $s['title'], $this->sent);
    }
}
