<?php

namespace App\Panneau\Resources\Pages;

use Folklore\Panneau\Fields\PageSlug;

class Landing extends Home
{
    public function fields(): array
    {
        return [
            PageSlug::make('slug'),
        ];
    }
}
?>
-----
<?php

namespace App\Panneau\Resources\Pages;

use Folklore\Panneau\Fields\PageSlug;

class Landing extends Home
{
    public function fields(): array
    {
        return [
            PageSlug::make('slug')->localized(false),
        ];
    }
}
?>
