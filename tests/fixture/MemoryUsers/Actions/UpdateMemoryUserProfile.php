<?php

namespace TestApp\MemoryUsers\Actions;

use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use TestApp\MemoryUsers\MemoryUser;
use TestApp\MemoryUsers\MemoryUserDirectory;

/**
 * The site's own Fortify action that saves the name and the email of its users.
 */
class UpdateMemoryUserProfile implements UpdatesUserProfileInformation
{
    public function __construct(private readonly MemoryUserDirectory $directory) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function update(mixed $user, array $input): void
    {
        if (! $user instanceof MemoryUser) {
            throw new InvalidArgumentException('Not a memory user.');
        }
        Validator::make($input, ['name' => ['required', 'string'], 'email' => ['required', 'email']])->validate();

        $this->directory->update($user->id, ['name' => (string) $input['name'], 'email' => (string) $input['email']]);
    }
}
