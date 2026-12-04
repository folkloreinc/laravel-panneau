<?php

namespace Panneau\Auth\Actions;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Panneau\Actions\Action;
use Panneau\Actions\ActionRefresh;
use Panneau\Actions\ActionResult;
use Panneau\Actions\ActionScope;
use Panneau\Actions\ActionValues;
use Panneau\Auth\Invitations;
use Panneau\Fields\Email;
use Panneau\Fields\Select;
use Panneau\Fields\Text;
use Panneau\Roles\RoleManager;

/**
 * "Invite", on the resource of users (decision 0039): asks for a name, an email and, with the
 * roles module, roles, and invites them as `panneau:user create --invite` does, through
 * `Invitations::invite()`. Offered to the users that the `invitePanneauUsers` gate allows, with
 * `panneau.auth.invitations` on. Choosing roles also needs `roles.assign`.
 *
 *     public function actions(): array
 *     {
 *         return [InviteUser::class, ResendInvitation::class, SendPasswordResetLink::class];
 *     }
 */
final class InviteUser extends Action
{
    public function __construct(
        private readonly Invitations $invitations,
        private readonly Config $config,
        private readonly Gate $gate,
        private readonly RoleManager $roles,
    ) {}

    public function id(): string
    {
        return 'invite';
    }

    public function label(): string
    {
        return __('Invite');
    }

    public function icon(): string
    {
        return 'user-plus';
    }

    public function scope(): array
    {
        return [ActionScope::Resource];
    }

    public function fields(): array
    {
        $fields = [
            Text::make('name')->label(__('Name'))->required()->max(255),
            Email::make('email')->label(__('Email'))->required()->max(255),
        ];
        if ($this->rolesEnabled()) {
            $roles = $this->roles->roles();
            if ($roles !== []) {
                $fields[] = Select::make('roles')->label(__('Roles'))->multiple()
                    ->options(array_map(fn (array $role): string => $role['label'], $roles));
            }
        }

        return $fields;
    }

    public function authorizeResource(?Authenticatable $user): bool
    {
        return $this->invitations->allows($user);
    }

    public function handle(Collection $items, ActionValues $values, ActionResult $result): ActionResult
    {
        $inviter = $this->context()->user;
        $email = $values->string('email');
        $roles = $this->rolesOf($values, $inviter);
        try {
            $this->invitations->invite($email, $values->string('name'), $inviter, $roles);
        } catch (InvalidArgumentException $exception) {
            // The user has accepted, or has an account
            throw ValidationException::withMessages(['email' => [$exception->getMessage()]]);
        }

        return $result->message(__('Sent an invitation to :email.', ['email' => $email]))->refresh(ActionRefresh::List);
    }

    /**
     * The roles chosen, or null to leave them: choosing any needs `roles.assign`.
     *
     * @return list<string>|null
     */
    private function rolesOf(ActionValues $values, ?Authenticatable $inviter): ?array
    {
        $roles = $values->get('roles');
        if (! $this->rolesEnabled() || ! is_array($roles) || $roles === []) {
            return null;
        }
        if ($inviter === null || $this->gate->forUser($inviter)->denies(RoleManager::ASSIGN)) {
            throw ValidationException::withMessages(['roles' => [__('You can\'t assign roles.')]]);
        }

        return array_values(array_map(strval(...), array_filter($roles, is_scalar(...))));
    }

    private function rolesEnabled(): bool
    {
        return $this->config->get('panneau.roles.enabled') === true;
    }
}
