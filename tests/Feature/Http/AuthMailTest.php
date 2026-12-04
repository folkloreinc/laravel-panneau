<?php

namespace Panneau\Tests\Feature\Http;

use Illuminate\Auth\Notifications\ResetPassword as BaseResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Orchestra\Testbench\Attributes\WithMigration;
use Panneau\Auth\AuthMail;
use Panneau\Auth\Notifications\ResetPassword;
use Panneau\Auth\Notifications\VerifyEmail;
use Panneau\Tests\TestCase;
use TestApp\Models\User;

/**
 * `panneau.auth.mailer` and `panneau.auth.mail_from` (decision 0037): the mailer and the sender
 * of Panneau's emails, and the warning when they go nowhere.
 */
#[WithMigration]
class AuthMailTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('panneau.auth.mode', 'panneau');
        $app['config']->set('panneau.auth.password_reset', true);
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('mail.default', 'smtp');
        $app['config']->set('mail.from', ['address' => 'hello@example.com', 'name' => 'Example']);
        $app['config']->set('mail.mailers.shared', ['transport' => 'mailgun']);
    }

    protected function tearDown(): void
    {
        ResetPassword::$toMailCallback = null;
        BaseResetPassword::$createUrlCallback = null;

        parent::tearDown();
    }

    private function user(): User
    {
        return User::query()->firstOrCreate(['email' => 'ada@example.com'], ['name' => 'Ada', 'password' => Hash::make('secret')]);
    }

    /**
     * @return list<MailMessage>
     */
    private function mails(): array
    {
        $user = $this->user();

        return [
            (new ResetPassword('token', 'https://example.com/panneau/auth/reset-password?token=token'))->toMail($user),
            (new VerifyEmail('https://example.com/panneau/auth/verify-email?token=token'))->toMail($user),
        ];
    }

    public function test_the_emails_go_through_the_sites_mailer_by_default(): void
    {
        foreach ($this->mails() as $mail) {
            $this->assertNull($mail->mailer);
            $this->assertSame([], $mail->from);
        }
    }

    public function test_the_emails_go_through_panneaus_mailer_from_panneaus_sender(): void
    {
        $this->app['config']->set('panneau.auth.mailer', 'shared');
        $this->app['config']->set('panneau.auth.mail_from', ['address' => 'noreply@mg.example.org', 'name' => 'The site']);

        foreach ($this->mails() as $mail) {
            $this->assertSame('shared', $mail->mailer);
            $this->assertSame(['noreply@mg.example.org', 'The site'], $mail->from);
        }
    }

    public function test_the_sender_has_the_sites_name_by_default(): void
    {
        $this->app['config']->set('panneau.auth.mail_from', ['address' => 'noreply@mg.example.org']);

        foreach ($this->mails() as $mail) {
            $this->assertNull($mail->mailer);
            $this->assertSame(['noreply@mg.example.org', 'Example'], $mail->from);
        }
    }

    public function test_a_mailable_of_the_callback_goes_through_panneaus_mailer(): void
    {
        $this->app['config']->set('panneau.auth.mailer', 'shared');
        $this->app['config']->set('panneau.auth.mail_from', ['address' => 'noreply@mg.example.org', 'name' => 'The site']);
        ResetPassword::toMailUsing(fn (): Mailable => new Mailable);

        $mail = (new ResetPassword('token', 'https://example.com'))->toMail($this->user());

        $this->assertInstanceOf(Mailable::class, $mail);
        $this->assertSame('shared', $mail->mailer);
        $this->assertTrue($mail->hasFrom('noreply@mg.example.org', 'The site'));
    }

    public function test_the_sites_own_emails_are_left_alone(): void
    {
        $this->app['config']->set('panneau.auth.mailer', 'shared');

        BaseResetPassword::createUrlUsing(fn (): string => 'https://example.com/reset');
        $mail = (new BaseResetPassword('token'))->toMail($this->user());

        $this->assertNull($mail->mailer);
    }

    public function test_emails_that_go_nowhere_are_logged_once(): void
    {
        $this->app['env'] = 'production';
        $this->app['config']->set('mail.default', 'log');
        $this->app['config']->set('mail.mailers.log', ['transport' => 'log']);
        Log::spy();

        $this->mails();
        $this->mails();

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'the mailer "log" of mail.default has the "log" transport'));
    }

    public function test_a_mailer_that_does_not_exist_is_logged(): void
    {
        $this->app['env'] = 'production';
        $this->app['config']->set('panneau.auth.mailer', 'mailgun-shared');
        Log::spy();

        $this->mails();

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, 'the mailer "mailgun-shared" of panneau.auth.mailer is not in the mailers'));
    }

    public function test_nothing_is_logged_locally_or_with_a_mailer_that_sends(): void
    {
        $this->app['config']->set('mail.default', 'array');
        Log::spy();
        $this->mails();

        $this->app['env'] = 'production';
        $this->app['config']->set('panneau.auth.mailer', 'shared');
        $this->mails();

        // Without the reset or the verification, Panneau sends no email
        $this->app['config']->set('panneau.auth.mailer', null);
        $this->app['config']->set('panneau.auth.password_reset', false);
        $this->mails();

        Log::shouldNotHaveReceived('warning');
    }

    public function test_invitations_alone_are_checked(): void
    {
        $this->app['env'] = 'production';
        $this->app['config']->set('mail.default', 'log');
        $this->app['config']->set('mail.mailers.log', ['transport' => 'log']);
        $this->app['config']->set('panneau.auth.password_reset', false);
        $this->app['config']->set('panneau.auth.invitations', true);

        $this->assertStringContainsString('the "log" transport', (string) $this->app->make(AuthMail::class)->problem());
    }

    public function test_create_invite_fails_when_emails_go_nowhere(): void
    {
        Notification::fake();
        $this->app['env'] = 'production';
        $this->app['config']->set('mail.default', 'log');
        $this->app['config']->set('mail.mailers.log', ['transport' => 'log']);
        $this->app['config']->set('panneau.auth.invitations', true);

        $this->artisan('panneau:user', ['action' => 'create', 'user' => 'grace@example.com', '--name' => 'Grace', '--invite' => true, '--no-interaction' => true])
            ->expectsOutputToContain('the mailer "log" of mail.default has the "log" transport')
            ->assertFailed();
        Notification::assertNothingSent();
        $this->assertNull(User::query()->where('email', 'grace@example.com')->first());
    }

    public function test_reset_send_fails_when_emails_go_nowhere(): void
    {
        Notification::fake();
        Gate::define('viewPanneau', fn (): bool => true);
        $user = $this->user();
        $this->app['env'] = 'production';
        $this->app['config']->set('mail.default', 'log');
        $this->app['config']->set('mail.mailers.log', ['transport' => 'log']);

        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com', '--send' => true])
            ->expectsOutputToContain('the mailer "log" of mail.default has the "log" transport')
            ->assertFailed();
        Notification::assertNothingSent();

        // The printed link is the way in
        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com'])->assertSuccessful();

        $this->app['config']->set('panneau.auth.mailer', 'shared');
        $this->artisan('panneau:user', ['action' => 'reset', 'user' => 'ada@example.com', '--send' => true])->assertSuccessful();
        Notification::assertSentTo($user, ResetPassword::class);
    }
}
