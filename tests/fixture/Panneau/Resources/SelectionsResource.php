<?php

namespace TestApp\Panneau\Resources;

use Panneau\Fields\Relation;
use Panneau\Fields\Text;
use Panneau\Resources\Resource;
use TestApp\Models\Selection;

class SelectionsResource extends Resource
{
    public function model(): string
    {
        return Selection::class;
    }

    public function itemTitle(): ?string
    {
        return 'title';
    }

    public function fields(): array
    {
        return [Text::make('title')->required(), Relation::make('edition')->resource(EditionsResource::class)->required()];
    }
}
