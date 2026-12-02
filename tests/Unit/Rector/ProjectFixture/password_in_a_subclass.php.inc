<?php

namespace App\Panneau\Resources\Pages;

use Panneau\Fields\Password;

class Members extends Home
{
    public function fields(): array
    {
        return [
            Password::make('code'),
        ];
    }
}
?>
-----
<?php

namespace App\Panneau\Resources\Pages;

use Panneau\Fields\Password;

class Members extends Home
{
    public function fields(): array
    {
        return [
            // TODO(panneau-5): 'code' is a Password: write-only and required to create only in 5.x. hashed(false) leaves the hashing to the repository, as in 1.x: remove it if neither the repository nor the model hashes. Not a password? Use Text
            Password::make('code')->hashed(false),
        ];
    }
}
?>
