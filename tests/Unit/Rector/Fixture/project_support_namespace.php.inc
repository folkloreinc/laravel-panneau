<?php

namespace App\Panneau\Resources;

use App\Panneau\Support\Hasher;
use Panneau\Fields\Password;
use Panneau\Resources\Resource;

class Members extends Resource
{
    public function fields(): array
    {
        return [
            // A namespace of the project named Panneau\Support isn't 1.x code (#363)
            Password::make('pin'),
        ];
    }

    public function hasher(): string
    {
        return Hasher::class;
    }
}

?>
