# 0036: One command for the users of an admin, on the guard's user provider and Fortify's actions

- Status: proposed
- Date: 2026-12-04
- Issue: [#409](https://github.com/folkloreinc/laravel-panneau/issues/409)
- Amended by: [0041](0041-users-that-are-not-eloquent-models.md), for users that aren't Eloquent models: listing and deleting go through a `UserStore`, and the site's actions get any user

## Context

The only command for the users of an admin was `panneau:role` ([decision 0014](0014-roles-module.md)). Sites created their first admin, changed a password or deleted a user in tinker, or wrote the same command again. And when a site's email is broken, nobody can reset a password: the "Forgot your password?" email never arrives.

The users of an admin aren't always the site's: `panneau.auth.guard` can be a separate guard, with its own user provider and model ([decision 0005](0005-auth.md)). Their models differ too: some sites have more columns to fill when a user is created.

## Decision

- **One command, `panneau:user`, with an action:** `list`, `create`, `edit`, `delete` and `reset`. Without an action, a menu (Laravel Prompts). Every action runs without interaction when its arguments and options are given, for scripts: a password is then generated (`--generate`) and shown once, since a password typed on the command line stays in the shell's history. `panneau:role` is removed: `--role` and `--grant` on `create` and `edit` do what it did, with the same checks, made before anything is saved.
- **Users are read through the user provider of `panneau.auth.guard`** (`retrieveById()`, `retrieveByCredentials()`), by id or email. Listing and deleting need an Eloquent provider, since a `UserProvider` can do neither. Deleting a user removes their roles and grants with the roles module.
- **Users are saved by Fortify's actions,** as the account page and the reset save them ([decisions 0016](0016-password-reset-and-email-verification.md) and [0018](0018-account-endpoints.md)): `panneau.auth.create_user_using` (`CreatesNewUsers`, new) creates them, `update_profile_using` saves a new name or email, and `reset_password_using` sets a new password without the current one. A site points them to its own actions; Panneau's defaults save Eloquent users of the guard's provider, with passwords that follow `Password::defaults()`. The default creation marks the address verified: whoever creates the user typed it.
- **`reset` makes a link to the page of the app,** with a token of the broker of `panneau.auth.passwords`, as the "Forgot your password?" email does: the way in when the email is broken. `--send` sends Panneau's email instead, which also tests the site's email. It needs the `panneau` mode with `password_reset`; in the `external` mode, it says to set a password with `edit --password`. A user the `viewPanneau` gate refuses gets no link, since the reset would refuse them.
- **The logic is in classes, not in the command,** for the invitations and the resource of users that come next: `Panneau\Auth\AdminUsers` (finding, listing, creating, saving and deleting users), `Panneau\Auth\PasswordResetLinks` (the links and the email of the reset, which the "Forgot your password?" route now uses too) and `RoleManager::assign()`. They are internal: their public API is the command and the config.

## Consequences

- A site creates its first admin with `php artisan panneau:user create ada@example.com --name=Ada --role=admin`, on a separate guard as on the site's.
- `panneau:role` is gone (5.0 is in alpha): `panneau:role ada@example.com admin --grant=stats.view` becomes `panneau:user edit ada@example.com --role=admin --grant=stats.view`.
- A site whose users have more to fill on creation sets `panneau.auth.create_user_using` to its Fortify `CreateNewUser`, which gets a `password_confirmation` as it expects.
