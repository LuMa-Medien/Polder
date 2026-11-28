<?php

declare(strict_types=1);

namespace Polder\Metrics;

/**
 * Kennung einer Hetzner Storage Box: { host, account, subAccount } (docs/API.md „Dashboard“).
 *
 * Erkannt an der Mount-Quelle: Host u123456(-subN).your-storagebox.de (CIFS //host/share, NFS host:/pfad,
 * davfs https://host/…, SSHFS user@host:…) bzw. bei SSHFS am Benutzer uXXXX(-subN)@… (Zugriff über einen
 * Alias-Host). Messungen derselben Box (gleicher account, auch über verschiedene Sub-Accounts) werden im
 * Dashboard zu einer Box zusammengeführt.
 */
final class StorageBoxIdent
{
    private const HOST = '/(?<![a-z0-9-])(u[0-9]{1,10})(-sub[0-9]{1,6})?\.your-storagebox\.de(?![a-z0-9-])/i';
    private const SSH_USER = '/^(u[0-9]{1,10})(-sub[0-9]{1,6})?@/i';

    /**
     * Kennung aus Mount-Quelle und Dateisystemtyp; null = keine Storage Box.
     *
     * @return array{host: string, account: string, subAccount: string|null}|null
     */
    public static function fromSource(?string $source, ?string $fsType = null): ?array
    {
        if ($source === null || $source === '') {
            return null;
        }
        if (preg_match(self::HOST, $source, $m)) {
            return self::make(strtolower($m[1]), isset($m[2]) ? strtolower($m[2]) : null);
        }
        $type = strtolower((string) $fsType);
        if (($type === 'fuse.sshfs' || $type === 'sshfs') && preg_match(self::SSH_USER, $source, $m)) {
            return self::make(strtolower($m[1]), isset($m[2]) ? strtolower($m[2]) : null);
        }
        return null;
    }

    /**
     * Vom Agent gemeldete Kennung prüfen und vereinheitlichen; null = ungültig.
     *
     * @return array{host: string, account: string, subAccount: string|null}|null
     */
    public static function validate(mixed $v): ?array
    {
        if (!is_array($v) || !is_string($v['account'] ?? null)) {
            return null;
        }
        $account = strtolower($v['account']);
        if (!preg_match('/^u[0-9]{1,10}$/', $account)) {
            return null;
        }
        $sub = $v['subAccount'] ?? null;
        if ($sub !== null) {
            if (!is_string($sub) || !preg_match('/^' . $account . '(-sub[0-9]{1,6})$/', strtolower($sub), $m)) {
                return null;
            }
            $sub = $m[1];
        }
        $host = $v['host'] ?? null;
        if ($host !== null && (!is_string($host) || !preg_match('/^' . $account . '(-sub[0-9]{1,6})?\.your-storagebox\.de$/', strtolower($host)))) {
            return null;
        }
        $ident = self::make($account, $sub);
        if (is_string($host)) {
            $ident['host'] = strtolower($host);
        }
        return $ident;
    }

    /**
     * Kennung der Box, die unter $path eingebunden ist, aus einer mounts-Datei (/proc/self/mounts).
     *
     * @return array{host: string, account: string, subAccount: string|null}|null
     */
    public static function forPath(string $path, string $mountsFile = '/proc/self/mounts'): ?array
    {
        $raw = @file_get_contents($mountsFile);
        if (!is_string($raw)) {
            return null;
        }
        $path = rtrim($path, '/') . '/';
        $best = null;
        $bestLen = -1;
        foreach (explode("\n", $raw) as $line) {
            $f = explode(' ', trim($line));
            if (count($f) < 3) {
                continue;
            }
            $mount = rtrim(self::unescape($f[1]), '/') . '/';
            // längster Mountpunkt, unter dem der Pfad liegt (autofs-Eintrag und echter Mount darüber: die Box zählt)
            if (!str_starts_with($path, $mount) || strlen($mount) < $bestLen) {
                continue;
            }
            $ident = self::fromSource(self::unescape($f[0]), $f[2]);
            if ($ident !== null || strlen($mount) > $bestLen) {
                $best = $ident;
                $bestLen = strlen($mount);
            }
        }
        return $best;
    }

    /** @return array{host: string, account: string, subAccount: string|null} */
    private static function make(string $account, ?string $subSuffix): array
    {
        $sub = $subSuffix === null ? null : $account . $subSuffix;
        return ['host' => ($sub ?? $account) . '.your-storagebox.de', 'account' => $account, 'subAccount' => $sub];
    }

    /** Oktal-Escapes der mounts-Datei (\040 = Leerzeichen). */
    private static function unescape(string $s): string
    {
        return (string) preg_replace_callback('/\\\\([0-7]{3})/', fn (array $m): string => chr((int) octdec($m[1])), $s);
    }
}
