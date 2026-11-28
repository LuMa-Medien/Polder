<?php

declare(strict_types=1);

namespace Polder\Config;

use Symfony\Component\Dotenv\Dotenv;

/**
 * Zentrale Konfiguration. Quelle: /etc/polder/polder.env (Produktion), sonst server/.env.
 * Über POLDER_ENV_FILE lässt sich eine andere Datei erzwingen (Tests).
 */
final class Config
{
    /** @var array<string, string> Werte aus der Datenbank (Verwaltung), Vorrang vor polder.env */
    private array $overrides = [];

    /** @param array<string, string> $values */
    private function __construct(private array $values, private string $baseDir)
    {
    }

    /**
     * Werte aus der Verwaltung (instance_settings) über polder.env legen. Nur für die in
     * Polder\Settings\SettingsRegistry genannten Schlüssel (Kernel::applySettings).
     *
     * @param array<string, string> $overrides
     */
    public function applyOverrides(array $overrides): void
    {
        $this->overrides = $overrides;
    }

    /** Wert ohne die Werte der Verwaltung (polder.env bzw. Umgebung). */
    public function envValue(string $key): ?string
    {
        $v = $this->values[$key] ?? null;
        return ($v === null || $v === '') ? null : $v;
    }

    public function hasOverride(string $key): bool
    {
        return array_key_exists($key, $this->overrides);
    }

    public static function load(?string $baseDir = null): self
    {
        $baseDir ??= dirname(__DIR__, 2);
        $file = getenv('POLDER_ENV_FILE') ?: null;
        if ($file === null) {
            $file = is_readable('/etc/polder/polder.env') ? '/etc/polder/polder.env' : $baseDir . '/.env';
        }
        $values = [];
        if (is_readable($file)) {
            $values = (new Dotenv())->parse((string) file_get_contents($file), $file);
        }
        // Echte Umgebungsvariablen haben Vorrang (z. B. in Tests)
        foreach ($values as $k => $_) {
            $env = getenv($k);
            if ($env !== false) {
                $values[$k] = $env;
            }
        }
        return new self($values, $baseDir);
    }

    /** @param array<string, string> $values */
    public static function fromArray(array $values, ?string $baseDir = null): self
    {
        return new self($values, $baseDir ?? dirname(__DIR__, 2));
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $v = $this->overrides[$key] ?? $this->values[$key] ?? null;
        return ($v === null || $v === '') ? $default : $v;
    }

    public function require(string $key): string
    {
        $v = $this->get($key);
        if ($v === null) {
            throw new \RuntimeException("Konfigurationswert fehlt: $key");
        }
        return $v;
    }

    public function int(string $key, int $default): int
    {
        $v = $this->get($key);
        return $v === null ? $default : (int) $v;
    }

    /** Pfad; relative Angaben gelten relativ zum server/-Verzeichnis. */
    public function path(string $key, ?string $default = null): string
    {
        $v = $this->get($key, $default);
        if ($v === null) {
            throw new \RuntimeException("Konfigurationswert fehlt: $key");
        }
        if (!str_starts_with($v, '/')) {
            $v = $this->baseDir . '/' . ltrim($v, './');
        }
        return rtrim($v, '/');
    }

    /** @return list<string> */
    public function list(string $key): array
    {
        $v = $this->get($key);
        if ($v === null) {
            return [];
        }
        return array_values(array_filter(array_map('trim', explode(',', $v)), fn ($s) => $s !== ''));
    }

    /**
     * Öffentliche Adresse der Instanz ohne Schrägstrich am Ende (Links in Mails, Kopplungs-, Display- und
     * Repository-URLs). Quelle: PUBLIC_URL, sonst APP_URL; ohne beides http://localhost (nur Entwicklung).
     */
    public function publicUrl(): string
    {
        return rtrim($this->get('PUBLIC_URL') ?? $this->get('APP_URL') ?? 'http://localhost', '/');
    }

    public function isProduction(): bool
    {
        return $this->get('APP_ENV', 'production') === 'production';
    }

    public function baseDir(): string
    {
        return $this->baseDir;
    }
}
