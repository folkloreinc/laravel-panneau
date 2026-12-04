<?php

namespace Panneau\Auth;

use Illuminate\Auth\AuthManager;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use LogicException;
use Panneau\Panels\Panels;
use Panneau\Roles\RoleManager;
use ReflectionMethod;

/**
 * The users of the admin (decision 0036), read through the user provider of
 * `panneau.auth.guard` (a separate guard with its own model works), and saved by the actions of
 * config: created by `panneau.auth.create_user_using`, renamed by `update_profile_using`, given
 * a new password by `reset_password_using`. `panneau:user` uses it, and so will the invitations
 * and the resource of users.
 *
 * Listing and deleting need an Eloquent user provider: a `UserProvider` can do neither.
 *
 * @internal
 */
final class AdminUsers
{
    public function __construct(
        private readonly AuthManager $auth,
        private readonly Config $config,
        private readonly Panels $panels,
        private readonly Container $container,
        private readonly RoleManager $roles,
    ) {}

    /**
     * The guard of the admin users: `panneau.auth.guard`, or the default guard.
     */
    public function guard(): string
    {
        $guard = $this->panels->config('auth.guard');

        return is_string($guard) && $guard !== '' ? $guard : $this->auth->getDefaultDriver();
    }

    public function provider(): UserProvider
    {
        $name = $this->config->get('auth.guards.'.$this->guard().'.provider');
        $provider = $this->auth->createUserProvider(is_string($name) ? $name : null);
        if ($provider === null) {
            throw new LogicException(sprintf('The guard "%s" has no user provider.', $this->guard()));
        }

        return $provider;
    }

    /**
     * The user of an id, or of an email when it has an "@".
     */
    public function find(string $user): ?Authenticatable
    {
        $provider = $this->provider();

        return str_contains($user, '@')
            ? $provider->retrieveByCredentials(['email' => $user])
            : $provider->retrieveById($user);
    }

    /**
     * The query of the users, ordered by key.
     *
     * @return Builder<Authenticatable&Model>
     */
    public function query(): Builder
    {
        $provider = $this->provider();
        if (! $provider instanceof EloquentUserProvider) {
            throw new LogicException(sprintf('Listing the users needs an Eloquent user provider, and the guard "%s" has another one.', $this->guard()));
        }
        $model = $provider->createModel();

        return $model->newQuery()->orderBy($model->getKeyName());
    }

    /**
     * Creates a user with the action of `panneau.auth.create_user_using` (Fortify's
     * `CreatesNewUsers`), which validates the input: a `name`, an `email` and a `password`.
     *
     * @param  array{name: string, email: string, password: string}  $input
     */
    public function create(array $input): Authenticatable
    {
        $action = $this->action('create_user_using', CreateNewUser::class, CreatesNewUsers::class);
        // The password was given once, or generated: the rules of Fortify's actions ask for a confirmation
        /** @var mixed $user The action of a site returns what it saved */
        $user = $action->create([...$input, 'password_confirmation' => $input['password']]);
        if (! $user instanceof Authenticatable) {
            throw new LogicException('panneau.auth.create_user_using must return the user it creates.');
        }

        return $user;
    }

    /**
     * Saves the name and the email of a user with the action of
     * `panneau.auth.update_profile_using`, as the account page does.
     */
    public function update(Authenticatable $user, string $name, string $email): void
    {
        $action = $this->action('update_profile_using', UpdateUserProfileInformation::class, UpdatesUserProfileInformation::class);
        $input = ['name' => $name, 'email' => $email];
        $action instanceof UpdateUserProfileInformation ? $action->update($user, $input) : $action->update($this->fortifyUser($user), $input);
        if ($user instanceof Model) {
            $user->refresh();
        }
    }

    /**
     * Sets a new password with the action of `panneau.auth.reset_password_using`: it follows the
     * rules of that action, and the current one isn't asked for. The remember token is renewed,
     * so browsers remembered with the old password are logged out. The reset of the app and
     * `panneau:user edit` both set passwords here.
     */
    public function setPassword(Authenticatable $user, #[\SensitiveParameter] string $password): void
    {
        $action = $this->action('reset_password_using', ResetUserPassword::class, ResetsUserPasswords::class);
        $input = ['password' => $password, 'password_confirmation' => $password];
        $action instanceof ResetUserPassword ? $action->reset($user, $input) : $action->reset($this->fortifyUser($user), $input);
        if ($user->getRememberTokenName() !== '' && method_exists($user, 'save')) {
            $user->setRememberToken(Str::random(60));
            $user->save();
        }
    }

    /**
     * Deletes a user, and their roles and grants with the roles module.
     */
    public function delete(Authenticatable $user): void
    {
        if (! $user instanceof Model) {
            throw new LogicException(sprintf('Deleting a user needs an Eloquent model, and %s is not one.', $user::class));
        }
        if ($this->config->get('panneau.roles.enabled') === true) {
            $this->roles->syncRoles($user, []);
            $this->roles->syncGrants($user, []);
        }
        $user->delete();
    }

    /**
     * A password that follows the usual `Password::defaults()`: letters of both cases, numbers
     * and symbols.
     */
    public function generatePassword(): string
    {
        return Str::password(24);
    }

    public function nameOf(Authenticatable $user): ?string
    {
        return $this->property($user, 'name');
    }

    public function emailOf(Authenticatable $user): ?string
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

    private function fortifyUser(Authenticatable $user): User
    {
        if (! $user instanceof User) {
            throw new LogicException(sprintf('Fortify\'s actions save users of %s: use Panneau\'s default, or an action for your users.', User::class));
        }

        return $user;
    }

    /**
     * @template T of object
     *
     * @param  class-string  $default
     * @param  class-string<T>  $contract
     * @return T
     */
    private function action(string $key, string $default, string $contract): object
    {
        $class = $this->panels->config('auth.'.$key, $default);
        $action = $this->container->make(is_string($class) ? $class : $default);
        if (! $action instanceof $contract) {
            throw new LogicException(sprintf('panneau.auth.%s must implement %s.', $key, $contract));
        }

        return $action;
    }
}
