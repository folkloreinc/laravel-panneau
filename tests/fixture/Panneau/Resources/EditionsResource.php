<?php

namespace TestApp\Panneau\Resources;

use Panneau\Fields\Text;
use Panneau\Resources\Resource;
use TestApp\Models\Edition;
use TestApp\Panneau\Flows\SetUpFestivalFlow;

class EditionsResource extends Resource
{
    public function model(): string
    {
        return Edition::class;
    }

    public function itemTitle(): ?string
    {
        return 'name';
    }

    public function createFlows(): array
    {
        return [SetUpFestivalFlow::class, 'new-edition'];
    }

    public function fields(): array
    {
        return [Text::make('name')->required(), Text::make('year')->required()];
    }
}
