<?php

declare(strict_types=1);

namespace Polder\Backup;

use Polder\Http\ApiException;
use Polder\Http\Time;
use Polder\Storage\StorageUnavailableException;

/**
 * Wiederherstellung im Web: Ordner eines Snapshots auflisten und Dateien bzw. Ordner (als ZIP) gestreamt ausliefern
 * (restic dump). Läuft mit dem lokalen Repository-Pfad und dem Backup-Passwort des Nutzers; ohne Sperre (--no-lock),
 * damit Backups und prune nicht warten müssen.
 *
 * ls kommt aus dem Ordnerbaum-Zwischenspeicher (SnapshotTreeCache), sobald er für den Snapshot aufgebaut ist – dann
 * auch mit depth 2…3 (children, je Ordner höchstens MAX_CHILDREN Einträge, insgesamt höchstens MAX_NESTED); sonst
 * direkt mit restic ls (nicht rekursiv, ohne children).
 */
final class SnapshotBrowser
{
    public const MAX_DEPTH = 3;
    /** Ordner mit mehr Einträgen bekommen in children keine Liste (childrenTruncated) */
    public const MAX_CHILDREN = 500;
    /** Höchstens so viele Einträge in allen children einer Antwort zusammen (Rest: childrenTruncated) */
    public const MAX_NESTED = 10_000;
    private const LS_TIMEOUT = 300;
    private const DUMP_TIMEOUT = 6 * 3600;

    public function __construct(
        private readonly BackupRepos $repos,
        private readonly BackupSecrets $secrets,
        private readonly ResticRunner $restic,
        private readonly SnapshotTreeCache $trees,
    ) {
    }

    /**
     * Pfad im Snapshot prüfen und normalisieren: absolut, ohne „.“/„..“-Teile, ohne Steuerzeichen;
     * doppelte und abschließende Schrägstriche entfallen. null = ungültig.
     */
    public static function normalizePath(?string $path): ?string
    {
        $path ??= '/';
        if ($path === '' || $path[0] !== '/' || strlen($path) > 4096 || !mb_check_encoding($path, 'UTF-8') || preg_match('/\p{Cc}/u', $path)) {
            return null;
        }
        $parts = [];
        foreach (explode('/', $path) as $p) {
            if ($p === '') {
                continue;
            }
            if ($p === '.' || $p === '..') {
                return null;
            }
            $parts[] = $p;
        }
        return '/' . implode('/', $parts);
    }

