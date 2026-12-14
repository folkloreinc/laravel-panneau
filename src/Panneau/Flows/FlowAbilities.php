<?php

namespace Panneau\Flows;

use Illuminate\Contracts\Auth\Authenticatable;
use LogicException;
use Panneau\Auth\Authorizer;
use Panneau\Fields\Field;
use Panneau\Layout\Node;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;

/**
 * What a user can do with a flow and its steps, and the fields of each step (panneau-js decision
 * 0132): a `ResourceStep` needs `create` in its resource to create or collect an item, and
 * `viewAny` to update one, whose own policy is checked when it is saved.
 *
 * @internal
 */
final class FlowAbilities
{
    public function __construct(
        private readonly FlowRegistry $flows,
        private readonly ResourceRegistry $resources,
        private readonly Authorizer $authorizer,
    ) {}

    /**
     * Whether the user can start the flow: its `can()`, and every required step.
     */
    public function canStart(?Authenticatable $user, Flow $flow): bool
    {
        if (! $flow->can($user)) {
            return false;
        }
        foreach ($this->flows->steps($flow) as $step) {
            if (! $step->isOptional() && ! $this->allowsStep($user, $step)) {
                return false;
            }
        }

        return true;
    }

    public function allowsStep(?Authenticatable $user, Step $step): bool
    {
        if ($step instanceof FlowStep) {
            return $step->authorize($user);
        }
        if ($step instanceof ResourceStep) {
            $ability = $step->mode() === ResourceStep::UPDATE ? 'viewAny' : 'create';

            return $this->authorizer->allowsResource($user, $this->resourceOf($step), $ability);
        }

        return false;
    }

    /**
     * The resource of a `ResourceStep`.
     */
    public function resourceOf(ResourceStep $step): Resource
    {
        return $this->resources->resolve($step->resource())
            ?? throw new LogicException(sprintf('The step "%s" saves into the resource %s, which is not registered.', $step->id(), $step->resource()));
    }

    /**
     * The fields of a step, in order: those of a `FlowStep`, or the fields of the resource that a
     * `ResourceStep` names.
     *
     * @return list<Field>
     */
    public function fields(Step $step): array
    {
        if ($step instanceof FlowStep) {
            return $step->fields();
        }
        if (! $step instanceof ResourceStep) {
            return [];
        }
        $resource = $this->resourceOf($step);
        if ($step->fieldNames() === []) {
            throw new LogicException(sprintf('The step "%s" shows no field of the resource "%s": name them with fields().', $step->id(), $resource->id()));
        }

        return array_map(
            fn (string $name): Field => $resource->field($name)
                ?? throw new LogicException(sprintf('The step "%s" shows the field "%s", which the resource "%s" doesn\'t have.', $step->id(), $name, $resource->id())),
            $step->fieldNames(),
        );
    }

    /**
     * The fields of a step that the user can edit.
     *
     * @return list<Field>
     */
    public function writableFields(?Authenticatable $user, Step $step): array
    {
        if (! $step instanceof ResourceStep) {
            return $this->fields($step);
        }
        $writable = array_map(fn (Field $field): string => $field->name(), $this->authorizer->writableFields($user, $this->resourceOf($step)));

        return array_values(array_filter($this->fields($step), fn (Field $field): bool => in_array($field->name(), $writable, true)));
    }

    /**
     * @return list<Node>
     */
    public function layout(Step $step): array
    {
        return match (true) {
            $step instanceof FlowStep => $step->layout(),
            $step instanceof ResourceStep => $step->getLayout(),
            default => [],
        };
    }
}
