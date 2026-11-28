<?php

declare(strict_types=1);

namespace Polder\Access;

use Polder\I18n\Translator;

/**
 * Katalog der Limits (docs/API.md „Rechte, Rollen und Limits“): je Rolle, je Konto überschreibbar; null = unbegrenzt.
 * Schlüssel in camelCase wie in der API.
 */
final class Limits
{
    public const BACKUP_SERVERS = 'backupServers';
    public const BACKUP_DESKTOPS = 'backupDesktops';
    public const STORAGE_BACKUP = 'storageBackupBytes';
    public const STORAGE_PHOTOS = 'storagePhotosBytes';
    public const STORAGE_DRIVE = 'storageDriveBytes';
    public const DISPLAY_LINKS = 'displayLinks';
    public const SHARES = 'shares';
    public const RETENTION_DAYS = 'retentionDays';
    public const UPLOAD_KBPS = 'uploadKbps';

    /** @var array<string, array{label: string, unit: string, description: string}> unit: count | bytes | days | kbps */
    private const CATALOG = [
        'backupServers' => ['label' => 'limit.backupServers.label', 'unit' => 'count', 'description' => 'limit.backupServers.description'],
        'backupDesktops' => ['label' => 'limit.backupDesktops.label', 'unit' => 'count', 'description' => 'limit.backupDesktops.description'],
        'storageBackupBytes' => ['label' => 'limit.storageBackupBytes.label', 'unit' => 'bytes', 'description' => 'limit.storageBackupBytes.description'],
        'storagePhotosBytes' => ['label' => 'limit.storagePhotosBytes.label', 'unit' => 'bytes', 'description' => 'limit.storagePhotosBytes.description'],
        'storageDriveBytes' => ['label' => 'limit.storageDriveBytes.label', 'unit' => 'bytes', 'description' => 'limit.storageDriveBytes.description'],
        'displayLinks' => ['label' => 'limit.displayLinks.label', 'unit' => 'count', 'description' => 'limit.displayLinks.description'],
        'shares' => ['label' => 'limit.shares.label', 'unit' => 'count', 'description' => 'limit.shares.description'],
        'retentionDays' => ['label' => 'limit.retentionDays.label', 'unit' => 'days', 'description' => 'limit.retentionDays.description'],
        'uploadKbps' => ['label' => 'limit.uploadKbps.label', 'unit' => 'kbps', 'description' => 'limit.uploadKbps.description'],
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::CATALOG);
    }

    public static function exists(string $name): bool
    {
        return isset(self::CATALOG[$name]);
    }

    /** @return list<array{key: string, label: string, unit: string, description: string}> */
    public static function describe(): array
    {
        $out = [];
        foreach (self::CATALOG as $k => $l) {
            $out[] = ['key' => $k, 'label' => Translator::render($l['label']), 'unit' => $l['unit'], 'description' => Translator::render($l['description'])];
        }
        return $out;
    }

    /**
     * Eingabe prüfen: Name => ganze Zahl ≥ 0 oder null (unbegrenzt). Unbekannte Namen und ungültige Werte → Fehler je Feld.
     *
     * @param array<mixed> $raw
     * @return array{0: array<string, int|null>, 1: array<string, string>}
     */
    public static function validate(array $raw, string $prefix = 'limits'): array
    {
        $out = [];
        $errors = [];
        foreach ($raw as $k => $v) {
            if (!is_string($k) || !self::exists($k)) {
                $errors[$prefix . '.' . $k] = 'err.unknown_limit';
            } elseif ($v === null) {
                $out[$k] = null;
            } elseif (is_int($v) && $v >= 0) {
                $out[$k] = $v;
            } else {
                $errors[$prefix . '.' . $k] = 'err.whole_number_from_0_or_null_unlimited_expected';
            }
        }
        return [$out, $errors];
    }
}
