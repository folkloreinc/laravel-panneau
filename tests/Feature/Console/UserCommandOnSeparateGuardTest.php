<?php

namespace Panneau\Tests\Feature\Console;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\Attributes\WithMigration;
use Panneau\Auth\Notifications\ResetPassword;
use Panneau\Tests\TestCase;
use TestApp\Models\Admin;
use TestApp\Models\User;

/**
 * `panneau:user` on a separate guard, `admins`, with its own model and table: the site's users
 * are left alone.
 */
#[WithMigration]
class UserCommandOnSeparateGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('auth.providers.admins', ['driver' => 'eloquent', 'model' => Admin::class]);
        $app['config']->set('auth.guards.admins', ['driver' => 'session', 'provider' => 'admins']);
        $app['config']->set('auth.passwords.admins', ['provider' => 'admins', 'table' => 'password_reset_tokens', 'expire' => 60, 'throttle' => 0]);
        $app['config']->set('panneau.auth.mode', 'panneau');
        $app['config']->set('panneau.auth.guard', 'admins');
        $app['config']->set('panneau.auth.passwords', 'admins');
        $app['config']->set('panneau.auth.password_reset', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('admins', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
        Gate::define('viewPanneau', fn ($user): bool => $user instanceof Admin);
        // A user of the site with the same email
        User::query()->create(['name' => 'Ada of the site', 'email' => 'ada@example.com', 'password' => Hash::make('site')]);
    }

    public function test_it_creates_lists_edits_and_deletes_admins(): void
    {
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--generate' => true, '--no-interaction' => true])->assertSuccessful();
        $admin = Admin::query()->sole();
        $this->assertSame('Ada', $admin->name);

        $this->artisan('panneau:user', ['action' => 'list'])
            ->expectsTable(['Id', 'Name', 'Email'], [[(string) $admin->getKey(), 'Ada', 'ada@example.com']])
            ->assertSuccessful();

        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'ada@example.com', '--name' => 'Ada Lovelace', '--password' => true])
            ->expectsQuestion('Password', 'a new passphrase')
            ->assertSuccessful();
        $this->assertSame('Ada Lovelace', $admin->fresh()?->name);
        $this->assertTrue(Hash::check('a new passphrase', (string) $admin->fresh()?->password));

        $this->artisan('panneau:user', ['action' => 'delete', 'user' => (string) $admin->getKey(), '--force' => true])->assertSuccessful();
        $this->assertSame(0, Admin::query()->count());

        // The site's user is left alone
        $user = User::query()->sole();
        $this->assertSame('Ada of the site', $user->name);
        $this->assertTrue(Hash::check('site', $user->password));
    }

    public function test_reset_uses_the_broker_of_the_admins(): void
    {
        Notification::fake();
        $admin = Admin::query()->create(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => Hash::make('secret')]);

        $this->assertSame(0, Artisan::call('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com']));
        $this->assertSame(1, preg_match('~/panneau/auth/reset-password\?token=(\w+)&~', Artisan::output(), $match));
        $this->assertTrue(Password::broker('admins')->tokenExists($admin, $match[1]));

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com', '--send' => true])->assertSuccessful();
        Notification::assertSentTo($admin, ResetPassword::class);
        Notification::assertNotSentTo(User::query()->sole(), ResetPassword::class);
    }
}
