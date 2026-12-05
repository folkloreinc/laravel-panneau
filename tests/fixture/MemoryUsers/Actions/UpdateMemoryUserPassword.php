<?php

namespace TestApp\MemoryUsers\Actions;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;
use TestApp\MemoryUsers\MemoryUser;
use TestApp\MemoryUsers\MemoryUserDirectory;

/**
 * The site's own Fortify action that changes the password of its users, from the current one.
 */
class UpdateMemoryUserPassword implements UpdatesUserPasswords
{
    public function __construct(
        private readonly MemoryUserDirectory $directory,
        private readonly Hasher $hasher,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(mixed $user, array $input): void
    {
        if (! $user instanceof MemoryUser) {
            throw new InvalidArgumentException('Not a memory user.');
        }
        Validator::make($input, [
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ])->validate();
        if (! $this->hasher->check((string) $input['current_password'], $user->getAuthPassword())) {
            throw ValidationException::withMessages(['current_password' => 'The provided password does not match your current password.']);
        }

        $this->directory->update($user->id, ['password' => $this->hasher->make((string) $input['password'])]);
    }
}
