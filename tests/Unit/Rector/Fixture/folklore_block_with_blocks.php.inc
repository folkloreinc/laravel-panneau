<?php

namespace App\Panneau\Types;

use Folklore\Panneau\Resources\BlockWithBlocks;
use Panneau\Fields\Password;

class Hero extends BlockWithBlocks
{
    public function fields(): array
    {
        return [
            Password::make('code', 'Code'),
        ];
    }
}

?>
-----
<?php

namespace App\Panneau\Types;

use Folklore\Panneau\Resources\BlockWithBlocks;
use Panneau\Fields\Password;

// TODO(panneau-5): a 1.x resource type: a BlockType of the Repeater of the blocks (BlockTypes::register() of laravel-folklore 2), then delete it
class Hero extends BlockWithBlocks
{
    public function fields(): array
    {
        return [
            // TODO(panneau-5): 'code' is a Password: write-only and required to create only in 5.x. hashed(false) leaves the hashing to the repository, as in 1.x: remove it if neither the repository nor the model hashes. Not a password? Use Text
            Password::make('code')->hashed(false)->label('Code'),
        ];
    }
}

?>
