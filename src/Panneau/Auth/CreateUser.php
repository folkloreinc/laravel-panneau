<?php

namespace Panneau\Auth;

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Contracts\Validation\Factory as Validator;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use LogicException;

/**
 * Creates a user of the admin, after Fortify's `CreateNewUser` stub: a name, an email unique in
 * its table and a password that follows `Password::defaults()`, saved hashed on the model of the
 * Eloquent user provider of `panneau.auth.guard` (an `Illuminate\Foundation\Auth\User`), with
 * its address verified when its table has `email_verified_at`. The default of
 * `panneau.auth.create_user_using`: a site can point it to its own Fortify action, such as
 * `App\Actions\Fortify\CreateNewUser`.
 */
class CreateUser implements CreatesNewUsers
{
    public function __construct(
        private readonly Validator $validator,
        private readonly Hasher $hasher,
        private readonly Users $users,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(array $input): User
    {
        $user = $this->users->model();
        if (! $user instanceof User) {
            throw new LogicException(sprintf('The default creation of users saves models of %s: set panneau.auth.create_user_using to an action that creates yours.', User::class));
        }
        $this->validator->make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique($user::class, 'email')],
            'password' => ['required', 'string', Password::default(), 'confirmed'],
        ])->validate();

        $user->forceFill([
            'name' => (string) $input['name'],
            'email' => (string) $input['email'],
            'password' => $this->hasher->make((string) $input['password']),
        ]);
        if ($user->getConnection()->getSchemaBuilder()->hasColumn($user->getTable(), 'email_verified_at')) {
            $user->forceFill(['email_verified_at' => Carbon::now()]);
        }
        $user->save();

        return $user;
    }
}
