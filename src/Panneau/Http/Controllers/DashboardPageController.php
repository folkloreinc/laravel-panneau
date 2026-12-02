<?php

namespace Panneau\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Panneau\Dashboard\Dashboard;
use Panneau\Http\Controllers\Concerns\ReadsRouteParameters;
use Panneau\Http\Problem;

/**
 * `GET /dashboard/pages/{page}?params[content]=42`: a dashboard page with params, for their
 * values (panneau-js decision 0118). Its `resolve()` finds what they name and `can()` checks the
 * user, then it answers its title, or null for its label. A page that isn't a dashboard page of
 * the user with params, values that aren't exactly its params, or that name nothing, are a
 * `404`; a user who can't view it a `403`; malformed params a `422`.
 *
 * @internal
 */
final class DashboardPageController
{
    use ReadsRouteParameters;

    public function __construct(private readonly Dashboard $dashboard) {}

    public function __invoke(Request $request): JsonResponse
    {
        $page = $this->routeParameter($request, 'page');
        $user = $request->user();
        $params = $this->dashboard->resolvePage($user, $page, PageParamsQuery::read($request));
        if ($params === null) {
            return Problem::response(404, detail: __('This page does not exist.'));
        }

        return new JsonResponse(['title' => $this->dashboard->pageTitle($user, $page, $params)]);
    }
}
