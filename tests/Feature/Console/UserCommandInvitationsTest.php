<?php

namespace Panneau\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Orchestra\Testbench\Attributes\WithMigration;
use Panneau\Auth\Invitations;
use Panneau\Auth\Notifications\Invitation;
use Panneau\Auth\Notifications\ResetPassword;
use Panneau\Roles\RoleManager;
use Panneau\Tests\TestCase;
use TestApp\Models\User;

/**
 * `panneau:user create --invite` and `reset --send` on a user that hasn't accepted (decision
 * 0038).
 */
#[WithMigration]
class UserCommandInvitationsTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('panneau.auth.mode', 'panneau');
        $app['config']->set('panneau.auth.password_reset', true);
        $app['config']->set('panneau.auth.invitations', true);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('panneau.roles', [
            'enabled' => true,
            'roles' => ['admin' => ['label' => 'Admin', 'permissions' => ['*']]],
            'grantable' => [],
            'permissions' => [],
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('viewPanneau', fn ($user): bool => $this->app->make(RoleManager::class)->rolesOf($user) !== []);
    }

    public function test_create_invites(): void
    {
        Notification::fake();

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--role' => ['admin'], '--invite' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Sent an invitation to "ada@example.com"')
            ->doesntExpectOutputToContain('refuses')
            ->assertSuccessful();

        $user = User::query()->where('email', 'ada@example.com')->firstOrFail();
        $this->assertSame('Ada', $user->name);
        $this->assertFalse($user->hasVerifiedEmail());
        $this->assertSame(['admin'], $this->app->make(RoleManager::class)->rolesOf($user));
        Notification::assertSentTo($user, Invitation::class, fn (Invitation $notification): bool => str_starts_with($notification->url, 'http://localhost/panneau/auth/invitation?token=')
            && $notification->inviter === null);
    }

    public function test_create_warns_when_the_gate_refuses_the_invited_user(): void
    {
        Notification::fake();

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--invite' => true, '--no-interaction' => true])
            ->expectsOutputToContain('The viewPanneau gate refuses "ada@example.com"')
            ->assertSuccessful();

        Notification::assertSentTo(User::query()->where('email', 'ada@example.com')->firstOrFail(), Invitation::class);
    }

    public function test_create_invite_needs_invitations(): void
    {
        $this->app['config']->set('panneau.auth.invitations', false);

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--invite' => true, '--no-interaction' => true])
            ->expectsOutputToContain('panneau.auth.invitations')
            ->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_create_invite_refuses_a_password(): void
    {
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--invite' => true, '--generate' => true, '--no-interaction' => true])
            ->expectsOutputToContain('--invite and --generate')
            ->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_create_invite_refuses_a_user_that_accepted(): void
    {
        Notification::fake();
        $user = User::query()->create(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => Hash::make('secret')]);
        $user->markEmailAsVerified();

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--invite' => true, '--no-interaction' => true])
            ->expectsOutputToContain('send them a password reset link')
            ->assertFailed();

        Notification::assertNothingSent();
    }

    public function test_reset_send_invites_again_a_user_that_has_not_accepted(): void
    {
        Notification::fake();
        $user = $this->app->make(Invitations::class)->invite('ada@example.com', 'Ada', roles: ['admin']);

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com', '--send' => true])
            ->expectsOutputToContain('Sent a new invitation to "ada@example.com".')
            ->assertSuccessful();

        Notification::assertSentToTimes($user, Invitation::class, 2);
        Notification::assertNotSentTo($user, ResetPassword::class);
    }

    public function test_reset_send_resets_a_user_that_accepted(): void
    {
        Notification::fake();
        $user = User::query()->create(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => Hash::make('secret')]);
        $user->markEmailAsVerified();
        $this->app->make(RoleManager::class)->assign($user, ['admin']);

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com', '--send' => true])
            ->expectsOutputToContain('Sent a password reset link to "ada@example.com".')
            ->assertSuccessful();

        Notification::assertSentTo($user, ResetPassword::class);
        Notification::assertNotSentTo($user, Invitation::class);
    }

    public function test_reset_send_invites_again_without_the_password_reset(): void
    {
        $this->app['config']->set('panneau.auth.password_reset', false);
        Notification::fake();
        $user = $this->app->make(Invitations::class)->invite('ada@example.com', 'Ada', roles: ['admin']);

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com', '--send' => true])
            ->expectsOutputToContain('Sent a new invitation')
            ->assertSuccessful();

        Notification::assertSentToTimes($user, Invitation::class, 2);
    }
}
