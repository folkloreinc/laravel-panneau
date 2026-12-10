# 0041: The users of an admin can be anything a user provider returns, with a `UserStore` for what a provider can't do

- Status: accepted
- Date: 2026-12-05
- Issue: [#422](https://github.com/folkloreinc/laravel-panneau/issues/422)
- Amends: [0036](0036-user-command.md) and [0038](0038-invitations.md)

## Context

[Decision 0036](0036-user-command.md) read the users of an admin through the user provider of `panneau.auth.guard`, saved them with Fortify's actions, and left listing and deleting to an Eloquent provider. The code went further than that: it only worked with Eloquent models that extend `Illuminate\Foundation\Auth\User`.

- `AdminUsers` and `AccountController` refused to give the site's own Fortify actions (`reset_password_using`, `update_profile_using`, `update_password_using`) a user of another class, although those actions are the site's code and Fortify itself calls them with the user of the guard, whatever its class. Only the docblocks of Fortify's contracts say `Illuminate\Foundation\Auth\User`, the class of its stubs.
- `panneau:user list` and `delete` needed an `EloquentUserProvider` and a `Model`.
- An invitation unmarked the address of the new user on an Eloquent model only.
- The user was refreshed after an action only when it was a model: another user kept its old name and email.

Sites whose user provider returns something else can't use any of it. The sites built on laravel-folklore are such sites: their provider is its `repository` driver, and their users are entities that wrap a model.

## Decision

- **The site's actions get the user of the guard as it is.** Panneau calls the actions of `create_user_using`, `update_profile_using`, `update_password_using` and `reset_password_using` with whatever the user provider returned. Only Panneau's defaults (`Panneau\Auth\CreateNewUser`, `ResetUserPassword`, `UpdateUserProfileInformation`, `UpdateUserPassword`) need Eloquent users, and their errors say which key to set.
- **After an action, the user is read again:** a model is refreshed, any other user is retrieved again from the provider (`retrieveById()`), since the action may have saved another object than the one Panneau holds, as a repository of entities does.
- **The remember token is renewed through the provider** (`UserProvider::updateRememberToken()`), as Laravel's guards renew it, rather than by `save()` on the user. Every provider saves it already: no new method.
- **A small contract, `Panneau\Contracts\Auth\UserStore`, does what a `UserProvider` can't,** set in `panneau.auth.user_store` (per panel, as the other keys of `auth`). Its default, `Panneau\Auth\EloquentUserStore`, is what Panneau did until now. It has four methods, each for something Panneau does without an action:
  - `all(UserProvider $provider): iterable`, for `panneau:user list`: a `UserProvider` finds a user, but can't list them.
  - `delete(UserProvider $provider, Authenticatable $user): void`, for `panneau:user delete`: Fortify has no action that deletes a user, and a provider can't. Panneau forgets the roles and grants of the user afterwards, with the roles module.
  - `name(Authenticatable $user): ?string` and `email(Authenticatable $user): ?string`: `Authenticatable` has neither, and the app (the definition of the user), the command and the invitation (who invited) show them. The default reads an attribute or a public method without parameters, as before; a site whose users have a first and a last name, say, joins them here.

  The provider is given to the methods that need the users of a guard, so that one store serves the guards of several panels, and a store of users of a repository can reach it through its provider.
- **What isn't in the contract:**
  - Creating, renaming and setting a password: Fortify's actions, already in config.
  - Finding a user: `retrieveById()` and `retrieveByCredentials()` of the provider.
  - Unmarking an address as verified, for the invitations ([decision 0038](0038-invitations.md)): the user's own `markEmailAsUnverified()`, which `MustVerifyEmail` has from Laravel 13 and Laravel's trait from 12.x. An Eloquent model of an earlier 12 has its column cleared; another user without the method is an error that names it. Marking it verified on acceptance is already `markEmailAsVerified()` of the user.
  - The resource of users: it reads and saves users through the repository of the resource, which a site chooses ([decision 0039](0039-users-resource.md)); its actions go through `Invitations` and `PasswordResetLinks`, and so through the provider, the actions and the store.
- **An invitation creates the user before it can tell whether they verify their address,** since the class of a user of a provider isn't known before one exists. A new user that doesn't implement `MustVerifyEmail` is deleted again through the store, and the error is the same as before.
- **Panneau knows nothing of laravel-folklore.** Its plugin for Panneau implements `UserStore` and the four actions for its `repository` users, and sets the keys.

## Consequences

- A site whose users are entities of a repository turns the `panneau` mode, `panneau:user`, the reset, the account page and the invitations on with its own actions and a `UserStore`: see "Users that aren't Eloquent models" in [`docs/architecture.md`](../architecture.md).
- Two-factor authentication still needs Eloquent users (`TwoFactorController`, on Fortify's `TwoFactorAuthenticatable`): it isn't part of this change.
- `panneau.auth.user_store` is a new key, whose default keeps the Eloquent behaviour: a site with Eloquent users changes nothing.
