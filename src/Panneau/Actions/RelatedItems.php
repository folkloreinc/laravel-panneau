<?php

namespace Panneau\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use LogicException;
use Panneau\Auth\Authorizer;
use Panneau\Contracts\Repositories\Restorable;
use Panneau\Query\ResourceQuery;
use Panneau\Resources\ItemReference;
use Panneau\Resources\ItemSerializer;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;

/**
 * Finds the items that go with the items of a delete, by the groups of the resource's
 * `deletesWith()` (panneau-js decision 0137): those the user may delete, by the policy of their
 * own resource, and that aren't among the items.
 *
 * @internal
 */
final class RelatedItems
{
    public function __construct(
        private readonly ResourceRegistry $resources,
        private readonly Authorizer $authorizer,
        private readonly ItemSerializer $serializer,
    ) {}

    /**
     * Whether the delete of a resource offers related items: it declares groups, and lists the
     * built-in `delete` among its item actions.
     */
    public function offers(Resource $resource): bool
    {
        return count($resource->deletesWith()) > 0
            && in_array('delete', $resource->itemActions() ?? Resource::ITEM_ACTIONS, true);
    }

    /**
     * The groups of items that go with some items of a resource. A group without items is left
     * out, and so is one whose resource the user can't list or delete items of. A group of more
     * than `Action::UNDO_LIMIT` items has its total and no items.
     *
     * @param  list<object>  $items  Items of the resource.
     * @param  bool  $keepEmpty  Keeps the groups without items too, for a run to say why it left
     *                           out the chosen ones.
     * @param  bool  $exclusive  False: every item that goes with the items, in exclusive groups
     *                           too, even if it goes with others.
     * @return list<array{id: string, resource: resource, label: string, items: list<object>, total: int, checked: bool, forbidden: list<string>}>
     */
    public function groups(Resource $resource, array $items, ActionContext $context, bool $keepEmpty = false, bool $exclusive = true): array
    {
        if (count($items) === 0) {
            return [];
        }
        $repository = $this->resources->repository($resource);
        $ids = array_map(fn (object $item): string => $repository->id($item), $items);
        $groups = [];
        foreach ($resource->deletesWith() as $declaration) {
            $related = $this->resources->resolve($declaration->resource())
                ?? throw new LogicException(sprintf('The resource "%s" deletes with "%s", which is not a resource.', $resource->id(), $declaration->resource()));
            $delete = $this->resources->action($related, 'delete');
            if (! $delete instanceof Action || ! $this->canDelete($context->user, $related, $delete)) {
                continue;
            }
            [$candidates, $total] = $this->candidates($declaration, $resource, $related, $items, $ids, $context);
            $relatedRepository = $this->resources->repository($related);
            $exclusiveField = $exclusive ? $declaration->exclusiveField() : null;
            $allowed = [];
            $forbidden = [];
            foreach ($candidates as $candidate) {
                $id = $relatedRepository->id($candidate);
                // An item already being deleted isn't offered again
                if (isset($allowed[$id]) || ($related->id() === $resource->id() && in_array($id, $ids, true))) {
                    continue;
                }
                // Nor one that goes with another item too, in an exclusive group
                if ($exclusiveField !== null && ! $this->onlyWith($related, $candidate, $exclusiveField, $ids)) {
                    continue;
                }
                if ($this->authorizer->allowsAction($context->user, $related, $delete, $candidate)) {
                    $allowed[$id] = $candidate;
                } else {
                    $forbidden[] = $id;
                }
            }
            // Every item found was read: the count is exact. Above the limit, it is the count of the
            // items found, before the policies.
            $total = $total === null ? count($allowed) : $total;
            if ($total === 0 && ! $keepEmpty) {
                continue;
            }
            $groups[] = [
                'id' => $declaration->id() ?? $related->id(),
                'resource' => $related,
                'label' => $declaration->labelOrNull() ?? $related->pluralLabel(),
                'items' => $total <= Action::UNDO_LIMIT ? array_slice(array_values($allowed), 0, Action::UNDO_LIMIT) : [],
                'total' => $total,
                'checked' => $declaration->isChecked(),
                'forbidden' => $forbidden,
            ];
        }

        return $groups;
    }

