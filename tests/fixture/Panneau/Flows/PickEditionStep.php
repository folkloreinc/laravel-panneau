<?php

namespace TestApp\Panneau\Flows;

use Illuminate\Validation\ValidationException;
use Panneau\Fields\Text;
use Panneau\Flows\FlowRun;
use Panneau\Flows\FlowStep;
use Panneau\Flows\FlowValues;
use TestApp\Models\Edition;
use TestApp\Panneau\Resources\EditionsResource;

/**
 * Finds an edition by its name, and puts it in the run.
 */
class PickEditionStep extends FlowStep
{
    public function fields(): array
    {
        return [Text::make('name')->required()];
    }

    public function handle(FlowValues $values, FlowRun $run): void
    {
        $edition = Edition::query()->where('name', $values->string('name'))->first();
        if ($edition === null) {
            throw ValidationException::withMessages(['name' => ['No edition has this name.']]);
        }
        $run->put('edition', $edition, EditionsResource::class);
    }
}
