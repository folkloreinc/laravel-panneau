<?php

namespace TestApp\MemoryUsers\Actions;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use TestApp\MemoryUsers\MemoryUser;
use TestApp\MemoryUsers\MemoryUserDirectory;

/**
 * The site's own Fortify action that sets a new password, for its own users only.
 */
class ResetMemoryUserPassword implements ResetsUserPasswords
{
    public function __construct(
        private readonly MemoryUserDirectory $directory,
        private readonly Hasher $hasher,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function reset(mixed $user, array $input): void
    {
        if (! $user instanceof MemoryUser) {
            throw new InvalidArgumentException('Not a memory user.');
        }
        Validator::make($input, ['password' => ['required', 'string', 'min:8', 'confirmed']])->validate();

        $this->directory->update($user->id, ['password' => $this->hasher->make((string) $input['password'])]);
    }
}
