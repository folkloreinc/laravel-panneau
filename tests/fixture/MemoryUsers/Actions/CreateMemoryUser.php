<?php

namespace TestApp\MemoryUsers\Actions;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use TestApp\MemoryUsers\MemoryUser;
use TestApp\MemoryUsers\MemoryUserDirectory;

/**
 * The site's own Fortify action that creates its users, verified as Panneau's default does.
 */
class CreateMemoryUser implements CreatesNewUsers
{
    public function __construct(
        private readonly MemoryUserDirectory $directory,
        private readonly Hasher $hasher,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input): MemoryUser
    {
        Validator::make($input, [
            'name' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ])->validate();

        return $this->directory->add((string) $input['name'], (string) $input['email'], $this->hasher->make((string) $input['password']));
    }
}
