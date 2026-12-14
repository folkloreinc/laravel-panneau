<?php

namespace TestApp\Panneau\Flows;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Panneau\Fields\Textarea;
use Panneau\Flows\FlowRun;
use Panneau\Flows\FlowStep;
use Panneau\Flows\FlowValues;
use TestApp\Models\Film;
use TestApp\Panneau\Resources\FilmsResource;

/**
 * One film per line, in the selection of the run.
 */
class AddFilmsStep extends FlowStep
{
    public function fields(): array
    {
        return [Textarea::make('titles')->required()];
    }

    public function authorize(?Authenticatable $user): bool
    {
        return Gate::forUser($user)->allows('create', Film::class);
    }

    public function handle(FlowValues $values, FlowRun $run): void
    {
        foreach ($run->items('films') as $film) {
            $film->delete();
        }
        $titles = array_values(array_filter(array_map(trim(...), explode("\n", $values->string('titles')))));
        $films = array_map(
            fn (string $title): Film => Film::query()->create(['title' => $title, 'selection_id' => $run->itemId('selection')]),
            $titles,
        );
        $run->put('films', $films, FilmsResource::class);
    }

    public function discard(FlowRun $run): void
    {
        foreach ($run->items('films') as $film) {
            $film->delete();
        }
    }
}
