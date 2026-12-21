<?php

namespace Panneau\Operations;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Panneau\Actions\Action;
use Panneau\Actions\ActionContext;
use Panneau\Actions\ActionResult;
use Panneau\Actions\ActionReview;
use Panneau\Actions\ActionScope;
use Panneau\Actions\ActionValues;
use Panneau\Actions\RelatedItems;
use Panneau\Agents\AgentCaller;
use Panneau\Auth\Authorizer;
use Panneau\Contracts\Repositories\Restorable;
use Panneau\Contracts\ResourceRepository;
use Panneau\Definition\DefinitionBuilder;
use Panneau\Forms\Form;
use Panneau\Forms\FormMode;
use Panneau\Operations\Concerns\ResolvesItems;
use Panneau\Operations\Concerns\ValidatesValues;
use Panneau\Panels\Panels;
use Panneau\Query\ResourceQuery;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;
use Panneau\Uploads\Uploads;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Runs a server action, as `POST /resources/{resource}/actions/{action}` does: on a selection
 * of items, or on the whole resource. The user must be able to list the resource (`viewAny`)
 * and to run the action; items they can't run it on are skipped. With `dryRun`, counts the
 * items it would run on and those it would skip, without running it. With `review`, answers what
 * it will do with the values, as rows in a table, without running it (panneau-js decision 0145).
 *
 * The built-in `delete` and `restore` are reached as any other action, through
 * `ResourceRegistry::action()`. On a resource with `deletesWith()` (panneau-js decision 0137), the
 * dry run of `delete` lists the items that go with its items, its run deletes the chosen ones
 * (`related`) with the `delete` of their own resource, and `restore` puts them back with theirs.
 */
final class RunAction
{
    use ResolvesItems;
    use ValidatesValues;

    public function __construct(
        private readonly ResourceRegistry $resources,
        private readonly Authorizer $authorizer,
        private readonly DefinitionBuilder $definition,
        private readonly ValidationFactory $validator,
        private readonly Panels $panels,
        private readonly Uploads $uploads,
        private readonly RelatedItems $related,
    ) {}

    /**
     * @param  array<string, mixed>  $payload  As the body of the request: `selection`, `values`,
     *                                         `dryRun`, `review` and `related`.
     * @param  Request  $request  For the scope of the resource, the media of the values, and
     *                            the context of the action.
     * @param  AgentCaller|null  $agent  The connection of the agent, for a run through a tool:
     *                                   the action reads it in its context.
     * @return array<string, mixed> The result of the action, the counts of a dry run, or the
     *                              rows of a review, as the body of the response.
     *
     * @throws NotFoundHttpException When the resource or the action doesn't exist, or a
     *                               selection of a single id isn't found.
     * @throws AuthorizationException When the user can't list the resource or run the action,
     *                                or can't run it on a selection of a single id.
     * @throws BadRequestHttpException On a dry run of an action that doesn't answer dry runs,
     *                                 a review of one that doesn't answer reviews, or both.
     * @throws ValidationException When the payload or the values aren't valid, or the
     *                             selection is over `panneau.actions.sync_limit`.
     */
    public function handle(?Authenticatable $user, Resource|string $resource, string $action, array $payload, Request $request, ?AgentCaller $agent = null): array
    {
        return $this->run($user, $resource, $action, $payload, $request, $agent)['result'];
    }