    /** Snapshot-ID (voll oder Kurzform, Hex) prüfen. */
    public static function validSnapshotId(string $id): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8,64}$/', $id);
    }

    /**
     * Ordner auflisten. $snapshotId ist die volle ID, wenn BackupController sie über backup_snapshots auflösen konnte
     * (nur dann kommt der Zwischenspeicher in Frage). Zugriff (Freischaltung, Gerät) hat der Aufrufer geprüft.
     *
     * @param array<string, mixed> $repo
     * @return array{entries: list<array<string, mixed>>, cached: bool}
     */
    public function ls(int $userId, array $repo, string $snapshotId, string $path, int $depth = 1): array
    {
        $depth = max(1, min(self::MAX_DEPTH, $depth));
        [$repoPath, $password] = $this->open($userId, $repo);
        $tree = $this->trees->reader($userId, $repo, $snapshotId);
        if ($tree !== null) {
            try {
                $entries = $this->fromTree($tree, $path, $depth);
                if ($entries !== null) {
                    return ['entries' => $entries, 'cached' => true];
                }
            } catch (TreeCorrupt) {
                $this->trees->discard((string) $repo['id'], $snapshotId);
            }
        }
        $entries = $this->direct($repoPath, $password, $snapshotId, $path);
        if ($depth > 1) {
            // ohne Zwischenspeicher keine weiteren Ebenen: der Client fragt Ordner einzeln an
            foreach ($entries as $i => $e) {
                if ($e['type'] === 'dir') {
                    $entries[$i]['childrenTruncated'] = true;
                }
            }
        }
        return ['entries' => $entries, 'cached' => false];
    }

    /**
     * Ordner aus dem Zwischenspeicher, Unterebenen breitenweise (erst alle der zweiten Ebene, dann der dritten), bis
     * MAX_NESTED erreicht ist. null = Ordner zu groß für den Zwischenspeicher (dann direkt).
     *
     * @return list<array<string, mixed>>|null
     * @throws TreeCorrupt
     */
    private function fromTree(SnapshotTreeReader $tree, string $path, int $depth): ?array
    {
        $dir = $tree->dir($path);
        if ($dir === null) {
            throw ApiException::notFound('err.folder_not_in_snapshot');
        }
        if ($dir['entries'] === null) {
            return null;
        }
        /** @var list<array{item: array<string, mixed>, want: bool, kids: ?list<int>}> $nodes */
        $nodes = [];
        $queue = [];
        $add = function (string $base, array $list, int $levels) use (&$nodes, &$queue): array {
            $ids = [];
            foreach ($list as $e) {
                $p = ($base === '/' ? '' : $base) . '/' . $e['name'];
                $ids[] = $id = count($nodes);
                $want = $levels > 0 && $e['type'] === 'dir';
                $nodes[] = ['item' => ['name' => $e['name'], 'type' => $e['type'], 'size' => $e['size'], 'mtime' => $e['mtime'], 'path' => $p], 'want' => $want, 'kids' => null];
                if ($want) {
                    $queue[] = [$id, $p, $levels];
                }
            }
            return $ids;
        };
        $top = $add($path, $dir['entries'], $depth - 1);
        $budget = self::MAX_NESTED;
        for ($q = 0; $q < count($queue); $q++) {
            [$id, $p, $levels] = $queue[$q];
            $child = $tree->dir($p, false);
            if ($child === null || $child['count'] > self::MAX_CHILDREN || $child['count'] > $budget
                || ($child = $tree->dir($p)) === null || $child['entries'] === null) {
                continue;
            }
            $budget -= $child['count'];
            $nodes[$id]['kids'] = $add($p, $child['entries'], $levels - 1);
        }
        $build = function (array $ids) use (&$build, &$nodes): array {
            $out = [];
            foreach ($ids as $id) {
                $item = $nodes[$id]['item'];
                if ($nodes[$id]['kids'] !== null) {
                    $item['children'] = $build($nodes[$id]['kids']);
                    $item['childrenTruncated'] = false;
                } elseif ($nodes[$id]['want']) {
                    // mehr als MAX_CHILDREN Einträge, Gesamtgrenze erreicht oder Ordner zu groß: einzeln anfragen
                    $item['childrenTruncated'] = true;
                }
                $out[] = $item;
            }
            return $out;
        };
        return $build($top);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function direct(string $repoPath, string $password, string $snapshotId, string $path): array
    {
        $nodes = $this->nodes($repoPath, $password, $snapshotId, $path);
        $self = null;
        $entries = [];
        foreach ($nodes as $n) {
            if ($n['path'] === $path) {
                $self = $n;
                continue;
            }
            // Geräte, FIFOs und Sockets gibt es in der Liste nicht (nur dir/file/symlink)
            if ($n['type'] !== 'other' && self::parent($n['path']) === $path) {
                $entries[] = [
                    'name' => $n['name'],
                    'type' => $n['type'],
                    'size' => $n['type'] === 'file' ? $n['size'] : null,
                    'mtime' => $n['mtime'],
                    'path' => $n['path'],
                ];
            }
        }
        if ($path !== '/' && ($self === null || $self['type'] !== 'dir')) {
            throw ApiException::notFound('err.folder_not_in_snapshot');
        }
        usort($entries, fn (array $a, array $b): int => [$a['type'] !== 'dir', mb_strtolower((string) $a['name'])] <=> [$b['type'] !== 'dir', mb_strtolower((string) $b['name'])]);
        return $entries;
    }

    /**
     * Datei oder Ordner (ZIP) als Strom. $filename ersetzt den Namen für Content-Disposition (ohne .zip).
     *
     * @param array<string, mixed> $repo
     * @return array{filename: string, mime: string, size: ?int, stream: \Closure(): \Generator<int, string>}
     */
    public function download(int $userId, array $repo, string $snapshotId, string $path, ?string $filename = null): array
    {
        [$repoPath, $password] = $this->open($userId, $repo);
        if ($path === '/') {
            $type = 'dir';
            $size = null;
        } else {
            $node = null;
            foreach ($this->nodes($repoPath, $password, $snapshotId, $path) as $n) {
                if ($n['path'] === $path) {
                    $node = $n;
                }
            }
            if ($node === null || !in_array($node['type'], ['file', 'dir'], true)) {
                throw ApiException::notFound('err.path_not_in_snapshot');
            }
            $type = $node['type'];
            $size = $node['type'] === 'file' ? (int) $node['size'] : null;
        }
        $base = $filename ?? ($path === '/' ? 'snapshot-' . substr($snapshotId, 0, 8) : basename($path));
        $args = $type === 'dir'
            ? ['dump', '--no-lock', '--archive', 'zip', $snapshotId, $path]
            : ['dump', '--no-lock', $snapshotId, $path];
        $restic = $this->restic;
        return [
            'filename' => $type === 'dir' ? $base . '.zip' : $base,
            'mime' => $type === 'dir' ? 'application/zip' : 'application/octet-stream',
            'size' => $size,
            'stream' => static fn (): \Generator => $restic->stream($repoPath, $password, $args, self::DUMP_TIMEOUT),
        ];
    }

    /**
     * Repository zum Lesen öffnen (auch für FileVersions): initialisiert, Box erreichbar, Passwort vorhanden.
     *
     * @param array<string, mixed> $repo
     * @return array{0: string, 1: string} [Repository-Pfad, Passwort]
     */
    public function open(int $userId, array $repo): array
    {
        if ($repo['initialized_at'] === null) {
            throw ApiException::notFound('err.no_backup_yet');
        }
        if (!$this->repos->isAvailable((int) $repo['box_id'])) {
            throw new StorageUnavailableException('Storage Box nicht erreichbar');
        }
        $password = $this->secrets->forRepo($userId, $repo);
        if ($password === null) {
            throw ApiException::conflict('err.no_backup_password_set');
        }
        return [$this->repos->path($repo), $password];
    }

    /** @return list<array{name: string, type: string, path: string, size: int, mtime: ?string}> */
    private function nodes(string $repoPath, string $password, string $snapshotId, string $path): array
    {
        try {
            $rows = $this->restic->jsonLines($repoPath, $password, ['ls', '--no-lock', $snapshotId, $path], self::LS_TIMEOUT);
        } catch (ResticException $e) {
            if (preg_match('/no matching ID found|ambiguous|invalid id|snapshot .* not found/i', $e->stderr . $e->getMessage())) {
                throw ApiException::notFound('err.snapshot_not_found');
            }
            throw $e;
        }
        $out = [];
        foreach ($rows as $r) {
            if (($r['struct_type'] ?? $r['message_type'] ?? null) !== 'node' || !is_string($r['path'] ?? null) || !is_string($r['name'] ?? null)) {
                continue;
            }
            $out[] = [
                'name' => $r['name'],
                'type' => in_array($r['type'] ?? null, ['dir', 'file', 'symlink'], true) ? (string) $r['type'] : 'other',
                'path' => $r['path'],
                'size' => (int) ($r['size'] ?? 0),
                'mtime' => Time::iso($r['mtime'] ?? null),
            ];
        }
        return $out;
    }

    private static function parent(string $path): string
    {
        $p = strrpos($path, '/');
        return $p === false || $p === 0 ? '/' : substr($path, 0, $p);
    }
}
