<?php

namespace TestApp\MemoryUsers;

use Panneau\Auth\Actions\InviteUser;
use Panneau\Auth\Actions\ResendInvitation;
use Panneau\Auth\Actions\SendPasswordResetLink;
use Panneau\Fields\Email;
use Panneau\Fields\Text;
use Panneau\Lists\ResourceList;
use Panneau\Resources\Resource;

/**
 * The resource of the users of the admin when they aren't Eloquent models, with the actions of
 * the package.
 */
class MemoryUsersResource extends Resource
{
    public function id(): string
    {
        return 'users';
    }

    public function repository(): ?string
    {
        return MemoryUsersRepository::class;
    }

    public function itemClass(): ?string
    {
        return MemoryUser::class;
    }

    public function fields(): array
    {
        return [
            Text::make('name')->required()->max(255),
            Email::make('email')->required()->max(255),
        ];
    }

    public function list(ResourceList $list): ResourceList
    {
        return $list->columns(['name', 'email']);
    }

    public function actions(): array
    {
        return [InviteUser::class, ResendInvitation::class, SendPasswordResetLink::class];
    }
}
