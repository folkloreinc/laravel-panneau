<?php

namespace Panneau\Tests\Concerns;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use TestApp\MemoryUsers\Actions\CreateMemoryUser;
use TestApp\MemoryUsers\Actions\ResetMemoryUserPassword;
use TestApp\MemoryUsers\Actions\UpdateMemoryUserPassword;
use TestApp\MemoryUsers\Actions\UpdateMemoryUserProfile;
use TestApp\MemoryUsers\MemoryUser;
use TestApp\MemoryUsers\MemoryUserDirectory;
use TestApp\MemoryUsers\MemoryUserProvider;
use TestApp\MemoryUsers\MemoryUserStore;

/**
 * The admin's users aren't Eloquent models (#422): the guard `memory`, with the default
 * `panneau` mode's broker, on the user provider of `MemoryUserDirectory`, whose users are plain
 * objects, with the site's own Fortify actions and `UserStore`.
 */
trait UsesMemoryUsers
{
    protected function useMemoryUsers(Application $app): void
    {
        $app->singleton(MemoryUserDirectory::class);
        $app['auth']->provider('memory', fn (Application $app): MemoryUserProvider => $app->make(MemoryUserProvider::class));
        $config = $app['config'];
        $config->set('auth.providers.memory', ['driver' => 'memory']);
        $config->set('auth.guards.memory', ['driver' => 'session', 'provider' => 'memory']);
        $config->set('auth.passwords.memory', ['provider' => 'memory', 'table' => 'password_reset_tokens', 'expire' => 60, 'throttle' => 0]);
        $config->set('panneau.auth.mode', 'panneau');
        $config->set('panneau.auth.guard', 'memory');
        $config->set('panneau.auth.passwords', 'memory');
        $config->set('panneau.auth.create_user_using', CreateMemoryUser::class);
        $config->set('panneau.auth.reset_password_using', ResetMemoryUserPassword::class);
        $config->set('panneau.auth.update_profile_using', UpdateMemoryUserProfile::class);
        $config->set('panneau.auth.update_password_using', UpdateMemoryUserPassword::class);
        $config->set('panneau.auth.user_store', MemoryUserStore::class);
    }

    protected function memoryUsers(): MemoryUserDirectory
    {
        return $this->app->make(MemoryUserDirectory::class);
    }

    protected function allowMemoryUsers(): void
    {
        Gate::define('viewPanneau', fn ($user): bool => $user instanceof MemoryUser && $user->email !== 'refused@example.com');
    }
}
