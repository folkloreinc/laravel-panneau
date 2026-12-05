<?php

namespace Panneau\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Panneau\Contracts\Auth\UserStore;
use ReflectionMethod;

/**
 * The default of `panneau.auth.user_store` (decision 0041): lists the models of an `eloquent`
 * user provider, deletes Eloquent users, and reads the `name` and the `email` of
 * any user, as an attribute or a public method without parameters (entities). Users of another
 * provider need a store of their own: each method that needs Eloquent says so.
 */
final class EloquentUserStore implements UserStore
{
    public function all(UserProvider $provider): iterable
    {
        if (! $provider instanceof EloquentUserProvider) {
            throw new LogicException(sprintf('Listing the users needs an Eloquent user provider, and %s is not one: set panneau.auth.user_store to a %s for your users.', $provider::class, UserStore::class));
        }
        $model = $provider->createModel();

        /** @var iterable<Authenticatable> */
        return $model->newQuery()->orderBy($model->getKeyName())->lazy();
    }

    public function delete(UserProvider $provider, Authenticatable $user): void
    {
        if (! $user instanceof Model) {
            throw new LogicException(sprintf('Deleting a user needs an Eloquent model, and %s is not one: set panneau.auth.user_store to a %s for your users.', $user::class, UserStore::class));
        }
        $user->delete();
    }

    public function name(Authenticatable $user): ?string
    {
        return $this->property($user, 'name');
    }

    public function email(Authenticatable $user): ?string
    {
        return $this->property($user, 'email');
    }

    /**
     * An attribute of the user, or its public method without parameters (entities).
     */
    private function property(Authenticatable $user, string $property): ?string
    {
        $value = data_get($user, $property);
        if (! is_string($value) && method_exists($user, $property)) {
            $method = new ReflectionMethod($user, $property);
            if ($method->isPublic() && ! $method->isStatic() && $method->getNumberOfRequiredParameters() === 0) {
                $value = $method->invoke($user);
            }
        }

        return is_string($value) ? $value : null;
    }
}
