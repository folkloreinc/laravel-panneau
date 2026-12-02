<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Folklore\Panneau\Fields\PageSlug;

// 5.x code, though it names its parent without a use: its PageSlug keeps the localized default
class Landings extends Resource
{
    public function fields(): array
    {
        return [PageSlug::make('fq')];
    }
}
?>
-----
<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Folklore\Panneau\Fields\PageSlug;

// 5.x code, though it names its parent without a use: its PageSlug keeps the localized default
class Landings extends Resource
{
    public function fields(): array
    {
        return [PageSlug::make('fq')];
    }
}
?>
