<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User as BaseUser;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use LogicException;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Attributes\WithMigration;
use Panneau\Auth\Invitations;
use Panneau\Auth\Notifications\Invitation;
use Panneau\Roles\RoleManager;
use Panneau\Support\Facade as Panneau;
use TestApp\Models\User;

/**
 * The invitations of the `panneau` mode (decision 0038): the operation, its email, and
 * `POST auth/invitation`, where the invited user chooses their password.
 */
#[WithMigration]
class InvitationTest extends HttpTestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('panneau.auth.mode', 'panneau');
        $app['config']->set('panneau.auth.invitations', true);
        $app['config']->set('panneau.name', 'The Admin');
        $app['config']->set('auth.providers.users.model', User::class);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['auth']->guard()->forgetUser();
        Gate::define('viewPanneau', fn ($user): bool => $user->email !== 'eve@example.com');
    }

    protected function tearDown(): void
    {
        Invitation::$toMailCallback = null;

        parent::tearDown();
    }

    private function invitations(): Invitations
    {
        return $this->app->make(Invitations::class);
    }

    /**
     * Invites someone, and gives the link of the email.
     *
     * @return array{User, string}
     */
    private function invite(string $email, ?User $inviter = null): array
    {
        Notification::fake();
        $user = $this->invitations()->invite($email, ucfirst(strstr($email, '@', true) ?: $email), $inviter);
        $this->assertInstanceOf(User::class, $user);
        $url = null;
        Notification::assertSentTo($user, Invitation::class, function (Invitation $notification) use (&$url): bool {
            $url = $notification->url;

            return true;
        });
        $this->assertIsString($url);

        return [$user, $url];
    }

    /**
     * The token and the email of a link.
     *
     * @return array{token: string, email: string}
     */
    private function linkOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertIsString($query['token'] ?? null);
        $this->assertIsString($query['email'] ?? null);

        return ['token' => $query['token'], 'email' => $query['email']];
    }

    public function test_the_definition_offers_invitations(): void
    {
        $user = User::query()->create(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => Hash::make('secret')]);
        $user->markEmailAsVerified();
        $this->actingAs($user);

        $this->getJson('/panneau/api/definition')->assertOk()->assertJsonPath('auth.invitations', true);

        $this->app['config']->set('panneau.auth.invitations', false);
        $this->getJson('/panneau/api/definition')->assertOk()->assertJsonMissingPath('auth.invitations');
    }

    public function test_an_invitation_creates_a_user_nobody_knows_the_password_of(): void
    {
        $inviter = User::query()->create(['name' => 'Grace', 'email' => 'grace@example.com', 'password' => Hash::make('secret')]);

        [$user, $url] = $this->invite('ada@example.com', $inviter);

        $this->assertSame('Ada', $user->name);
        $this->assertFalse($user->fresh()?->hasVerifiedEmail());
        $this->assertTrue($this->invitations()->pending($user));
        $this->assertStringStartsWith('http://localhost/panneau/auth/invitation?token=', $url);
        $this->assertStringEndsWith('&email=ada%40example.com', $url);
        Notification::assertSentTo($user, Invitation::class, function (Invitation $notification): bool {
            $this->assertSame('Grace', $notification->inviter);
            $this->assertSame('The Admin', $notification->admin);
            $this->assertSame(10080, $notification->expire);

            return true;
        });
    }

    public function test_the_email_says_who_invited_and_where(): void
    {
        $mail = (new Invitation('https://example.com/panneau/auth/invitation?token=t', 'The Admin', 10080, 'Grace'))->toMail(new User);

        $this->assertInstanceOf(MailMessage::class, $mail);
        $this->assertSame('You are invited to The Admin', $mail->subject);
        $this->assertSame('Grace invited you to The Admin.', $mail->introLines[0]);
        $this->assertSame('https://example.com/panneau/auth/invitation?token=t', $mail->actionUrl);
        $this->assertSame('This link will expire in 7 days.', $mail->outroLines[0]);

        $mail = (new Invitation('https://example.com/i', 'The Admin', 30))->toMail(new User);
        $this->assertInstanceOf(MailMessage::class, $mail);
        $this->assertSame('You are invited to The Admin.', $mail->introLines[0]);
        $this->assertSame('This link will expire in 30 minutes.', $mail->outroLines[0]);
    }

    public function test_the_email_goes_through_the_mailer_of_panneau_and_can_be_changed(): void
    {
        $this->app['config']->set('panneau.auth.mailer', 'array');
        $this->app['config']->set('panneau.auth.mail_from', ['address' => 'admin@example.com', 'name' => 'Admin']);
        Invitation::toMailUsing(fn ($notifiable, Invitation $invitation): MailMessage => (new MailMessage)->line('Join '.$invitation->admin));

        $mail = (new Invitation('https://example.com/i', 'The Admin', 10080))->toMail(new User);

        $this->assertInstanceOf(MailMessage::class, $mail);
        $this->assertSame(['Join The Admin'], $mail->introLines);
        $this->assertSame('array', $mail->mailer);
        $this->assertSame(['admin@example.com', 'Admin'], $mail->from);
    }

    public function test_accepting_sets_the_password_verifies_the_address_and_logs_in(): void
    {
        Event::fake([Verified::class]);
        [$user, $url] = $this->invite('ada@example.com');

        $this->postJson('/panneau/api/auth/invitation', [...$this->linkOf($url), 'password' => 'a new password'])->assertNoContent();

        $user->refresh();
        $this->assertTrue(Hash::check('a new password', $user->password));
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertFalse($this->invitations()->pending($user));
        $this->assertAuthenticatedAs($user);
        Event::assertDispatched(Verified::class, fn (Verified $event): bool => $event->user->is($user));
    }

    public function test_a_link_works_once(): void
    {
        [, $url] = $this->invite('ada@example.com');
        $this->postJson('/panneau/api/auth/invitation', [...$this->linkOf($url), 'password' => 'a new password'])->assertNoContent();
        $this->app['auth']->guard()->logout();

        $this->postJson('/panneau/api/auth/invitation', [...$this->linkOf($url), 'password' => 'another password'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'This invitation link is invalid or has expired.');
    }

    public function test_a_link_expires(): void
    {
        $this->app['config']->set('panneau.auth.invitation_expire', 60);
        [$user, $url] = $this->invite('ada@example.com');

        Carbon::setTestNow(Carbon::now()->addMinutes(61));
        try {
            $this->postJson('/panneau/api/auth/invitation', [...$this->linkOf($url), 'password' => 'a new password'])
                ->assertStatus(422)
                ->assertJsonPath('errors.email.0', 'This invitation link is invalid or has expired.');
        } finally {
            Carbon::setTestNow();
        }
        $this->assertTrue($this->invitations()->pending($user->fresh() ?? $user));
        $this->assertGuest();
    }

    public function test_a_second_invitation_sends_a_new_link_and_the_first_accepted_ends_both(): void
    {
        [$user, $first] = $this->invite('ada@example.com');
        [$again, $second] = $this->invite('ada@example.com');

        $this->assertTrue($again->is($user));
        $this->assertSame(1, User::query()->count());
        $this->assertNotSame($first, $second);
        $this->postJson('/panneau/api/auth/invitation', [...$this->linkOf($second), 'password' => 'a new password'])->assertNoContent();
        $this->app['auth']->guard()->logout();
        $this->postJson('/panneau/api/auth/invitation', [...$this->linkOf($first), 'password' => 'another password'])->assertStatus(422);
        $this->assertTrue(Hash::check('a new password', $user->fresh()?->password ?? ''));
    }

    public function test_a_user_that_accepted_is_not_invited_again(): void
    {
        $user = User::query()->create(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => Hash::make('secret')]);
        $user->markEmailAsVerified();
        Notification::fake();

        try {
            $this->invitations()->invite('ada@example.com', 'Ada');
            $this->fail('A user that accepted was invited.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('send them a password reset link', $exception->getMessage());
        }
        Notification::assertNothingSent();
        $this->assertTrue(Hash::check('secret', $user->fresh()?->password ?? ''));
    }

    public function test_a_wrong_or_tampered_link_is_refused(): void
    {
        [, $url] = $this->invite('ada@example.com');
        $query = $this->linkOf($url);
        $this->invite('grace@example.com');

        // A token of another user, a token that isn't one, a token of the email verification
        $this->postJson('/panneau/api/auth/invitation', ['token' => $query['token'], 'email' => 'grace@example.com', 'password' => 'a new password'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['email']]);
        $this->postJson('/panneau/api/auth/invitation', ['token' => 'wrong', 'email' => 'ada@example.com', 'password' => 'a new password'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['email']]);
        $this->postJson('/panneau/api/auth/invitation', ['token' => $query['token'], 'email' => 'nobody@example.com', 'password' => 'a new password'])
            ->assertStatus(422)->assertJsonStructure(['errors' => ['email']]);
        $this->assertGuest();
    }

    public function test_users_the_gate_refuses_cannot_accept(): void
    {
        [$eve, $url] = $this->invite('eve@example.com');

        $this->postJson('/panneau/api/auth/invitation', [...$this->linkOf($url), 'password' => 'a new password'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'This invitation link is invalid or has expired.');

        $this->assertTrue($this->invitations()->pending($eve->fresh() ?? $eve));
        $this->assertGuest();
    }

    public function test_the_rules_of_the_password_apply(): void
    {
        [$user, $url] = $this->invite('ada@example.com');

        $this->postJson('/panneau/api/auth/invitation', [...$this->linkOf($url), 'password' => 'short'])
            ->assertStatus(422)
            ->assertJsonStructure(['errors' => ['password']]);

        $this->assertTrue($this->invitations()->pending($user->fresh() ?? $user));
        $this->assertGuest();
        // The link still works
        $this->postJson('/panneau/api/auth/invitation', [...$this->linkOf($url), 'password' => 'a new password'])->assertNoContent();
    }

    public function test_requests_are_throttled(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/panneau/api/auth/invitation', ['token' => 'wrong', 'email' => 'nobody@example.com', 'password' => 'a new password'])->assertStatus(422);
        }

        $this->postJson('/panneau/api/auth/invitation', ['token' => 'wrong', 'email' => 'nobody@example.com', 'password' => 'a new password'])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_the_route_needs_the_option(): void
    {
        $this->assertTrue(Route::has('panneau.api.auth.invitation'));

        $this->app['router']->setRoutes(new RouteCollection);
        $this->app['config']->set('panneau.auth.invitations', false);
        Panneau::routes();
        $this->app['router']->getRoutes()->refreshNameLookups();

        $this->assertFalse(Route::has('panneau.api.auth.invitation'));
        $this->assertTrue(Route::has('panneau.api.auth.login'));
    }

    public function test_the_operation_needs_the_option(): void
    {
        $this->app['config']->set('panneau.auth.invitations', false);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('panneau.auth.invitations');

        $this->invitations()->invite('ada@example.com', 'Ada');
    }

    public function test_roles_are_given_before_the_email(): void
    {
        $this->app['config']->set('panneau.roles', [
            'enabled' => true,
            'roles' => ['admin' => ['label' => 'Admin', 'permissions' => ['*']]],
            'grantable' => [],
            'permissions' => [],
        ]);
        $this->loadMigrationsFrom(__DIR__.'/../../../database/roles');
        Notification::fake();

        $user = $this->invitations()->invite('ada@example.com', 'Ada', roles: ['admin']);

        $this->assertSame(['admin'], $this->app->make(RoleManager::class)->rolesOf($user));

        $this->expectException(InvalidArgumentException::class);
        $this->invitations()->invite('grace@example.com', 'Grace', roles: ['nobody']);
    }

    public function test_the_gate_says_who_can_invite(): void
    {
        $ada = User::query()->create(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => Hash::make('secret')]);
        $grace = User::query()->create(['name' => 'Grace', 'email' => 'grace@example.com', 'password' => Hash::make('secret')]);

        // Nobody, until the project defines it
        $this->assertFalse($this->invitations()->allows($ada));

        Gate::define(RoleManager::INVITE, fn (User $user): bool => $user->email === 'ada@example.com');
        $this->assertTrue($this->invitations()->allows($ada));
        $this->assertFalse($this->invitations()->allows($grace));
        $this->assertFalse($this->invitations()->allows(null));

        $this->app['config']->set('panneau.auth.invitations', false);
        $this->assertFalse($this->invitations()->allows($ada));
    }

    /**
     * @param  Application  $app
     */
    protected function withRoles($app): void
    {
        $app['config']->set('panneau.roles', [
            'enabled' => true,
            'roles' => [
                'admin' => ['label' => 'Admin', 'permissions' => ['*']],
                'manager' => ['label' => 'Manager', 'permissions' => [RoleManager::INVITE]],
                'editor' => ['label' => 'Editor', 'permissions' => ['posts.*']],
            ],
            'grantable' => [],
            'permissions' => [],
        ]);
    }

    #[DefineEnvironment('withRoles')]
    public function test_the_roles_answer_the_gate(): void
    {
        $roles = $this->app->make(RoleManager::class);
        $users = [];
        foreach (['admin', 'manager', 'editor'] as $role) {
            $users[$role] = User::query()->create(['name' => $role, 'email' => $role.'@example.com', 'password' => Hash::make('secret')]);
            $roles->assign($users[$role], [$role]);
        }

        $this->assertTrue($this->invitations()->allows($users['admin']));
        $this->assertTrue($this->invitations()->allows($users['manager']));
        $this->assertFalse($this->invitations()->allows($users['editor']));
    }

    public function test_invitations_need_users_that_verify_their_address(): void
    {
        $this->app['config']->set('auth.providers.users.model', UnverifiableUser::class);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('MustVerifyEmail');

        $this->invitations()->invite('ada@example.com', 'Ada');
    }
}

class UnverifiableUser extends BaseUser
{
    protected $table = 'users';

    protected $guarded = [];
}
