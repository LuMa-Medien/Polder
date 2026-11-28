<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Storage\StoragePool;

final class StorageListCommand implements Command
{
    public function __construct(private readonly StoragePool $pool)
    {
    }

    public function name(): string
    {
        return 'storage:list';
    }

    public function description(): string
    {
        return Translator::t('cli.storage_list.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        // Belegung frisch messen (statvfs auf jedem erreichbaren Mount)
        $this->pool->refreshStats();
        $boxes = $this->pool->overview();
        $out->table(
            ['cli.col.no', 'cli.col.name', 'cli.col.path', 'cli.col.capacity', 'cli.col.used', 'cli.col.pct', 'cli.col.free_new', 'cli.col.new', 'cli.col.reachable', 'cli.col.blobs', 'cli.col.data', 'cli.col.repos'],
            array_map(function (array $b): array {
                $cap = $b['capacity_bytes'];
                $used = $b['used_bytes'];
                $known = $cap !== null && $used !== null && $cap > 0;
                return [
                    $b['id'], $b['name'], $b['root'],
                    self::size($cap), self::size($used),
                    $known ? sprintf('%.0f', $used / $cap * 100) : '–',
                    $known ? self::size(max(0, $this->pool->freeForNew($cap, $used))) : '–',
                    $b['accepts_new'], $b['online'], $b['blob_count'], self::size($b['blob_bytes']), $b['repo_count'],
                ];
            }, $boxes),
        );
        $candidate = $this->pool->placementCandidate();
        if (!$this->pool->hasRoomForNew()) {
            $out->line(Translator::t('cli.storage_list.no_room'));
        } elseif ($candidate !== null) {
            $out->line(Translator::t('cli.storage_list.placement', ['name' => $candidate['name']]));
        }
        $down = array_filter($boxes, fn (array $b): bool => !$b['online']);
        return $down === [] ? 0 : 1;
    }

    private static function size(?int $bytes): string
    {
        if ($bytes === null) {
            return '–';
        }
        return $bytes >= 1e12 ? sprintf('%.2f TB', $bytes / 1e12) : sprintf('%.1f GB', $bytes / 1e9);
    }
}