    /**
     * Runs an action as handle() does, and tells the ids of the items it succeeded on, which
     * the result doesn't list: none for a dry run.
     *
     * @param  array<string, mixed>  $payload
     * @return array{result: array<string, mixed>, items: list<string>}
     *
     * @throws NotFoundHttpException|AuthorizationException|BadRequestHttpException|ValidationException As handle().
     */
    public function run(?Authenticatable $user, Resource|string $resource, string $action, array $payload, Request $request, ?AgentCaller $agent = null): array
    {
        [$resource, $action] = $this->authorizedAction($user, $resource, $action);

        // Refused before anything else: an action that doesn't answer dry runs never runs on one.
        $dryRun = filter_var($payload['dryRun'] ?? false, FILTER_VALIDATE_BOOLEAN);
        // A delete that offers the items that go with its items answers one, even one of the
        // project's own: the definition says so (panneau-js decision 0137).
        $answersDryRun = $action->supportsDryRun() || ($action->id() === 'delete' && $this->related->offers($resource));
        if ($dryRun && ! $answersDryRun) {
            throw new BadRequestHttpException(__('This action does not answer dry runs.'));
        }
        // A review answers what the action will do with the values (panneau-js decision 0145)
        $review = filter_var($payload['review'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($review && ! $action->supportsReview()) {
            throw new BadRequestHttpException(__('This action does not answer reviews.'));
        }
        if ($review && $dryRun) {
            throw new BadRequestHttpException(__('A review is not a dry run.'));
        }

        $this->validatePayload($payload, $action);
        // A dry run comes before the parameters: its values are not validated.
        $uploads = $this->uploadResolver($user);
        $values = $dryRun ? [] : Form::validate(
            $this->validator,
            $action->fields(),
            is_array($payload['values'] ?? null) ? $payload['values'] : [],
            $this->validationContext($user, $request, FormMode::Create, uploads: $uploads),
            $action->layout(),
        );

        $repository = $this->resources->repository($resource);
        $scope = $resource->repositoryScope($request);
        $result = new ActionResult(fn (object $item): string => $repository->id($item));
        $selection = $payload['selection'] ?? null;
        $items = is_array($selection)
            ? $this->selectItems($user, $resource, $action, $repository, $scope, $selection, $result)
            : [];
        $ids = array_map(fn (object $item): string => $repository->id($item), $items);

        $context = new ActionContext($resource, $repository, $scope, $request, $user, $agent);
        // The items that go with the items of a delete (panneau-js decision 0137)
        $offersRelated = $action->id() === 'delete' && $this->related->offers($resource);
        if ($dryRun) {
            // The items the action would run on count as succeeded; nothing runs.
            if ($offersRelated) {
                // The undo of a run on more than UNDO_LIMIT items puts nothing back
                $undoable = count($items) <= Action::UNDO_LIMIT;
                foreach ($this->related->groups($resource, $items, $context) as $group) {
                    $result->related($this->related->toArray($group, $undoable && $this->related->undoable($resource, $group['resource'])));
                }
            }

            return ['result' => $result->toArray($ids), 'items' => []];
        }

        if ($review) {
            // Nothing runs: the action says what it will do with these values.
            $action->setContext($context);
            $answer = $action->review(collect($items), new ActionValues($values, $uploads), new ActionReview);

            return ['result' => $answer->toArray(), 'items' => []];
        }

        $chosen = $this->chosenRelated($payload);
        // Found before the delete: a filter by a relation no longer finds the items in the trash
        $groups = $offersRelated && $chosen !== [] ? $this->related->groups($resource, $items, $context, keepEmpty: true) : null;
        $action->setContext($context);
        $values = new ActionValues($values, $uploads);
        $result = $action->handle(collect($items), $values, $result);
        if ($groups !== null) {
            $succeeded = $result->succeededIds($ids);
            $kept = array_values(array_filter($items, fn (object $item): bool => ! in_array($repository->id($item), $succeeded, true)));
            $this->deleteRelated($user, $resource, $this->withoutKept($resource, $groups, $kept, $context), count($succeeded) > 0, $chosen, $context, $result, $agent);
        } elseif ($action->id() === 'restore' && $chosen !== []) {
            $this->restoreRelated($user, $resource, $chosen, $request, $result, $agent);
        }
        // What can be undone says how: the inverse action, on the items that succeeded, up to
        // Action::UNDO_LIMIT of them (panneau-js decision 0063).
        $inverse = $action->inverse();
        if ($inverse !== null) {
            $result->undo($inverse, $action->inverseParams());
        }

        return ['result' => $result->toArray($ids), 'items' => $result->succeededIds($ids)];
    }

    /**
     * The related items of a payload, by group: `{ "events": ["12"] }`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, list<string>>
     */
    private function chosenRelated(array $payload): array
    {
        $related = is_array($payload['related'] ?? null) ? $payload['related'] : [];
        $chosen = [];
        foreach ($related as $group => $ids) {
            $ids = is_array($ids) ? array_values(array_unique(array_map(strval(...), array_filter($ids, is_scalar(...))))) : [];
            if (count($ids) > 0) {
                $chosen[(string) $group] = $ids;
            }
        }

        return $chosen;
    }

    /**
     * Deletes the chosen items that still go with the deleted ones, with the `delete` of their
     * own resource, as if the user deleted them there. The others are left alone, and the result
     * says why, in the `results` of their group: `not_found` for an item that no longer goes with
     * them, `forbidden`, `in_use`, or a failure. Those that the delete of the selection took
     * with it (a foreign key that cascades) count as deleted.
     *
     * @param  list<array{id: string, resource: resource, label: string, items: list<object>, total: int, checked: bool, forbidden: list<string>}>  $found  The groups of
     *                                                                                                                                                      the items, found before the delete.
     * @param  array<string, list<string>>  $chosen
     */
    private function deleteRelated(?Authenticatable $user, Resource $resource, array $found, bool $deleted, array $chosen, ActionContext $context, ActionResult $result, ?AgentCaller $agent): void
    {
        // Nothing was deleted: nothing goes with it, and the result already says why
        if (! $deleted) {
            return;
        }
        $groups = [];
        foreach ($found as $group) {
            $groups[$group['id']] = $group;
        }
        foreach ($chosen as $id => $ids) {
            $group = $groups[$id] ?? null;
            if ($group === null) {
                // A group whose items the user can't delete; one the resource doesn't declare is ignored
                $this->forbiddenRelated($resource, $id, $ids, $result);

                continue;
            }
            $related = $group['resource'];
            $relatedRepository = $this->resources->repository($related);
            $offered = array_map(fn (object $item): string => $relatedRepository->id($item), $group['items']);
            $leftOut = [];
            foreach (array_diff($ids, $offered) as $item) {
                $leftOut[] = ['id' => $item, 'status' => 'skipped', 'reason' => in_array($item, $group['forbidden'], true) ? 'forbidden' : 'not_found'];
            }
            $toDelete = array_values(array_intersect($ids, $offered));
            [$gone, $erased] = $this->goneWith($related, $toDelete, $context);
            [$done, $results] = $this->runOnRelated($user, $related, 'delete', array_values(array_diff($toDelete, $gone)), $context->request, $agent);
            $done = [...$gone, ...$done];
            $leftOut = [...$leftOut, ...$results];
            if (count($done) === 0 && count($leftOut) === 0) {
                continue;
            }
            $items = array_values(array_filter($group['items'], fn (object $item): bool => in_array($relatedRepository->id($item), $done, true)));
            $result->related(
                [...$this->related->toArray([...$group, 'items' => $items, 'total' => count($items)]), ...(count($leftOut) > 0 ? ['results' => $leftOut] : [])],
                $this->related->undoable($resource, $related) ? array_values(array_diff($done, $erased)) : [],
            );
        }
    }

    /**
     * The chosen items that the delete of the selection took with it: a foreign key that
     * cascades, or a hook of the model. They went with it, and are not deleted again; those
     * that aren't in the trash can't be put back.
     *
     * @param  list<string>  $ids
     * @return array{0: list<string>, 1: list<string>} The items gone, and those of them erased.
     */
    private function goneWith(Resource $related, array $ids, ActionContext $context): array
    {
        $repository = $this->resources->repository($related);
        $scope = $related->repositoryScope($context->request);
        $gone = [];
        $erased = [];
        foreach ($ids as $id) {
            if ($repository->find($id, $scope) !== null) {
                continue;
            }
            $gone[] = $id;
            if (! $repository instanceof Restorable || $repository->findDeleted($id, $scope) === null) {
                $erased[] = $id;
            }
        }

        return [$gone, $erased];
    }

    /**
     * The groups of the items of a delete without the related items that go with an item it
     * didn't delete (forbidden, in use): they stay with it. Exclusive or not, and whoever may
     * delete them; a group too large to list for those items keeps none of its items.
     *
     * @param  list<array{id: string, resource: resource, label: string, items: list<object>, total: int, checked: bool, forbidden: list<string>}>  $groups
     * @param  list<object>  $kept
     * @return list<array{id: string, resource: resource, label: string, items: list<object>, total: int, checked: bool, forbidden: list<string>}>
     */
    private function withoutKept(Resource $resource, array $groups, array $kept, ActionContext $context): array
    {
        if ($kept === []) {
            return $groups;
        }
        $staying = [];
        foreach ($this->related->groups($resource, $kept, $context, exclusive: false) as $group) {
            $repository = $this->resources->repository($group['resource']);
            $staying[$group['id']] = $group['items'] === [] && $group['total'] > 0
                ? null
                : [...array_map(fn (object $item): string => $repository->id($item), $group['items']), ...$group['forbidden']];
        }

        return array_map(function (array $group) use ($staying): array {
            if (! array_key_exists($group['id'], $staying)) {
                return $group;
            }
            $stay = $staying[$group['id']];
            $repository = $this->resources->repository($group['resource']);
            $items = $stay === null ? [] : array_values(array_filter($group['items'], fn (object $item): bool => ! in_array($repository->id($item), $stay, true)));

            return [...$group, 'items' => $items, 'total' => count($items)];
        }, $groups);
    }

    /**
     * Says that the chosen items of a group were left out because the user can't delete items
     * of its resource, when the resource declares the group.
     *
     * @param  list<string>  $ids
     */
    private function forbiddenRelated(Resource $resource, string $id, array $ids, ActionResult $result): void
    {
        foreach ($resource->deletesWith() as $declaration) {
            $related = $this->resources->resolve($declaration->resource());
            if ($related === null || ($declaration->id() ?? $related->id()) !== $id) {
                continue;
            }
            $result->related([
                'id' => $id,
                'resource' => $related->id(),
                'label' => $declaration->labelOrNull() ?? $related->pluralLabel(),
                'items' => [],
                'total' => 0,
                'results' => array_map(fn (string $item): array => ['id' => $item, 'status' => 'skipped', 'reason' => 'forbidden'], $ids),
            ]);

            return;
        }
    }

    /**
     * Puts back the chosen items of the groups of the resource, with the `restore` of their own
     * resource: the undo of a delete that deleted them.
     *
     * @param  array<string, list<string>>  $chosen
     */
    private function restoreRelated(?Authenticatable $user, Resource $resource, array $chosen, Request $request, ActionResult $result, ?AgentCaller $agent): void
    {
        foreach ($resource->deletesWith() as $declaration) {
            $related = $this->resources->resolve($declaration->resource());
            if ($related === null) {
                continue;
            }
            $id = $declaration->id() ?? $related->id();
            [$done] = $this->runOnRelated($user, $related, 'restore', $chosen[$id] ?? [], $request, $agent);
            if (count($done) > 0) {
                $result->related([
                    'id' => $id,
                    'resource' => $related->id(),
                    'label' => $declaration->labelOrNull() ?? $related->pluralLabel(),
                    'items' => array_map(fn (string $item): array => ['id' => $item], $done),
                    'total' => count($done),
                ]);
            }
        }
    }

    /**
     * Runs an action of a related resource on some of its items, as its own request would: by
     * its policies, its hooks and its trash.
     *
     * @param  list<string>  $ids
     * @return array{0: list<string>, 1: list<array<string, mixed>>} The ids of the items it
     *                                                               succeeded on, and the results of the others.
     */
    private function runOnRelated(?Authenticatable $user, Resource $related, string $action, array $ids, Request $request, ?AgentCaller $agent): array
    {
        if (count($ids) === 0 || $this->resources->action($related, $action) === null) {
            return [[], []];
        }
        $leftOut = fn (string $status, ?string $reason = null): array => array_map(
            fn (string $id): array => array_filter(['id' => $id, 'status' => $status, 'reason' => $reason], fn (?string $value): bool => $value !== null),
            $ids,
        );
        try {
            $run = $this->run($user, $related, $action, ['selection' => ['ids' => $ids]], $request, $agent);
        } catch (AuthorizationException) {
            return [[], $leftOut('skipped', 'forbidden')];
        } catch (NotFoundHttpException) {
            return [[], $leftOut('skipped', 'not_found')];
        } catch (ValidationException) {
            return [[], $leftOut('failed')];
        }
        $done = $run['items'];
        /** @var list<array<string, mixed>> $results */
        $results = is_array($run['result']['results'] ?? null) ? array_values($run['result']['results']) : [];
        // The results of a run are capped: the items it reports nothing for didn't succeed either
        $reported = array_map(fn (array $entry): string => (string) ($entry['id'] ?? ''), $results);
        foreach (array_diff($ids, $done, $reported) as $id) {
            $results[] = ['id' => $id, 'status' => 'skipped', 'reason' => 'not_found'];
        }

        return [$done, $results];
    }

    /**
     * How many items the selection of a payload holds, checked as a run checks it (the user,
     * the payload, the values and `panneau.actions.sync_limit`), without running the action:
     * the number of distinct ids, or the total of the query. Items the user can't run the
     * action on are counted. Null for an action on the whole resource.
     *
     * @param  array<string, mixed>  $payload  As for handle(); `dryRun` is ignored.
     *
     * @throws NotFoundHttpException|AuthorizationException|ValidationException As handle().
     */
    public function count(?Authenticatable $user, Resource|string $resource, string $action, array $payload, Request $request): ?int
    {
        [$resource, $action] = $this->authorizedAction($user, $resource, $action);
        unset($payload['dryRun']);
        $this->validatePayload($payload, $action);
        Form::validate(
            $this->validator,
            $action->fields(),
            is_array($payload['values'] ?? null) ? $payload['values'] : [],
            $this->validationContext($user, $request, FormMode::Create, uploads: $this->uploadResolver($user)),
            $action->layout(),
        );
        $selection = $payload['selection'] ?? null;
        if (! is_array($selection)) {
            return null;
        }
        $limit = max(1, (int) $this->panels->config('actions.sync_limit', 500));
        if (isset($selection['ids']) && is_array($selection['ids'])) {
            $count = count(array_unique(array_map(strval(...), $selection['ids'])));
        } elseif ($action->findsDeletedItems()) {
            throw ValidationException::withMessages(['selection' => [__('The selection needs ids.')]]);
        } else {
            $count = $this->resources->repository($resource)->query($this->selectionQuery($resource, $selection, $resource->repositoryScope($request), 1))->total();
        }
        $this->ensureWithinLimit($count, $limit);

        return $count;
    }

    /**
     * The resource and its action, when the user can list the resource and run the action.
     *
     * @return array{resource, Action}
     */
    private function authorizedAction(?Authenticatable $user, Resource|string $resource, string $action): array
    {
        $resource = $this->findResource($resource);
        $action = $this->resources->action($resource, $action);
        if (! $action instanceof Action) {
            throw new NotFoundHttpException;
        }
        if (! $this->authorizer->allowsResource($user, $resource, 'viewAny')
            || ! $this->authorizer->allowsActionOnResource($user, $action, $resource)) {
            throw new AuthorizationException;
        }

        return [$resource, $action];
    }

    /**
     * The list query of a selection by query, on its first page of `$perPage` items.
     *
     * @param  array<string, mixed>  $selection
     * @param  array<string, mixed>  $scope
     */
    private function selectionQuery(Resource $resource, array $selection, array $scope, int $perPage): ResourceQuery
    {
        $query = is_array($selection['query'] ?? null) ? $selection['query'] : [];

        return ResourceQuery::fromParameters(
            ['filter' => $query['filter'] ?? [], 'q' => $query['q'] ?? null],
            $this->resources->queryOptions($resource),
            $scope,
        )
            ->withExcept(array_values(array_map(strval(...), is_array($selection['except'] ?? null) ? $selection['except'] : [])))
            ->withPage(1, $perPage);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function validatePayload(array $payload, Action $action): void
    {
        $rules = [
            'selection' => [$action->appliesToResource() ? 'nullable' : 'required', 'array'],
            'values' => ['sometimes', 'array'],
            'dryRun' => ['sometimes', 'boolean'],
            'review' => ['sometimes', 'boolean'],
            'related' => ['sometimes', 'array'],
            'related.*' => ['array', 'max:'.Action::UNDO_LIMIT],
            'related.*.*' => [function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) && ! is_int($value)) {
                    $fail(__('The :attribute must be an id.'));
                }
            }],
        ];
        if (is_array($payload['selection'] ?? null)) {
            $rules += [
                'selection.ids' => ['sometimes', 'array', 'min:1'],
                'selection.ids.*' => ['required', 'distinct', function (string $attribute, mixed $value, \Closure $fail): void {
                    if (! is_string($value) && ! is_int($value)) {
                        $fail(__('The :attribute must be an id.'));
                    }
                }],
                'selection.query' => ['sometimes', 'array'],
                'selection.query.filter' => ['sometimes', 'array'],
                'selection.query.q' => ['sometimes', 'nullable', 'string'],
                'selection.except' => ['sometimes', 'array'],
                'selection.except.*' => ['string'],
            ];
        }
        $validator = $this->validator->make($payload, $rules);
        $validator->after(function ($validator) use ($payload, $action): void {
            $selection = $payload['selection'] ?? null;
            if ($selection === null) {
                return;
            }
            if (! $action->appliesToItems()) {
                $validator->errors()->add('selection', __('This action does not take a selection.'));
            } elseif (is_array($selection) && ! array_key_exists('ids', $selection) && ! array_key_exists('query', $selection)) {
                $validator->errors()->add('selection', __('The selection needs ids or a query.'));
            } elseif (is_array($selection) && $this->takesOneItem($action) && (array_key_exists('query', $selection) || (is_array($selection['ids'] ?? null) && count($selection['ids']) > 1))) {
                // An action on one item never runs on a selection, whatever the request asks
                $validator->errors()->add('selection', __('This action takes one item.'));
            }
        });

        // Not validated(): it would add empty keys for the wildcard rules of a missing
        // selection.ids
        $validator->validate();
    }

