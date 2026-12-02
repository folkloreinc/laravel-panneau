<?php

namespace App\Panneau\Resources;

use Acme\Widgets\Fields\Caption;
use Folklore\Panneau\Fields\PageSlug;
use Panneau\Resources\Resource;

class Posts extends Resource
{
    public function fields(): array
    {
        return [
            Caption::make('caption'),
            PageSlug::make('slug'),
        ];
    }
}

?>
