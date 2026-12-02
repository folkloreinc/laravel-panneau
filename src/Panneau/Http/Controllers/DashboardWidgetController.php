<?php

namespace Panneau\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Panneau\Auth\Authorizer;
use Panneau\Dashboard\Dashboard;
use Panneau\Dashboard\Period;
use Panneau\Dashboard\Widget;
use Panneau\Dashboard\WidgetPeriod;
use Panneau\Dashboard\WidgetRequest;
use Panneau\Http\Controllers\Concerns\ReadsRouteParameters;
use Panneau\Http\Problem;
use Panneau\Panels\Panels;
use Panneau\Query\ResourceQuery;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;
use stdClass;

/**
 * `GET /dashboard/widgets/{widget}`: the data of a widget, as the user (panneau-js decisions 0064,
 * 0084 and 0089), of a dashboard page (`?page={page}`, the home page without it), or of the summary
 * of a resource (`?resource={resource}`, with the filters and the search of its list), with the
 * period of its overview (`period[option]`, `period[from]`, `period[to]`), and on a dashboard page
 * with params, their values (`params[content]=42`, panneau-js decision 0118), resolved and
 * authorized by the page: a `404` or a `403` as `GET /dashboard/pages/{page}`. A widget that isn't on
 * that page or in that summary of the user, or that reads resources (a resource, the sources of a
 * series, the rows of a table), is a `404`; `page` and
 * `resource` together, an empty one, or a wrong period, a `422`; the summary of a resource the
 * user can't list a `403`; data in the wrong shape a `500`.
 *
 * @internal
 */
final class DashboardWidgetController
{
    use ReadsRouteParameters;

    public function __construct(
        private readonly Dashboard $dashboard,
        private readonly ResourceRegistry $resources,
        private readonly Authorizer $authorizer,
        private readonly Panels $panels,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $id = $this->routeParameter($request, 'widget');
        $user = $request->user();
        $place = $this->place($request);
        $period = WidgetPeriod::read($request->query('period'));
        if (is_string($period)) {
            throw ValidationException::withMessages(['period' => [$period]]);
        }

        if ($place['resource'] !== null) {
            $resource = $this->resources->find($place['resource']);
            if ($resource !== null && ! $this->authorizer->allowsResource($user, $resource, 'viewAny')) {
                throw new AuthorizationException;
            }
            $widget = $resource !== null ? $this->dashboard->findInSummary($user, $resource, $id) : null;
            $widgetRequest = $resource !== null && $widget !== null
                ? new WidgetRequest(
                    $id,
                    null,
                    $resource->id(),
                    $this->listQuery($request, $resource, $widget),
                    $this->periodOf($widget, $this->dashboard->summaryPeriod($resource), $period),
                )
                : null;
        } else {
            $values = PageParamsQuery::read($request);
            $params = null;
            if ($values !== [] || $this->dashboard->hasParams($user, $place['page'])) {
                $params = $this->dashboard->resolvePage($user, $place['page'], $values);
                if ($params === null) {
                    return Problem::response(404, detail: __('This widget is not on your dashboard.'));
                }
            }
            $widget = $this->dashboard->find($user, $id, $place['page'], $params);
            $widgetRequest = $widget !== null
                ? new WidgetRequest($id, $place['page'], period: $this->periodOf($widget, $this->dashboard->pagePeriod($user, $place['page']), $period), params: $params)
                : null;
        }
        if ($widget === null || $widgetRequest === null || $widget->readsResources()) {
            return Problem::response(404, detail: __('This widget is not on your dashboard.'));
        }
        $data = $this->dashboard->data($widget, $user, $widgetRequest);

        // An empty object, not a JSON list
        return new JsonResponse($data === [] ? new stdClass : $data);
    }

    /**
     * Where the widget is: a dashboard page, `home` without one, or the summary of a resource,
     * as `readWidgetDataQuery()` of `@panneau/protocol` reads it.
     *
     * @return array{page: string, resource: null}|array{page: null, resource: string}
     *
     * @throws ValidationException
     */
    private function place(Request $request): array
    {
        // An empty value is null after the middleware that converts empty strings
        $hasPage = $request->query->has('page');
        $hasResource = $request->query->has('resource');
        if ($hasPage && $hasResource) {
            throw ValidationException::withMessages(['page' => [__('A widget is on a page or in a summary, not both.')]]);
        }
        if ($hasResource) {
            if ($request->query->has('params')) {
                throw ValidationException::withMessages(['params' => [__('A widget of a summary has no params.')]]);
            }
            $resource = $request->query('resource');
            if (! is_string($resource) || $resource === '') {
                throw ValidationException::withMessages(['resource' => [__('The resource must not be empty.')]]);
            }

            return ['page' => null, 'resource' => $resource];
        }
        $page = $hasPage ? $request->query('page') : Dashboard::HOME;
        if (! is_string($page) || $page === '') {
            throw ValidationException::withMessages(['page' => [__('The page must not be empty.')]]);
        }

        return ['page' => $page, 'resource' => null];
    }

    /**
     * The period a widget gets: the one of the request, when its overview has a period and the
     * widget follows it.
     */
    private function periodOf(Widget $widget, ?Period $overview, ?WidgetPeriod $period): ?WidgetPeriod
    {
        return $overview !== null && $widget->getPeriod() !== false ? $period : null;
    }

    /**
     * The query of the list of a summary, as the list reads it: its filters and its search, in
     * the scope of the resource. Without them for a widget that doesn't follow the list.
     */
    private function listQuery(Request $request, Resource $resource, Widget $widget): ResourceQuery
    {
        $parameters = $widget->getFollowsList() === false
            ? []
            : array_intersect_key($request->query(), ['filter' => true, 'q' => true]);

        return ResourceQuery::fromParameters(
            $parameters,
            $this->resources->queryOptions(
                $resource,
                (int) $this->panels->config('list.per_page', 20),
                (int) $this->panels->config('list.max_per_page', 100),
            ),
            $resource->repositoryScope($request),
        );
    }
}
