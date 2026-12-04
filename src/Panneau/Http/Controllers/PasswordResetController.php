<?php

namespace Panneau\Http\Controllers;

use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Contracts\Auth\PasswordBroker;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Panneau\Auth\AdminUsers;
use Panneau\Auth\PasswordResetLinks;
use Panneau\Panels\Panels;

/**
 * `POST /auth/password/forgot` and `POST /auth/password/reset` of the `panneau` auth mode, with
 * `panneau.auth.password_reset` (panneau-js decision 0048), on the password broker of
 * `panneau.auth.passwords`.
 *
 * The link is sent with Panneau's own notification, to users that the `viewPanneau` gate allows
 * in, and opens the page of the app: the site's reset notification and its URL are left alone.
 * The answer is the same whether the address has an account or not. The new password is set by
 * the Fortify action of `panneau.auth.reset_password_using`, and the reset doesn't log in.
 *
 * @internal
 */
final class PasswordResetController
{
    /**
     * Name of the rate limiter of the password reset and of the email verification.
     */
    public const RATE_LIMITER = 'panneau-auth';

    public function __construct(
        private readonly Gate $gate,
        private readonly Panels $panels,
        private readonly Events $events,
        private readonly PasswordResetLinks $links,
        private readonly AdminUsers $users,
    ) {}

    public function forgot(Request $request): Response
    {
        $email = (string) $request->validate(['email' => ['required', 'string', 'email']])['email'];

        // Unknown addresses, users the gate refuses and links sent too recently get the same answer
        $this->links->broker()->sendResetLink(['email' => $email], function (CanResetPassword $user, string $token): string {
            if ($user instanceof Authenticatable && $this->gate->forUser($user)->allows($this->panels->current()->gate())) {
                $this->links->send($user, $token);
            }

            return PasswordBroker::RESET_LINK_SENT;
        });

        return new Response(status: 204);
    }

    public function reset(Request $request): Response
    {
        $input = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);
        $credentials = [
            'email' => (string) $input['email'],
            'password' => (string) $input['password'],
            'token' => (string) $input['token'],
        ];

        $status = $this->links->broker()->reset($credentials, function (CanResetPassword $user, string $password): void {
            if (! $user instanceof Authenticatable || $this->gate->forUser($user)->denies($this->panels->current()->gate())) {
                throw ValidationException::withMessages(['email' => trans(PasswordBroker::INVALID_TOKEN)]);
            }
            // The app checked the confirmation; remembered browsers are logged out
            $this->users->setPassword($user, $password);
            $this->events->dispatch(new PasswordReset($user));
        });
        if ($status !== PasswordBroker::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => trans($status)]);
        }

        return new Response(status: 204);
    }
}
