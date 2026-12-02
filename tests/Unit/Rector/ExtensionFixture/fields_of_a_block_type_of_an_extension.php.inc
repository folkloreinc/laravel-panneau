<?php

namespace App\Panneau\Types;

use Acme\Widgets\Fields\Caption;
use Acme\Widgets\Resources\WidgetType;

class Hero extends WidgetType
{
    public function fields(): array
    {
        return [
            Caption::make('caption'),
        ];
    }
}

?>
-----
<?php

namespace App\Panneau\Types;

use Acme\Widgets\Fields\Caption;
use Acme\Widgets\Resources\WidgetType;

// TODO(panneau-5): a 1.x resource type: a Widget of acme/laravel-widgets 2, then delete it
class Hero extends WidgetType
{
    public function fields(): array
    {
        return [
            Caption::make('caption')->localized(false),
        ];
    }
}

?>
