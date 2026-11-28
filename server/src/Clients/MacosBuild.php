<?php

declare(strict_types=1);

namespace Polder\Clients;

use Polder\Config\Config;
use Polder\Db\Database;
use Polder\Http\ApiException;
use Psr\Http\Message\StreamInterface;

/**
 * macOS-App auf einem Mac bauen und hier veröffentlichen (Verwaltung → Einstellungen → Apps und Agent).
 *
 * Ablauf: Ein Administrator erzeugt ein Einmal-Token (2 Stunden gültig) und kopiert die angezeigte Zeile ins
 * Terminal des Macs. Das Skript (GET /clients/macos/build.sh) lädt mit dem Token den Quellstand dieses Servers
 * (GET /clients/macos/source; bereitgestellt von polder-build-clients), baut Polder.pkg und lädt es in Teilen
 * hoch (PUT /clients/macos/upload). Nach dem letzten Teil prüft der Server die Prüfsumme, veröffentlicht das
 * Paket unter /api/v1/clients/macos/Polder.pkg (Liste: GET /clients) und verwirft das Token.
 *
 * Dateien in CLIENTS_STATE_DIR (Standard /var/lib/polder/clients):
 *   macos-src.tar.gz       Quellstand (polder-build-clients, als root)
 *   upload/Polder.pkg.part laufender Upload
 *   macos/Polder.pkg       veröffentlichtes Paket, macos/manifest.json dessen Eintrag
 */
final class MacosBuild
{
    public const FILE = 'Polder.pkg';
    public const TOKEN_TTL = 7200;
    public const PART_MAX = 16 * 1024 * 1024;
    public const SIZE_MAX = 512 * 1024 * 1024;
    private const STATE_KEY = 'clients:macos_build';

    public function __construct(
        private readonly Config $config,
        private readonly Database $db,
    ) {
    }

    public function dir(): string
    {
        return rtrim($this->config->get('CLIENTS_STATE_DIR', '/var/lib/polder/clients') ?? '/var/lib/polder/clients', '/');
    }

    public function sourceFile(): ?string
    {
        $f = $this->dir() . '/macos-src.tar.gz';
        return is_file($f) && is_readable($f) ? $f : null;
    }

