<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Attributes\WithMigration;
use Panneau\Auth\Notifications\Invitation;
use Panneau\Auth\Notifications\ResetPassword;
use Panneau\Roles\RoleManager;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\Concerns\ValidatesProtocol;
use Panneau\Tests\TestCase;
use TestApp\Conformance\Panneau\Resources\UsersResource;
use TestApp\Conformance\Policies\UserPolicy;
use TestApp\Models\User;

/**
 * The resource of users of `panneau:install --users` (decision 0039), as the command writes it,
 * and the actions of the package it lists: "Invite", "Send the invitation again" and "Send a
 * reset link".
 */
#[WithMigration]
class UserActionsTest extends TestCase
{
    use RefreshDatabase;
    use ValidatesProtocol;

    private User $admin;

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../fixture/database/migrations');
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('panneau.locales', ['en']);
        $app['config']->set('panneau.auth.mode', 'panneau');
        $app['config']->set('panneau.auth.password_reset', true);
        $app['config']->set('panneau.auth.invitations', true);
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Gate::define('viewPanneau', fn ($user): bool => $user->email !== 'refused@example.com');
        Gate::define('invitePanneauUsers', fn ($user): bool => $user->email === 'admin@example.com');
        Gate::policy(User::class, UserPolicy::class);
        Panneau::resources([UsersResource::class]);
        Panneau::routes();
        $this->app['router']->getRoutes()->refreshNameLookups();

