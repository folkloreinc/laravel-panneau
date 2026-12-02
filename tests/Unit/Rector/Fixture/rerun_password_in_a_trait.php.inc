<?php

namespace App\Panneau\Concerns;

use Panneau\Fields\Password;

trait HasCredentials
{
    public function credentials(): array
    {
        return [
            // TODO(panneau-5): 'password' is a Password, which 5.x hashes in the field: add hashed(false) if the repository or the model hashes it, as in 1.x, or hashed() to settle it
            Password::make('password'),
            // TODO(panneau-5): 'code' is a Password: write-only and required to create only in 5.x. hashed(false) leaves the hashing to the repository, as in 1.x: remove it if neither the repository nor the model hashes. Not a password? Use Text
            Password::make('code')->hashed(false)->label(__('fields.code')),
            // TODO(panneau-5): 'secret' is a Password: write-only and required to create only in 5.x. hashed(false) leaves the hashing to the repository, as in 1.x: remove it if neither the repository nor the model hashes. Not a password? Use Text
            Password::make('secret')->hashed(false)->label('Secret'),
        ];
    }
}
?>
-----
<?php

namespace App\Panneau\Concerns;

use Panneau\Fields\Password;

trait HasCredentials
{
    public function credentials(): array
    {
        return [
            // TODO(panneau-5): 'password' is a Password, which 5.x hashes in the field: add hashed(false) if the repository or the model hashes it, as in 1.x, or hashed() to settle it
            Password::make('password'),
            // TODO(panneau-5): 'code' is a Password: write-only and required to create only in 5.x. hashed(false) leaves the hashing to the repository, as in 1.x: remove it if neither the repository nor the model hashes. Not a password? Use Text
            Password::make('code')->hashed(false)->label(__('fields.code')),
            // TODO(panneau-5): 'secret' is a Password: write-only and required to create only in 5.x. hashed(false) leaves the hashing to the repository, as in 1.x: remove it if neither the repository nor the model hashes. Not a password? Use Text
            Password::make('secret')->hashed(false)->label('Secret'),
        ];
    }
}
?>
