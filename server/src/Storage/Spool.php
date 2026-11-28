<?php

declare(strict_types=1);

namespace Polder\Storage;

/**
 * Lokaler Zwischenspeicher auf der Server-SSD. Dateien bleiben hier, bis sie
 * verschlüsselt auf der Storage Box liegen und dort geprüft wurden.
 *
 *   uploads/<upload-id>.part         laufende Uploads
 *   objects/<blob-id>                Originale (Klartext), warten auf Speicherung
 *   previews/<media-id>.<variante>   Vorschauen, warten auf den Paketbau
 *   packs/<blob-id>                  fertige, verschlüsselte Pakete, warten auf Speicherung
 *   tmp/                             Arbeitsdateien
 */
final class Spool
{
    public const DIRS = ['uploads', 'objects', 'previews', 'packs', 'tmp'];

    public function __construct(
        private readonly string $root,
        private readonly int $minFreePercent = 15,
        private readonly int $warnFreePercent = 25,
    ) {
    }

    public function root(): string
    {
        return $this->root;
    }

    public function ensureDirs(): void
    {
        foreach (self::DIRS as $d) {
            $p = $this->root . '/' . $d;
            if (!is_dir($p) && !mkdir($p, 02770, true) && !is_dir($p)) {
                throw new StorageException("Spool-Verzeichnis kann nicht angelegt werden: $p");
            }
        }
    }

    public function path(string $dir, string $name): string
    {
        if (!in_array($dir, self::DIRS, true) || !preg_match('/^[A-Za-z0-9._-]+$/', $name) || str_contains($name, '..')) {
            throw new \InvalidArgumentException('Ungültiger Spool-Pfad');
        }
        return $this->root . '/' . $dir . '/' . $name;
    }

    public function freePercent(): float
    {
        $free = @disk_free_space($this->root);
        $total = @disk_total_space($this->root);
        if ($free === false || $total === false || $total <= 0) {
            return 0.0;
        }
        return $free / $total * 100;
    }

    /** Neue Uploads nur annehmen, wenn genug Platz frei ist. */
    public function acceptsUploads(int $incomingBytes = 0): bool
    {
        $free = @disk_free_space($this->root);
        $total = @disk_total_space($this->root);
        if ($free === false || $total === false || $total <= 0) {
            return false;
        }
        return ($free - $incomingBytes) / $total * 100 >= $this->minFreePercent;
    }

    /** Größte Datei, die jetzt noch angenommen würde (acceptsUploads), in Bytes; 0, wenn der Mindestfreiplatz erreicht ist. */
    public function roomBytes(): int
    {
        $free = @disk_free_space($this->root);
        $total = @disk_total_space($this->root);
        if ($free === false || $total === false || $total <= 0) {
            return 0;
        }
        return max(0, (int) floor($free - $total * $this->minFreePercent / 100));
    }

    public function isLow(): bool
    {
        return $this->freePercent() < $this->warnFreePercent;
    }

    /** Datei dauerhaft auf die Platte bringen (Daten + Verzeichniseintrag). */
    public static function fsyncFile(string $path): void
    {
        $fh = fopen($path, 'r+b');
        if ($fh !== false) {
            fsync($fh);
            fclose($fh);
        }
        self::fsyncDir(dirname($path));
    }

    public static function fsyncDir(string $dir): void
    {
        $fh = @fopen($dir, 'r');
        if ($fh !== false) {
            @fsync($fh);
            fclose($fh);
        }
    }

    /**
     * Zweiten Namen für dieselbe Datei anlegen (gleiches Dateisystem), Quelle bleibt bestehen.
     * Ohne Hardlink-Unterstützung: Kopie mit fsync.
     */
    public static function linkDurably(string $from, string $to): void
    {
        if (!@link($from, $to)) {
            if (!@copy($from, $to)) {
                throw new StorageException("Verknüpfen fehlgeschlagen: $from → $to");
            }
            self::fsyncFile($to);
            return;
        }
        self::fsyncDir(dirname($to));
    }

    /** Atomar verschieben (gleiches Dateisystem), danach Verzeichnis synchronisieren. */
    public static function moveDurably(string $from, string $to): void
    {
        if (!rename($from, $to)) {
            throw new StorageException("Verschieben fehlgeschlagen: $from → $to");
        }
        self::fsyncDir(dirname($to));
    }
}
