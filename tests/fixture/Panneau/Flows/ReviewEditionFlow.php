<?php

namespace TestApp\Panneau\Flows;

use Panneau\Flows\Flow;
use Panneau\Flows\FlowRun;
use Panneau\Flows\ResourceStep;
use TestApp\Panneau\Resources\EditionsResource;

/**
 * An existing edition, found by its name, then its year when it has none.
 */
class ReviewEditionFlow extends Flow
{
    public function steps(): array
    {
        return [
            PickEditionStep::make('pick'),
            ResourceStep::update('year', EditionsResource::class, 'edition')
                ->fields(['year'])
                ->skipWhen(fn (FlowRun $run): bool => $run->item('edition')?->year !== null),
        ];
    }
}
