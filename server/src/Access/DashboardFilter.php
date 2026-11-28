<?php

declare(strict_types=1);

namespace Polder\Access;

/**
 * Entfernt aus Dashboard-Antworten, was das Konto nicht sehen darf (Rechte dashboard.metrics, dashboard.ops und
 * deren Einzelbereiche, docs/API.md „Rechte, Rollen und Limits“). Felder bleiben als null bzw. leer erhalten, damit
 * Clients ihre Form behalten. Gilt für Anmeldung und – mit den Rechten des Erstellers zum Abrufzeitpunkt – für Displays.
 */
final class DashboardFilter
{
    /** Alarm => Bereich (Teil von Permissions::OPS_PARTS) */
    private const ALERT_PART = [
        'service_down' => 'services', 'tls_expiring' => 'tls', 'domain_expiring' => 'tls', 'security_updates' => 'updates',
        'reboot_required' => 'updates', 'eol' => 'software', 'raid_degraded' => 'system', 'smart_failing' => 'system',
    ];

    /**
     * @param array<string, mixed> $dash Ergebnis von Dashboard::build bzw. der Display-Ansicht
     * @return array<string, mixed>
     */
    public static function overview(array $dash, Access $a): array
    {
        $metrics = $a->can(Permissions::DASHBOARD_METRICS);
        $parts = array_flip($a->opsParts());
        $ops = $a->can(Permissions::DASHBOARD_OPS);
        foreach ($dash['servers'] ?? [] as $i => $s) {
            if (!$metrics) {
                $s['current'] = null;
                $s['peaks'] = [];
            }
            if (!$ops || !is_array($s['ops'] ?? null)) {
                if (!$ops) {
                    $s['ops'] = null;
                }
            } else {
                $s['ops'] = self::ops($s['ops'], $parts);
            }
            if (!isset($parts['availability']) && array_key_exists('connectivity', $s)) {
                $s['connectivity'] = null;
            }
            $dash['servers'][$i] = $s;
        }
        if (!$metrics) {
            foreach ($dash['storageBoxes'] ?? [] as $i => $b) {
                foreach (['capacityBytes', 'usedBytes', 'usedPercent', 'growthBytesPerDay30d', 'fullInDays'] as $k) {
                    if (array_key_exists($k, $b)) {
                        $b[$k] = null;
                    }
                }
                if (array_key_exists('peaks', $b)) {
                    $b['peaks'] = [];
                }
                $dash['storageBoxes'][$i] = $b;
            }
        }
        return $dash;
    }

    /**
     * @param array<string, mixed> $o
     * @param array<string, int> $parts erlaubte Bereiche (Schlüssel)
     * @return array<string, mixed>
     */
    private static function ops(array $o, array $parts): array
    {
        $hide = static function (string $part, array $fields) use (&$o, $parts): void {
            if (!isset($parts[$part])) {
                foreach ($fields as $f) {
                    if (array_key_exists($f, $o)) {
                        $o[$f] = null;
                    }
                }
            }
        };
        $hide('services', ['services']);
        $hide('updates', ['updates', 'rebootRequired']);
        $hide('tls', ['tls', 'domains']);
        $hide('software', ['eol']);
        $hide('system', ['storage']);
        $hide('dbload', ['databases']);
        $hide('http', ['web']);
        $hide('processes', ['phpFpm']);
        if (isset($o['alerts']) && is_array($o['alerts'])) {
            $o['alerts'] = array_values(array_filter($o['alerts'], static fn (string $al): bool => !isset(self::ALERT_PART[$al]) || isset($parts[self::ALERT_PART[$al]])));
        }
        return $o;
    }

    /**
     * Betriebsdetails eines Servers (GET /devices/{id}/ops).
     *
     * @param array<string, mixed> $d
     * @return array<string, mixed>
     */
    public static function opsDetails(array $d, Access $a): array
    {
        $parts = array_flip($a->opsParts());
        $map = [
            'services' => ['failedUnits' => []],
            'updates' => ['updates' => []],
            'tls' => ['tls' => [], 'domains' => [], 'certIgnores' => []],
            'software' => ['software' => null, 'runtime' => null, 'eol' => [], 'changes' => []],
            'system' => ['system' => null],
            'processes' => ['processes' => null],
            'dbload' => ['dbLoad' => []],
            'http' => ['http5xx' => null, 'http' => null, 'errorLog' => []],
            'availability' => ['availability' => null],
        ];
        foreach ($map as $part => $fields) {
            if (!isset($parts[$part])) {
                foreach ($fields as $f => $empty) {
                    if (array_key_exists($f, $d)) {
                        $d[$f] = $empty;
                    }
                }
            }
        }
        return $d;
    }
}
