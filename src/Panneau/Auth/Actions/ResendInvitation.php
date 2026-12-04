<?php

namespace Panneau\Auth\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;
use Panneau\Actions\Action;
use Panneau\Actions\ActionResult;
use Panneau\Actions\ActionScope;
use Panneau\Actions\ActionValues;
use Panneau\Auth\Invitations;

/**
 * "Send the invitation again", on a user of the resource of users who hasn't accepted their
 * invitation (decision 0039): a new link, through `Invitations::send()`, as
 * `panneau:user reset --send` does for them. Offered to the users that the `invitePanneauUsers`
 * gate allows, with `panneau.auth.invitations` on, on the users that `Invitations::pending()`
 * finds. The policy of the users then answers as for any action (`resendInvitation()`,
 * `runAction()` or `update()`).
 */
final class ResendInvitation extends Action
{
    public function __construct(private readonly Invitations $invitations) {}

    public function id(): string
    {
        return 'resend-invitation';
    }

    public function label(): string
    {
        return __('Send the invitation again');
    }

    public function icon(): string
    {
        return 'mail';
    }

    public function scope(): array
    {
        return [ActionScope::Item];
    }

    public function authorizeResource(?Authenticatable $user): bool
    {
        return $this->invitations->allows($user);
    }

    public function authorize(?Authenticatable $user, object $item): ?bool
    {
        return $item instanceof Authenticatable && $this->invitations->pending($item) ? null : false;
    }

    public function handle(Collection $items, ActionValues $values, ActionResult $result): ActionResult
    {
        $inviter = $this->context()->user;
        foreach ($items as $user) {
            if (! $user instanceof Authenticatable || ! $this->invitations->pending($user)) {
                $result->skipped($user);

                continue;
            }
            $this->invitations->send($user, $inviter);
            $result->message(__('Sent a new invitation to :email.', ['email' => $user->getEmailForVerification()]));
        }

        return $result;
    }
}
