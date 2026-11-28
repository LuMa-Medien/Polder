<?php

declare(strict_types=1);

namespace Polder\Storage;

/**
 * Zugriff auf die eingebundene Storage Box. Ablage nur unter zufälliger ID:
 *   <STORAGE_DIR>/data/<erste zwei Hex-Zeichen>/<32 Hex-Zeichen>
 * Der Watchdog (deploy/bin/polder-storage-watchdog) hält den Mount am Leben und
 * schreibt seinen Zustand nach /run/polder/storage.state.
 *
 * Prüfungen (Zurücklesen nach dem Speichern, Scrubbing) lesen über STORAGE_VERIFY_DIR:
 * in Produktion ein zweiter, nur lesbarer Mount derselben Freigabe mit cache=none, damit
 * nicht bloß der lokale SMB-Seitencache geprüft wird. Standard: STORAGE_DIR.
 */
final class StorageBox
{
    private readonly string $verifyRoot;
    private readonly string $verifyMarker;
    private readonly ?string $verifyStateFile;

    /**
     * @param string|null $verifyStateFile Zustandsdatei des Watchdogs für den Prüf-Mount
     *        (Standard: verify.state neben $stateFile, nur wenn ein eigener Prüf-Mount konfiguriert ist)
     */
    public function __construct(
        private readonly string $root,
        private readonly string $marker,
        private readonly string $stateFile = '/run/polder/storage.state',
        ?string $verifyRoot = null,
        private readonly int $visibilityDelayMs = 1000,
        ?string $verifyStateFile = null,
    ) {
        $this->verifyRoot = rtrim($verifyRoot ?? $root, '/');
        $root = rtrim($root, '/');
        // Markerdatei über den Prüf-Mount: gleicher relativer Pfad wie unter STORAGE_DIR
        $this->verifyMarker = str_starts_with($marker, $root . '/')
            ? $this->verifyRoot . substr($marker, strlen($root))
            : $this->verifyRoot . '/' . basename($marker);
        $this->verifyStateFile = $verifyStateFile
            ?? ($this->verifyRoot !== $root ? dirname($stateFile) . '/verify.state' : null);
    }

    public static function keyFor(string $blobId): string
    {
        $hex = strtolower(str_replace('-', '', $blobId));
        if (!preg_match('/^[0-9a-f]{32}$/', $hex)) {
            throw new \InvalidArgumentException('Ungültige Blob-ID');
        }
        return 'data/' . substr($hex, 0, 2) . '/' . $hex;
    }

    public function pathFor(string $storageKey): string
    {
        return $this->root . '/' . self::validKey($storageKey);
    }

    /** Pfad derselben Datei über den Prüf-Mount (STORAGE_VERIFY_DIR). */
    public function verifyPathFor(string $storageKey): string
    {
        return $this->verifyRoot . '/' . self::validKey($storageKey);
    }

    /**
     * Wartet kurz, bis die Datei über den Prüf-Mount sichtbar ist (bis zu $attempts Versuche,
     * dazwischen je $visibilityDelayMs). Liefert false, wenn sie nicht auftaucht.
     */
    public function waitVisibleForVerify(string $storageKey, int $attempts = 5): bool
    {
        $path = $this->verifyPathFor($storageKey);
        for ($i = 0; $i < $attempts; $i++) {
            if ($i > 0 && $this->visibilityDelayMs > 0) {
                usleep($this->visibilityDelayMs * 1000);
            }
            clearstatcache(true, $path);
            if (is_file($path)) {
                return true;
            }
        }
        return false;
    }

    /** Schlüssel der Segmentdatei $k eines Blobs in geteilter Ablage (LMC1 Version 2): <schlüssel>.s<k>. */
    public static function segmentKey(string $storageKey, int $k): string
    {
        if (!preg_match('#^data/[0-9a-f]{2}/[0-9a-f]{32}$#', $storageKey) || $k < 0) {
            throw new \InvalidArgumentException('Ungültiger Speicherschlüssel');
        }
        return $storageKey . '.s' . $k;
    }

    private static function validKey(string $storageKey): string
    {
        // Blob- bzw. Kopfdatei, oder Segmentdatei eines Blobs in geteilter Ablage (.s<k>)
        if (!preg_match('#^data/[0-9a-f]{2}/[0-9a-f]{32}(\.s(0|[1-9][0-9]{0,11}))?$#', $storageKey)) {
            throw new \InvalidArgumentException('Ungültiger Speicherschlüssel');
        }
        return $storageKey;
    }

    /**
     * Erreichbar = Watchdog meldet nicht „down“ und die Markerdatei ist sichtbar.
     */
    public function isAvailable(): bool
    {
        $state = @file_get_contents($this->stateFile);
        if (is_string($state) && str_starts_with($state, 'down')) {
            return false;
        }
        clearstatcache(true, $this->marker);
        return is_file($this->marker);
    }