    /** Neues Einmal-Token (ersetzt ein älteres). @return array{token: string, expiresAt: string} */
    public function createToken(int $userId): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expires = time() + self::TOKEN_TTL;
        $this->saveState(['hash' => hash('sha256', $token), 'expires' => $expires, 'by' => $userId, 'next' => 0]);
        return ['token' => $token, 'expiresAt' => gmdate(DATE_ATOM, $expires)];
    }

    /** Token prüfen; liefert den gespeicherten Zustand. */
    public function requireToken(?string $token): array
    {
        $state = $this->state();
        if ($token === null || $token === '' || $state === null || !is_string($state['hash'] ?? null)
            || !hash_equals($state['hash'], hash('sha256', $token)) || (int) ($state['expires'] ?? 0) < time()) {
            throw new ApiException(403, 'build_token_invalid', 'err.build_token_invalid');
        }
        return $state;
    }

    /**
     * Einen Teil des Pakets annehmen (Teile der Reihe nach, 0 … total-1). Nach dem letzten Teil: Prüfsumme
     * vergleichen, veröffentlichen, Token verwerfen. Liefert den veröffentlichten Eintrag oder null (noch nicht fertig).
     *
     * @return array<string, mixed>|null
     */
    public function receivePart(string $token, int $index, int $total, StreamInterface $body, string $sha256, string $version): ?array
    {
        $state = $this->requireToken($token);
        if ($total < 1 || $total > intdiv(self::SIZE_MAX, 1024 * 1024) || $index < 0 || $index >= $total) {
            throw ApiException::validation(['part' => 'err.invalid_format']);
        }
        if (!preg_match('/^[0-9a-f]{64}$/', $sha256)) {
            throw ApiException::validation(['sha256' => 'err.invalid_format']);
        }
        if (!preg_match('/^v?[0-9A-Za-z][0-9A-Za-z.+-]{0,63}$/', $version)) {
            throw ApiException::validation(['version' => 'err.invalid_format']);
        }
        $expected = (int) ($state['next'] ?? 0);
        if ($index !== $expected) {
            throw new ApiException(409, 'build_part_order', 'err.conflict', ['expected' => $expected]);
        }
        $updir = $this->dir() . '/upload';
        if (!is_dir($updir) && !@mkdir($updir, 0770, true) && !is_dir($updir)) {
            throw new ApiException(503, 'build_dir_missing', 'err.build_dir_missing');
        }
        $part = $updir . '/' . self::FILE . '.part';
        $fh = @fopen($part, $index === 0 ? 'wb' : 'ab');
        if ($fh === false) {
            throw new ApiException(503, 'build_dir_missing', 'err.build_dir_missing');
        }
        $written = 0;
        try {
            while (!$body->eof()) {
                $data = $body->read(1 << 20);
                if ($data === '') {
                    break;
                }
                $written += strlen($data);
                if ($written > self::PART_MAX) {
                    throw ApiException::payloadTooLarge();
                }
                fwrite($fh, $data);
            }
        } finally {
            fclose($fh);
        }
        clearstatcache(true, $part);
        if ($written === 0 || (int) filesize($part) > self::SIZE_MAX) {
            @unlink($part);
            $this->saveState(['next' => 0] + $state);
            throw ApiException::validation(['part' => 'err.invalid_format']);
        }
        if ($index < $total - 1) {
            $this->saveState(['next' => $index + 1] + $state);
            return null;
        }
        // letzter Teil: vollständig und unverändert? (xar-Archiv: macOS-Installationspaket)
        $head = (string) @file_get_contents($part, false, null, 0, 4);
        if (!hash_equals($sha256, (string) hash_file('sha256', $part)) || $head !== 'xar!') {
            @unlink($part);
            $this->saveState(['next' => 0] + $state);
            throw new ApiException(422, 'build_checksum', 'err.build_checksum');
        }
        $outdir = $this->dir() . '/macos';
        if (!is_dir($outdir) && !@mkdir($outdir, 0770, true) && !is_dir($outdir)) {
            throw new ApiException(503, 'build_dir_missing', 'err.build_dir_missing');
        }
        $size = (int) filesize($part);
        rename($part, $outdir . '/' . self::FILE);
        $entry = [
            'platform' => 'macos', 'kind' => 'desktop', 'arch' => 'universal', 'file' => self::FILE,
            'sha256' => $sha256, 'size' => $size, 'version' => $version, 'builtAt' => gmdate('Y-m-d\TH:i:s\Z'),
        ];
        file_put_contents($outdir . '/manifest.json.new', (string) json_encode($entry, JSON_UNESCAPED_SLASHES));
        rename($outdir . '/manifest.json.new', $outdir . '/manifest.json');
        $this->db->exec('DELETE FROM system_state WHERE key = ?', [self::STATE_KEY]); // Token verbraucht
        return $entry;
    }

    /** Veröffentlichtes Paket (Eintrag für GET /clients) oder null. @return array<string, mixed>|null */
    public function published(): ?array
    {
        $dir = $this->dir() . '/macos';
        $raw = @file_get_contents($dir . '/manifest.json');
        $e = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($e) || ($e['file'] ?? null) !== self::FILE || !is_file($dir . '/' . self::FILE)
            || !is_string($e['sha256'] ?? null) || !preg_match('/^[0-9a-f]{64}$/', $e['sha256'])) {
            return null;
        }
        return $e;
    }

    public function publishedFile(): ?string
    {
        return $this->published() !== null ? $this->dir() . '/macos/' . self::FILE : null;
    }

    /** @return array<string, mixed>|null */
    private function state(): ?array
    {
        $raw = $this->db->value('SELECT value FROM system_state WHERE key = ?', [self::STATE_KEY]);
        $s = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($s) ? $s : null;
    }

    /** @param array<string, mixed> $state */
    private function saveState(array $state): void
    {
        $this->db->exec(
            'INSERT INTO system_state (key, value, updated_at) VALUES (?, ?::jsonb, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            [self::STATE_KEY, $state],
        );
    }
}
