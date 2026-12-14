<?php

namespace Panneau\Flows;

use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;

/**
 * A guided flow (panneau-js decision 0132): a task of several steps, each a form, which may save
 * into several resources one after the other, or fill one long item over several steps. The
 * server keeps a run of each user going through it: the ids of what its steps saved, the status
 * of each step, and where the user stands. Register it with `Panneau::flows()`.
 *
 * Override the methods to declare it; `steps()` returns its steps, in order.
 */
abstract class Flow
{
    /**
     * The steps, in order: `ResourceStep`s, which save an item through its resource, and steps
     * of their own (`FlowStep`).
     *
     * @return list<Step>
     */
    abstract public function steps(): array;

    /**
     * The id, derived from the class name: `NewEdition` and `NewEditionFlow` give `new-edition`.
     */
    public function id(): string
    {
        return Str::kebab(Str::beforeLast(class_basename($this), 'Flow') ?: class_basename($this));
    }

    public function label(): string
    {
        return Str::ucfirst(str_replace('-', ' ', $this->id()));
    }

    public function icon(): ?string
    {
        return null;
    }

    /**
     * A line under its label, where it is offered.
     */
    public function description(): ?string
    {
        return null;
    }

    /**
     * Whether a run that the user leaves stays open, to continue later. Without it, starting the
     * flow again cancels the open run, keeping what it saved.
     */
    public function resumable(): bool
    {
        return true;
    }

    /**
     * Whether the user can start the flow, on top of the abilities its required steps need in
     * their resources.
     */
    public function can(?Authenticatable $user): bool
    {
        return true;
    }

    /**
     * The step after a submitted one, or null to finish the run. By default, the step after it
     * in order that the server doesn't pass over; after the last one, the first required step
     * still to do, or null when there is none.
     */
    public function next(FlowRun $run, string $step): ?string
    {
        return $run->following($step);
    }

    /**
     * What the end screen says once the run finishes: a message and links. The items the run
     * saved are listed without it.
     */
    public function finished(FlowRun $run, FlowResult $result): FlowResult
    {
        return $result;
    }

    /**
     * The id of a flow named by its class or by its id.
     *
     * @internal
     */
    public static function idOf(string $flow): string
    {
        if (is_subclass_of($flow, self::class)) {
            /** @var Flow $instance */
            $instance = Container::getInstance()->make($flow);

            return $instance->id();
        }

        return $flow;
    }
}
