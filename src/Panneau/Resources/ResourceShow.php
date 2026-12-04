<?php

namespace Panneau\Resources;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Panneau\Dashboard\Period;
use Panneau\Dashboard\Widget;

/**
 * The page of an item (panneau-js decision 0123), for a resource whose `open()` returns `show`:
 * widgets about the item in the grid of a dashboard, the period they follow, then the item's
 * fields. `Resource::show()` configures it; untouched, it is the read-only page of the item's
 * fields.
 *
 * ```php
 * public function open(): string|Open
 * {
 *     return 'show';
 * }
 *
 * public function show(ResourceShow $show): ResourceShow
 * {
 *     return $show
 *         ->widgets(fn () => [
 *             Widget::stat('views')->cache(300)->using(fn (WidgetRequest $request): array => [
 *                 'value' => $this->stats->views($request->itemId, $request->period),
 *             ]),
 *         ])
 *         ->period(['7d', '30d', '90d', 'year'], '30d')
 *         ->fields(false);
 * }
 * ```
 *
 * The data of its widgets is asked for at `GET /resources/{resource}/{id}/widgets/{widget}`:
 * the item is found and authorized as `GET /resources/{resource}/{id}` finds it, then given to
 * the widget in its `WidgetRequest` (`$request->item`, `$request->itemId`).
 */
final class ResourceShow
{
    /**
     * @var list<Widget>|Closure|null
     */
    private array|Closure|null $widgets = null;

    private ?Period $period = null;

    private bool $fields = true;

    /**
     * The widgets of the page, in order, the same for every item: `Widget` builders, or a closure
     * called through the container with the user as `$user`, which returns them. Each user gets
     * those whose ability they have (`Widget::can()`), which also gets the item:
     *
     * - a method of the policy of the items (`->can('viewStats')`, with
     *   `viewStats($user, Post $post)`) decides per item: the widget is in the definition, and its
     *   data is a `404` for an item the method refuses, which hides it;
     * - a Gate ability gets the item as its argument, a closure as `$item`. While the definition
     *   is built they are checked without it: make it optional and answer for null,
     *   `?Post $post = null` in a Gate ability, `?Post $item` in a closure. One that requires it
     *   fails the definition with a `LogicException`, for every user.
     *
     * Widgets with data of their own (`using()`) get the item in their `WidgetRequest`. Widgets
     * on a resource (`resource()`, `sources()`, `rows()`) read it as on any page: the item
     * doesn't filter them.
     *
     * @param  list<Widget>|(Closure(?Authenticatable): list<Widget>)  $widgets
     */
    public function widgets(array|Closure $widgets): self
    {
        $this->widgets = $widgets;

        return $this;
    }

    /**
     * One period for the widgets of the page, chosen in its header among `$options` (`7d`,
     * `30d`, `90d`, `month`, `year`), `$default` or the first one when it opens, as on a
     * dashboard page. The widgets with data of their own get its days in their `WidgetRequest`,
     * unless they have `Widget::period(false)`.
     *
     * @param  list<string>  $options
     */
    public function period(array $options, ?string $default = null): self
    {
        $this->period = new Period($options, $default);

        return $this;
    }

    /**
     * Whether the page shows the item's fields under its widgets: yes by default. Without them
     * (`false`), the page reads the header of the item (`GET /resources/{resource}/{id}/header`)
     * instead of the whole item: give the repository `FindsItemHeaders` when its `find()` is
     * costly (an `EloquentRepository` leaves out its heavy columns with `findWithout()`).
     */
    public function fields(bool $fields = true): self
    {
        $this->fields = $fields;

        return $this;
    }

    /**
     * @internal Read by `Dashboard`.
     *
     * @return list<Widget>|Closure|null
     */
    public function getWidgets(): array|Closure|null
    {
        return $this->widgets;
    }

    /**
     * @internal Read by `Dashboard`.
     */
    public function getPeriod(): ?Period
    {
        return $this->period;
    }

    /**
     * @internal Read by `Dashboard`.
     */
    public function hasFields(): bool
    {
        return $this->fields;
    }

    /**
     * Whether `show()` configured anything: widgets, a period, or no fields.
     *
     * @internal Read by `DefinitionBuilder`.
     */
    public function isConfigured(): bool
    {
        return $this->widgets !== null || $this->period !== null || ! $this->fields;
    }
}
