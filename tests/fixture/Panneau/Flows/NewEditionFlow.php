<?php

namespace TestApp\Panneau\Flows;

use Panneau\Flows\Flow;
use Panneau\Flows\ResourceStep;
use TestApp\Panneau\Resources\EditionsResource;

/**
 * One edition over two steps: the first one keeps its name, the second one saves it all.
 */
class NewEditionFlow extends Flow
{
    public function resumable(): bool
    {
        return false;
    }

    public function steps(): array
    {
        return [
            ResourceStep::collect('name', EditionsResource::class, 'edition')->fields(['name']),
            ResourceStep::create('year', EditionsResource::class, 'edition')->fields(['year']),
        ];
    }
}
