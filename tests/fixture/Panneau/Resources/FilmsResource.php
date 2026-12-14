<?php

namespace TestApp\Panneau\Resources;

use Panneau\Fields\Relation;
use Panneau\Fields\Text;
use Panneau\Resources\Resource;
use TestApp\Models\Film;

class FilmsResource extends Resource
{
    public function model(): string
    {
        return Film::class;
    }

    public function itemTitle(): ?string
    {
        return 'title';
    }

    public function fields(): array
    {
        return [Text::make('title')->required(), Relation::make('selection')->resource(SelectionsResource::class)];
    }
}
