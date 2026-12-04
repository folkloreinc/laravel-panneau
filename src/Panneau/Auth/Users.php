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
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use LogicException;
use Panneau\Panels\Panels;

/**
 * The users of the admin: those of the user provider of the guard of `panneau.auth.guard`, so a
 * separate guard with its own model works. Finds them by id or email, and creates, updates and
 * deletes them through the actions a site can replace: `panneau.auth.create_user_using`,
 * `update_profile_using` and `reset_password_using`. Listing and deleting need an Eloquent
 * provider. `panneau:user` uses it, as will the invitations and the resource of users.
 *
 * @internal
 */
final class Users
{
    public function __construct(
        private readonly AuthManager $auth,
        private readonly Config $config,
        private readonly Panels $panels,
        private readonly Container $container,
    ) {}

    /**
     * The user provider of the guard of `panneau.auth.guard`: the default provider for a guard
     * without one.
     */
    public function provider(): UserProvider
    {
        $guard = $this->panels->config('auth.guard');
        $guard = is_string($guard) ? $guard : $this->config->get('auth.defaults.guard');
        $name = is_string($guard) ? $this->config->get("auth.guards.{$guard}.provider") : null;
        $provider = $this->auth->createUserProvider(is_string($name) ? $name : null);
        if ($provider === null) {
            throw new LogicException(sprintf('The guard "%s" of panneau.auth.guard has no user provider.', is_string($guard) ? $guard : ''));
        }

        return $provider;
    }

    /**
     * A user by id, or by email when it has an `@`.
     */
    public function find(string $user): ?Authenticatable
    {
        $provider = $this->provider();

        return str_contains($user, '@')
            ? $provider->retrieveByCredentials(['email' => $user])
            : $provider->retrieveById($user);
    }

    /**
     * A query of the users, by id.
     *
     * @return Builder<Model>
     */
    public function query(): Builder
    {
        return $this->model()->newQuery()->orderBy($this->model()->getKeyName());
    }

    /**
     * A new instance of the model of an Eloquent provider.
     */
    public function model(): Model
    {
        $provider = $this->provider();
        if (! $provider instanceof EloquentUserProvider) {
            throw new LogicException('Listing and deleting the users of the admin needs an Eloquent user provider on the guard of panneau.auth.guard.');
        }

        return $provider->createModel();
    }

    /**
     * Creates a user with a `name`, an `email` and a `password`, through the action of
     * `panneau.auth.create_user_using`, which validates them.
     *
     * @param  array{name: string, email: string, password: string}  $input
     *
     * @throws ValidationException
     */
    public function create(array $input): Authenticatable
    {
        $action = $this->action('create_user_using', CreateUser::class, CreatesNewUsers::class);

        // The password is typed once, or generated: the rules of Fortify's actions ask for a confirmation
        return $action->create([...$input, 'password_confirmation' => $input['password']]);
    }

    /**
     * Saves the name and the email of a user, through the action of
     * `panneau.auth.update_profile_using`, which validates them.
     *
     * @param  array{name: string, email: string}  $input
     *
     * @throws ValidationException
     */
    public function update(Authenticatable $user, array $input): void
    {
        $action = $this->action('update_profile_using', UpdateUserProfileInformation::class, UpdatesUserProfileInformation::class);
        if ($action instanceof UpdateUserProfileInformation) {
            $action->update($user, $input);
        } else {
            $action->update($this->fortifyUser($user), $input);
        }
    }

    /**
     * Sets the password of a user, through the action of `panneau.auth.reset_password_using`,
     * which validates it, and logs out the browsers that it remembers.
     *
     * @throws ValidationException
     */
    public function setPassword(Authenticatable $user, #[\SensitiveParameter] string $password): void
    {
        $action = $this->action('reset_password_using', ResetUserPassword::class, ResetsUserPasswords::class);
        $input = ['password' => $password, 'password_confirmation' => $password];
        if ($action instanceof ResetUserPassword) {
            $action->reset($user, $input);
        } else {
            $action->reset($this->fortifyUser($user), $input);
        }
        if ($user instanceof Model && $user->getRememberTokenName() !== '') {
            $user->setRememberToken(Str::random(60));
            $user->save();
        }
    }

    /**
     * Deletes a user, which must be an Eloquent model.
     */
    public function delete(Authenticatable $user): void
    {
        if (! $user instanceof Model) {
            throw new LogicException('Deleting the users of the admin needs an Eloquent user provider on the guard of panneau.auth.guard.');
        }
        $user->delete();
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

    private function fortifyUser(Authenticatable $user): User
    {
        if (! $user instanceof User) {
            throw new LogicException(sprintf('Fortify\'s actions update users of %s: use Panneau\'s default, or an action for your users.', User::class));
        }

        return $user;
    }
}
