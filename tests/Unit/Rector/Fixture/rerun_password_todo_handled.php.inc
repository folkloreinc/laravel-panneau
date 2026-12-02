<?php

namespace App\Panneau\Resources;

use Panneau\Fields\Password;
use Panneau\Resources\Resource;

class Users extends Resource
{
    public function fields(): array
    {
        return [
            // The TODO of the conversion, handled and deleted by hand: not added back (#363)
            Password::make('code')->hashed(false),
        ];
    }
}

?>
