<?php

namespace TestApp\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A user of a separate guard of the admin, with its own table and no `email_verified_at`.
 */
class Admin extends Authenticatable
{
    use Notifiable;

    protected $table = 'admins';

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];
}
