<?php

namespace Panneau\Auth;

use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Auth\PasswordBrokerFactory;
use Illuminate\Contracts\Notifications\Dispatcher as Notifications;
use LogicException;
use Panneau\Auth\Notifications\ResetPassword;
use Panneau\Panels\Panels;

/**
 * The links of the password reset of the `panneau` mode (decision 0016): a token of the broker
 * of `panneau.auth.passwords`, in a link to the page of the app (`{path}/auth/reset-password`),
 * and Panneau's own email that sends it. The "Forgot your password?" page uses it, and so do
 * `panneau:user reset` and the `SendPasswordResetLink` action.
 *
 * @internal
 */
final class PasswordResetLinks
{
    public function __construct(
        private readonly PasswordBrokerFactory $passwords,
        private readonly Panels $panels,
        private readonly AuthPages $pages,
        private readonly Notifications $notifications,
    ) {}

    /**
     * Why there is no reset, or null: it needs the `panneau` mode with `password_reset`.
     */
    public function unavailable(): ?string
    {
        if ($this->panels->config('auth.mode') !== 'panneau') {
            return 'The password reset of Panneau needs the "panneau" auth mode (panneau.auth.mode): in the "external" mode, the site resets passwords.';
        }
        if ($this->panels->config('auth.password_reset') !== true) {
            return 'The password reset of Panneau is off: set panneau.auth.password_reset.';
        }

        return null;
    }

    public function broker(): PasswordBroker
    {
        $name = $this->panels->config('auth.passwords');
        $broker = $this->passwords->broker(is_string($name) ? $name : null);
        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('The password reset of Panneau needs a broker of the framework.');
        }

        return $broker;
    }

    /**
     * The link of a token to the page of the app.
     */
    public function url(CanResetPassword $user, #[\SensitiveParameter] string $token): string
    {
        return $this->pages->url(AuthPages::RESET_PASSWORD, [
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ]);
    }

    /**
     * A new link for the user: their earlier links stop working.
     */
    public function create(CanResetPassword $user): string
    {
        return $this->url($user, $this->broker()->createToken($user));
    }

    /**
     * Sends Panneau's email with a token, the one given or a new one.
     */
    public function send(CanResetPassword&Authenticatable $user, #[\SensitiveParameter] ?string $token = null): void
    {
        $token ??= $this->broker()->createToken($user);
        $this->notifications->send($user, new ResetPassword($token, $this->url($user, $token)));
    }
}
