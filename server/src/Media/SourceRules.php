<?php

declare(strict_types=1);

namespace Polder\Media;

use Polder\Db\Database;

/** Regeln für die Herkunfts-Kategorien (Tabelle source_rules), versioniert per Hash. */
final class SourceRules
{
    private const FIELDS = [
        'origin' => 'origin',
        'owner_package_name' => 'ownerPackageName',
        'relative_path' => 'relativePath',
        'bucket_display_name' => 'bucketDisplayName',
        'takeout_device_folder' => 'takeoutDeviceFolder',
        'original_filename' => 'originalFilename',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return $this->db->all(
            'SELECT id, priority, category_key, label, match_field, pattern FROM source_rules
             WHERE is_active ORDER BY priority, id',
        );
    }

    /** md5 über alle aktiven Regeln – ändert sich bei jeder inhaltlichen Änderung. */
    public function version(): string
    {
        $parts = [];
        foreach ($this->rows() as $r) {
            $parts[] = implode("\x1f", [$r['id'], $r['priority'], $r['category_key'], $r['label'], $r['match_field'], $r['pattern']]);
        }
        return md5(implode("\x1e", $parts));
    }

    /** @return list<array<string, mixed>> */
    public function rules(): array
    {
        return array_map(fn (array $r): array => [
            'priority' => (int) $r['priority'],
            'categoryKey' => (string) $r['category_key'],
            'label' => (string) $r['label'],
            'field' => self::FIELDS[(string) $r['match_field']] ?? (string) $r['match_field'],
            'pattern' => (string) $r['pattern'],
        ], $this->rows());
    }
}
