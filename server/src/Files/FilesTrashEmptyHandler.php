<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Jobs\JobHandler;
use Psr\Log\LoggerInterface;

/**
 * Job „files.trash_empty“ (Queue maintenance): großen Datei-Papierkorb im Hintergrund leeren – alles,
 * was zum Zeitpunkt der Anfrage (Payload „before“) darin lag.
 */
final class FilesTrashEmptyHandler implements JobHandler
{
    public function __construct(private readonly FileService $files, private readonly LoggerInterface $log)
    {
    }

    public function handle(array $payload): void
    {
        $userId = (int) ($payload['user_id'] ?? 0);
        $before = (string) ($payload['before'] ?? '');
        if ($userId <= 0 || $before === '') {
            return;
        }
        $n = $this->files->emptyTrashBefore($userId, $before);
        $this->log->info('Datei-Papierkorb geleert', ['user' => $userId, 'count' => $n]);
    }
}
