<?php

namespace Panneau\Actions;

use LogicException;
use Panneau\Flows\Flow;

/**
 * An action that starts a guided flow (panneau-js decision 0132), or offers to continue the
 * user's open run of it, where the resource offers its actions, such as the header of its list:
 * `FlowAction::make('import-catalog')->flow(ImportCatalog::class)`. On the whole resource only
 * (`ActionScope::Resource`). The user can run it when they can start the flow.
 */
final class FlowAction extends FluentAction
{
    /**
     * @var list<ActionScope>
     */
    protected array $scope = [ActionScope::Resource];

    private ?string $flow = null;

    /**
     * The flow, by class or by id.
     */
    public function flow(string $flow): self
    {
        $this->flow = $flow;

        return $this;
    }

    /**
     * The flow, by class or by id, as given.
     *
     * @internal
     */
    public function getFlow(): string
    {
        return $this->flow ?? throw new LogicException(sprintf('The flow action "%s" needs a flow().', $this->id));
    }

    public function toDefinition(): array
    {
        if ($this->scope !== [ActionScope::Resource]) {
            throw new LogicException(sprintf('The flow action "%s" starts its flow on the whole resource: its scope is only ActionScope::Resource.', $this->id));
        }

        return [...$this->baseDefinition('flow'), 'flow' => Flow::idOf($this->getFlow())];
    }
}
