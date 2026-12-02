<?php

namespace App\Panneau\Resources;

use Folklore\Panneau\Fields\PageSlug;
use Panneau\Resources\Resource;
use Panneau\Support\Facade as Panneau;

class Pages extends Resource
{
    public function fields(): array
    {
        return [
            // The PageSlug of laravel-folklore 2, in a 5.x file: left as is (#364)
            PageSlug::make('slug'),
        ];
    }

    public function facade(): string
    {
        return Panneau::class;
    }
}

?>
