<?php

declare(strict_types=1);

namespace Polder\Access;

use Polder\Http\ApiException;
use Polder\Modules\Modules;

/**
 * Wirksame Rechte und Limits eines Kontos für eine Anfrage (Ergebnis von Policy). Nur die Prüfmethoden
 * can()/require()/limit() sind der Weg, Rechte abzufragen – keine verstreuten is_admin-Prüfungen in Controllern.
 *
 * Instanz-Administrator (is_admin): alles. Sonst gilt Rolle + Überschreibungen, mit erzwungener Hierarchie
 * (Permissions::effective). Rechte eines abgeschalteten Moduls sind wirkungslos.
 */
final class Access
{
    /** @var array<string, true> */
    private array $set;
    /** @var list<string>|null aktive Module (einmal je Anfrage gelesen) */
    private ?array $modulesOn = null;

    /**
     * @param list<string> $granted vergebene Rechte (Rolle + Überschreibungen), Hierarchie noch nicht angewendet
     * @param array<string, int|null> $limits wirksame Limits (fehlend/null = unbegrenzt)
     */
    public function __construct(
        public readonly int $userId,
        public readonly bool $instanceAdmin,
        array $granted,
        private readonly array $limits,
        private readonly Modules $modules,
        public readonly ?string $roleKey = null,
        public readonly ?int $roleId = null,
    ) {
        $this->set = array_fill_keys($instanceAdmin ? Permissions::all() : Permissions::effective($granted), true);
    }

    /** Hat das Konto das Recht (und ist das Modul des Rechts aktiv)? Unbekannte Schlüssel sind ein Programmierfehler. */
    public function can(string $key): bool
    {
        if (!Permissions::exists($key)) {
            throw new \InvalidArgumentException('Unbekanntes Recht: ' . $key);
        }
        if (!isset($this->set[$key])) {
            return false;
        }
        $module = Permissions::module($key);
        return $module === null || $this->moduleOn($module);
    }

    /** Mindestens eines der Rechte? */
    public function canAny(string ...$keys): bool
    {
        foreach ($keys as $k) {
            if ($this->can($k)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @throws ApiException 403 permission_denied (Verwaltung: 404, die Endpunkte sind für andere Konten nicht vorhanden)
     */
    public function require(string $key): void
    {
        if (!$this->can($key)) {
            throw self::denied($key);
        }
    }

    /** @throws ApiException wie require(), wenn keines der Rechte vorhanden ist */
    public function requireAny(string ...$keys): void
    {
        if (!$this->canAny(...$keys)) {
            throw self::denied($keys[0] ?? '');
        }
    }

    public static function denied(string $key): ApiException
    {
        if (Permissions::isAdminKey($key)) {
            return ApiException::notFound();
        }
        return new ApiException(403, 'permission_denied', 'err.you_do_not_have_permission_for_this', ['permission' => $key]);
    }

    /** Wirksames Limit (null = unbegrenzt). */
    public function limit(string $name): ?int
    {
        if (!Limits::exists($name)) {
            throw new \InvalidArgumentException('Unbekanntes Limit: ' . $name);
        }
        return $this->limits[$name] ?? null;
    }

    /** @return array<string, int|null> alle Limits (null = unbegrenzt) */
    public function limits(): array
    {
        $out = [];
        foreach (Limits::all() as $name) {
            $out[$name] = $this->limits[$name] ?? null;
        }
        return $out;
    }

    /**
     * Wirksame Rechte (Hierarchie und Module berücksichtigt) in Katalogreihenfolge, für /me.
     *
     * @return list<string>
     */
    public function permissions(): array
    {
        return array_values(array_filter(Permissions::all(), fn (string $k): bool => $this->can($k)));
    }

    /**
     * Teile der Betriebsdetails, die das Konto sehen darf (Schlüssel von Permissions::OPS_PARTS), sonst leer.
     *
     * @return list<string>
     */
    public function opsParts(): array
    {
        if (!$this->can(Permissions::DASHBOARD_OPS)) {
            return [];
        }
        return array_values(array_filter(array_keys(Permissions::OPS_PARTS), fn (string $p): bool => $this->can(Permissions::OPS_PARTS[$p])));
    }

    private function moduleOn(string $module): bool
    {
        $this->modulesOn ??= $this->modules->enabled();
        if ($module === Modules::DEVICES) {
            return in_array(Modules::BACKUP, $this->modulesOn, true) || in_array(Modules::DASHBOARD, $this->modulesOn, true);
        }
        return in_array($module, $this->modulesOn, true);
    }
}
