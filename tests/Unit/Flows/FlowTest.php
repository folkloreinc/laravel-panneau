<?php

namespace Panneau\Tests\Unit\Flows;

use InvalidArgumentException;
use LogicException;
use Panneau\Actions\ActionScope;
use Panneau\Actions\FlowAction;
use Panneau\Flows\Flow;
use Panneau\Flows\ResourceStep;
use Panneau\Tests\TestCase;
use TestApp\Panneau\Flows\AddFilmsStep;
use TestApp\Panneau\Flows\NewEditionFlow;
use TestApp\Panneau\Flows\SetUpFestivalFlow;
use TestApp\Panneau\Flows\StageFileStep;

class FlowTest extends TestCase
{
    public function test_the_id_comes_from_the_class(): void
    {
        $this->assertSame('set-up-festival', (new SetUpFestivalFlow)->id());
        $this->assertSame('new-edition', Flow::idOf(NewEditionFlow::class));
        $this->assertSame('new-edition', Flow::idOf('new-edition'));
        $this->assertSame('New edition', (new NewEditionFlow)->label());
        $this->assertTrue((new SetUpFestivalFlow)->resumable());
    }

    public function test_steps(): void
    {
        $step = ResourceStep::collect('basics', 'editions', 'edition')->fields(['name'])->optional()->submitLabel('Next');
        $this->assertSame(['basics', 'Basics', true, 'Next'], [$step->id(), $step->getLabel(), $step->isOptional(), $step->getSubmitLabel()]);
        $this->assertSame([ResourceStep::COLLECT, 'edition'], [$step->mode(), $step->item()]);
        $this->assertSame('selection', ResourceStep::create('selection', 'selections')->item());
        $this->assertTrue(AddFilmsStep::make('films')->discards());
        $this->assertFalse(AddFilmsStep::make('films')->hasCancelled());
        $this->assertTrue(StageFileStep::make('file')->hasCancelled());
        $this->assertFalse(StageFileStep::make('file')->discards());

        $this->expectException(InvalidArgumentException::class);
        ResourceStep::create('', 'editions');
    }

    public function test_a_flow_action(): void
    {
        $this->assertSame(
            ['id' => 'set-up', 'label' => 'Set up', 'kind' => 'flow', 'scope' => ['resource'], 'flow' => 'set-up-festival'],
            FlowAction::make('set-up')->label('Set up')->flow(SetUpFestivalFlow::class)->toDefinition(),
        );

        $this->expectException(LogicException::class);
        FlowAction::make('set-up')->flow('set-up-festival')->scope([ActionScope::Item])->toDefinition();
    }
}
