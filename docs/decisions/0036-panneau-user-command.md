# 0036: One command for the users of the admin, through the guard's provider and Fortify's actions

- Status: proposed
- Date: 2026-12-04
- Amends: [0014](0014-roles-module.md)
- Issue: [#409](https://github.com/folkloreinc/laravel-panneau/issues/409)

## Context

The only command for the users of an admin was `panneau:role`, for the first admin ([decision 0014](0014-roles-module.md)). Creating a user, changing a password or deleting someone was done in tinker, or with a command that each site wrote again. A site whose email is broken had no way to give someone a password reset link. User models differ from site to site, and an admin can have a separate guard with its own model.

## Decision

- **One command, `panneau:user`, with an action:** `list`, `create`, `edit`, `delete` and `reset`, and a menu (Laravel Prompts) without one, rather than a command per task. Every action runs without interaction when its arguments and options are given. `panneau:role` is removed: `--role` and `--grant` on `create` and `edit` do what it did, with the same checks, and fail when the roles module is off.
- **The users are those of the user provider of `panneau.auth.guard`**, found by id or by email, so a separate guard works. Listing and deleting need an Eloquent provider.
- **Fortify's contracts do the saving,** as on the account page ([decision 0018](0018-account-endpoints.md)): a new config key, `panneau.auth.create_user_using` (`CreatesNewUsers`), creates the user; `update_profile_using` saves the name and the email; `reset_password_using` sets the password, which then logs out the browsers the user is remembered in. A site can point each to its own action. Panneau's `CreateUser` follows Fortify's stub on the Eloquent model of the provider, with the address verified when the table has `email_verified_at`. Passwords are typed (hidden) or generated, never given as an option.
- **`reset` is the way in when email is broken:** it prints a link to the app's page with a token of the broker of `panneau.auth.passwords`, or sends Panneau's notification with `--send`, which also tests the site's email. It needs the `panneau` mode with `password_reset`, and a user the `viewPanneau` gate lets in, as the routes of the reset do; in the `external` mode it fails and points to `edit --password`.
- **The logic is in classes that the invitations and the resource of users will reuse,** not in the command: `Panneau\Auth\Users`, `Panneau\Auth\PasswordResetLinks` and `Panneau\Roles\RoleAssignment`, all `@internal` ([decision 0035](0035-capped-upgrade-and-small-public-api.md)). The routes of the reset use `PasswordResetLinks` too.

## Consequences

- A site's `App\Actions\Fortify\CreateNewUser` works as is, for users of `Illuminate\Foundation\Auth\User`; one with other rules (a terms checkbox) needs an action of its own for the admin.
- Sites that called `panneau:role` in scripts or docs call `panneau:user edit {user} --role=… --grant=…`.
- `--invite` on `create` comes with the invitations ([#411](https://github.com/folkloreinc/laravel-panneau/issues/411)).
