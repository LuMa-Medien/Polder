<?php

declare(strict_types=1);

namespace Polder\Api;

use Polder\Access\DashboardFilter;
use Polder\Access\Permissions;
use Polder\Http\ApiException;
use Polder\Http\Input;
use Polder\Http\Json;
use Polder\Metrics\Dashboard;
use Polder\Metrics\DisplayMiddleware;
use Polder\Metrics\DisplayPresenter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Öffentlicher Abruf eines Dashboard-Displays (docs/API.md „Dashboard-Anzeige ohne Anmeldung“): ohne Sitzung,
 * nur mit „X-Display-Token“ (DisplayMiddleware), nur lesend. Sicht des Nutzers, der das Display angelegt hat;
 * die Antwort enthält nur die Felder der Positivliste (DisplayPresenter).
 */
final class DisplayController
{
    /** Zeiträume für Displays (längere nur in der angemeldeten Oberfläche) */
    private const RANGES = ['24h', '7d'];

    public function __construct(private readonly Dashboard $dashboard)
    {
    }

    public function dashboard(Request $request, Response $response): Response
    {
        $ctx = DisplayMiddleware::context($request);
        // mit Auswahl: PCs gehören dazu, wenn sie ausgewählt sind; Reihenfolge bleibt die des Dashboards
        $acc = $ctx->access ?? throw ApiException::unauthorized();
        $acc->require(Permissions::DASHBOARD_VIEW);
        $dash = $this->dashboard->build($ctx->userId, $ctx->isAdmin, $ctx->items !== null || $ctx->includeDesktops, $acc->can(Permissions::DEVICES_VIEW_ORG));
        $dash = DashboardFilter::overview($dash, $acc);
        if ($ctx->items !== null) {
            $dash['servers'] = array_values(array_filter($dash['servers'] ?? [], fn (array $s): bool => $ctx->shows('device', (string) ($s['device']['id'] ?? ''))));
            $dash['storageBoxes'] = array_values(array_filter($dash['storageBoxes'] ?? [], fn (array $b): bool => $ctx->shows('box', (string) ($b['id'] ?? ''))));
        }
        return Json::write($response, DisplayPresenter::dashboard($dash, $ctx, $ctx->label));
    }

    /** GET /display/series?ref=…&metric=…&range=24h|7d – nur für Objekte dieses Displays (sonst 404). */
    public function series(Request $request, Response $response): Response
    {
        $ctx = DisplayMiddleware::context($request);
        $ref = Input::queryString($request, 'ref');
        $range = Input::queryString($request, 'range') ?? '24h';
        if (!in_array($range, self::RANGES, true)) {
            throw ApiException::badRequest('err.invalid_range_parameter_24h_7d');
        }
        if ($ref === null || !preg_match('/^[sb]_[A-Za-z0-9_-]{22}$/', $ref)) {
            throw ApiException::notFound();
        }
        $acc = $ctx->access ?? throw ApiException::unauthorized();
        $acc->require(Permissions::DASHBOARD_VIEW);
        $acc->require(Permissions::DASHBOARD_METRICS);
        $org = $acc->can(Permissions::DEVICES_VIEW_ORG);
        $targets = $this->dashboard->targets($ctx->userId, $ctx->isAdmin, $ctx->items !== null || $ctx->includeDesktops, $org);
        $device = null;
        $box = null;
        // Referenz über alle Objekte des Displays nachrechnen (hash_equals: Vergleich in konstanter Zeit)
        foreach ($ref[0] === 's' ? $targets['devices'] : [] as $id) {
            if ($ctx->shows('device', $id) && hash_equals(DisplayPresenter::ref($ctx, 'server', $id), $ref)) {
                $device = $id;
            }
        }
        foreach ($ref[0] === 'b' ? $targets['boxes'] : [] as $id) {
            if ($ctx->shows('box', (string) $id) && hash_equals(DisplayPresenter::ref($ctx, 'box', $id), $ref)) {
                $box = $id;
            }
        }
        if ($device === null && $box === null) {
            throw ApiException::notFound();
        }
        $points = $this->dashboard->series($ctx->userId, $ctx->isAdmin, $device, $box, Input::queryString($request, 'metric'), $range, $org);
        return Json::write($response, ['points' => $points]);
    }
}
