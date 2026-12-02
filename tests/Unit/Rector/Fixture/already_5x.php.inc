<?php

namespace App\Panneau\Resources;

use Panneau\Fields\Password;
use Panneau\Support\Facade as Panneau;
use Panneau\Fields\Text;
use Panneau\Lists\ResourceList;
use Panneau\Resources\Resource;

class TagsResource extends Resource
{
    public function repository(): ?string
    {
        return \App\Contracts\Repositories\Tags::class;
    }

    public function fields(): array
    {
        return [
            Text::make('name')->localized()->required()->label(__('fields.name')),
            // Written for 5.x: no TODO (#363)
            Password::make('password')->hashed(),
            // Hashed by the field, or its hashed(false) removed once handled: left as is
            Password::make('pin'),
        ];
    }

    // A 5.x class of Panneau\Support: the file isn't taken for 1.x code
    public function facade(): string
    {
        return Panneau::class;
    }

    public function list(ResourceList $list): ResourceList
    {
        return $list->columns(['name']);
    }
}
-----
<?php

namespace App\Panneau\Resources;

use App\Contracts\Repositories\Tags;
use Panneau\Fields\Password;
use Panneau\Support\Facade as Panneau;
use Panneau\Fields\Text;
use Panneau\Lists\ResourceList;
use Panneau\Resources\Resource;

class TagsResource extends Resource
{
    public function repository(): ?string
    {
        return Tags::class;
    }

    public function fields(): array
    {
        return [
            Text::make('name')->localized()->required()->label(__('fields.name')),
            // Written for 5.x: no TODO (#363)
            Password::make('password')->hashed(),
            // Hashed by the field, or its hashed(false) removed once handled: left as is
            Password::make('pin'),
        ];
    }

    // A 5.x class of Panneau\Support: the file isn't taken for 1.x code
    public function facade(): string
    {
        return Panneau::class;
    }

    public function list(ResourceList $list): ResourceList
    {
        return $list->columns(['name']);
    }
}
