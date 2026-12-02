<?php

namespace App\Panneau\Resources;

use Acme\Widgets\Fields\Caption;
use Acme\Widgets\Fields\Gallery;
use App\Panneau\Fields\Carousel;
use Folklore\Panneau\Fields\PageSlug;
use Folklore\Panneau\Fields\PageSlugLocalized;

class Articles extends \Panneau\Support\Resource
{
    public function fields()
    {
        return [
            Gallery::make('photos')->withTransLabel('fields.photos')->withSettings(['slides' => 3]),
            Caption::make('caption'),
            Carousel::make('carousel'),
            PageSlug::make('slug'),
            PageSlugLocalized::make('other_slug'),
        ];
    }
}

?>
-----
<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Acme\Widgets\Fields\Images;
use Acme\Widgets\Fields\Caption;
use App\Panneau\Fields\Carousel;
use Folklore\Panneau\Fields\PageSlug;
use Folklore\Panneau\Fields\PageSlugLocalized;

class Articles extends Resource
{
    public function fields()
    {
        return [
            // TODO(panneau-5): 'photos' is a gallery: check its slides
            Images::make('photos')->multiple()->accept(['image/*'])->label(__('fields.photos'))->withSettings(['slides' => 3]),
            Caption::make('caption')->localized(false),
            Carousel::make('carousel'),
            PageSlug::make('slug')->localized(false),
            PageSlugLocalized::make('other_slug'),
        ];
    }
}

?>
