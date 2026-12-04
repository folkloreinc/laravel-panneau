<?php

namespace Panneau\Http\Controllers;

use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Contracts\Events\Dispatcher as Events;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use LogicException;
use Panneau\Auth\Invitations;
use Panneau\Auth\PasswordConfirmation;
use Panneau\Panels\Panels;

/**
 * `POST /auth/invitation` of the `panneau` auth mode, with `panneau.auth.invitations` (decision
 * 0038): the page of the app sends the token and the email of the link, and the password the
 * user chose. The password is set by the action of `panneau.auth.reset_password_using`, the
 * address is marked as verified, and the user is logged in on the session of the guard.
 *
 * A link that expired or was used, is invalid, or is for a user the `viewPanneau` gate
 * refuses gets the answer of an invalid token of the password reset: a 422 on `email`.
 *
 * @internal
 */
final class InvitationController
{
    public function __construct(
        private readonly Auth $auth,
        private readonly Gate $gate,
        private readonly Panels $panels,
        private readonly Events $events,
        private readonly Invitations $invitations,
        private readonly PasswordConfirmation $confirmation,
    ) {}

    public function __invoke(Request $request): Response
    {
        $input = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        // Unknown, expired and refused links take as long
        $user = (new Timebox)->call(fn () => $this->invitations->userOf((string) $input['email'], (string) $input['token']), 200000);
        if ($user === null || $this->gate->forUser($user)->denies($this->panels->current()->gate())) {
            throw ValidationException::withMessages(['email' => __('This invitation link is invalid or has expired.')]);
        }

        // The app checked the confirmation; the rules of the action can refuse it with a 422
        $this->invitations->accept($user, (string) $input['password']);
        $this->events->dispatch(new Verified($user));

        $guard = $this->guard();
        $guard->login($user);
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }
        $this->confirmation->confirm($request);

        return new Response(status: 204);
    }

    private function guard(): SessionGuard
    {
        $name = $this->panels->config('auth.guard');
        $guard = $this->auth->guard(is_string($name) ? $name : null);
        if (! $guard instanceof SessionGuard) {
            throw new LogicException('The "panneau" auth mode needs a session guard: set panneau.auth.guard to one.');
        }

        return $guard;
    }
}
