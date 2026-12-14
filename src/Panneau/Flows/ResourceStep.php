<?php

namespace Panneau\Flows;

use Closure;
use Panneau\Layout\Node;

/**
 * A step that saves an item through its resource (panneau-js decision 0132): its fields, picked
 * by name, with the resource's rules, its repository, its hooks (`creating()`, `created()`,
 * `updating()`, `updated()`, `saved()`) and its policy, as its own endpoints do.
 *
 * - `create()` creates the item and puts it in the run, under `item` (the id of the step by
 *   default), with the values that earlier `collect()` steps kept for it. Submitted again after
 *   Back, it updates the item it created. Cancel can delete it.
 * - `update()` updates the item that an earlier step put in the run under `item`.
 * - `collect()` validates its fields and keeps their values in the run, without saving: the
 *   `create()` of the same item saves them with its own.
 */
final class ResourceStep extends Step
{
    public const CREATE = 'create';

    public const UPDATE = 'update';

    public const COLLECT = 'collect';

    /**
     * @var list<string>
     */
    private array $fields = [];

    /**
     * @var list<Node>
     */
    private array $layout = [];

    /**
     * @var (Closure(FlowRun): array<string, mixed>)|null
     */
    private ?Closure $values = null;

    /**
     * @var (Closure(FlowRun): array<string, mixed>)|null
     */
    private ?Closure $with = null;

    /**
     * @var (Closure(FlowRun): bool)|null
     */
    private ?Closure $skipWhen = null;

    private readonly string $item;

    /**
     * @param  string  $resource  The resource, by class or by id.
     */
    private function __construct(string $id, private readonly string $mode, private readonly string $resource, ?string $item)
    {
        parent::__construct($id);
        $this->item = $item ?? $id;
    }

    /**
     * Creates an item of the resource, a class or an id.
     */
    public static function create(string $id, string $resource, ?string $item = null): self
    {
        return new self($id, self::CREATE, $resource, $item);
    }

    /**
     * Updates the item that an earlier step put in the run under `item`.
     */
    public static function update(string $id, string $resource, ?string $item = null): self
    {
        return new self($id, self::UPDATE, $resource, $item);
    }

    /**
     * Keeps the values of its fields for the `create()` of the same item, without saving.
     */
    public static function collect(string $id, string $resource, ?string $item = null): self
    {
        return new self($id, self::COLLECT, $resource, $item);
    }

    /**
     * The fields of the resource that the step shows, by name, in order.
     *
     * @param  list<string>  $names
     */
    public function fields(array $names): self
    {
        $this->fields = $names;

        return $this;
    }

    /**
     * How the step lays out its fields. Without it, they follow each other.
     *
     * @param  list<Node>  $layout
     */
    public function layout(array $layout): self
    {
        $this->layout = $layout;

        return $this;
    }

    /**
     * The values the form starts with when the run reaches the step, from what the run holds:
     * `fn (FlowRun $run) => ['title' => …]`. The values of the item, once the step saved it, or
     * those it kept, come over them.
     *
     * @param  Closure(FlowRun): array<string, mixed>  $values
     */
    public function values(Closure $values): self
    {
        $this->values = $values;

        return $this;
    }

    /**
     * Values the user doesn't see, set on the server from the run, such as the edition of the
     * run in `fn (FlowRun $run) => ['edition' => $run->itemId('edition')]`. They are validated
     * and saved as the others: they name fields of the resource.
     *
     * @param  Closure(FlowRun): array<string, mixed>  $with
     */
    public function with(Closure $with): self
    {
        $this->with = $with;

        return $this;
    }

    /**
     * Passes over the step when it has nothing to do (`skipped`, reason `done`).
     *
     * @param  Closure(FlowRun): bool  $skip
     */
    public function skipWhen(Closure $skip): self
    {
        $this->skipWhen = $skip;

        return $this;
    }

    /**
     * @internal
     */
    public function mode(): string
    {
        return $this->mode;
    }

    /**
     * The resource, by class or by id.
     *
     * @internal
     */
    public function resource(): string
    {
        return $this->resource;
    }

    /**
     * The key of the item in the run.
     *
     * @internal
     */
    public function item(): string
    {
        return $this->item;
    }

    /**
     * @return list<string>
     *
     * @internal
     */
    public function fieldNames(): array
    {
        return $this->fields;
    }

    /**
     * @return list<Node>
     *
     * @internal
     */
    public function getLayout(): array
    {
        return $this->layout;
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    public function startingValues(FlowRun $run): array
    {
        return $this->values !== null ? ($this->values)($run) : [];
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    public function hiddenValues(FlowRun $run): array
    {
        return $this->with !== null ? ($this->with)($run) : [];
    }

    /**
     * @internal
     */
    public function shouldSkip(FlowRun $run): bool
    {
        return $this->skipWhen !== null && ($this->skipWhen)($run) === true;
    }
}
