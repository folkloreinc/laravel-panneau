<?php

namespace Panneau\Auth;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Contracts\Validation\Factory as Validator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use LogicException;

/**
 * Creates a user of the admin, after Fortify's `CreateNewUser` stub: a name, an email unique in
 * the table, and a password that follows `Password::defaults()`, saved hashed on the Eloquent
 * model of the user provider of `panneau.auth.guard`. A user that verifies its address
 * (`MustVerifyEmail`) is created verified: whoever creates it typed the address. The default of
 * `panneau.auth.create_user_using`: a site whose users have more to fill points it to its own
 * Fortify action.
 */
class CreateNewUser implements CreatesNewUsers
{
    public function __construct(
        private readonly Validator $validator,
        private readonly Hasher $hasher,
        private readonly AdminUsers $users,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return Authenticatable&Model
     */
    public function create(array $input): Model
    {
        $provider = $this->users->provider();
        if (! $provider instanceof EloquentUserProvider) {
            throw new LogicException('The default creation of users saves Eloquent users: set panneau.auth.create_user_using to an action that creates yours.');
        }
        $user = $provider->createModel();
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
        if ($user instanceof MustVerifyEmail) {
            $user->forceFill(['email_verified_at' => Carbon::now()]);
        }
        $user->save();

        return $user;
    }
}
