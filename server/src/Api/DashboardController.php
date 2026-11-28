<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\I18n\Translator;
use Polder\Access\DashboardFilter;
use Polder\Access\Limits;
use Polder\Access\Permissions;
use Polder\Access\Usage;
use Polder\Auth\AuthMiddleware;
use Polder\Backup\DeviceRepository;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Metrics\Dashboard;
use Polder\Metrics\DashboardDisplays;
use Polder\Metrics\ServerOrder;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * GET /dashboard und GET /dashboard/series (docs/API.md „Dashboard“): nur mit App-/Browser-Sitzung
 * (Agent-Token → 403), eigene Geräte; Storage Boxen des Speicherpools nur für Admins. Dazu die Verwaltung
 * der Display-Links, die Namen der Storage Boxen (docs/API.md „Dashboard-Anzeige ohne Anmeldung …“) und die
 * Anordnung der Server (docs/API.md „Dashboard: Anordnung der Server“).
 */
final class DashboardController
{
    public function __construct(
        private readonly Dashboard $dashboard,
        private readonly DeviceRepository $devices,
        private readonly DashboardDisplays $displays,
        private readonly Usage $usage,
    ) {
    }

    public function overview(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $desktops = match (Input::queryString($request, 'includeDesktops')) {
            null, 'false', '0' => false,
            'true', '1' => true,
            default => throw ApiException::badRequest('err.invalid_includedesktops_parameter'),
        };
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::DASHBOARD_VIEW);
        $dash = $this->dashboard->build($ctx->userId, $acc->can(Permissions::ADMIN_STORAGE), $desktops, $acc->can(Permissions::DEVICES_VIEW_ORG));
        return Json::write($response, DashboardFilter::overview($dash, $acc));
    }

    public function series(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::DASHBOARD_VIEW);
        $acc->require(Permissions::DASHBOARD_METRICS);
        $points = $this->dashboard->series(
            $ctx->userId,
            $acc->can(Permissions::ADMIN_STORAGE),
            Input::queryString($request, 'device'),
            Input::queryString($request, 'storageBox'),
            Input::queryString($request, 'metric'),
            Input::queryString($request, 'range'),
            $acc->can(Permissions::DEVICES_VIEW_ORG),
        );
        return Json::write($response, ['points' => $points]);
    }

    public function displays(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        AuthMiddleware::access($request)->require(Permissions::DASHBOARD_DISPLAYS);
        return Json::write($response, ['displays' => $this->displays->list($ctx->userId)]);
    }

    public function createDisplay(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        AuthMiddleware::access($request)->require(Permissions::DASHBOARD_DISPLAYS);
        $in = Input::json($request);
        $label = $in->string('label', true, 100);
        if ($label !== null && (trim($label) === '' || preg_match('/\p{Cc}/u', $label))) {
            $in->addError('label', 'err.label_without_control_characters_expected');
        }
        $desktops = $in->bool('includeDesktops') ?? false;
        $s = self::displaySettings($in);
        $in->validate();
        $this->usage->check(AuthMiddleware::access($request), Limits::DISPLAY_LINKS);
        $created = $this->displays->create($ctx->userId, trim((string) $label), $desktops, $s['items'] ?? null, $s['perPage'] ?? null,
            $s['rotateSeconds'] ?? DashboardDisplays::DEFAULT_ROTATE)
            ?? throw new ApiException(409, 'conflict', Translator::m('err.max_active_display_links', ['max' => DashboardDisplays::MAX_ACTIVE]));
        return Json::write($response, $created, 201);
    }

    /**
     * PATCH /dashboard/displays/{id} – nur die übergebenen Felder (label, includeDesktops, items, perPage,
     * rotateSeconds) ändern; der Link bleibt gleich. Unbekannt/fremd → 404, widerrufen → 409.
     *
     * @param array<string, string> $args
     */
    public function updateDisplay(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        AuthMiddleware::access($request)->require(Permissions::DASHBOARD_DISPLAYS);
        $id = Input::uuidArg($args['id'] ?? null);
        $in = Input::json($request);
        $changes = self::displaySettings($in);
        if ($in->has('label')) {
            $label = $in->string('label', true, 100);
            if ($label !== null && (trim($label) === '' || preg_match('/\p{Cc}/u', $label))) {
                $in->addError('label', 'err.label_without_control_characters_expected');
            }
            $changes['label'] = trim((string) $label);
        }
        if ($in->has('includeDesktops')) {
            $changes['includeDesktops'] = $in->bool('includeDesktops', true);
        }
        $in->validate();
        $result = $this->displays->update($ctx->userId, $id, $changes);
        if ($result === 'missing') {
            throw ApiException::notFound();
        }
        if ($result === 'revoked') {
            throw new ApiException(409, 'conflict', 'err.the_display_link_has_been_revoked');
        }
        foreach ($this->displays->list($ctx->userId) as $d) {
            if ($d['id'] === $id) {
                return Json::write($response, $d);
            }
        }
        throw ApiException::notFound();
    }

    /**
     * Auswahl und Rotation aus der Anfrage (nur vorhandene Schlüssel): items (null = alle, sonst Liste
     * „device:<uuid>“ / „box:<Kennung>“, Doppelte entfernt), perPage (null oder 1…50), rotateSeconds (5…3600).
     *
     * @return array<string, mixed>
     */
    private static function displaySettings(Input $in): array
    {
        $out = [];
        if ($in->has('items')) {
            $out['items'] = $in->raw('items') === null ? null : array_values(array_unique(array_map(
                fn (string $i): string => str_starts_with($i, 'device:') ? strtolower($i) : $i,
                $in->stringList('items', '/^(?:device:[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}|box:[A-Za-z0-9._-]{1,100})$/',
                    DashboardDisplays::MAX_ITEMS),
            )));
        }
        if ($in->has('perPage')) {
            $out['perPage'] = $in->int('perPage', false, 1, DashboardDisplays::MAX_PER_PAGE);
        }
        if ($in->has('rotateSeconds')) {
            $out['rotateSeconds'] = $in->int('rotateSeconds', true, DashboardDisplays::MIN_ROTATE, DashboardDisplays::MAX_ROTATE);
        }
        return $out;
    }

    /** @param array<string, string> $args */
    public function revokeDisplay(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        AuthMiddleware::access($request)->require(Permissions::DASHBOARD_DISPLAYS);
        if (!$this->displays->revoke($ctx->userId, Input::uuidArg($args['id'] ?? null))) {
            throw ApiException::notFound();
        }
        return Json::noContent($response);
    }

    /**
     * PUT /dashboard/server-order { "deviceIds": ["…", …] } → 200 { "deviceIds": [gespeicherte Reihenfolge] }.
     * Höchstens ServerOrder::MAX_ITEMS UUIDs ohne Doppelte (sonst 422); fremde/unbekannte/entfernte Geräte werden
     * übergangen.
     */
    public function putServerOrder(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        AuthMiddleware::access($request)->require(Permissions::DASHBOARD_ARRANGE);
        $in = Input::json($request);
        $ids = array_map('strtolower', $in->stringList('deviceIds', '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', ServerOrder::MAX_ITEMS));
        if (count(array_unique($ids)) !== count($ids)) {
            $in->addError('deviceIds', 'err.each_device_at_most_once');
        }
        $in->validate();
        return Json::write($response, ['deviceIds' => $this->dashboard->saveServerOrder($ctx->userId, $ids)]);
    }

    /** DELETE /dashboard/server-order → 204 (wieder alphabetisch nach Namen) */
    public function resetServerOrder(Request $request, Response $response): Response
    {
        $ctx = AuthMiddleware::context($request);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        AuthMiddleware::access($request)->require(Permissions::DASHBOARD_ARRANGE);
        $this->dashboard->resetServerOrder($ctx->userId);
        return Json::noContent($response);
    }

    /**
     * PATCH /dashboard/storage-boxes/{id} { "name": "…" | null } → 204 (null/leer = Standardname)
     *
     * @param array<string, string> $args
     */
    public function renameBox(Request $request, Response $response, array $args): Response
    {
        $ctx = AuthMiddleware::context($request);
        DeviceController::denyAgent($this->devices, $ctx->userId, $ctx->sessionId);
        $acc = AuthMiddleware::access($request);
        $acc->require(Permissions::DASHBOARD_ARRANGE);
        $box = (string) ($args['id'] ?? '');
        $in = Input::json($request);
        if (!$in->has('name')) {
            $in->addError('name', 'err.required');
        }
        $name = $in->string('name', false, 100);
        if ($name !== null) {
            $name = trim($name);
            if (preg_match('/\p{Cc}/u', $name)) {
                $in->addError('name', 'err.name_without_control_characters_expected');
            }
        }
        $in->validate();
        $this->dashboard->renameBox($ctx->userId, $acc->can(Permissions::ADMIN_STORAGE), $box, $name === '' ? null : $name);
        return Json::noContent($response);
    }
}
