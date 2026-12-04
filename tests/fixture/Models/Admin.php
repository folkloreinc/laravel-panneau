<?php

namespace TestApp\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A user of a separate guard, `admins`, with its own table, as an admin whose users aren't the
 * site's.
 */
class Admin extends Authenticatable
{
    use Notifiable;

    protected $table = 'admins';

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];
}
