<?php

namespace Panneau\Auth;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Notifications\Dispatcher as Notifications;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use LogicException;
use Panneau\Auth\Notifications\Invitation;
use Panneau\Panels\Panels;
use Panneau\Roles\RoleManager;

/**
 * The invitations of the `panneau` mode (decision 0038): a user is created with a random
 * password nobody knows, and gets Panneau's email with a link to the page of the app
 * (`{path}/auth/invitation`), where they choose their password and are logged in.
 *
 * A user that hasn't accepted is one whose address isn't verified (`MustVerifyEmail`): the
 * invitation unmarks it, accepting marks it, as the link proved it. A link is a token like the
 * email verification's, encrypted with the key of the app: the id of the user, a hash of their
 * address and of their password, and an expiry (`panneau.auth.invitation_expire`). Accepting sets
 * the password, so a link works once. The address is unmarked and marked by the user's own
 * `markEmailAsUnverified()` and `markEmailAsVerified()`, and the user is created by the action
 * of `panneau.auth.create_user_using`, so users that aren't Eloquent models can be invited
 * (decision 0041). A new invitation leaves the password alone: a user whose
 * address isn't verified may have one already, on a site without email verification, and the
 * earlier links work until they expire or one of them is accepted.
 *
 * `panneau:user create --invite` and `reset --send` use it, and so do the actions of the
 * resource of users (`Panneau\Auth\Actions`, decision 0039).
 *
 * @internal
 */
final class Invitations
{
    public function __construct(
        private readonly AdminUsers $users,
        private readonly Panels $panels,
        private readonly AuthPages $pages,
        private readonly Notifications $notifications,
        private readonly Encrypter $encrypter,
        private readonly Config $config,
        private readonly RoleManager $roles,
        private readonly Gate $gate,
    ) {}

    /**
     * Why there are no invitations, or null: they need the `panneau` mode with `invitations`.
     */
    public function unavailable(): ?string
    {
        if ($this->panels->config('auth.mode') !== 'panneau') {
            return 'The invitations of Panneau need the "panneau" auth mode (panneau.auth.mode): in the "external" mode, the site creates its users.';
        }
        if ($this->panels->config('auth.invitations') !== true) {
            return 'The invitations of Panneau are off: set panneau.auth.invitations.';
        }

        return null;
    }

    /**
     * Whether a user can invite others from the app: invitations are on, and the
     * `invitePanneauUsers` gate allows them. The project defines it, or the roles module answers
     * it for the roles with that permission (or `*`); otherwise nobody can.
     */
    public function allows(?Authenticatable $user): bool
    {
        return $user !== null && $this->unavailable() === null && $this->gate->forUser($user)->allows(RoleManager::INVITE);
    }

    /**
     * Invites someone: creates their user with the action of `panneau.auth.create_user_using`
     * and a random password, gives them the roles and grants given (null leaves them), and sends
     * the invitation. A user of that email that hasn't accepted gets a new link, and keeps their
     * name; one that has accepted is an error.
     *
     * @param  list<string>|null  $roles
     * @param  list<string>|null  $grants
     *
     * @throws InvalidArgumentException When the user has accepted, or a role is unknown.
     * @throws LogicException When invitations are off, or the users can't verify their address.
     */
    public function invite(string $email, string $name, ?Authenticatable $inviter = null, ?array $roles = null, ?array $grants = null): Authenticatable
    {
        $this->ensureAvailable();
        if ($roles !== null || $grants !== null) {
            if ($this->config->get('panneau.roles.enabled') !== true) {
                throw new InvalidArgumentException('Roles and grants need the roles module: set panneau.roles.enabled.');
            }
            $unknown = $this->roles->unknown($roles ?? [], $grants ?? []);
            if ($unknown !== []) {
                throw new InvalidArgumentException(sprintf('Unknown roles or permissions: %s.', implode(', ', $unknown)));
            }
        }

        $user = $this->users->find($email);
        if ($user !== null) {
            $this->ensurePending($user);
            $this->assign($user, $roles, $grants);
            $this->send($user, $inviter);

            return $user;
        }

        $user = $this->users->create(['name' => $name, 'email' => $email, 'password' => $this->users->generatePassword()]);
        if (! $user instanceof MustVerifyEmail) {
            // Without a way to tell whether they accepted, nobody could accept: undone
            try {
                $this->users->delete($user);
            } finally {
                $this->ensureVerifiable($user);
            }
        }
        // Whoever creates a user typed the address: an invitation proves it once accepted
        if ($user->hasVerifiedEmail()) {
            $this->markEmailAsUnverified($user);
        }
        $this->assign($user, $roles, $grants);
        $this->notify($user, $inviter);

        return $user;
    }

    /**
     * Sends a new invitation to a user that hasn't accepted. Their earlier links still work until
     * they expire, or one of them is accepted.
     *
     * @throws InvalidArgumentException When the user has accepted.
     */
    public function send(Authenticatable $user, ?Authenticatable $inviter = null): void
    {
        $this->ensureAvailable();
        $this->ensurePending($user);
        $this->notify($user, $inviter);
    }

    /**
     * Whether the user was invited and hasn't accepted: their address isn't verified.
     *
     * @phpstan-assert-if-true MustVerifyEmail $user
     */
    public function pending(Authenticatable $user): bool
    {
        return $user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail();
    }

