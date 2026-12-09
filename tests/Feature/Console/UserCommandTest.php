<?php

namespace Panneau\Tests\Feature\Console;

use Illuminate\Console\OutputStyle;
use Illuminate\Console\View\Components\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Orchestra\Testbench\Attributes\WithMigration;
use Panneau\Auth\AdminUsers;
use Panneau\Auth\Notifications\ResetPassword;
use Panneau\Console\UserCommand;
use Panneau\Roles\RoleManager;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use TestApp\Models\User;

/**
 * `panneau:user` (decision 0036), on the default guard: list, create, edit, delete and reset.
 */
#[WithMigration]
class UserCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('panneau.auth.mode', 'panneau');
        $app['config']->set('panneau.auth.password_reset', true);
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('viewPanneau', fn ($user): bool => $user->email !== 'eve@example.com');
    }

    protected function tearDown(): void
    {
        PasswordRule::$defaultCallback = null;

        parent::tearDown();
    }

    private function user(string $email, string $password = 'secret'): User
    {
        return User::query()->create([
            'name' => ucfirst(strstr($email, '@', true) ?: $email),
            'email' => $email,
            'password' => Hash::make($password),
        ]);
    }

    private function enableRoles(): void
    {
        $this->app['config']->set('panneau.roles', [
            'enabled' => true,
            'roles' => [
                'admin' => ['label' => 'Admin', 'permissions' => ['*']],
                'editor' => ['label' => 'Editor', 'permissions' => ['posts.*']],
            ],
            'grantable' => ['stats.view'],
            'permissions' => ['stats.view'],
        ]);
        $this->loadMigrationsFrom(__DIR__.'/../../../database/roles');
    }

    public function test_it_lists_the_users(): void
    {
        $this->artisan('panneau:user', ['action' => 'list'])->expectsOutputToContain('No users.')->assertSuccessful();

        $ada = $this->user('ada@example.com');
        $ada->forceFill(['email_verified_at' => now()])->save();
        $this->user('grace@example.com');

        $this->artisan('panneau:user', ['action' => 'list'])
            ->expectsTable(['Id', 'Name', 'Email', 'Verified'], [
                [(string) $ada->getKey(), 'Ada', 'ada@example.com', 'yes'],
                [(string) ($ada->getKey() + 1), 'Grace', 'grace@example.com', 'no'],
            ])
            ->assertSuccessful();
    }

    public function test_it_creates_a_verified_user_with_a_generated_password(): void
    {
        $this->assertSame(0, Artisan::call('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada Lovelace', '--generate' => true, '--no-interaction' => true]));
        $output = Artisan::output();

        $user = User::query()->sole();
        $this->assertSame('Ada Lovelace', $user->name);
        $this->assertSame('ada@example.com', $user->email);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertStringContainsString('The password is shown once', $output);
        preg_match('/^\S{24}$/m', $output, $match);
        $this->assertNotEmpty($match);
        $this->assertTrue(Hash::check($match[0], $user->password));
    }

    public function test_a_generated_password_is_shown_as_it_is(): void
    {
        // `Str::password()` can give `<` and `>`, which the console would read as a style
        $command = $this->app->make(UserCommand::class);
        $command->setLaravel($this->app);
        $buffer = new BufferedOutput;
        $output = new OutputStyle(new ArrayInput([]), $buffer);
        $user = User::query()->create(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'secret']);

        (function () use ($output, $user): void {
            $this->output = $output;
            $this->components = $this->laravel->make(Factory::class, ['output' => $output]);
            $this->details($this->laravel->make(AdminUsers::class), $this->laravel->make(RoleManager::class), $user, 'ab<cd>ef</>gh<info>\\x');
        })->call($command);

        $this->assertStringContainsString("\nab<cd>ef</>gh<info>\\x\n", $buffer->fetch());
    }

    public function test_it_asks_for_what_is_missing(): void
    {
        $this->artisan('panneau:user')
            ->expectsChoice('What do you want to do?', 'create', ['list', 'create', 'edit', 'delete', 'reset', 'List the users', 'Create a user', 'Edit a user', 'Delete a user', 'Make a password reset link'])
            ->expectsQuestion('Email', 'ada@example.com')
            ->expectsQuestion('Name', 'Ada')
            ->expectsQuestion('Password', 'a long passphrase')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('a long passphrase', User::query()->sole()->password));
    }

    public function test_without_interaction_it_says_what_is_missing(): void
    {
        $this->artisan('panneau:user', ['--no-interaction' => true])->expectsOutputToContain('Give an action')->assertFailed();
        $this->artisan('panneau:user', ['action' => 'create', '--no-interaction' => true])->expectsOutputToContain('Give the email')->assertFailed();
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--no-interaction' => true])->expectsOutputToContain('--name')->assertFailed();
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--no-interaction' => true])->expectsOutputToContain('--generate')->assertFailed();
        $this->artisan('panneau:user', ['action' => 'rename', '--no-interaction' => true])->expectsOutputToContain('Unknown action "rename"')->assertFailed();

        $this->assertSame(0, User::query()->count());
    }

    public function test_the_creation_is_validated(): void
    {
        $this->user('ada@example.com');
        PasswordRule::defaults(fn () => PasswordRule::min(12));

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--generate' => true])
            ->expectsOutputToContain('The email has already been taken.')
            ->assertFailed();
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'grace@example.com', '--name' => 'Grace'])
            ->expectsQuestion('Password', 'short')
            ->assertFailed();

        $this->assertSame(1, User::query()->count());
    }

    public function test_the_creation_can_be_replaced(): void
    {
        $this->app->bind('test.create-user', fn () => new class implements CreatesNewUsers
        {
            /** @param  array<string, mixed>  $input */
            public function create(array $input): User
            {
                return User::query()->create(['name' => strtoupper((string) $input['name']), 'email' => $input['email'], 'password' => Hash::make((string) $input['password'])]);
            }
        });
        $this->app['config']->set('panneau.auth.create_user_using', 'test.create-user');

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--generate' => true])->assertSuccessful();

        $this->assertSame('ADA', User::query()->sole()->name);
        $this->assertFalse(User::query()->sole()->hasVerifiedEmail());
    }

    public function test_it_edits_a_user(): void
    {
        $user = $this->user('ada@example.com');

        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'ada@example.com', '--name' => 'Ada Lovelace', '--email' => 'lovelace@example.com', '--no-interaction' => true])->assertSuccessful();
        $this->assertSame(['Ada Lovelace', 'lovelace@example.com'], [$user->fresh()?->name, $user->fresh()?->email]);

        $this->artisan('panneau:user', ['action' => 'edit', 'user' => (string) $user->getKey(), '--password' => true])
            ->expectsQuestion('Password', 'a new passphrase')
            ->assertSuccessful();
        $this->assertTrue(Hash::check('a new passphrase', (string) $user->fresh()?->password));

        $this->artisan('panneau:user', ['action' => 'edit', 'user' => (string) $user->getKey(), '--password' => true, '--no-interaction' => true])
            ->expectsOutputToContain('give --generate without interaction')
            ->assertFailed();
        $this->artisan('panneau:user', ['action' => 'edit', 'user' => (string) $user->getKey(), '--no-interaction' => true])
            ->expectsOutputToContain('Nothing to change')
            ->assertFailed();
        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'nobody@example.com', '--name' => 'Nobody'])
            ->expectsOutputToContain('No user "nobody@example.com".')
            ->assertFailed();
    }

    public function test_a_new_password_logs_out_remembered_browsers(): void
    {
        $user = $this->user('ada@example.com');
        $user->forceFill(['remember_token' => 'remembered'])->save();

        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'ada@example.com', '--password' => true])
            ->expectsQuestion('Password', 'a new passphrase')
            ->assertSuccessful();
        $token = $user->fresh()?->getRememberToken();
        $this->assertNotSame('remembered', $token);
        $this->assertSame(60, strlen((string) $token));

        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'ada@example.com', '--generate' => true, '--no-interaction' => true])->assertSuccessful();
        $this->assertNotSame($token, $user->fresh()?->getRememberToken());
    }

    public function test_editing_asks_for_each_value(): void
    {
        $user = $this->user('ada@example.com');

        $this->artisan('panneau:user', ['action' => 'edit'])
            ->expectsQuestion('User (id or email)', 'ada@example.com')
            ->expectsQuestion('Name', 'Ada Lovelace')
            ->expectsQuestion('Email', 'ada@example.com')
            ->expectsConfirmation('Set a new password?', 'yes')
            ->expectsQuestion('Password', 'a new passphrase')
            ->assertSuccessful();

        $this->assertSame('Ada Lovelace', $user->fresh()?->name);
        $this->assertTrue(Hash::check('a new passphrase', (string) $user->fresh()?->password));
    }

    public function test_it_deletes_a_user_once_confirmed(): void
    {
        $this->user('ada@example.com');

        $this->artisan('panneau:user', ['action' => 'delete', 'user' => 'ada@example.com'])
            ->expectsConfirmation('Delete "ada@example.com"?', 'no')
            ->assertSuccessful();
        $this->artisan('panneau:user', ['action' => 'delete', 'user' => 'ada@example.com', '--no-interaction' => true])
            ->expectsOutputToContain('--force')
            ->assertFailed();
        $this->assertSame(1, User::query()->count());

        $this->artisan('panneau:user', ['action' => 'delete', 'user' => 'ada@example.com'])
            ->expectsConfirmation('Delete "ada@example.com"?', 'yes')
            ->assertSuccessful();
        $this->assertSame(0, User::query()->count());

        $this->user('grace@example.com');
        $this->artisan('panneau:user', ['action' => 'delete', 'user' => 'grace@example.com', '--force' => true, '--no-interaction' => true])->assertSuccessful();
        $this->assertSame(0, User::query()->count());
    }

    public function test_roles_and_grants_are_checked_before_anything_is_saved(): void
    {
        $this->enableRoles();
        $roles = $this->app->make(RoleManager::class);

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--role' => ['owner'], '--generate' => true])
            ->expectsOutputToContain('Unknown roles or permissions: owner.')
            ->assertFailed();
        $this->assertSame(0, User::query()->count());

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--role' => ['admin', 'editor'], '--grant' => ['stats.view'], '--generate' => true])->assertSuccessful();
        $user = User::query()->sole();
        $this->assertSame(['admin', 'editor'], $roles->rolesOf($user));
        $this->assertSame(['stats.view'], $roles->grantsOf($user));

        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'ada@example.com', '--role' => ['editor']])->assertSuccessful();
        $user = User::query()->sole();
        $this->assertSame(['editor'], $roles->rolesOf($user));
        $this->assertSame(['stats.view'], $roles->grantsOf($user));

        $this->artisan('panneau:user', ['action' => 'list'])
            ->expectsTable(['Id', 'Name', 'Email', 'Verified', 'Roles', 'Grants'], [[(string) $user->getKey(), 'Ada', 'ada@example.com', 'yes', 'editor', 'stats.view']])
            ->assertSuccessful();

        // Deleting the user deletes their roles
        $this->artisan('panneau:user', ['action' => 'delete', 'user' => 'ada@example.com', '--force' => true])->assertSuccessful();
        $this->assertSame(0, $this->app['db']->table('panneau_role_user')->count());
        $this->assertSame(0, $this->app['db']->table('panneau_permission_user')->count());
    }

    public function test_roles_need_the_roles_module(): void
    {
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--role' => ['admin'], '--generate' => true])
            ->expectsOutputToContain('panneau.roles.enabled')
            ->assertFailed();
        $this->assertSame(0, User::query()->count());
    }

    public function test_reset_prints_a_link_to_the_page_of_the_app(): void
    {
        Panneau::routes();
        $this->app['router']->getRoutes()->refreshNameLookups();
        $user = $this->user('ada@example.com');

        $this->assertSame(0, Artisan::call('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com', '--no-interaction' => true]));

        $this->assertSame(1, preg_match('~^http://localhost/panneau/auth/reset-password\?token=(\w+)&email=ada%40example\.com$~m', Artisan::output(), $match));
        $this->assertTrue(Password::broker()->tokenExists($user, $match[1]));
        // The link resets the password, as the email's does
        $this->postJson('/panneau/api/auth/password/reset', ['token' => $match[1], 'email' => 'ada@example.com', 'password' => 'a new passphrase'])->assertNoContent();
        $this->assertTrue(Hash::check('a new passphrase', (string) $user->fresh()?->password));
    }

    public function test_reset_sends_panneaus_email(): void
    {
        Notification::fake();
        $user = $this->user('ada@example.com');

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com', '--send' => true])
            ->expectsOutputToContain('Sent a password reset link to "ada@example.com".')
            ->assertSuccessful();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $this->assertStringStartsWith('http://localhost/panneau/auth/reset-password?token=', $notification->url);
            $this->assertTrue(Password::broker()->tokenExists($user, $notification->token));

            return true;
        });
    }

    public function test_reset_refuses_users_the_gate_refuses(): void
    {
        Notification::fake();
        $this->user('eve@example.com');

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'eve@example.com', '--send' => true])
            ->expectsOutputToContain('The viewPanneau gate refuses "eve@example.com"')
            ->assertFailed();
        Notification::assertNothingSent();
    }

    public function test_reset_needs_the_password_reset(): void
    {
        $this->user('ada@example.com');
        $this->app['config']->set('panneau.auth.password_reset', false);

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com'])
            ->expectsOutputToContain('panneau.auth.password_reset')
            ->assertFailed();
    }

    public function test_in_the_external_mode_reset_points_to_edit(): void
    {
        $user = $this->user('ada@example.com');
        $this->app['config']->set('panneau.auth.mode', 'external');

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com'])
            ->expectsOutputToContain('panneau:user edit ada@example.com --password')
            ->assertFailed();

        // The other actions work
        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'ada@example.com', '--generate' => true])->assertSuccessful();
        $this->assertFalse(Hash::check('secret', (string) $user->fresh()?->password));
    }
}
