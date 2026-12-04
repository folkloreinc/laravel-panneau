<?php

namespace Panneau\Auth\Actions;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Collection;
use Panneau\Actions\Action;
use Panneau\Actions\ActionResult;
use Panneau\Actions\ActionScope;
use Panneau\Actions\ActionValues;
use Panneau\Auth\Invitations;
use Panneau\Auth\PasswordResetLinks;
use Panneau\Panels\Panels;

/**
 * "Send a reset link", on a user of the resource of users (decision 0039): Panneau's email of
 * the password reset, with a link to the page of the app, through `PasswordResetLinks::send()`,
 * as `panneau:user reset --send` does. Offered with `panneau.auth.password_reset` on; on each
 * user, the policy of the users answers as for any action (`sendPasswordResetLink()`,
 * `runAction()` or `update()`). The link replaces their earlier ones, and nobody sees it but them.
 *
 * Not on a user who hasn't accepted their invitation, with invitations on: "Send the invitation
 * again" is. A user whom the gate of the panel refuses fails: the reset would refuse them too.
 */
final class SendPasswordResetLink extends Action
{
    public function __construct(
        private readonly PasswordResetLinks $links,
        private readonly Invitations $invitations,
        private readonly Panels $panels,
        private readonly Gate $gate,
    ) {}

    public function id(): string
    {
        return 'send-password-reset-link';
    }

    public function label(): string
    {
        return __('Send a reset link');
    }

    public function icon(): string
    {
        return 'key-round';
    }

    public function scope(): array
    {
        return [ActionScope::Item];
    }

    public function authorizeResource(?Authenticatable $user): bool
    {
        return $user !== null && $this->links->unavailable() === null;
    }

    public function authorize(?Authenticatable $user, object $item): ?bool
    {
        if (! $item instanceof CanResetPassword || ! $item instanceof Authenticatable) {
            return false;
        }

        return $this->invitations->unavailable() === null && $this->invitations->pending($item) ? false : null;
    }

    public function handle(Collection $items, ActionValues $values, ActionResult $result): ActionResult
    {
        $gate = $this->panels->current()->gate();
        foreach ($items as $user) {
            if (! $user instanceof CanResetPassword || ! $user instanceof Authenticatable) {
                $result->skipped($user);

                continue;
            }
            if ($this->gate->forUser($user)->denies($gate)) {
                $result->failed($user, __('The :gate gate refuses this user: the reset would refuse them too.', ['gate' => $gate]));

                continue;
            }
            $this->links->send($user);
            $result->message(__('Sent a password reset link to :email.', ['email' => $user->getEmailForPasswordReset()]));
        }

        return $result;
    }
}
