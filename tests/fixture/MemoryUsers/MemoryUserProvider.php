<?php

namespace TestApp\MemoryUsers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Hashing\Hasher;

/**
 * The user provider of `MemoryUserDirectory` (the `memory` driver), as laravel-folklore's
 * `repository` driver is for its entities: it saves the remember token itself.
 */
class MemoryUserProvider implements UserProvider
{
    public function __construct(
        public readonly MemoryUserDirectory $directory,
        private readonly Hasher $hasher,
    ) {}

    public function retrieveById($identifier): ?MemoryUser
    {
        return is_scalar($identifier) ? $this->directory->find((string) $identifier) : null;
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token): ?MemoryUser
    {
        $user = $this->retrieveById($identifier);
        $remember = $user?->getRememberToken();

        return $remember !== null && hash_equals($remember, $token) ? $user : null;
    }

    public function updateRememberToken(Authenticatable $user, #[\SensitiveParameter] $token): void
    {
        $user->setRememberToken($token);
        $this->directory->update((string) $user->getAuthIdentifier(), ['remember_token' => $token]);
    }

    public function retrieveByCredentials(#[\SensitiveParameter] array $credentials): ?MemoryUser
    {
        $email = $credentials['email'] ?? null;

        return is_string($email) ? $this->directory->findByEmail($email) : null;
    }

    public function validateCredentials(Authenticatable $user, #[\SensitiveParameter] array $credentials): bool
    {
        return $this->hasher->check((string) ($credentials['password'] ?? ''), $user->getAuthPassword());
    }

    public function rehashPasswordIfRequired(Authenticatable $user, #[\SensitiveParameter] array $credentials, bool $force = false): void {}
}
