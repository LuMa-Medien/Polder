<?php

declare(strict_types=1);

// Jobtyp → Handler. Queue wird beim Einplanen festgelegt (JobQueue::enqueue).
return [
    'storage.store' => Polder\Storage\StoreBlobHandler::class,
    'storage.delete' => Polder\Storage\StorageDeleteHandler::class,
    'storage.scrub' => Polder\Storage\StorageScrubHandler::class,
    // Direktmodus: Segmente verworfener Direkt-Uploads von der Box entfernen
    'storage.direct_discard' => Polder\Storage\DirectDiscardHandler::class,
    'media.extract' => Polder\Media\MediaExtractHandler::class,
    'preview.ensure' => Polder\Media\PreviewEnsureHandler::class,
    'packs.build' => Polder\Packs\PacksBuildHandler::class,
    'packs.compact' => Polder\Packs\PacksCompactHandler::class,
    'previews.cleanup' => Polder\Packs\PreviewsCleanupHandler::class,
    'trash.purge' => Polder\Maintenance\TrashPurgeHandler::class,
    'trash.empty' => Polder\Maintenance\TrashEmptyHandler::class,
    'maintenance.cleanup' => Polder\Maintenance\MaintenanceCleanupHandler::class,
    'monitor.check' => Polder\Maintenance\MonitorCheckHandler::class,
    'import.run' => Polder\Import\ImportRunHandler::class,
    // Geräte-Backups (Queue backup)
    'backup.refresh' => Polder\Backup\BackupRefreshHandler::class,
    'backup.prune' => Polder\Backup\BackupPruneHandler::class,
    'backup.check' => Polder\Backup\BackupCheckHandler::class,
    'backup.delete_repo' => Polder\Backup\BackupDeleteRepoHandler::class,
    'backup.password_change' => Polder\Backup\BackupPasswordChangeHandler::class,
    // Ordnerbaum-Zwischenspeicher für „Backups durchsuchen“ (SnapshotTreeCache)
    'backup.tree_cache' => Polder\Backup\BackupTreeCacheHandler::class,
    'files.cleanup' => Polder\Files\FilesCleanupHandler::class,
    'files.trash_empty' => Polder\Files\FilesTrashEmptyHandler::class,
    // Vorschauen für Dateien (Queue media, Priorität unter allen Medien-Jobs)
    'files.preview' => Polder\Files\FilePreviewHandler::class,
    // Workspaces: gesammelter Push an den Eigentümer nach Link-Uploads
    'workspace.notify' => Polder\Workspace\WorkspaceNotifier::class,
    // Dashboard: Messwerte verdichten und aufräumen (Scheduler, direkt)
    'metrics.rollup' => Polder\Metrics\MetricsRollupHandler::class,
    // Dashboard: Ablauf der Domain-Registrierungen per RDAP (Scheduler, täglich)
    'domains.check' => Polder\Metrics\DomainsCheckHandler::class,
    // Neue Polder-Version? Hinweis und Benachrichtigung für Administratoren (Scheduler, täglich)
    'update.check' => Polder\Maintenance\UpdateCheckHandler::class,
];
