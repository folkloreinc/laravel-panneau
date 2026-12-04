<?php

namespace TestApp\Conformance\Panneau\Resources;

use Illuminate\Validation\Rule;
use Panneau\Auth\Actions\InviteUser;
use Panneau\Auth\Actions\ResendInvitation;
use Panneau\Auth\Actions\SendPasswordResetLink;
use Panneau\Fields\DateTime;
use Panneau\Fields\Email;
use Panneau\Fields\Text;
use Panneau\Forms\ValidationContext;
use Panneau\Lists\ResourceList;
use Panneau\Resources\Resource;
use TestApp\Models\User;

/**
 * The users of the admin. They are invited (the Invite action) or created with
 * `php artisan panneau:user`: the resource never shows nor sets a password. Nobody deletes
 * themselves (UserPolicy).
 */
class UsersResource extends Resource
{
    public function model(): string
    {
        return User::class;
    }

    public function fields(): array
    {
        return [
            Text::make('name')->required()->max(255),
            Email::make('email')->required()->max(255)
                ->rules(fn (ValidationContext $context): array => [Rule::unique(User::class, 'email')->ignore($context->item)]),
            DateTime::make('email_verified_at')->label('Verified')->readOnly(),
        ];
    }

    public function list(ResourceList $list): ResourceList
    {
        return $list
            ->columns(['name', 'email', 'email_verified_at'])
            ->sorts(['name', 'email'])
            ->search(['name', 'email']);
    }

    /**
     * Each is offered only when its feature is on: the invitations (panneau.auth.invitations),
     * the password reset (panneau.auth.password_reset).
     */
    public function actions(): array
    {
        return [InviteUser::class, ResendInvitation::class, SendPasswordResetLink::class];
    }
}
