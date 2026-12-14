<?php

namespace Panneau\Flows;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use LogicException;

/**
 * The flows of a panel, registered with `Panneau::flows()`, and their steps, built once per
 * flow and checked: unique ids, at least one step.
 *
 * @internal
 */
final class FlowRegistry
{
    /**
     * @var list<class-string<Flow>|Flow>
     */
    private array $declared = [];

    /**
     * @var array<string, Flow>|null
     */
    private ?array $flows = null;

    /**
     * @var array<string, list<Step>>
     */
    private array $steps = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  list<class-string<Flow>|Flow>  $flows
     */
    public function register(array $flows): void
    {
        foreach ($flows as $flow) {
            if (! $flow instanceof Flow && ! is_subclass_of($flow, Flow::class)) {
                throw new InvalidArgumentException(sprintf('%s is not a flow: extend %s.', $flow, Flow::class));
            }
            $this->declared[] = $flow;
        }
        $this->flows = null;
    }

    /**
     * @return array<string, Flow>
     */
    public function all(): array
    {
        if ($this->flows !== null) {
            return $this->flows;
        }
        $flows = [];
        foreach ($this->declared as $declared) {
            /** @var Flow $flow */
            $flow = $declared instanceof Flow ? $declared : $this->container->make($declared);
            if (isset($flows[$flow->id()])) {
                throw new LogicException(sprintf('Two flows have the id "%s".', $flow->id()));
            }
            $flows[$flow->id()] = $flow;
        }

        return $this->flows = $flows;
    }

    public function find(string $id): ?Flow
    {
        return $this->all()[$id] ?? null;
    }

    /**
     * A flow by class or by id.
     */
    public function resolve(string $flow): ?Flow
    {
        return $this->find(Flow::idOf($flow));
    }

    /**
     * The steps of a flow, checked.
     *
     * @return list<Step>
     */
    public function steps(Flow $flow): array
    {
        if (isset($this->steps[$flow->id()])) {
            return $this->steps[$flow->id()];
        }
        $steps = $flow->steps();
        if ($steps === []) {
            throw new LogicException(sprintf('The flow "%s" has no steps.', $flow->id()));
        }
        $ids = [];
        foreach ($steps as $step) {
            if (isset($ids[$step->id()])) {
                throw new LogicException(sprintf('The flow "%s" has two steps with the id "%s".', $flow->id(), $step->id()));
            }
            $ids[$step->id()] = true;
        }

        return $this->steps[$flow->id()] = $steps;
    }

    public function isEmpty(): bool
    {
        return $this->declared === [];
    }
}
