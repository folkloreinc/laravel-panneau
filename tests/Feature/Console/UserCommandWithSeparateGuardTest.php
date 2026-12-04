<?php

namespace Panneau\Tests\Feature\Console;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use TestApp\Models\Admin;
use TestApp\Models\User;

/**
 * `panneau:user` (#409) on a separate guard of the admin, with its own model, table and password
 * broker: the site's users are left alone.
 */
class UserCommandWithSeparateGuardTest extends UserCommandTest
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('auth.guards.panneau', ['driver' => 'session', 'provider' => 'admins']);
        $app['config']->set('auth.providers.admins', ['driver' => 'eloquent', 'model' => Admin::class]);
        $app['config']->set('auth.passwords.admins', ['provider' => 'admins', 'table' => 'password_reset_tokens', 'expire' => 60, 'throttle' => 0]);
        $app['config']->set('panneau.auth.guard', 'panneau');
        $app['config']->set('panneau.auth.passwords', 'admins');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('admins', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        // The site's users are left alone
        $this->assertSame(0, User::query()->count());

        parent::tearDown();
    }

    protected function model(): string
    {
        return Admin::class;
    }

    protected function broker(): ?string
    {
        return 'admins';
    }
}
