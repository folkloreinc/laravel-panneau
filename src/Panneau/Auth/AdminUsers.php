<?php

namespace Panneau\Auth;

use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Laravel\Fortify\Contracts\ResetsUserPasswords;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use LogicException;
use Panneau\Contracts\Auth\UserStore;
use Panneau\Panels\Panels;
use Panneau\Roles\RoleManager;

/**
 * The users of the admin (decision 0036), read through the user provider of
 * `panneau.auth.guard` (a separate guard with its own model works), and saved by the actions of
 * config: created by `panneau.auth.create_user_using`, renamed by `update_profile_using`, given
 * a new password by `reset_password_using`. Those actions get the user of the provider as it is,
 * whatever its class. What a `UserProvider` can't do (listing, deleting, reading a name and an
 * email) goes through the `UserStore` of `panneau.auth.user_store`
 * (decision 0041). `panneau:user` uses it, and so do the invitations.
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
     * The store of `panneau.auth.user_store`.
     */
    public function store(): UserStore
    {
        $class = $this->panels->config('auth.user_store', EloquentUserStore::class);
        $store = $this->container->make(is_string($class) ? $class : EloquentUserStore::class);
        if (! $store instanceof UserStore) {
            throw new LogicException(sprintf('panneau.auth.user_store must implement %s.', UserStore::class));
        }

        return $store;
    }

    /**
     * Every user, ordered by id.
     *
     * @return iterable<Authenticatable>
     */
    public function all(): iterable
    {
        return $this->store()->all($this->provider());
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
     * `panneau.auth.update_profile_using`, as the account page does, and returns the user as
     * saved.
     */
    public function update(Authenticatable $user, string $name, string $email): Authenticatable
    {
        $this->action('update_profile_using', UpdateUserProfileInformation::class, UpdatesUserProfileInformation::class)
            ->update($user, ['name' => $name, 'email' => $email]);

        return $this->fresh($user);
    }

    /**
     * Sets a new password with the action of `panneau.auth.reset_password_using`: it follows the
     * rules of that action, and the current one isn't asked for. The remember token is renewed
     * through the user provider, so browsers remembered with the old password are logged out.
     * The reset of the app, `panneau:user edit` and the invitations set passwords here.
     */
    public function setPassword(Authenticatable $user, #[\SensitiveParameter] string $password): void
    {
        $this->action('reset_password_using', ResetUserPassword::class, ResetsUserPasswords::class)
            ->reset($user, ['password' => $password, 'password_confirmation' => $password]);
        if ($user->getRememberTokenName() !== '') {
            $this->provider()->updateRememberToken($user, Str::random(60));
        }
    }

    /**
     * The user as saved, after an action saved it: an Eloquent model is refreshed, any other
     * user is retrieved again from the provider, since the action may have saved another object
     * of it (entities of a repository).
     */
    public function fresh(Authenticatable $user): Authenticatable
    {
        if ($user instanceof Model) {
            $user->refresh();

            return $user;
        }

        return $this->provider()->retrieveById($user->getAuthIdentifier()) ?? $user;
    }

    /**
     * Deletes a user, and their roles and grants with the roles module.
     */
    public function delete(Authenticatable $user): void
    {
        $this->store()->delete($this->provider(), $user);
        if ($this->config->get('panneau.roles.enabled') === true) {
            $this->roles->forget($user);
        }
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
        return $this->store()->name($user);
    }

    public function emailOf(Authenticatable $user): ?string
    {
        return $this->store()->email($user);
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
