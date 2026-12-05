<?php

namespace TestApp\MemoryUsers;

use Illuminate\Contracts\Auth\Authenticatable;

class MemoryUserPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return true;
    }

    public function view(Authenticatable $user, MemoryUser $item): bool
    {
        return true;
    }

    public function create(Authenticatable $user): bool
    {
        return false;
    }

    public function update(Authenticatable $user, MemoryUser $item): bool
    {
        return true;
    }

    public function delete(Authenticatable $user, MemoryUser $item): bool
    {
        return (string) $user->getAuthIdentifier() !== $item->id;
    }
}
