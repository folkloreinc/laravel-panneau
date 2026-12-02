<?php

namespace App\Panneau\Concerns;

use Acme\Widgets\Fields\Caption;

trait HasCaption
{
    protected function captionField()
    {
        return Caption::make('caption', 'Légende');
    }
}

?>
-----
<?php

namespace App\Panneau\Concerns;

use Acme\Widgets\Fields\Caption;

trait HasCaption
{
    protected function captionField()
    {
        return Caption::make('caption')->localized(false)->label('Légende');
    }
}

?>
