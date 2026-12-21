<?php

namespace Panneau\Flows;

use Illuminate\Contracts\Auth\Authenticatable;
use Panneau\Fields\Field;
use Panneau\Layout\Node;
use ReflectionMethod;

/**
 * A step of a flow with code of its own: its fields, and `handle()`, which saves what it wants
 * and puts it in the run (`$run->put()`), or only keeps its values there (`$run->remember()`)
 * for a later step to save. It runs in a database transaction: a step that fails saves nothing.
 *
 * A step drawn by a component of a plugin (`component()`) gets the values its component sent,
 * validated by its `fields()` when it declares some, and as they are otherwise: check them in
 * `handle()`.
 *
 * @phpstan-consistent-constructor
 */
abstract class FlowStep extends Step
{
    public static function make(string $id): static
    {
        return new static($id);
    }

    /**
     * Saves the step, or keeps its values in the run. Throw a `ValidationException` keyed by its
     * fields for a `422`.
     */
    abstract public function handle(FlowValues $values, FlowRun $run): void;

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [];
    }

    /**
     * @return list<Node>
     */
    public function layout(): array
    {
        return [];
    }

    /**
     * The component of a plugin that draws the step instead of a form.
     */
    public function component(): ?string
    {
        return null;
    }

    /**
     * The values the form of the step starts with when the run reaches it, or comes back to it:
     * by default, those it was submitted with.
     *
     * @return array<string, mixed>
     */
    public function values(FlowRun $run): array
    {
        return $run->values($this->id());
    }

    /**
     * Whether the step has nothing to do, so the run passes over it (`skipped`, reason `done`).
     */
    public function skip(FlowRun $run): bool
    {
        return false;
    }

    /**
     * Deletes what the step saved, when the user cancels the run and deletes what it saved.
     * Without it, the run can only be cancelled keeping what the step saved.
     */
    public function discard(FlowRun $run): void {}

    /**
     * Called once the run is cancelled, however it is: by the user, keeping what it saved or
     * deleting it (after `discard()`), when it expires (in `panneau:expire-flow-runs`, or when an
     * expired run is read), or when a flow that can't be resumed is started again. Removes what
     * the step keeps outside the database for the run, such as a file it staged: find it in the
     * run (`$run->remembered($this->id())`, `$run->values($this->id())`).
     *
     * It is called once per run, on every step that declares it, the last first, whether the step
     * was done or not, after the run is saved as cancelled: an exception is reported and the run
     * stays cancelled. `$run->user()` is null when the run expires in `panneau:expire-flow-runs`.
     * A run that finishes doesn't call it: clean up in the last step, or in `Flow::finished()`.
     */
    public function cancelled(FlowRun $run): void {}

    /**
     * Whether the user can do the step. A required step the user can't do keeps them from
     * starting the flow; an optional one is passed over (`skipped`, reason `forbidden`).
     */
    public function authorize(?Authenticatable $user): bool
    {
        return true;
    }

    /**
     * Whether the step declares `discard()`.
     *
     * @internal
     */
    public function discards(): bool
    {
        return $this->declares('discard');
    }

    /**
     * Whether the step declares `cancelled()`.
     *
     * @internal
     */
    public function hasCancelled(): bool
    {
        return $this->declares('cancelled');
    }

    private function declares(string $method): bool
    {
        return (new ReflectionMethod($this, $method))->getDeclaringClass()->getName() !== self::class;
    }
}