        $this->admin = $this->createUser('admin@example.com', 'Admin');
        $this->actingAs($this->admin);
        Notification::fake();
    }

    private function createUser(string $email, string $name = 'Someone', bool $verified = true): User
    {
        $user = new User;
        $user->forceFill(['name' => $name, 'email' => $email, 'password' => 'secret', 'email_verified_at' => $verified ? now() : null])->save();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function runAction(string $action, array $payload): TestResponse
    {
        return $this->postJson(self::API.'/resources/users/actions/'.$action, $payload);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function actions(): array
    {
        $response = $this->getJson(self::API.'/definition')->assertOk();
        $this->assertValidDefinition($response->json());

        return collect(collect($response->json('resources'))->firstWhere('id', 'users')['actions'] ?? [])->keyBy('id')->all();
    }

    public function test_the_resource_declares_the_actions_and_no_password(): void
    {
        $actions = $this->actions();
        $this->assertSame(['resource'], $actions['invite']['scope']);
        $this->assertSame(['name', 'email'], array_column($actions['invite']['fields'], 'name'));
        $this->assertSame(['item'], $actions['resend-invitation']['scope']);
        $this->assertSame(['item'], $actions['send-password-reset-link']['scope']);

        $response = $this->getJson(self::API.'/definition')->assertOk();
        $users = collect($response->json('resources'))->firstWhere('id', 'users');
        $this->assertSame(['name', 'email', 'email_verified_at'], array_column($users['fields'], 'name'));
        $this->assertFalse($users['abilities']['create']);
        $this->getJson(self::API.'/resources/users/'.$this->admin->getKey())->assertOk()->assertJsonMissingPath('data.password');
    }

    public function test_invite_creates_the_user_and_sends_the_invitation(): void
    {
        $this->runAction('invite', ['values' => ['name' => 'Ada', 'email' => 'ada@example.com']])
            ->assertOk()
            ->assertJsonPath('message', 'Sent an invitation to ada@example.com.')
            ->assertJsonPath('refresh', 'list');

        $ada = User::query()->where('email', 'ada@example.com')->firstOrFail();
        $this->assertSame('Ada', $ada->name);
        $this->assertFalse($ada->hasVerifiedEmail());
        Notification::assertSentTo($ada, Invitation::class, fn (Invitation $notification): bool => $notification->inviter === 'Admin');
    }

    public function test_invite_validates_its_values_and_refuses_a_user_who_has_accepted(): void
    {
        $this->runAction('invite', ['values' => ['name' => 'Ada']])->assertUnprocessable();
        $this->createUser('ada@example.com');

        $this->runAction('invite', ['values' => ['name' => 'Ada', 'email' => 'ada@example.com']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
        Notification::assertNothingSent();
    }

    public function test_invite_needs_the_gate_and_the_invitations(): void
    {
        $this->actingAs($this->createUser('editor@example.com'));
        $this->assertSame(['run' => false], $this->actions()['invite']['abilities']);
        $this->runAction('invite', ['values' => ['name' => 'Ada', 'email' => 'ada@example.com']])->assertForbidden();

        $this->actingAs($this->admin);
        $this->app['config']->set('panneau.auth.invitations', false);
        $this->runAction('invite', ['values' => ['name' => 'Ada', 'email' => 'ada@example.com']])->assertForbidden();
        $this->assertNull(User::query()->where('email', 'ada@example.com')->first());
    }

    protected function withRoles($app): void
    {
        $app['config']->set('panneau.roles', [
            'enabled' => true,
            'roles' => [
                'admin' => ['label' => 'Admin', 'permissions' => ['*']],
                'inviter' => ['label' => 'Inviter', 'permissions' => ['invitePanneauUsers']],
            ],
            'grantable' => [],
            'permissions' => [],
        ]);
    }

    #[DefineEnvironment('withRoles')]
    public function test_invite_chooses_roles_with_roles_assign(): void
    {
        $roles = $this->app->make(RoleManager::class);
        $roles->syncRoles($this->admin, ['admin']);
        $this->assertSame(['admin', 'inviter'], array_column(collect($this->actions()['invite']['fields'])->firstWhere('name', 'roles')['options'], 'value'));

        $this->runAction('invite', ['values' => ['name' => 'Ada', 'email' => 'ada@example.com', 'roles' => ['inviter']]])->assertOk();
        $ada = User::query()->where('email', 'ada@example.com')->firstOrFail();
        $this->assertSame(['inviter'], $roles->rolesOf($ada));

        // Inviting doesn't give the right to choose roles
        $this->actingAs($ada);
        $this->runAction('invite', ['values' => ['name' => 'Grace', 'email' => 'grace@example.com', 'roles' => ['admin']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['roles']);
        $this->runAction('invite', ['values' => ['name' => 'Grace', 'email' => 'grace@example.com', 'roles' => ['unknown']]])
            ->assertUnprocessable();
        $this->assertNull(User::query()->where('email', 'grace@example.com')->first());
        $this->runAction('invite', ['values' => ['name' => 'Grace', 'email' => 'grace@example.com']])->assertOk();
        $this->assertSame([], $roles->rolesOf(User::query()->where('email', 'grace@example.com')->firstOrFail()));
    }

    public function test_the_invitation_is_sent_again_to_a_user_who_has_not_accepted(): void
    {
        $pending = $this->createUser('pending@example.com', verified: false);
        $accepted = $this->createUser('accepted@example.com');

        $this->getJson(self::API.'/resources/users/'.$pending->getKey())->assertOk()
            ->assertJsonPath('data.abilities.resend-invitation', true)
            ->assertJsonPath('data.abilities.send-password-reset-link', false);
        $this->getJson(self::API.'/resources/users/'.$accepted->getKey())->assertOk()
            ->assertJsonPath('data.abilities.resend-invitation', false)
            ->assertJsonPath('data.abilities.send-password-reset-link', true);

        $this->runAction('resend-invitation', ['selection' => ['ids' => [(string) $pending->getKey()]]])
            ->assertOk()
            ->assertJsonPath('message', 'Sent a new invitation to pending@example.com.');
        Notification::assertSentTo($pending, Invitation::class);

        $this->runAction('resend-invitation', ['selection' => ['ids' => [(string) $accepted->getKey()]]])->assertForbidden();
        Notification::assertNotSentTo($accepted, Invitation::class);

        // Only those who can invite
        $this->actingAs($accepted);
        $this->runAction('resend-invitation', ['selection' => ['ids' => [(string) $pending->getKey()]]])->assertForbidden();
    }

    public function test_a_reset_link_is_sent_to_a_user(): void
    {
        $user = $this->createUser('ada@example.com');

        $this->runAction('send-password-reset-link', ['selection' => ['ids' => [(string) $user->getKey()]]])
            ->assertOk()
            ->assertJsonPath('message', 'Sent a password reset link to ada@example.com.');
        Notification::assertSentTo($user, ResetPassword::class, fn (ResetPassword $notification): bool => str_starts_with($notification->url, 'http://localhost/panneau/auth/reset-password?token='));
    }

    public function test_the_reset_link_needs_the_password_reset_and_a_user_the_gate_allows(): void
    {
        $refused = $this->createUser('refused@example.com');
        $this->runAction('send-password-reset-link', ['selection' => ['ids' => [(string) $refused->getKey()]]])
            ->assertOk()
            ->assertJsonPath('summary.failed', 1);
        Notification::assertNothingSent();

        // A user who hasn't accepted gets the invitation again, not a reset link
        $pending = $this->createUser('pending@example.com', verified: false);
        $this->runAction('send-password-reset-link', ['selection' => ['ids' => [(string) $pending->getKey()]]])->assertForbidden();
        $this->app['config']->set('panneau.auth.invitations', false);
        $this->runAction('send-password-reset-link', ['selection' => ['ids' => [(string) $pending->getKey()]]])->assertOk();
        Notification::assertSentTo($pending, ResetPassword::class);

        $this->app['config']->set('panneau.auth.password_reset', false);
        $this->assertSame(['run' => false], $this->actions()['send-password-reset-link']['abilities']);
        $this->runAction('send-password-reset-link', ['selection' => ['ids' => [(string) $pending->getKey()]]])->assertForbidden();
    }

    public function test_nobody_deletes_themselves(): void
    {
        $other = $this->createUser('other@example.com');

        $this->getJson(self::API.'/resources/users/'.$this->admin->getKey())->assertOk()->assertJsonPath('data.abilities.delete', false);
        $this->runAction('delete', ['selection' => ['ids' => [(string) $this->admin->getKey()]]])->assertForbidden();
        $this->runAction('delete', ['selection' => ['ids' => [(string) $other->getKey()]]])->assertOk();
        $this->assertNull($other->fresh());
        $this->assertNotNull($this->admin->fresh());
    }

    public function test_users_are_not_created_from_the_resource(): void
    {
        $this->postJson(self::API.'/resources/users', ['name' => 'Ada', 'email' => 'ada@example.com'])->assertForbidden();
    }

    public function test_the_email_is_unique(): void
    {
        $other = $this->createUser('other@example.com');

        $this->patchJson(self::API.'/resources/users/'.$other->getKey(), ['email' => 'admin@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
        $this->patchJson(self::API.'/resources/users/'.$other->getKey(), ['name' => 'Other', 'email' => 'other@example.com'])->assertOk();
    }
}