    /**
     * A group as a result gives it: its items by their ids and titles.
     *
     * @param  array{id: string, resource: resource, label: string, items: list<object>, total: int, checked: bool, forbidden?: list<string>}  $group
     * @param  bool|null  $undoable  Whether the undo can put its items back, in a dry run.
     * @return array<string, mixed>
     */
    public function toArray(array $group, ?bool $undoable = null): array
    {
        $related = $group['resource'];

        return array_filter([
            'id' => $group['id'],
            'resource' => $related->id(),
            'label' => $group['label'],
            'items' => array_map(function (object $item) use ($related): array {
                $reference = ItemReference::of($this->resources, $related, $item) ?? ['id' => ''];

                return array_filter(
                    ['id' => $reference['id'], 'title' => $reference['label'] ?? null],
                    fn (?string $value): bool => $value !== null && $value !== '',
                );
            }, $group['items']),
            'total' => $group['total'],
            'checked' => $undoable !== null && $group['checked'] ? true : null,
            'undoable' => $undoable,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * Whether the undo of the delete of a resource puts back the items of a related resource:
     * both have a trash.
     */
    public function undoable(Resource $resource, Resource $related): bool
    {
        return $this->resources->repository($resource) instanceof Restorable
            && $this->resources->repository($related) instanceof Restorable;
    }

    /**
     * The items a group finds, before the policies, by the filter of the related list or by the
     * group's closure, and how many there are when the filter found more than it read (null when
     * it read them all).
     *
     * @param  list<object>  $items
     * @param  list<string>  $ids
     * @return array{0: list<object>, 1: int|null}
     */
    private function candidates(DeletesWith $declaration, Resource $resource, Resource $related, array $items, array $ids, ActionContext $context): array
    {
        $closure = $declaration->closure();
        if ($closure !== null) {
            $given = $closure(collect($items), $context);
            // A page of them, with the total of all: the closure needn't read them all
            if ($given instanceof LengthAwarePaginator) {
                $found = array_values(collect($given->items())->all());

                return [$found, $given->total() > Action::UNDO_LIMIT ? $given->total() : null];
            }
            $found = array_values(collect($given)->all());

            return [$found, count($found) > Action::UNDO_LIMIT ? count($found) : null];
        }
        $filter = (string) $declaration->filterId();
        $repository = $this->resources->repository($related);
        $scope = $related->repositoryScope($context->request);
        $options = $this->resources->queryOptions($related);
        $query = fn (mixed $value): ResourceQuery => ResourceQuery::fromParameters(['filter' => [$filter => $value]], $options, $scope)
            ->withPage(1, Action::UNDO_LIMIT + 1);

        // One query for every item, when the filter takes several values; one per item otherwise
        $all = $query($ids);
        $queries = $all->filter($filter) !== null ? [$all] : array_map($query, $ids);
        $found = [];
        $total = 0;
        $complete = true;
        foreach ($queries as $candidate) {
            // Without its filter, the query would find every item of the resource
            if ($candidate->filter($filter) === null) {
                throw new LogicException(sprintf('The resource "%s" deletes with the filter "%s" of "%s", which its list doesn\'t declare.', $resource->id(), $filter, $related->id()));
            }
            $page = $repository->query($candidate);
            $total += $page->total();
            $complete = $complete && $page->total() <= Action::UNDO_LIMIT;
            foreach ($page->items() as $item) {
                $found[] = $item;
            }
        }

        return [$found, $complete ? null : $total];
    }

    /**
     * Whether an item of an exclusive group goes with none but the given items: the ids that the
     * value of its field holds, as the item is sent to the client (the public ids of a
     * `relation`, one or a list), are all among them.
     *
     * @param  list<string>  $ids
     *
     * @throws LogicException When the related resource has no such field.
     */
    private function onlyWith(Resource $related, object $item, string $field, array $ids): bool
    {
        $values = $this->serializer->serialize($related, $item, [$field]);
        if (! array_key_exists($field, $values)) {
            throw new LogicException(sprintf('The exclusive group of "%s" reads its field "%s", which its items don\'t have.', $related->id(), $field));
        }
        $value = $values[$field];
        $list = is_array($value) && array_is_list($value) ? $value : [$value];
        foreach ($list as $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : $entry;
            if ($id !== null && $id !== '' && is_scalar($id) && ! in_array((string) $id, $ids, true)) {
                return false;
            }
        }

        return true;
    }

    private function canDelete(?Authenticatable $user, Resource $related, Action $delete): bool
    {
        return $this->authorizer->allowsResource($user, $related, 'viewAny')
            && $this->authorizer->allowsActionOnResource($user, $delete, $related);
    }
}