    /**
     * The link of a new invitation of the user, to the page of the app.
     */
    public function url(MustVerifyEmail&Authenticatable $user): string
    {
        return $this->pages->url(AuthPages::INVITATION, [
            'token' => $this->token($user),
            'email' => $user->getEmailForVerification(),
        ]);
    }

    /**
     * The user that a token invites, when it hasn't expired, the user hasn't accepted, and
     * neither their address nor their password changed since. Null otherwise.
     */
    public function userOf(string $email, #[\SensitiveParameter] string $token): (MustVerifyEmail&Authenticatable)|null
    {
        try {
            $payload = json_decode($this->encrypter->decryptString($token), true);
        } catch (DecryptException) {
            return null;
        }
        if (! is_array($payload) || ($payload['purpose'] ?? null) !== 'invitation'
            || ! is_int($payload['expires'] ?? null) || ! is_string($payload['hash'] ?? null) || ! is_string($payload['password'] ?? null)
            || ! (is_int($payload['id'] ?? null) || is_string($payload['id'] ?? null))
            || $payload['expires'] < Carbon::now()->getTimestamp()) {
            return null;
        }
        $user = $this->users->provider()->retrieveById($payload['id']);
        if ($user === null || ! $this->pending($user)) {
            return null;
        }

        return hash_equals($this->emailHash($user), $payload['hash'])
            && hash_equals($this->emailHash($user), $this->hash($email))
            && hash_equals($this->passwordHash($user), $payload['password'])
            ? $user
            : null;
    }

    /**
     * Accepts an invitation: sets the password with the action of
     * `panneau.auth.reset_password_using`, and marks the address as verified.
     */
    public function accept(MustVerifyEmail&Authenticatable $user, #[\SensitiveParameter] string $password): void
    {
        $this->users->setPassword($user, $password);
        $user->markEmailAsVerified();
    }

    private function token(MustVerifyEmail&Authenticatable $user): string
    {
        return $this->encrypter->encryptString((string) json_encode([
            'purpose' => 'invitation',
            'id' => $user->getAuthIdentifier(),
            'hash' => $this->emailHash($user),
            'password' => $this->passwordHash($user),
            'expires' => Carbon::now()->addMinutes($this->expire())->getTimestamp(),
        ]));
    }

    /**
     * Minutes that a link lasts.
     */
    private function expire(): int
    {
        $minutes = $this->panels->config('auth.invitation_expire', 10080);

        return is_numeric($minutes) && (int) $minutes > 0 ? (int) $minutes : 10080;
    }

    private function notify(MustVerifyEmail&Authenticatable $user, ?Authenticatable $inviter): void
    {
        $name = $this->panels->config('name') ?? $this->config->get('app.name');
        $this->notifications->send($user, new Invitation(
            $this->url($user),
            is_string($name) ? $name : 'Panneau',
            $this->expire(),
            $inviter !== null ? ($this->users->nameOf($inviter) ?? $this->users->emailOf($inviter)) : null,
        ));
    }

    /**
     * @param  list<string>|null  $roles
     * @param  list<string>|null  $grants
     */
    private function assign(Authenticatable $user, ?array $roles, ?array $grants): void
    {
        if ($roles !== null || $grants !== null) {
            $this->roles->assign($user, $roles, $grants);
        }
    }

    private function emailHash(MustVerifyEmail $user): string
    {
        return $this->hash($user->getEmailForVerification());
    }

    private function hash(string $email): string
    {
        return hash('sha256', mb_strtolower($email));
    }

    /**
     * A hash of the hash of the password: accepting changes it.
     */
    private function passwordHash(Authenticatable $user): string
    {
        return hash('sha256', $user->getAuthPassword());
    }

    /**
     * With the user's own `markEmailAsUnverified()`: Laravel's `MustVerifyEmail` contract has it
     * from Laravel 13, and its trait from 12.x. An Eloquent model of an earlier 12 has its column
     * cleared.
     */
    private function markEmailAsUnverified(MustVerifyEmail&Authenticatable $user): void
    {
        if (method_exists($user, 'markEmailAsUnverified')) {
            $user->markEmailAsUnverified();
        } elseif ($user instanceof Model) {
            $user->forceFill(['email_verified_at' => null])->save();
        } else {
            throw new LogicException(sprintf('An invitation unmarks the address of the user it creates as verified: %s needs a markEmailAsUnverified() method, as the MustVerifyEmail contract of Laravel 13 has.', $user::class));
        }
    }

    private function ensureAvailable(): void
    {
        $unavailable = $this->unavailable();
        if ($unavailable !== null) {
            throw new LogicException($unavailable);
        }
    }

    /**
     * @phpstan-assert MustVerifyEmail $user
     */
    private function ensurePending(Authenticatable $user): void
    {
        $this->ensureVerifiable($user);
        if ($user->hasVerifiedEmail()) {
            throw new InvalidArgumentException(sprintf('"%s" has accepted their invitation, or has an account: send them a password reset link instead.', $user->getEmailForVerification()));
        }
    }

    /**
     * @phpstan-assert MustVerifyEmail $user
     */
    private function ensureVerifiable(object $user): void
    {
        if (! $user instanceof MustVerifyEmail) {
            throw new LogicException(sprintf('Invitations need users that verify their address: %s must implement %s, with the email_verified_at column.', $user::class, MustVerifyEmail::class));
        }
    }
}
