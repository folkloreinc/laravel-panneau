<?php

namespace TestApp\MemoryUsers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use LogicException;
use Panneau\Contracts\Auth\UserStore;

/**
 * The site's `UserStore` for its users that aren't Eloquent models, through the directory of
 * the provider it is given.
 */
class MemoryUserStore implements UserStore
{
    public function all(UserProvider $provider): iterable
    {
        return $this->directory($provider)->all();
    }

    public function delete(UserProvider $provider, Authenticatable $user): void
    {
        $this->directory($provider)->delete((string) $user->getAuthIdentifier());
    }

    public function name(Authenticatable $user): ?string
    {
        return $user instanceof MemoryUser ? $user->name : null;
    }

    public function email(Authenticatable $user): ?string
    {
        return $user instanceof MemoryUser ? $user->email : null;
    }

    private function directory(UserProvider $provider): MemoryUserDirectory
    {
        if (! $provider instanceof MemoryUserProvider) {
            throw new LogicException('The memory users need their provider.');
        }

        return $provider->directory;
    }
}
