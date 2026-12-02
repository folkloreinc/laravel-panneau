<?php

namespace App\Panneau\Resources;

use Acme\Widgets\Fields\Gallery;
use Folklore\Panneau\Fields\PageSlug;
use Panneau\Support\Resource;

class Posts extends Resource
{
    public static $types = [\App\Panneau\Types\HeroBlock::class];

    public function fields()
    {
        return [
            Gallery::make('photos')->withTransLabel('fields.photos')->withSettings(['slides' => 3]),
            Gallery::make('more'),
            PageSlug::make('slug'),
        ];
    }
}
