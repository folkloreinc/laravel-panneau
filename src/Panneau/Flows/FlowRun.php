<?php

namespace Panneau\Flows;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;

/**
 * A user going through a flow, as its steps see it (panneau-js decision 0132): the items that
 * earlier steps saved, by key (`$run->item('edition')`), and the values of its steps. The ids
 * pass from step to step here, on the server, never through the client.
 */
final class FlowRun
{
    public const DONE = 'done';

    public const SKIPPED = 'skipped';

    /** A step the user skipped. */
    public const USER = 'user';

    /** A step the user can't do. */
    public const FORBIDDEN = 'forbidden';

    /** A step with nothing to do, that the server passed over. */
    public const NOTHING_TO_DO = 'done';

    /**
     * The items read in this request, by key.
     *
     * @var array<string, list<object>>
     */
    private array $loaded = [];

    /**
     * The step being submitted, whose `put()` and `remember()` are its own.
     */
    private ?string $submitting = null;

    /**
     * @param  list<Step>  $steps
     *
     * @internal
     */
    public function __construct(
        private readonly StoredFlowRun $stored,
        private readonly Flow $flow,
        private readonly array $steps,
        private readonly ?Authenticatable $user,
        private readonly Request $request,
        private readonly ResourceRegistry $resources,
    ) {}

    /**
     * The id of the run, `run_…`.
     */
    public function id(): string
    {
        return $this->stored->uid;
    }

    public function flow(): Flow
    {
        return $this->flow;
    }

    public function user(): ?Authenticatable
    {
        return $this->user;
    }

    /**
     * The item that a step put in the run under a key, read again from its resource, within its
     * scope; the first one of several. Null when there is none, or it is gone.
     */
    public function item(string $key): ?object
    {
        return $this->items($key)[0] ?? null;
    }

