<?php

namespace TestApp\Panneau\Flows;

use Panneau\Flows\Flow;
use Panneau\Flows\FlowResult;
use Panneau\Flows\FlowRun;
use Panneau\Flows\ResourceStep;
use TestApp\Panneau\Resources\EditionsResource;

/**
 * An edition, its first selection, then its films.
 */
class SetUpFestivalFlow extends Flow
{
    public function label(): string
    {
        return 'Set up a festival';
    }

    public function icon(): ?string
    {
        return 'calendar-plus';
    }

    public function description(): ?string
    {
        return 'An edition, its first selection and its films.';
    }

    public function steps(): array
    {
        return [
            ResourceStep::create('edition', EditionsResource::class)
                ->label('Edition')
                ->fields(['name', 'year']),
            ResourceStep::create('selection', 'selections')
                ->fields(['title'])
                ->values(fn (FlowRun $run): array => ['title' => 'Official selection '.$run->item('edition')?->year])
                ->with(fn (FlowRun $run): array => ['edition' => $run->itemId('edition')]),
            AddFilmsStep::make('films')->optional()->submitLabel('Add the films'),
        ];
    }

    public function finished(FlowRun $run, FlowResult $result): FlowResult
    {
        $edition = $run->item('edition');

        return $result
            ->message(sprintf('%s is ready.', $edition?->name))
            ->link('Open the edition', $edition)
            ->link('Program', 'https://example.com/program');
    }
}
