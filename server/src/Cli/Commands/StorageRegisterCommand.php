<?php

declare(strict_types=1);

namespace Polder\Cli\Commands;

use Polder\Cli\Command;
use Polder\Cli\Output;
use Polder\I18n\Translator;
use Polder\Storage\StoragePool;

/**
 * Weitere Storage Box in den Speicherpool eintragen (ruft deploy/bin/polder-storage-add auf). Erneutes Eintragen
 * derselben Box aktualisiert ihre Pfade. --conf liest die Werte aus /etc/polder/storageboxes.d/box<N>.conf
 * (z. B. nach einer Wiederherstellung der Datenbank).
 */
final class StorageRegisterCommand implements Command
{
    /** Schlüssel der Box-Konfiguration (polder-storage-add) → Option */
    private const CONF_KEYS = [
        'NR' => 'id', 'NAME' => 'name', 'MOUNT' => 'data-dir', 'VERIFY_MOUNT' => 'verify-dir', 'MARKER' => 'marker',
        'STATE_FILE' => 'state-file', 'VERIFY_STATE_FILE' => 'verify-state-file',
    ];

    public function __construct(private readonly StoragePool $pool)
    {
    }

    public function name(): string
    {
        return 'storage:register';
    }

    public function description(): string
    {
        return Translator::t('cli.storage_register.desc');
    }

    public function run(array $args, array $opts, Output $out): int
    {
        if (isset($opts['conf'])) {
            $conf = is_string($opts['conf']) ? self::readConf($opts['conf']) : null;
            if ($conf === null) {
                $out->error(Translator::t('cli.storage_register.conf_unreadable', ['file' => is_string($opts['conf']) ? $opts['conf'] : '']));
                return 1;
            }
            // Angaben auf der Kommandozeile haben Vorrang
            $opts += $conf;
        }
        $name = self::opt($opts, 'name');
        $dataDir = self::opt($opts, 'data-dir');
        if ($name === null || $dataDir === null) {
            $out->error(Translator::t('cli.storage_register.usage'));
            return 2;
        }
        $id = self::opt($opts, 'id');
        if ($id !== null && !ctype_digit($id)) {
            $out->error(Translator::t('cli.storage_register.id_number'));
            return 2;
        }
        try {
            $boxId = $this->pool->register(
                $name,
                $dataDir,
                self::opt($opts, 'verify-dir'),
                self::opt($opts, 'marker') ?? rtrim($dataDir, '/') . '/.polder-mount-marker',
                self::opt($opts, 'state-file'),
                self::opt($opts, 'verify-state-file'),
                $id === null ? null : (int) $id,
            );
        } catch (\InvalidArgumentException $e) {
            $out->error($e->getMessage());
            return 2;
        }
        $box = $this->pool->box($boxId);
        $out->line(Translator::t('cli.storage_register.done', ['name' => $name, 'id' => $boxId, 'root' => $box->root(), 'verify' => $box->verifyRoot()]));
        if (!$box->isAvailable()) {
            $out->error(Translator::t('cli.storage_register.note_unreachable'));
        } elseif (!$box->isVerifyAvailable()) {
            $out->error(Translator::t('cli.storage_register.note_verify'));
        }
        $this->pool->refreshStats();
        return 0;
    }

    /** @param array<string, string|bool> $opts */
    private static function opt(array $opts, string $key): ?string
    {
        $v = $opts[$key] ?? null;
        return is_string($v) && trim($v) !== '' ? trim($v) : null;
    }

    /** @return array<string, string>|null Optionen aus einer Box-Konfiguration (KEY=VALUE, wie polder.env) */
    private static function readConf(string $file): ?array
    {
        $raw = @file_get_contents($file);
        if (!is_string($raw)) {
            return null;
        }
        $opts = [];
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            if (!preg_match('/^\s*([A-Z_]+)\s*=\s*(.*?)\s*$/', $line, $m) || !isset(self::CONF_KEYS[$m[1]])) {
                continue;
            }
            $v = $m[2];
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[strlen($v) - 1] === $v[0]) {
                $v = substr($v, 1, -1);
            }
            $opts[self::CONF_KEYS[$m[1]]] = $v;
        }
        return $opts;
    }
}