    /**
     * The items that a step put in the run under a key, read again from their resource.
     *
     * @return list<object>
     */
    public function items(string $key): array
    {
        if (array_key_exists($key, $this->loaded)) {
            return $this->loaded[$key];
        }
        $entry = $this->entry($key);
        $resource = $entry !== null ? $this->resources->find($entry['resource']) : null;
        if ($entry === null || $resource === null) {
            return [];
        }
        $repository = $this->resources->repository($resource);
        $scope = $resource->repositoryScope($this->request);
        $items = [];
        foreach ($entry['ids'] as $id) {
            $item = $repository->find($id, $scope);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $this->loaded[$key] = $items;
    }

    /**
     * The id of the item under a key, without reading it.
     */
    public function itemId(string $key): ?string
    {
        return $this->entry($key)['ids'][0] ?? null;
    }

    /**
     * Puts items that the step saved in the run, under a key, for later steps (`item()`) and the
     * end screen. Only their ids are kept.
     *
     * @param  object|iterable<object>  $items
     * @param  resource|string  $resource  Their resource, an instance, a class or an id.
     */
    public function put(string $key, object|iterable $items, Resource|string $resource): void
    {
        $this->store($key, $items, $resource, false);
    }

    /**
     * Puts an item that a `ResourceStep` created in the run: Cancel can delete it.
     *
     * @internal
     */
    public function putCreated(string $key, object $item, Resource $resource): void
    {
        $this->store($key, $item, $resource, true);
    }

    /**
     * @param  object|iterable<object>  $items
     */
    private function store(string $key, object|iterable $items, Resource|string $resource, bool $created): void
    {
        $resource = $resource instanceof Resource ? $resource : $this->resources->resolve($resource);
        if ($resource === null) {
            throw new InvalidArgumentException(sprintf('The step "%s" puts items of a resource that is not registered in the run.', $this->submitting ?? '?'));
        }
        $list = is_iterable($items) ? [...$items] : [$items];
        $repository = $this->resources->repository($resource);
        $previous = $this->entry($key);
        $this->setState(['items', $key], [
            'resource' => $resource->id(),
            'ids' => array_values(array_map(fn (object $item): string => $repository->id($item), $list)),
            'step' => $previous['step'] ?? $this->submitting,
            // An item stays created by the run when a later step puts it again
            'created' => $created || ($previous['created'] ?? false),
        ]);
        $this->loaded[$key] = array_values($list);
    }

    /**
     * Keeps the values of the step in the run, without saving them, for a later step.
     *
     * @param  FlowValues|array<string, mixed>  $values
     */
    public function remember(FlowValues|array $values): void
    {
        $step = $this->submitting ?? throw new InvalidArgumentException('Only a step being submitted can remember its values.');
        $this->setState(['remembered', $step], $values instanceof FlowValues ? $values->all() : $values);
    }

    /**
     * The values that a step kept with `remember()`.
     *
     * @return array<string, mixed>
     */
    public function remembered(string $step): array
    {
        $values = $this->stored->state['remembered'][$step] ?? [];

        return is_array($values) ? $values : [];
    }

    /**
     * The values a step was last submitted with.
     *
     * @return array<string, mixed>
     */
    public function values(string $step): array
    {
        $values = $this->stored->state['steps'][$step]['values'] ?? [];

        return is_array($values) ? $values : [];
    }

    /**
     * Where a step stands: `done`, `skipped`, or null while it is to do.
     */
    public function status(string $step): ?string
    {
        $status = $this->stored->state['steps'][$step]['status'] ?? null;

        return is_string($status) ? $status : null;
    }

    /**
     * The step after a submitted one that the server doesn't pass over; after the last one, the
     * first required step still to do, or null to finish.
     *
     * @internal
     */
    public function following(string $step): ?string
    {
        $ids = array_map(fn (Step $candidate): string => $candidate->id(), $this->steps);
        $index = array_search($step, $ids, true);
        foreach (array_slice($this->steps, $index === false ? 0 : $index + 1) as $candidate) {
            if ($this->reason($candidate->id()) !== FlowRun::FORBIDDEN) {
                return $candidate->id();
            }
        }
        foreach ($this->steps as $candidate) {
            if (! $candidate->isOptional() && $this->status($candidate->id()) === null) {
                return $candidate->id();
            }
        }

        return null;
    }

    /**
     * Why a step is skipped: the user skipped it (`user`), the user can't do it (`forbidden`), or
     * it had nothing to do (`done`).
     *
     * @internal
     */
    public function reason(string $step): ?string
    {
        $reason = $this->stored->state['steps'][$step]['reason'] ?? null;

        return is_string($reason) ? $reason : null;
    }

    /**
     * @internal
     */
    public function setStep(string $step, ?string $status, ?string $reason = null, ?array $values = null): void
    {
        $current = $this->stored->state['steps'][$step] ?? [];
        $current = is_array($current) ? $current : [];
        $current['status'] = $status;
        $current['reason'] = $reason;
        if ($values !== null) {
            $current['values'] = $values;
        }
        $this->setState(['steps', $step], $current);
    }

    /**
     * @internal
     */
    public function submitting(?string $step): void
    {
        $this->submitting = $step;
    }

    /**
     * Keeps values for the `create()` of an item.
     *
     * @param  array<string, mixed>  $values
     *
     * @internal
     */
    public function collect(string $item, string $step, array $values): void
    {
        $this->setState(['collected', $item, $step], $values);
    }

    /**
     * The values kept for the `create()` of an item, in the order of the steps that kept them.
     *
     * @return array<string, mixed>
     *
     * @internal
     */
    public function collected(string $item): array
    {
        $collected = $this->stored->state['collected'][$item] ?? [];
        $values = [];
        foreach ($this->steps as $step) {
            if (is_array($collected[$step->id()] ?? null)) {
                $values = [...$values, ...$collected[$step->id()]];
            }
        }

        return $values;
    }

    /**
     * The entries of the items of the run, by key.
     *
     * @return array<string, array{resource: string, ids: list<string>, step: string|null, created: bool}>
     *
     * @internal
     */
    public function entries(): array
    {
        $entries = [];
        foreach (array_keys(is_array($this->stored->state['items'] ?? null) ? $this->stored->state['items'] : []) as $key) {
            $entry = $this->entry((string) $key);
            if ($entry !== null) {
                $entries[(string) $key] = $entry;
            }
        }

        return $entries;
    }

    /**
     * Forgets the items under a key, once deleted.
     *
     * @internal
     */
    public function forget(string $key): void
    {
        $state = $this->stored->state;
        unset($state['items'][$key]);
        $this->stored->state = $state;
        unset($this->loaded[$key]);
    }

    /**
     * The resource and the id of an item that the run read or saved, for a link of its end
     * screen.
     *
     * @return array{resource: string, id: string}|null
     *
     * @internal
     */
    public function locate(object $item): ?array
    {
        foreach ($this->loaded as $key => $items) {
            if (in_array($item, $items, true)) {
                $entry = $this->entry($key);
                $resource = $entry !== null ? $this->resources->find($entry['resource']) : null;
                if ($resource !== null) {
                    return ['resource' => $resource->id(), 'id' => $this->resources->repository($resource)->id($item)];
                }
            }
        }

        return null;
    }

    /**
     * Records that a step updated the item under a key.
     *
     * @internal
     */
    public function setUpdated(string $step, string $key): void
    {
        $this->setState(['steps', $step, 'updated'], $key);
    }

    /**
     * The key of the item that a step updated, if any.
     *
     * @internal
     */
    public function updated(string $step): ?string
    {
        $key = $this->stored->state['steps'][$step]['updated'] ?? null;

        return is_string($key) ? $key : null;
    }

    /**
     * @internal
     */
    public function request(): Request
    {
        return $this->request;
    }

    /**
     * @internal
     */
    public function stored(): StoredFlowRun
    {
        return $this->stored;
    }

    /**
     * @return array{resource: string, ids: list<string>, step: string|null, created: bool}|null
     */
    private function entry(string $key): ?array
    {
        $entry = $this->stored->state['items'][$key] ?? null;
        if (! is_array($entry) || ! is_string($entry['resource'] ?? null) || ! is_array($entry['ids'] ?? null)) {
            return null;
        }

        return [
            'resource' => $entry['resource'],
            'ids' => array_values(array_map(strval(...), $entry['ids'])),
            'step' => is_string($entry['step'] ?? null) ? $entry['step'] : null,
            'created' => ($entry['created'] ?? false) === true,
        ];
    }

    /**
     * @param  list<string>  $path
     */
    private function setState(array $path, mixed $value): void
    {
        $state = $this->stored->state;
        $target = &$state;
        foreach ($path as $segment) {
            if (! isset($target[$segment]) || ! is_array($target[$segment])) {
                $target[$segment] = [];
            }
            $target = &$target[$segment];
        }
        $target = $value;
        unset($target);
        $this->stored->state = $state;
    }
}
