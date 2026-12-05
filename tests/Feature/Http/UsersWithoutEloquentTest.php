<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\Attributes\WithMigration;
use Panneau\Auth\Invitations;
use Panneau\Auth\Notifications\Invitation;
use Panneau\Auth\Notifications\ResetPassword;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\Concerns\UsesMemoryUsers;
use Panneau\Tests\Concerns\ValidatesProtocol;
use Panneau\Tests\TestCase;
use TestApp\MemoryUsers\MemoryUser;
use TestApp\MemoryUsers\MemoryUserPolicy;
use TestApp\MemoryUsers\MemoryUsersResource;

/**
 * The users of the admin when they aren't Eloquent models (#422): the reset of the app, the
 * account page, the invitations and the actions of the resource of users get the site's own
 * users, through its Fortify actions and its `UserStore`.
 */
#[WithMigration]
class UsersWithoutEloquentTest extends TestCase
{
    use RefreshDatabase;
    use UsesMemoryUsers;
    use ValidatesProtocol;

    private MemoryUser $admin;

    protected function defineEnvironment($app): void
    {
        $this->useMemoryUsers($app);
        $app['config']->set('panneau.locales', ['en']);
        $app['config']->set('panneau.auth.password_reset', true);
        $app['config']->set('panneau.auth.invitations', true);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->allowMemoryUsers();
        Gate::define('invitePanneauUsers', fn ($user): bool => $user instanceof MemoryUser && $user->email === 'admin@example.com');
        Gate::policy(MemoryUser::class, MemoryUserPolicy::class);
        Panneau::resources([MemoryUsersResource::class]);
        Panneau::routes();
        $this->app['router']->getRoutes()->refreshNameLookups();

        $this->admin = $this->memoryUsers()->add('Admin', 'admin@example.com', Hash::make('secret'));
        Notification::fake();
    }

    /**
     * Invites someone, and gives the token and the email of the link.
     *
     * @return array{MemoryUser, array{token: string, email: string}}
     */
    private function invite(string $email): array
    {
        $user = $this->app->make(Invitations::class)->invite($email, 'Ada');
        $this->assertInstanceOf(MemoryUser::class, $user);
        $url = null;
        Notification::assertSentTo($user, Invitation::class, function (Invitation $notification) use (&$url): bool {
            $url = $notification->url;

            return true;
        });
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);
        $this->assertIsString($query['token'] ?? null);
        $this->assertIsString($query['email'] ?? null);

        return [$user, ['token' => $query['token'], 'email' => $query['email']]];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function runAction(string $action, array $payload): TestResponse
    {
        return $this->postJson(self::API.'/resources/users/actions/'.$action, $payload);
    }

    public function test_the_reset_of_the_app_sets_the_password_with_the_sites_action(): void
    {
        $user = $this->memoryUsers()->add('Ada', 'ada@example.com', Hash::make('secret'));
        $this->memoryUsers()->update($user->id, ['remember_token' => 'remembered']);
        $token = Password::broker('memory')->createToken($user);

        $this->postJson(self::API.'/auth/password/reset', ['token' => $token, 'email' => 'ada@example.com', 'password' => 'a new password'])
            ->assertNoContent();

        $user = $this->memoryUsers()->find($user->id);
        $this->assertTrue(Hash::check('a new password', (string) $user?->getAuthPassword()));
        // Renewed through the provider: remembered browsers are logged out
        $this->assertNotSame('remembered', $user?->getRememberToken());
        $this->assertGuest('memory');
        $this->postJson(self::API.'/auth/login', ['email' => 'ada@example.com', 'password' => 'a new password'])->assertOk();
    }

    public function test_the_account_page_saves_with_the_sites_actions(): void
    {
        $this->actingAs($this->admin, 'memory');

        $this->getJson(self::API.'/account')->assertOk()
            ->assertJsonPath('data.name', 'Admin')
            ->assertJsonPath('data.email', 'admin@example.com');

        // The user as saved, read again from the provider
        $this->patchJson(self::API.'/account', ['name' => 'The Admin', 'email' => 'admin@example.com'])->assertOk()
            ->assertJsonPath('data.name', 'The Admin');
        $this->assertSame('The Admin', $this->memoryUsers()->find($this->admin->id)?->name);

        $this->putJson(self::API.'/account/password', ['currentPassword' => 'wrong', 'password' => 'a new password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['currentPassword']);
        $this->putJson(self::API.'/account/password', ['currentPassword' => 'secret', 'password' => 'a new password'])->assertNoContent();
        $this->assertTrue(Hash::check('a new password', (string) $this->memoryUsers()->find($this->admin->id)?->getAuthPassword()));
    }

    public function test_an_invitation_is_accepted(): void
    {
        [$user, $link] = $this->invite('ada@example.com');
        // The site's action created it verified: the invitation unmarked it
        $this->assertFalse($this->memoryUsers()->find($user->id)?->hasVerifiedEmail());

        $this->postJson(self::API.'/auth/invitation', [...$link, 'password' => 'a new password'])->assertNoContent();

        $user = $this->memoryUsers()->find($user->id);
        $this->assertInstanceOf(MemoryUser::class, $user);
        $this->assertTrue(Hash::check('a new password', $user->getAuthPassword()));
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertAuthenticatedAs($user, 'memory');

        // Once
        $this->postJson(self::API.'/auth/invitation', [...$link, 'password' => 'another password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
    }

    public function test_the_actions_of_the_resource_of_users(): void
    {
        $this->actingAs($this->admin, 'memory');

        $this->runAction('invite', ['values' => ['name' => 'Ada', 'email' => 'ada@example.com']])
            ->assertOk()
            ->assertJsonPath('message', 'Sent an invitation to ada@example.com.');
        $ada = $this->memoryUsers()->findByEmail('ada@example.com');
        $this->assertInstanceOf(MemoryUser::class, $ada);
        $this->assertSame('Ada', $ada->name);
        $this->assertFalse($ada->hasVerifiedEmail());
        Notification::assertSentTo($ada, Invitation::class, fn (Invitation $notification): bool => $notification->inviter === 'Admin');

        $this->getJson(self::API.'/resources/users/'.$ada->id)->assertOk()
            ->assertJsonPath('data.abilities.resend-invitation', true)
            ->assertJsonPath('data.abilities.send-password-reset-link', false);
        $this->runAction('resend-invitation', ['selection' => ['ids' => [$ada->id]]])
            ->assertOk()
            ->assertJsonPath('message', 'Sent a new invitation to ada@example.com.');
        Notification::assertSentToTimes($ada, Invitation::class, 2);

        $grace = $this->memoryUsers()->add('Grace', 'grace@example.com', Hash::make('secret'));
        $this->runAction('send-password-reset-link', ['selection' => ['ids' => [$grace->id]]])
            ->assertOk()
            ->assertJsonPath('message', 'Sent a password reset link to grace@example.com.');
        Notification::assertSentTo($grace, ResetPassword::class);
    }
}