    /**
     * Whether the action runs on one item only: its scope has `item`, without `selection`.
     */
    private function takesOneItem(Action $action): bool
    {
        $scope = $action->scope();

        return in_array(ActionScope::Item, $scope, true) && ! in_array(ActionScope::Selection, $scope, true);
    }

    /**
     * Resolves the selection through the repository and the resource's scope. Items that are
     * not found or not allowed are reported as skipped, unless the selection is a single
     * item: then they are errors.
     *
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $selection
     * @return list<object>
     */
    private function selectItems(
        ?Authenticatable $user,
        Resource $resource,
        Action $action,
        ResourceRepository $repository,
        array $scope,
        array $selection,
        ActionResult $result,
    ): array {
        $limit = max(1, (int) $this->panels->config('actions.sync_limit', 500));
        $items = [];

        if (isset($selection['ids']) && is_array($selection['ids'])) {
            $ids = array_values(array_unique(array_map(strval(...), $selection['ids'])));
            $this->ensureWithinLimit(count($ids), $limit);
            $single = count($ids) === 1;
            foreach ($ids as $id) {
                $item = $action->findsDeletedItems() && $repository instanceof Restorable
                    ? $repository->findDeleted($id, $scope)
                    : $repository->find($id, $scope);
                if ($item === null) {
                    if ($single) {
                        throw new NotFoundHttpException;
                    }
                    $result->skipped($id, 'not_found');

                    continue;
                }
                if (! $this->authorizer->allowsAction($user, $resource, $action, $item)) {
                    if ($single) {
                        throw new AuthorizationException;
                    }
                    $result->skipped($item, 'forbidden');

                    continue;
                }
                $items[] = $item;
            }

            return $items;
        }

        // The trash has no list query: items are restored by their ids.
        if ($action->findsDeletedItems()) {
            throw ValidationException::withMessages(['selection' => [__('The selection needs ids.')]]);
        }

        $page = $repository->query($this->selectionQuery($resource, $selection, $scope, $limit));
        $this->ensureWithinLimit($page->total(), $limit);

        foreach ($page->items() as $item) {
            if ($this->authorizer->allowsAction($user, $resource, $action, $item)) {
                $items[] = $item;
            } else {
                $result->skipped($item, 'forbidden');
            }
        }

        return $items;
    }

    private function ensureWithinLimit(int $count, int $limit): void
    {
        if ($count > $limit) {
            throw ValidationException::withMessages([
                'selection' => [__('This action can run on :limit items at most.', ['limit' => $limit])],
            ]);
        }
    }
}
