<?php

namespace App\Panneau\Resources\Pages;

use Panneau\Support\ResourceType;

class BlockedUserType extends ResourceType
{
    public function fields(): array
    {
        return [];
    }
}

class TextBlock extends ResourceType
{
    public function fields(): array
    {
        return [];
    }
}
class BlockImage extends ResourceType
{
    public function fields(): array
    {
        return [];
    }
}
?>
-----
<?php

namespace App\Panneau\Resources\Pages;

use Panneau\Support\ResourceType;

class BlockedUserType extends \Panneau\Resources\ResourceType
{
    public function id(): string
    {
        return 'blockedUserType';
    }
    public function fields(): array
    {
        return [];
    }
}

// TODO(panneau-5): a 1.x resource type: a BlockType of the Repeater of the blocks (BlockTypes::register() of laravel-folklore 2), then delete it
class TextBlock extends ResourceType
{
    public function fields(): array
    {
        return [];
    }
}
// TODO(panneau-5): a 1.x resource type: a BlockType of the Repeater of the blocks (BlockTypes::register() of laravel-folklore 2), then delete it
class BlockImage extends ResourceType
{
    public function fields(): array
    {
        return [];
    }
}
?>
