<?php

namespace App\Panneau\Resources\Blocks;

use Panneau\Fields\Text;
use Panneau\Support\ResourceType;

class TextBlock extends ResourceType
{
    public function fields(): array
    {
        return [Text::make('body')];
    }
}

?>
-----
<?php

namespace App\Panneau\Resources\Blocks;

use Panneau\Fields\Text;
use Panneau\Support\ResourceType;

// TODO(panneau-5): a 1.x resource type: a BlockType of the Repeater of the blocks (BlockTypes::register() of laravel-folklore 2), then delete it
class TextBlock extends ResourceType
{
    public function fields(): array
    {
        return [Text::make('body')];
    }
}

?>