    /**
     * Meldet der Watchdog den Daten-Mount als gesund – „ok <unix-zeit>“, höchstens $maxAgeSeconds alt? Liest nur die
     * lokale Zustandsdatei (/run/polder), nie den Mount: hängt der Mount, hört der Watchdog auf, „ok“ zu schreiben
     * (oder schreibt „down“), und diese Prüfung schlägt spätestens nach $maxAgeSeconds fehl, ohne selbst zu hängen.
     * Ohne Zustandsdatei (kein Watchdog) false.
     */
    public function watchdogHealthy(int $maxAgeSeconds): bool
    {
        $state = @file_get_contents($this->stateFile);
        if (!is_string($state) || !preg_match('/^ok\s+(\d+)/', $state, $m)) {
            return false;
        }
        $age = time() - (int) $m[1];
        return $age >= -60 && $age <= $maxAgeSeconds;
    }

    /**
     * Prüf-Mount (STORAGE_VERIFY_DIR) eingebunden? Watchdog meldet nicht „down“ und die Markerdatei ist
     * über den Prüf-Mount sichtbar. Fehlt er, ist das ein Infrastrukturproblem – keine defekte Datei.
     */
    public function isVerifyAvailable(): bool
    {
        if ($this->verifyStateFile !== null) {
            $state = @file_get_contents($this->verifyStateFile);
            if (is_string($state) && str_starts_with($state, 'down')) {
                return false;
            }
        }
        clearstatcache(true, $this->verifyMarker);
        return is_file($this->verifyMarker);
    }

    /** @throws StorageUnavailableException Box oder Prüf-Mount nicht erreichbar */
    public function assertVerifyAvailable(): void
    {
        $this->assertAvailable();
        if (!$this->isVerifyAvailable()) {
            throw new StorageUnavailableException('Prüf-Mount der Storage Box nicht erreichbar');
        }
    }

    public function assertAvailable(): void
    {
        if (!$this->isAvailable()) {
            throw new StorageUnavailableException('Storage Box nicht erreichbar');
        }
    }

