<?php

declare(strict_types=1);

namespace Polder\Files;

use Polder\Media\CursorInvalidException;
use Polder\Media\SyncService;

/**
 * Änderungs-Feed für Dateien (GET /files/changes) über dasselbe Änderungsprotokoll und dieselbe
 * Cursor-Logik wie /sync/changes (SyncService::read, Einträge mit entity = 'file').
 *
 * Geliefert wird der aktuelle Zustand jedes geänderten Knotens, den der Nutzer sehen darf (eigene
 * Knoten inkl. Papierkorb mit trashedAt; Knoten in angenommenen Freigaben ohne Papierkorb). Alles
 * andere – gelöscht, entzogen, verlassen, aus der Freigabe verschoben, für Mitglieder im Papierkorb –
 * steht in „deleted“.
 */
final class FileChanges
{
    public function __construct(
        private readonly SyncService $sync,
        private readonly FileRepository $repo,
        private readonly FilePresenter $presenter,
    ) {
    }

    public function currentCursor(int $userId): string
    {
        return $this->sync->currentCursor($userId);
    }

    /**
     * @return array{cursor: string, hasMore: bool, nodes: list<array<string, mixed>>, deleted: list<string>}
     * @throws CursorInvalidException
     */
    public function changes(int $userId, string $cursor, int $limit): array
    {
        $feed = $this->sync->read($userId, $cursor, $limit, ['file']);
        $ids = [];
        foreach ($feed['rows'] as $r) {
            $ids[(string) $r['entity_id']] = true;
        }
        $ids = array_keys($ids);
        $nodes = $this->presenter->presentMany($this->repo->findMany($userId, $ids));
        return [
            'cursor' => $feed['cursor'],
            'hasMore' => $feed['hasMore'],
            'nodes' => $nodes,
            'deleted' => array_values(array_diff($ids, array_column($nodes, 'id'))),
        ];
    }
}
