<?php

namespace Panneau\Tests\Feature\Console;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as FoundationUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Orchestra\Testbench\Attributes\WithMigration;
use Panneau\Auth\Notifications\ResetPassword;
use Panneau\Tests\TestCase;
use TestApp\Models\User;

/**
 * `panneau:user` (#409), on the users of the default guard. `UserCommandWithSeparateGuardTest`
 * runs the same tests on a separate guard with its own model.
 */
#[WithMigration]
class UserCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('viewPanneau', fn ($user): bool => $user->email !== 'eve@example.com');
    }

    /**
     * The model of the users of the admin.
     *
     * @return class-string<FoundationUser>
     */
    protected function model(): string
    {
        return User::class;
    }

    /**
     * The password broker of the users of the admin.
     */
    protected function broker(): ?string
    {
        return null;
    }

    private function user(string $email, string $name = 'Ada'): FoundationUser
    {
        $model = $this->model();
        $user = new $model;
        $user->forceFill(['name' => $name, 'email' => $email, 'password' => Hash::make('an old password')])->save();

        return $user;
    }

    private function find(string $email): ?FoundationUser
    {
        return $this->model()::query()->where('email', $email)->first();
    }

    private function usePasswordReset(): void
    {
        $this->app['config']->set('panneau.auth.mode', 'panneau');
        $this->app['config']->set('panneau.auth.password_reset', true);
    }

    public function test_the_users_are_listed(): void
    {
        $this->artisan('panneau:user', ['action' => 'list'])->expectsOutputToContain('No users.')->assertSuccessful();

        $this->user('ada@example.com');
        $this->user('grace@example.com', 'Grace');

        $this->artisan('panneau:user', ['action' => 'list'])
            ->expectsOutputToContain('ada@example.com')
            ->expectsOutputToContain('Grace')
            ->assertSuccessful();
    }

    public function test_a_user_is_created_without_interaction(): void
    {
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--generate' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Created the user ada@example.com.')
            ->expectsOutputToContain('The password is shown once')
            ->assertSuccessful();

        $user = $this->find('ada@example.com');
        $this->assertNotNull($user);
        $this->assertSame('Ada', $user->getAttribute('name'));
        $this->assertTrue(Hash::isHashed((string) $user->getAttribute('password')));
        if ($user instanceof User) {
            $this->assertTrue($user->hasVerifiedEmail());
        }
    }

    public function test_a_user_is_created_with_a_typed_password(): void
    {
        $this->artisan('panneau:user', ['action' => 'create'])
            ->expectsQuestion('Email', 'ada@example.com')
            ->expectsQuestion('Name', 'Ada')
            ->expectsQuestion('Password', 'a long password')
            ->doesntExpectOutputToContain('a long password')
            ->assertSuccessful();

        $this->assertTrue(Hash::check('a long password', (string) $this->find('ada@example.com')?->getAttribute('password')));
    }

    public function test_a_user_is_not_created_without_a_password_or_with_an_email_taken(): void
    {
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--no-interaction' => true])
            ->expectsOutputToContain('Give --generate')
            ->assertFailed();
        $this->assertNull($this->find('ada@example.com'));

        $this->user('grace@example.com', 'Grace');
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'grace@example.com', '--name' => 'Grace', '--generate' => true, '--no-interaction' => true])
            ->expectsOutputToContain('The email has already been taken.')
            ->assertFailed();
        // Passwords follow Password::defaults()
        $this->artisan('panneau:user', ['action' => 'create'])
            ->expectsQuestion('Email', 'ada@example.com')
            ->expectsQuestion('Name', 'Ada')
            ->expectsQuestion('Password', 'short')
            ->assertFailed();
        $this->assertNull($this->find('ada@example.com'));
    }

    public function test_roles_need_the_roles_module(): void
    {
        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--role' => ['admin'], '--generate' => true, '--no-interaction' => true])
            ->expectsOutputToContain('panneau.roles.enabled')
            ->assertFailed();
        $this->assertNull($this->find('ada@example.com'));
    }

    public function test_a_site_creates_its_users_with_its_own_action(): void
    {
        $this->app->instance('test.create_user', new class($this->model()) implements CreatesNewUsers
        {
            /**
             * @param  class-string<FoundationUser>  $model
             */
            public function __construct(private readonly string $model) {}

            /**
             * @param  array<string, mixed>  $input
             */
            public function create(array $input): Model
            {
                $user = new $this->model;
                $user->forceFill(['name' => strtoupper((string) $input['name']), 'email' => $input['email'], 'password' => Hash::make((string) $input['password_confirmation'])])->save();

                return $user;
            }
        });
        $this->app['config']->set('panneau.auth.create_user_using', 'test.create_user');

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'ada@example.com', '--name' => 'Ada', '--generate' => true, '--no-interaction' => true])->assertSuccessful();

        $this->assertSame('ADA', $this->find('ada@example.com')?->getAttribute('name'));
    }

    public function test_a_user_is_edited_without_interaction(): void
    {
        $user = $this->user('ada@example.com');

        $this->artisan('panneau:user', ['action' => 'edit', 'user' => (string) $user->getKey(), '--name' => 'Ada Lovelace', '--email' => 'lovelace@example.com', '--generate' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Saved the user lovelace@example.com.')
            ->assertSuccessful();

        $user = $user->fresh();
        $this->assertSame('Ada Lovelace', $user?->getAttribute('name'));
        $this->assertSame('lovelace@example.com', $user?->getAttribute('email'));
        $this->assertFalse(Hash::check('an old password', (string) $user?->getAttribute('password')));
    }

    public function test_a_password_is_typed_and_logs_out_remembered_browsers(): void
    {
        $user = $this->user('ada@example.com');
        $user->forceFill(['remember_token' => 'remembered'])->save();

        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'ada@example.com', '--password' => true])
            ->expectsQuestion('Password', 'a new password')
            ->assertSuccessful();

        $user = $user->fresh();
        $this->assertTrue(Hash::check('a new password', (string) $user?->getAttribute('password')));
        $this->assertNotSame('remembered', $user?->getRememberToken());
        $this->assertSame('Ada', $user?->getAttribute('name'));

        // Without interaction, --password can't ask
        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'ada@example.com', '--password' => true, '--no-interaction' => true])
            ->expectsOutputToContain('--password asks for the password')
            ->assertFailed();
    }

    public function test_a_user_is_edited_interactively(): void
    {
        $this->user('ada@example.com');

        $this->artisan('panneau:user', ['action' => 'edit'])
            ->expectsQuestion('Which user? (an id or an email)', 'ada@example.com')
            ->expectsQuestion('Name', 'Ada Lovelace')
            ->expectsQuestion('Email', 'ada@example.com')
            ->expectsConfirmation('Change the password?', 'no')
            ->assertSuccessful();

        $this->assertSame('Ada Lovelace', $this->find('ada@example.com')?->getAttribute('name'));
    }

    public function test_an_unknown_user_is_reported(): void
    {
        $this->artisan('panneau:user', ['action' => 'edit', 'user' => 'nobody@example.com', '--name' => 'Nobody', '--no-interaction' => true])
            ->expectsOutputToContain('No user "nobody@example.com".')
            ->assertFailed();
        $this->artisan('panneau:user', ['action' => 'delete', 'user' => '42', '--force' => true])->assertFailed();
    }

    public function test_a_user_is_deleted_once_confirmed(): void
    {
        $this->user('ada@example.com');

        // Without interaction, nothing is deleted without --force
        $this->artisan('panneau:user', ['action' => 'delete', 'user' => 'ada@example.com', '--no-interaction' => true])->assertFailed();
        $this->artisan('panneau:user', ['action' => 'delete', 'user' => 'ada@example.com'])
            ->expectsConfirmation('Delete the user ada@example.com?', 'no')
            ->assertFailed();
        $this->assertNotNull($this->find('ada@example.com'));

        $this->artisan('panneau:user', ['action' => 'delete', 'user' => 'ada@example.com'])
            ->expectsConfirmation('Delete the user ada@example.com?', 'yes')
            ->assertSuccessful();
        $this->assertNull($this->find('ada@example.com'));

        $this->user('grace@example.com', 'Grace');
        $this->artisan('panneau:user', ['action' => 'delete', 'user' => 'grace@example.com', '--force' => true, '--no-interaction' => true])->assertSuccessful();
        $this->assertNull($this->find('grace@example.com'));
    }

    public function test_the_reset_needs_the_password_reset_of_the_panneau_mode(): void
    {
        $this->user('ada@example.com');

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com'])
            ->expectsOutputToContain('panneau:user edit {user} --password')
            ->assertFailed();

        $this->app['config']->set('panneau.auth.mode', 'panneau');
        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com'])
            ->expectsOutputToContain('panneau.auth.password_reset')
            ->assertFailed();
    }

    public function test_the_reset_prints_a_link_to_the_page_of_the_app(): void
    {
        $this->usePasswordReset();
        $user = $this->user('ada@example.com');
        Notification::fake();

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com'])
            ->expectsOutputToContain('http://localhost/panneau/auth/reset-password?token=')
            ->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->getAttribute('email')]);
    }

    public function test_the_reset_sends_panneau_s_email(): void
    {
        $this->usePasswordReset();
        $user = $this->user('ada@example.com');
        Notification::fake();

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com', '--send' => true])
            ->expectsOutputToContain('Sent a password reset link to ada@example.com.')
            ->assertSuccessful();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification) use ($user): bool {
            $this->assertStringStartsWith('http://localhost/panneau/auth/reset-password?token=', $notification->url);
            $this->assertTrue($this->app['auth.password']->broker($this->broker())->tokenExists($user, $notification->token));

            return true;
        });
    }

    public function test_the_reset_refuses_a_user_the_gate_refuses(): void
    {
        $this->usePasswordReset();
        $this->user('eve@example.com', 'Eve');
        Notification::fake();

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'eve@example.com', '--send' => true])
            ->expectsOutputToContain('The viewPanneau gate refuses eve@example.com')
            ->assertFailed();

        Notification::assertNothingSent();
    }

    public function test_without_an_action_a_menu_asks(): void
    {
        $this->user('ada@example.com');

        $this->artisan('panneau:user')
            ->expectsQuestion('What do you want to do?', 'list')
            ->expectsOutputToContain('ada@example.com')
            ->assertSuccessful();
        $this->artisan('panneau:user', ['--no-interaction' => true])->assertFailed();
        $this->artisan('panneau:user', ['action' => 'promote'])->expectsOutputToContain('Unknown action "promote"')->assertFailed();
    }
}