    /**
     * Schreibt atomar: <ziel>.<zufall>.part → fsync → rename. $writer erhält den offenen Stream.
     * Der zufällige Teil verhindert, dass sich parallele Schreiber dieselbe Arbeitsdatei teilen.
     *
     * @param callable(resource): void $writer
     */
    public function writeAtomically(string $storageKey, callable $writer): string
    {
        $this->assertAvailable();
        $path = $this->pathFor($storageKey);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new StorageUnavailableException("Verzeichnis auf der Storage Box nicht anlegbar: $dir");
        }
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.part';
        $fh = @fopen($tmp, 'wb');
        if ($fh === false) {
            throw new StorageUnavailableException("Datei auf der Storage Box nicht anlegbar: $tmp");
        }
        try {
            $writer($fh);
            if (!fflush($fh) || !fsync($fh)) {
                throw new StorageException('fsync auf der Storage Box fehlgeschlagen');
            }
        } catch (\Throwable $e) {
            fclose($fh);
            @unlink($tmp);
            throw $e;
        }
        fclose($fh);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new StorageException("Umbenennen auf der Storage Box fehlgeschlagen: $path");
        }
        return $path;
    }

    /**
     * Schrittweises atomares Schreiben (Direktmodus, Segmente): Arbeitsdatei <ziel>.<zufall>.part zum Schreiben
     * öffnen. Abschluss mit commitWrite(), Abbruch mit abortWrite().
     *
     * @return array{0: resource, 1: string} offener Stream und Pfad der Arbeitsdatei
     */
    public function beginWrite(string $storageKey): array
    {
        $this->assertAvailable();
        $path = $this->pathFor($storageKey);
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new StorageUnavailableException("Verzeichnis auf der Storage Box nicht anlegbar: $dir");
        }
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.part';
        $fh = @fopen($tmp, 'wb');
        if ($fh === false) {
            throw new StorageUnavailableException("Datei auf der Storage Box nicht anlegbar: $tmp");
        }
        return [$fh, $tmp];
    }

    /**
     * Arbeitsdatei aus beginWrite() abschließen: fsync, schließen (rclone: wartet auf den fertigen Upload),
     * umbenennen. $replace: eine vorhandene Zieldatei vorher entfernen (nur für Dateien, auf die noch nichts
     * verweist – z. B. ein Segment aus einem abgebrochenen Versuch).
     *
     * @param resource $fh
     */
    public function commitWrite($fh, string $tmp, string $storageKey, bool $replace = false): string
    {
        $path = $this->pathFor($storageKey);
        $ok = fflush($fh) && fsync($fh);
        // close() meldet bei rclone Fehler des Uploads – Ergebnis gehört zur Prüfung
        $ok = fclose($fh) && $ok;
        if (!$ok) {
            @unlink($tmp);
            throw new StorageException('Schreiben auf die Storage Box fehlgeschlagen (fsync/close)');
        }
        if ($replace) {
            clearstatcache(true, $path);
            if (is_file($path)) {
                @unlink($path);
            }
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new StorageException("Umbenennen auf der Storage Box fehlgeschlagen: $path");
        }
        return $path;
    }

    /**
     * Arbeitsdatei aus beginWrite() verwerfen.
     *
     * @param resource $fh
     */
    public function abortWrite($fh, string $tmp): void
    {
        if (is_resource($fh)) {
            @fclose($fh);
        }
        @unlink($tmp);
    }

    public function exists(string $storageKey): bool
    {
        $p = $this->pathFor($storageKey);
        clearstatcache(true, $p);
        return is_file($p);
    }

    /**
     * Arbeitsdateien (<ziel>.*.part, auch das alte Muster <ziel>.part) eines Blobs.
     *
     * @return list<string>
     */
    public function partFilesFor(string $storageKey): array
    {
        $p = $this->pathFor($storageKey);
        return array_values(array_filter(
            array_merge(glob($p . '.*.part') ?: [], is_file($p . '.part') ? [$p . '.part'] : []),
            'is_file',
        ));
    }

    /**
     * Liegengebliebene Arbeitsdateien (*.part) im data/-Baum entfernen, die älter als $maxAge
     * Sekunden sind (Abbruch zwischen Schreiben und Umbenennen). Liefert die Anzahl.
     */
    public function cleanupPartFiles(int $maxAge = 86400): int
    {
        $this->assertAvailable();
        $cutoff = time() - $maxAge;
        $removed = 0;
        foreach (glob($this->root . '/data/*', GLOB_ONLYDIR) ?: [] as $dir) {
            if (!preg_match('#/data/[0-9a-f]{2}$#', $dir)) {
                continue;
            }
            foreach (glob($dir . '/*.part') ?: [] as $part) {
                if (!preg_match('#/[0-9a-f]{32}(\.s[0-9]+)?(\.[0-9a-f]+)?\.part$#', $part)) {
                    continue;
                }
                $mtime = @filemtime($part);
                if ($mtime !== false && $mtime < $cutoff && is_file($part) && @unlink($part)) {
                    $removed++;
                }
            }
        }
        return $removed;
    }

    public function delete(string $storageKey): void
    {
        $this->assertAvailable();
        $p = $this->pathFor($storageKey);
        if (is_file($p) && !@unlink($p)) {
            throw new StorageException("Löschen fehlgeschlagen: $p");
        }
    }

    /**
     * Blob in geteilter Ablage entfernen: Segmente 0 … $segments − 1, liegengebliebene weitere Segmente und deren
     * Arbeitsdateien (<schlüssel>.s*), zuletzt die Kopfdatei. Fehlende Dateien sind kein Fehler.
     */
    public function deleteSegmented(string $storageKey, int $segments): void
    {
        $this->assertAvailable();
        $p = $this->pathFor($storageKey);
        for ($k = 0; $k < $segments; $k++) {
            $seg = $p . '.s' . $k;
            if (is_file($seg) && !@unlink($seg)) {
                throw new StorageException("Löschen fehlgeschlagen: $seg");
            }
        }
        foreach (glob($p . '.s*') ?: [] as $rest) {
            if (preg_match('#\.s[0-9]+(\.[0-9a-f]+\.part)?$#', $rest) && is_file($rest)) {
                @unlink($rest);
            }
        }
        $this->delete($storageKey);
    }

    /** Markerdatei anlegen (Ersteinrichtung). */
    public function initialize(): void
    {
        if (!is_dir($this->root . '/data') && !@mkdir($this->root . '/data', 0770, true)) {
            throw new StorageException('Storage-Verzeichnis nicht anlegbar: ' . $this->root);
        }
        if (!is_file($this->marker)) {
            file_put_contents($this->marker, "Polder – Markerdatei, nicht löschen.\n");
        }
    }

    public function root(): string
    {
        return $this->root;
    }

    /** Zustandsdatei des Watchdogs für den Daten-Mount. */
    public function stateFile(): string
    {
        return $this->stateFile;
    }

    /**
     * Belegungsdatei des Watchdogs (SFTP-Transport: rclone about als JSON), neben der Zustandsdatei:
     * storage.state → storage.usage, storage-2.state → storage-2.usage.
     */
    public function usageFile(): string
    {
        return (str_ends_with($this->stateFile, '.state') ? substr($this->stateFile, 0, -6) : $this->stateFile) . '.usage';
    }

    /** Wurzel des Prüf-Mounts (ohne eigenen Prüf-Mount = root()). */
    public function verifyRoot(): string
    {
        return $this->verifyRoot;
    }
}
