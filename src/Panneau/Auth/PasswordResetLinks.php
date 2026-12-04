<?php

namespace Panneau\Auth;

use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Auth\PasswordBrokerFactory;
use Illuminate\Contracts\Notifications\Dispatcher as Notifications;
use LogicException;
use Panneau\Auth\Notifications\ResetPassword;
use Panneau\Panels\Panels;

/**
 * The links of a password reset of the `panneau` auth mode, with `panneau.auth.password_reset`:
 * a token of the broker of `panneau.auth.passwords`, in a link that opens the page of the app
 * (`{path}/auth/reset-password`), which Panneau's notification sends. The routes of the reset,
 * `panneau:user reset` and the invitations use it.
 *
 * @internal
 */
final class PasswordResetLinks
{
    public function __construct(
        private readonly PasswordBrokerFactory $passwords,
        private readonly Panels $panels,
        private readonly Gate $gate,
        private readonly Notifications $notifications,
        private readonly AuthPages $pages,
    ) {}

    /**
     * Why there is no reset: the `external` mode, or `password_reset` off. Null when there is.
     */
    public function unavailable(): ?string
    {
        if ($this->panels->config('auth.mode') !== 'panneau') {
            return 'The password reset needs the "panneau" auth mode: in the "external" mode, the site resets passwords. Set a password with `panneau:user edit {user} --password` instead.';
        }
        if ($this->panels->config('auth.password_reset') !== true) {
            return 'The password reset is off: set panneau.auth.password_reset to true. Set a password with `panneau:user edit {user} --password` instead.';
        }

        return null;
    }

    /**
     * Whether the `viewPanneau` gate lets the user in: the reset refuses the others.
     */
    public function allows(Authenticatable $user): bool
    {
        return $this->gate->forUser($user)->allows($this->panels->current()->gate());
    }

    /**
     * A new link for a user, with a new token of the broker.
     */
    public function create(CanResetPassword $user): string
    {
        return $this->url($user, $this->broker()->createToken($user));
    }

    /**
     * Sends a new link to a user, with Panneau's notification.
     */
    public function send(CanResetPassword $user): void
    {
        $token = $this->broker()->createToken($user);
        $this->notify($user, $token);
    }

    /**
     * Sends the link of a token to a user, with Panneau's notification.
     */
    public function notify(CanResetPassword $user, #[\SensitiveParameter] string $token): void
    {
        $this->notifications->send($user, new ResetPassword($token, $this->url($user, $token)));
    }

    /**
     * The link of a token: the page of the app, with the token and the email.
     */
    public function url(CanResetPassword $user, #[\SensitiveParameter] string $token): string
    {
        return $this->pages->url(AuthPages::RESET_PASSWORD, [
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ]);
    }

    /**
     * The broker of `panneau.auth.passwords`.
     */
    public function broker(): PasswordBroker
    {
        $name = $this->panels->config('auth.passwords');
        $broker = $this->passwords->broker(is_string($name) ? $name : null);
        if (! $broker instanceof PasswordBroker) {
            throw new LogicException('The password reset of Panneau needs a broker of the framework.');
        }

        return $broker;
    }
}
