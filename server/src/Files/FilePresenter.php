<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Config\Config;
use Polder\Http\Time;
use Polder\Media\MediaPresenter;
use Polder\Workspace\WorkspaceUploadRecords;

/** FileNode-Objekte der API (docs/API.md „Dateien“) aus Zeilen von FileRepository. */
final class FilePresenter
{
    private int $retentionDays;

    public function __construct(Config $config, private readonly WorkspaceUploadRecords $workspaceUploads)
    {
        $this->retentionDays = $config->int('TRASH_RETENTION_DAYS', 30);
    }

    /**
     * @param array<string, mixed> $r Zeile aus FileRepository (mit role, shared, share_root, ggf. child_count)
     * @return array<string, mixed>
     */
    public function present(array $r): array
    {
        $isFile = $r['kind'] === 'file';
        $role = (string) $r['role'];
        $purgeAt = null;
        if ($r['trashed_at'] !== null) {
            $purgeAt = Time::iso((new \DateTimeImmutable((string) $r['trashed_at']))->modify("+{$this->retentionDays} days")->format(DATE_ATOM));
        }
        return [
            'id' => (string) $r['id'],
            // Mitglieder sehen die Freigabe als oberste Ebene: deren Elternordner gehört nicht dazu
            'parentId' => $r['parent_id'] === null || ($role !== 'owner' && $r['share_root'] === true) ? null : (string) $r['parent_id'],
            'kind' => (string) $r['kind'],
            'name' => (string) $r['name'],
            'size' => $isFile ? (int) $r['size'] : 0,
            'mimeType' => $isFile ? (string) ($r['mime'] ?? 'application/octet-stream') : null,
            'sha256' => $isFile && $r['sha_hex'] !== null ? (string) $r['sha_hex'] : null,
            'versionId' => $isFile && $r['current_version_id'] !== null ? (string) $r['current_version_id'] : null,
            'modifiedAt' => Time::iso($r['modified_at']),
            'createdAt' => Time::iso($r['created_at']),
            'updatedAt' => Time::iso($r['updated_at']),
            'origin' => (string) $r['origin'],
            // Nachweis zu Link-Uploads (Eigentümer und Mitglieder – nur sie bekommen FileNodes)
            'workspaceUpload' => $isFile && $r['origin'] === 'workspace' ? $this->workspaceUploads->summary((string) $r['id']) : null,
            'ownerId' => (int) $r['owner_id'],
            'role' => $role,
            'shared' => (bool) $r['shared'],
            'backupState' => $isFile ? MediaPresenter::backupState((string) ($r['blob_state'] ?? '')) : null,
            'trashedAt' => Time::iso($r['trashed_at']),
            'purgeAt' => $purgeAt,
            'childCount' => array_key_exists('child_count', $r) && $r['child_count'] !== null ? (int) $r['child_count'] : null,
            'preview' => FilePreviews::present($r),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function presentMany(array $rows): array
    {
        $this->workspaceUploads->preload(array_values(array_map(
            fn (array $r): string => (string) $r['id'],
            array_filter($rows, fn (array $r): bool => $r['kind'] === 'file' && $r['origin'] === 'workspace'),
        )));
        try {
            return array_map($this->present(...), $rows);
        } finally {
            $this->workspaceUploads->clearPreloaded();
        }
    }
}
