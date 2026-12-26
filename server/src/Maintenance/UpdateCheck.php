<?php

declare(strict_types=1);

namespace Polder\Maintenance;

use GuzzleHttp\ClientInterface;
use Polder\Config\Config;
use Polder\Db\Database;
use Polder\I18n\Translator;
use Polder\Notify\Notifier;
use Psr\Log\LoggerInterface;

/**
 * Update-Prüfung (Job „update.check“, täglich): fragt die neueste veröffentlichte Version des Polder-Repositorys ab
 * (Standard: GitHub-Releases von LuMa-Medien/polder, UPDATE_CHECK_URL) und vergleicht sie mit der installierten
 * (Datei VERSION im Checkout). Gibt es eine neuere, bekommen die Administratoren einmal je Version eine
 * Benachrichtigung; die Weboberfläche zeigt einen Hinweis (GET /admin/update). Es wird nie automatisch aktualisiert.
 * Fehler beim Abruf werden nur protokolliert; der zuletzt bekannte Stand bleibt erhalten.
 *
 * system_state: „update:latest“ (zuletzt gefundene Version), „update:notified“ (zuletzt gemeldete Version).
 */
final class UpdateCheck
{
    public const DEFAULT_URL = 'https://api.github.com/repos/LuMa-Medien/polder/releases/latest';
    public const COMMAND = 'polder-update';
    private const LATEST_KEY = 'update:latest';
    private const NOTIFIED_KEY = 'update:notified';

    public function __construct(
        private readonly Config $config,
        private readonly Database $db,
        private readonly ClientInterface $http,
        private readonly Notifier $notifier,
        private readonly LoggerInterface $log,
        private readonly string $versionFile,
    ) {
    }

    public function enabled(): bool
    {
        return $this->config->get('UPDATE_CHECK_ENABLED', '1') === '1';
    }

    public function url(): string
    {
        return $this->config->get('UPDATE_CHECK_URL', self::DEFAULT_URL) ?? self::DEFAULT_URL;
    }

    /** Installierte Version (VERSION im Checkout) oder null. */
    public function installedVersion(): ?string
    {
        $raw = @file_get_contents($this->versionFile);
        return is_string($raw) ? self::normalize($raw) : null;
    }

    /** „v1.2.3“ → „1.2.3“; null, wenn es keine Versionsnummer ist. */
    public static function normalize(string $v): ?string
    {
        $v = trim($v);
        $v = preg_replace('/^v(?=\d)/i', '', $v) ?? $v;
        return preg_match('/^\d+(\.\d+){1,3}([-+][0-9A-Za-z.-]+)?$/', $v) === 1 ? $v : null;
    }

    public static function isNewer(string $latest, string $installed): bool
    {
        return version_compare($latest, $installed, '>');
    }

    /**
     * Neueste Veröffentlichung aus der Antwort: ein Release-Objekt (…/releases/latest) oder eine Liste
     * (…/releases; die erste, die weder Entwurf noch Vorabversion ist).
     *
     * @return array{version: string, url: ?string, name: ?string, publishedAt: ?string}|null
     */
    public static function parseRelease(mixed $data): ?array
    {
        if (!is_array($data)) {
            return null;
        }
        $candidates = array_is_list($data) ? $data : [$data];
        foreach ($candidates as $r) {
            if (!is_array($r) || ($r['draft'] ?? false) === true || ($r['prerelease'] ?? false) === true) {
                continue;
            }
            $version = is_string($r['tag_name'] ?? null) ? self::normalize($r['tag_name']) : null;
            if ($version === null) {
                continue;
            }
            $url = is_string($r['html_url'] ?? null) && str_starts_with($r['html_url'], 'https://') ? $r['html_url'] : null;
            return [
                'version' => $version,
                'url' => $url,
                'name' => is_string($r['name'] ?? null) ? mb_substr($r['name'], 0, 200) : null,
                'publishedAt' => is_string($r['published_at'] ?? null) ? $r['published_at'] : null,
            ];
        }
        return null;
    }

