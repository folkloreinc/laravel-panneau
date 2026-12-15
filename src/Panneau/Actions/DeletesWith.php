<?php

namespace Panneau\Actions;

use Closure;
use Illuminate\Support\Collection;

/**
 * A group of items that go with the items of a resource, which their delete offers to delete with
 * them (panneau-js decision 0137): the event created for an order, the variants of a product, a
 * parent that exists only for its item. List them in the resource's `deletesWith()`.
 *
 * ```php
 * public function deletesWith(): array
 * {
 *     return [
 *         // The events whose list filter `orders` finds the order
 *         DeletesWith::filter('events', 'orders')->checked(),
 *         // Or the items the resource gives itself
 *         DeletesWith::using('variants', fn (Collection $products) => Variant::whereIn('product_id', $products->pluck('id'))->get()),
 *     ];
 * }
 * ```
 *
 * The app asks the dry run of the delete, which lists the groups and the items the user may
 * delete, and offers each group as a checkbox, unchecked unless it is `checked()`. The chosen
 * items are deleted by the `delete` of their own resource (its policy, its hooks, its trash), and
 * put back by its `restore` with the undo.
 */
final class DeletesWith
{
    private ?string $label = null;

    private bool $checked = false;

    /**
     * @param  (Closure(Collection<int, object>, ActionContext): iterable<object>)|null  $using
     */
    private function __construct(
        private readonly string $resource,
        private readonly ?string $filter,
        private readonly ?Closure $using,
        private readonly ?string $id,
    ) {}

    /**
     * The items of a resource that a filter of its list finds on the items: a `relation` filter
     * on this resource, such as the filters of the `usages` panel (panneau-js decision 0130). A
     * filter that isn't `multiple` is asked once per item.
     *
     * @param  string  $resource  The id or the class of the resource of the related items.
     * @param  string  $filter  The id of the filter of its list.
     * @param  string|null  $id  The id of the group, in requests: the resource's id by default.
     */
    public static function filter(string $resource, string $filter, ?string $id = null): self
    {
        return new self($resource, $filter, null, $id);
    }

    /**
     * The items of a resource that a closure gives for the items: those that exist only for
     * them, without the shared ones, for instance.
     *
     * @param  string  $resource  The id or the class of the resource of the related items.
     * @param  Closure(Collection<int, object>, ActionContext): iterable<object>  $items  Gets the
     *                                                                                    items being deleted, and the context of the action.
     * @param  string|null  $id  The id of the group, in requests: the resource's id by default.
     */
    public static function using(string $resource, Closure $items, ?string $id = null): self
    {
        return new self($resource, null, $items, $id);
    }

    /**
     * What the items of the group are, in the confirmation: the plural label of their resource
     * by default.
     */
    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /**
     * Offers the group checked: its items exist only for the item, such as the event created for
     * an order. Unchecked by default.
     */
    public function checked(bool $checked = true): self
    {
        $this->checked = $checked;

        return $this;
    }

    /**
     * @internal
     */
    public function resource(): string
    {
        return $this->resource;
    }

    /**
     * @internal
     */
    public function filterId(): ?string
    {
        return $this->filter;
    }

    /**
     * @internal
     *
     * @return (Closure(Collection<int, object>, ActionContext): iterable<object>)|null
     */
    public function closure(): ?Closure
    {
        return $this->using;
    }

    /**
     * @internal
     */
    public function id(): ?string
    {
        return $this->id;
    }

    /**
     * @internal
     */
    public function labelOrNull(): ?string
    {
        return $this->label;
    }

    /**
     * @internal
     */
    public function isChecked(): bool
    {
        return $this->checked;
    }
}
