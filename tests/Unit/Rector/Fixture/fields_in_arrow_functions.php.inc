<?php

namespace App\Panneau\Resources;

use Panneau\Fields\Fields;
use Panneau\Fields\Number;
use Panneau\Support\Resource;

class Scores extends Resource
{
    public function fields(): array
    {
        $scorers = ['a', 'b'];
        $settings = ['c'];

        return [
            Fields::make('weights')->withFields(array_map(
                fn (string $scorer) => Number::make($scorer)->withLabel($scorer),
                $scorers,
            )),
            ...array_map(
                fn (string $setting) => Number::make($setting)->withTransLabel('resources.fields.'.$setting)->withFieldAttributes(['step' => 1]),
                $settings,
            ),
        ];
    }
}

?>
-----
<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Panneau\Fields\Group;
use Panneau\Fields\Number;

class Scores extends Resource
{
    public function fields(): array
    {
        $scorers = ['a', 'b'];
        $settings = ['c'];

        return [
            Group::make('weights')->fields(array_map(
                fn (string $scorer) => Number::make($scorer)->label($scorer),
                $scorers,
            )),
            // TODO(panneau-5): The field called withFieldAttributes(), which Number doesn't have in 5.x: settings(), or a JS plugin
            ...array_map(
                fn (string $setting) => Number::make($setting)->label(__('resources.fields.'.$setting)),
                $settings,
            ),
        ];
    }
}

?>
