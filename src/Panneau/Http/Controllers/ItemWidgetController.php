<?php

namespace Panneau\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Panneau\Dashboard\Dashboard;
use Panneau\Dashboard\WidgetPeriod;
use Panneau\Dashboard\WidgetRequest;
use Panneau\Http\Controllers\Concerns\ReadsRouteParameters;
use Panneau\Http\Problem;
use Panneau\Operations\ShowItemHeader;
use Panneau\Resources\ResourceRegistry;
use stdClass;

/**
 * `GET /resources/{resource}/{id}/widgets/{widget}`: the data of a widget of the page of an item
 * (panneau-js decision 0123), as the user, with the period of the page (`period[option]`,
 * `period[from]`, `period[to]`). The item is found and authorized as
 * `GET /resources/{resource}/{id}/header` finds it, then the widget among the widgets of the
 * resource's `show()` for the user and that item:
 *
 * - `404` for an item that doesn't exist, a resource whose items don't open their page, a widget
 *   that isn't on that page for the user, or that is refused for the item (its ability gets it),
 *   a widget that reads resources, and for any id of a resource the user can't view at all;
 * - `403` for an item of a resource the user can list but can't view;
 * - `422` for a wrong period;
 * - `503` when a source fails (`SourceUnavailableException`), while the item or the data is read;
 * - `500` for data in the wrong shape.
 *
 * @internal
 */
final class ItemWidgetController
{
    use ReadsRouteParameters;

    public function __construct(
        private readonly Dashboard $dashboard,
        private readonly ResourceRegistry $resources,
        private readonly ShowItemHeader $items,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $id = $this->routeParameter($request, 'widget');
        $user = $request->user();
        $period = WidgetPeriod::read($request->query('period'));
        if (is_string($period)) {
            throw ValidationException::withMessages(['period' => [$period]]);
        }
        $resource = $this->items->resource($this->routeParameter($request, 'resource'));
        // A resource whose items have no page: a 404 for any id, which tells nothing of its items
        if ($resource->open() !== 'show') {
            return Problem::response(404, detail: __('This widget is not on the page of this item.'));
        }
        $item = $this->items->find($user, $resource, $this->routeParameter($request, 'id'), $request);
        // The ability of a widget decides for the item too: strictly, on an item read lightly
        $widget = $this->dashboard->findInShow($user, $resource, $id, $item, fn (Closure $check): bool => $this->items->checking($resource, $check));
        if ($widget === null || $widget->readsResources()) {
            return Problem::response(404, detail: __('This widget is not on the page of this item.'));
        }
        $overview = $this->dashboard->showPeriod($resource);
        $data = $this->dashboard->data($widget, $user, new WidgetRequest(
            $id,
            null,
            $resource->id(),
            period: $overview !== null && $widget->getPeriod() !== false ? $period : null,
            item: $item,
            itemId: $this->resources->repository($resource)->id($item),
        ));

        // An empty object, not a JSON list
        return new JsonResponse($data === [] ? new stdClass : $data);
    }
}
