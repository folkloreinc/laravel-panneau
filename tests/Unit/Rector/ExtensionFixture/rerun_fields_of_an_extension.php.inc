<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Acme\Widgets\Fields\Images;
use Acme\Widgets\Fields\Caption;
use Folklore\Panneau\Fields\PageSlug;

class Articles extends Resource
{
    public function fields()
    {
        return [
            // TODO(panneau-5): 'photos' is a gallery: check its slides
            Images::make('photos')->multiple()->accept(['image/*'])->label(__('fields.photos'))->withSettings(['slides' => 3]),
            Caption::make('caption')->localized(false),
            PageSlug::make('slug')->localized(false),
        ];
    }
}

?>
