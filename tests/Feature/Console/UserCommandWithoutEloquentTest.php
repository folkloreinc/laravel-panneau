<?php

namespace Panneau\Tests\Feature\Console;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Orchestra\Testbench\Attributes\WithMigration;
use Panneau\Auth\Notifications\Invitation;
use Panneau\Auth\Notifications\ResetPassword;
use Panneau\Roles\RoleManager;
use Panneau\Tests\Concerns\UsesMemoryUsers;
use Panneau\Tests\TestCase;
use TestApp\MemoryUsers\MemoryUser;

/**
 * `panneau:user` when the users of the admin aren't Eloquent models (#422): the site's own
 * Fortify actions get its own users, and its `UserStore` lists, deletes and unverifies them.
 */
#[WithMigration]
class UserCommandWithoutEloquentTest extends TestCase
{
    use RefreshDatabase;
    use UsesMemoryUsers;

    protected function defineEnvironment($app): void
    {
        $this->useMemoryUsers($app);
        $app['config']->set('panneau.auth.password_reset', true);
        $app['config']->set('panneau.auth.invitations', true);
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

        $this->allowMemoryUsers();
    }

    public function test_it_creates_lists_edits_and_deletes_users(): void
    {
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--role' => ['admin'], '--generate' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Created "ada@example.com" (id 1)')
            ->assertSuccessful();
        $user = $this->memoryUsers()->find('1');
        $this->assertInstanceOf(MemoryUser::class, $user);
        $this->assertSame('Ada', $user->name);
        $this->assertSame(['admin'], $this->app->make(RoleManager::class)->rolesOf($user));
        $this->memoryUsers()->add('Grace', 'grace@example.com', Hash::make('secret'), verified: false);

        $this->artisan('panneau:user', ['action' => 'list'])
            ->expectsTable(['Id', 'Name', 'Email', 'Verified', 'Roles', 'Grants'], [
                ['1', 'Ada', 'ada@example.com', 'yes', 'admin', ''],
                ['2', 'Grace', 'grace@example.com', 'no', '', ''],
            ])
            ->assertSuccessful();

        $this->memoryUsers()->update('1', ['remember_token' => 'remembered']);
        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'ada@example.com', '--name' => 'Ada Lovelace', '--email' => 'lovelace@example.com', '--password' => true])
            ->expectsQuestion('Password', 'a new passphrase')
            // What the action saved, read again from the provider
            ->expectsOutputToContain('Saved "lovelace@example.com"')
            ->assertSuccessful();
        $user = $this->memoryUsers()->find('1');
        $this->assertSame('Ada Lovelace', $user?->name);
        $this->assertSame('lovelace@example.com', $user->email);
        $this->assertTrue(Hash::check('a new passphrase', $user->getAuthPassword()));
        // Renewed through the provider: remembered browsers are logged out
        $this->assertNotSame('remembered', $user->getRememberToken());
        $this->assertNotNull($user->getRememberToken());

        $this->artisan('panneau:user', ['action' => 'edit', 'user' => '1', '--generate' => true])
            ->expectsOutputToContain('The password is shown once')
            ->assertSuccessful();
        $this->assertFalse(Hash::check('a new passphrase', $this->memoryUsers()->find('1')?->getAuthPassword() ?? ''));

        $this->artisan('panneau:user', ['action' => 'delete', 'user' => 'lovelace@example.com', '--force' => true])
            ->expectsOutputToContain('Deleted "lovelace@example.com"')
            ->assertSuccessful();
        $this->assertNull($this->memoryUsers()->find('1'));
        $this->assertSame([], $this->app->make(RoleManager::class)->rolesOf($user));
        $this->assertCount(1, $this->memoryUsers()->all());
    }

    public function test_it_invites_and_sends_links(): void
    {
        Notification::fake();

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--invite' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Sent an invitation to "ada@example.com" (id 1)')
            ->assertSuccessful();
        $user = $this->memoryUsers()->find('1');
        $this->assertInstanceOf(MemoryUser::class, $user);
        // The site's action created it verified: the store unmarked it
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentTo($user, Invitation::class);

        // A user that hasn't accepted gets a new invitation
        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com', '--send' => true])
            ->expectsOutputToContain('Sent a new invitation to "ada@example.com"')
            ->assertSuccessful();
        Notification::assertSentToTimes($user, Invitation::class, 2);

        $grace = $this->memoryUsers()->add('Grace', 'grace@example.com', Hash::make('secret'));
        $this->assertSame(0, Artisan::call('panneau:user', ['action' => 'reset', 'user' => 'grace@example.com']));
        $this->assertSame(1, preg_match('~/panneau/auth/reset-password\?token=(\w+)&~', Artisan::output(), $match));
        $this->assertTrue(Password::broker('memory')->tokenExists($grace, $match[1]));

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'grace@example.com', '--send' => true])
            ->expectsOutputToContain('Sent a password reset link to "grace@example.com"')
            ->assertSuccessful();
        Notification::assertSentTo($grace, ResetPassword::class);
    }
}
