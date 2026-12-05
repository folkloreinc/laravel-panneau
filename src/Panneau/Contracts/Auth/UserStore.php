<?php

namespace Panneau\Contracts\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;

/**
 * What Panneau does itself on the users of an admin, beyond what a `UserProvider` and the
 * Fortify actions of `panneau.auth` do (decision 0041), set in `panneau.auth.user_store`. The
 * default, `Panneau\Auth\EloquentUserStore`, works on the Eloquent models of an `eloquent` user
 * provider. A site whose users are something else (entities of a repository, users of an API)
 * implements it for them.
 *
 * The users given are those of the user provider given, the one of the guard of the admin
 * (`panneau.auth.guard`): a site with several guards gets the one of the panel.
 */
interface UserStore
{
    /**
     * Every user of the provider, ordered by id, for `php artisan panneau:user list`. A lazy
     * collection or a generator keeps a long list out of memory.
     *
     * @return iterable<Authenticatable>
     */
    public function all(UserProvider $provider): iterable;

    /**
     * Deletes a user, for `php artisan panneau:user delete`. Panneau forgets their roles and
     * grants with the roles module afterwards.
     */
    public function delete(UserProvider $provider, Authenticatable $user): void;

    /**
     * The name of a user, shown by the app and by `panneau:user`, or null.
     */
    public function name(Authenticatable $user): ?string;

    /**
     * The email of a user, shown by the app and by `panneau:user`, or null.
     */
    public function email(Authenticatable $user): ?string;
}
