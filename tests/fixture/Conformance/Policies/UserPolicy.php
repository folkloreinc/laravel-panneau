<?php

namespace TestApp\Conformance\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use TestApp\Models\User;

/**
 * Who can manage the users of the admin. Users already passed the viewPanneau gate: decide here
 * who among them manages the others.
 */
class UserPolicy
{
    public function viewAny(Authenticatable $user): bool
    {
        return true;
    }

    public function view(Authenticatable $user, User $item): bool
    {
        return true;
    }

    /**
     * Users are invited (the Invite action) or created with php artisan panneau:user: the
     * resource sets no password.
     */
    public function create(Authenticatable $user): bool
    {
        return false;
    }

    public function update(Authenticatable $user, User $item): bool
    {
        return true;
    }

    /**
     * Nobody deletes themselves.
     */
    public function delete(Authenticatable $user, User $item): bool
    {
        return ! ($user instanceof User && (string) $user->getAuthIdentifier() === (string) $item->getAuthIdentifier());
    }
}
