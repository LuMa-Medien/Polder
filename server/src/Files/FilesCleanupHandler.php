<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Config\Config;
use Polder\Jobs\JobHandler;
use Polder\Jobs\JobQueue;
use Psr\Log\LoggerInterface;

/**
 * Job „files.cleanup“ (Queue maintenance, täglich): Papierkorb nach TRASH_RETENTION_DAYS (30) endgültig
 * löschen, alte Versionen entfernen (älter als FILE_VERSION_DAYS = 30 Tage oder mehr als
 * FILE_VERSION_MAX = 100 je Datei; die aktuelle bleibt immer) und Blobs löschen, auf die keine Version
 * mehr zeigt (auch nach dem Löschen großer Ordner, siehe FileService::COLLECT_INLINE_MAX). Großer Rückstand →
 * Job plant sich erneut ein.
 */
final class FilesCleanupHandler implements JobHandler
{
    public function __construct(
        private readonly FileService $files,
        private readonly FileContentStore $contents,
        private readonly JobQueue $jobs,
        private readonly Config $config,
        private readonly LoggerInterface $log,
    ) {
    }

    public function handle(array $payload): void
    {
        $trash = $this->files->purgeExpired(max(1, $this->config->int('TRASH_RETENTION_DAYS', 30)));
        $versions = $this->files->pruneVersions(
            max(1, $this->config->int('FILE_VERSION_DAYS', 30)),
            max(1, $this->config->int('FILE_VERSION_MAX', 100)),
        );
        $moreBlobs = false;
        $blobs = $this->contents->collectUnreferenced(5000, $moreBlobs);
        $this->log->info('Dateien aufgeräumt', ['trash' => $trash['purged'], 'versions' => $versions, 'blobs' => $blobs]);
        if ($trash['more'] || $versions >= 5000 || $moreBlobs) {
            $this->jobs->enqueue('maintenance', 'files.cleanup', [], null, 60, 150);
        }
    }
}