    /** Job: abfragen, Stand speichern, bei neuer Version einmalig benachrichtigen. Liefert die gefundene Version. */
    public function run(): ?string
    {
        if (!$this->enabled()) {
            return null;
        }
        $url = $this->url();
        $release = $this->fetch($url);
        if ($release === null) {
            return null;
        }
        $this->db->exec(
            'INSERT INTO system_state (key, value, updated_at) VALUES (?, ?::jsonb, now())
             ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
            [self::LATEST_KEY, $release + ['checkedAt' => gmdate(DATE_ATOM)]],
        );
        $installed = $this->installedVersion();
        if ($installed === null || !self::isNewer($release['version'], $installed)) {
            return $release['version'];
        }
        $notified = $this->db->value("SELECT value->>'version' FROM system_state WHERE key = ?", [self::NOTIFIED_KEY]);
        if ($notified !== $release['version']) {
            // nur als gemeldet vermerken, wenn die Meldung angekommen ist – sonst beim nächsten Lauf erneut
            $delivered = $this->notifier->sendReported(
                Notifier::INFO,
                Translator::m('notify.update_available.title', ['version' => $release['version']]),
                Translator::m('notify.update_available.body', [
                    'version' => $release['version'], 'installed' => $installed, 'command' => self::COMMAND,
                    'url' => $release['url'] ?? $url,
                ]),
                'update:' . $release['version'],
                400 * 86400,
            );
            if (!$delivered) {
                return $release['version'];
            }
            $this->db->exec(
                'INSERT INTO system_state (key, value, updated_at) VALUES (?, ?::jsonb, now())
                 ON CONFLICT (key) DO UPDATE SET value = EXCLUDED.value, updated_at = now()',
                [self::NOTIFIED_KEY, ['version' => $release['version']]],
            );
        }
        return $release['version'];
    }

    /**
     * Stand für die Weboberfläche (GET /admin/update).
     *
     * @return array{enabled: bool, installed: ?string, latest: ?array{version: string, url: ?string, name: ?string, publishedAt: ?string}, checkedAt: ?string, updateAvailable: bool, command: string}
     */
    public function status(): array
    {
        $installed = $this->installedVersion();
        $latest = null;
        $checkedAt = null;
        if ($this->enabled()) {
            $raw = $this->db->value('SELECT value FROM system_state WHERE key = ?', [self::LATEST_KEY]);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            $parsed = is_array($data) && is_string($data['version'] ?? null) ? self::normalize($data['version']) : null;
            if ($parsed !== null) {
                $latest = [
                    'version' => $parsed,
                    'url' => is_string($data['url'] ?? null) ? $data['url'] : null,
                    'name' => is_string($data['name'] ?? null) ? $data['name'] : null,
                    'publishedAt' => is_string($data['publishedAt'] ?? null) ? $data['publishedAt'] : null,
                ];
                $checkedAt = is_string($data['checkedAt'] ?? null) ? $data['checkedAt'] : null;
            }
        }
        return [
            'enabled' => $this->enabled(),
            'installed' => $installed,
            'latest' => $latest,
            'checkedAt' => $checkedAt,
            'updateAvailable' => $latest !== null && $installed !== null && self::isNewer($latest['version'], $installed),
            'command' => self::COMMAND,
        ];
    }

    /** @return array{version: string, url: ?string, name: ?string, publishedAt: ?string}|null */
    private function fetch(string $url): ?array
    {
        if (!str_starts_with($url, 'https://')) {
            $this->log->warning('Update-Prüfung: nur https-Adressen werden abgefragt', ['url' => $url]);
            return null;
        }
        try {
            $res = $this->http->request('GET', $url, [
                'timeout' => 15, 'connect_timeout' => 5, 'http_errors' => false,
                'allow_redirects' => ['max' => 3, 'protocols' => ['https']],
                'headers' => ['Accept' => 'application/vnd.github+json, application/json', 'User-Agent' => 'Polder-Update-Check'],
            ]);
            if ($res->getStatusCode() !== 200) {
                $this->log->warning('Update-Prüfung fehlgeschlagen', ['url' => $url, 'status' => $res->getStatusCode()]);
                return null;
            }
            $release = self::parseRelease(json_decode($res->getBody()->read(1 << 20), true));
            if ($release === null) {
                $this->log->warning('Update-Prüfung: keine Versionsnummer in der Antwort', ['url' => $url]);
            }
            return $release;
        } catch (\Throwable $e) {
            $this->log->warning('Update-Prüfung fehlgeschlagen', ['url' => $url, 'error' => $e->getMessage()]);
            return null;
        }
    }
}
