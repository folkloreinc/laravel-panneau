<?php

namespace Panneau\Dashboard;

use Panneau\Navigation\PageParams;
use Panneau\Query\ResourceQuery;

/**
 * Where and how the data of a widget is asked for, at `GET {api}/dashboard/widgets/{widget}`
 * (panneau-js decisions 0064 and 0084): on a dashboard page, or in the summary of a resource with
 * the query of its list, and the period of its overview; or at
 * `GET {api}/resources/{resource}/{id}/widgets/{widget}` (panneau-js decision 0123), on the page
 * of an item, with the item and the period of the page.
 *
 * The data of a widget gets it from the container, for the time of the request: a `WidgetData`
 * class asks for it in its constructor, and a closure of `Widget::using()` as a parameter of
 * this type (`fn (?Authenticatable $user, WidgetRequest $request)`). `WidgetData::data()` keeps
 * its signature.
 */
final readonly class WidgetRequest
{
    /**
     * @param  string  $widget  The id of the widget.
     * @param  string|null  $page  The id of the dashboard page of the widget, `home` for the home
     *                             page, or null for a widget of a summary.
     * @param  string|null  $resource  The id of the resource whose summary or page of an item
     *                                 holds the widget, or null for a widget of a dashboard page.
     * @param  ResourceQuery|null  $query  In a summary: the query of the list, as the list reads
     *                                     it (its filters and its search, in the scope of the
     *                                     resource, page 1 and the default sort), to give to its
     *                                     repository. Without filters or search for a widget with
     *                                     `followsList(false)`. Null on a dashboard page.
     * @param  WidgetPeriod|null  $period  The period chosen in the overview of the widget, when it
     *                                     declares one: null without one, or for a widget with
     *                                     `period(false)`.
     * @param  PageParams|null  $params  On a dashboard page with params (panneau-js decision
     *                                   0120): their values, and what the page's `resolve()`
     *                                   found for them. Null on another page or in a summary.
     * @param  object|null  $item  On the page of an item (`Resource::show()`, panneau-js decision
     *                             0123): the item, found and authorized as
     *                             `GET /resources/{resource}/{id}` finds it, through the
     *                             repository's `findHeader()` when it `FindsItemHeaders`, else
     *                             its `find()`. `$resource` is then its resource, and `$page`
     *                             null. Null elsewhere.
     * @param  string|null  $itemId  On the page of an item: the id of the item, as the
     *                               repository gives it. Null elsewhere.
     */
    public function __construct(
        public string $widget,
        public ?string $page = Dashboard::HOME,
        public ?string $resource = null,
        public ?ResourceQuery $query = null,
        public ?WidgetPeriod $period = null,
        public ?PageParams $params = null,
        public ?object $item = null,
        public ?string $itemId = null,
    ) {}

    /**
     * The value of a param of the dashboard page, from its path, or null on a page without it.
     */
    public function param(string $name): ?string
    {
        return $this->params?->all()[$name] ?? null;
    }

    /**
     * What the dashboard page's `resolve()` found for its params, such as its item, or null.
     */
    public function resolved(): mixed
    {
        return $this->params?->resolved();
    }

    /**
     * The value of a filter of the list, as the list reads it, or null: in a summary only.
     */
    public function filter(string $id): mixed
    {
        return $this->query?->filter($id);
    }

    /**
     * The search of the list, or null: in a summary only.
     */
    public function search(): ?string
    {
        return $this->query?->search;
    }
}
