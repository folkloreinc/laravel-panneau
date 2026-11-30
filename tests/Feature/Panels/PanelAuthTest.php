<?php

namespace Panneau\Tests\Feature\Panels;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Fortify;
use Orchestra\Testbench\Attributes\WithMigration;
use Panneau\Auth\Notifications\ResetPassword;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\Feature\Http\HttpTestCase;
use PragmaRX\Google2FA\Google2FA;
use TestApp\Models\User;

/**
 * The `panneau` auth mode on another panel (decision 0033, #316): the login asks the panel's
 * ability, a two-factor login pending in one panel doesn't count in the other, the links of the
 * emails open the panel's pages, and a logout ends the login.
 */
#[WithMigration]
class PanelAuthTest extends HttpTestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('panneau.auth.mode', 'panneau');
        $app['config']->set('panneau.auth.two_factor', true);
        $app['config']->set('panneau.auth.password_reset', true);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('panneau.panels', ['stats' => ['name' => 'Stats']]);
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();
        $this->loadMigrationsFrom(__DIR__.'/../../../vendor/laravel/fortify/database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['auth']->guard()->forgetUser();
        // Ada sees both panels, Grace the admin only, Stat the stats panel only
        Gate::define('viewPanneau', fn ($user): bool => $user->email !== 'stat@example.com');
        Gate::define('viewPanneau:stats', fn ($user): bool => $user->email !== 'grace@example.com');
        Panneau::panel('stats')->routes();
        $this->app['router']->getRoutes()->refreshNameLookups();
    }

    private function user(string $email, bool $twoFactor = false): User
    {
        $user = User::query()->create([
            'name' => ucfirst(strstr($email, '@', true) ?: $email),
            'email' => $email,
            'password' => Hash::make('secret'),
        ]);
        if ($twoFactor) {
            $user->forceFill([
                'two_factor_secret' => Fortify::currentEncrypter()->encrypt($this->app->make(Google2FA::class)->generateSecretKey()),
                'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt((string) json_encode(['first-code', 'second-code'])),
                'two_factor_confirmed_at' => now(),
            ])->save();
        }

        return $user;
    }

    private function code(User $user): string
    {
        return $this->app->make(Google2FA::class)->getCurrentOtp((string) Fortify::currentEncrypter()->decrypt($user->two_factor_secret));
    }

    public function test_the_login_of_a_panel_asks_its_ability(): void
    {
        $this->user('stat@example.com');
        $this->user('grace@example.com');

        $this->postJson('/panneau/api/auth/login', ['email' => 'stat@example.com', 'password' => 'secret'])->assertStatus(422);
        $this->assertGuest();
        $this->postJson('/stats/api/auth/login', ['email' => 'grace@example.com', 'password' => 'secret'])->assertStatus(422);
        $this->assertGuest();

        $this->postJson('/stats/api/auth/login', ['email' => 'stat@example.com', 'password' => 'secret'])->assertOk();
        $this->getJson('/stats/api/definition')->assertOk()->assertJsonPath('name', 'Stats');
        // Logged in, but the admin's door is closed to them
        $this->getJson('/panneau/api/definition')->assertForbidden();
    }

    public function test_a_two_factor_login_pending_in_one_panel_does_not_count_in_the_other(): void
    {
        $user = $this->user('ada@example.com', twoFactor: true);

        $this->postJson('/stats/api/auth/login', ['email' => 'ada@example.com', 'password' => 'secret'])
            ->assertStatus(202)
            ->assertExactJson(['twoFactor' => true]);
        $this->assertTrue(session()->has('panneau.stats.auth.login'));
        $this->assertFalse(session()->has('panneau.auth.login'));

        // The challenge of the admin has no login pending
        $this->postJson('/panneau/api/auth/two-factor/challenge', ['code' => $this->code($user)])->assertStatus(422);
        $this->assertGuest();
        $this->postJson('/stats/api/auth/two-factor/challenge', ['code' => $this->code($user)])->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    public function test_the_link_of_a_password_reset_opens_the_page_of_the_panel(): void
    {
        Notification::fake();
        $user = $this->user('stat@example.com');

        $this->postJson('/stats/api/auth/password/forgot', ['email' => 'stat@example.com'])->assertNoContent();

        Notification::assertSentTo($user, ResetPassword::class, function (ResetPassword $notification): bool {
            $this->assertStringStartsWith('http://localhost/stats/auth/reset-password?token=', $notification->url);

            return true;
        });
    }

    public function test_a_password_reset_is_sent_to_users_the_panel_lets_in_only(): void
    {
        Notification::fake();
        $user = $this->user('grace@example.com');

        $this->postJson('/stats/api/auth/password/forgot', ['email' => 'grace@example.com'])->assertNoContent();

        Notification::assertNothingSentTo($user);
    }

    public function test_a_logout_of_a_panel_ends_the_login(): void
    {
        $this->user('ada@example.com');
        $this->postJson('/stats/api/auth/login', ['email' => 'ada@example.com', 'password' => 'secret'])->assertOk();

        $this->postJson('/stats/api/auth/logout')->assertNoContent();

        $this->assertGuest();
        // A shared login ends in both panels (decision 0033)
        $this->getJson('/panneau/api/definition')->assertUnauthorized();
    }
}
