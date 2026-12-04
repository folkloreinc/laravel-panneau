# 0039: A resource of users from `panneau:install`, with the actions of the package

- Status: proposed
- Date: 2026-12-04
- Issue: [#412](https://github.com/folkloreinc/laravel-panneau/issues/412)

## Context

Every site writes its own resource for the users of its admin, and an admin who wants to add a colleague asks a developer. `panneau:user` ([decision 0036](0036-user-command.md)) and the invitations ([decision 0038](0038-invitations.md)) give the operations: create, invite, roles, reset link. The admin needs them too, without a second copy of their logic, and a site that already has a resource of users needs them without rewriting it.

## Decision

- **`panneau:install --users`** (or yes to its question, asked with the first resource) writes `app/Panneau/Resources/UsersResource.php` and `app/Policies/{Model}Policy.php` for the model of the guard's Eloquent user provider. They are the site's files afterwards, as the other stubs. What the stub holds is decided at install time, as for the policy of the first resource: the roles module adds the `Roles` and `Grants` fields, a `roles` column and a `deleted()` hook; a `MustVerifyEmail` model a read-only `email_verified_at`; a `last_login_at` column a read-only one.
- **The actions are classes of the package,** `final`, in `Panneau\Auth\Actions`, so a site adds them to its own resource in one line, and they follow the operations as they change:
  - `InviteUser` (`invite`, on the resource) asks for a name, an email and, with the roles module, roles, and calls `Invitations::invite()`. It is offered when `Invitations::allows()` says so: the `invitePanneauUsers` gate, with `panneau.auth.invitations`. Choosing roles also needs `roles.assign`, as the `Roles` field does. An address that has accepted is a `422` on `email`.
  - `ResendInvitation` (`resend-invitation`, on a user) calls `Invitations::send()`, on the users that `Invitations::pending()` finds, behind the same gate.
  - `SendPasswordResetLink` (`send-password-reset-link`, on a user) calls `PasswordResetLinks::send()`, with `panneau.auth.password_reset`. It is not offered on a user who hasn't accepted while invitations are on, since the invitation is their way in, and fails on a user the gate of the panel refuses, as `panneau:user reset` does.
  - On each user, the policy of the users answers as for any action, so the gate of the reset link is the site's: the method named after the action, `runAction()` (`users.send-password-reset-link` with the roles module), or `update()`. They are item actions, not selections: emails go one user at a time.
  - Off features leave the actions in the definition with `"abilities": { "run": false }`, so the stub lists the three whatever is on.
- **No password from the resource.** The form has no password, and the policy refuses `create()`: users are invited, or created with `panneau:user` when the site has no invitations. Creating a user with a form would need a password, or a second way of inviting.
- **Nobody changes their own roles or grants,** in the `Roles` and `Grants` fields themselves, for every resource that uses them: a value that differs from what the user has, on their own item, is a `422`; the same value, which a form sends with the rest, passes. The field compares the user of the request with the item, by class and id. **Nobody deletes themselves,** in the policy of the stub, since deleting is the policy's decision and the built-in `delete` is final.
- **Deleting a user forgets their roles and grants:** `RoleManager::forget()`, public, called by the `deleted()` hook of the stub and by `AdminUsers::delete()`. A new user who gets the id of a deleted one would otherwise get their roles.
- **The email is unique,** by a server rule of the stub, and saved by the repository, like any field. The account page saves the user's own email through `update_profile_using`; the resource edits other users.

## Consequences

- An admin manages their colleagues without a developer: invite, send the invitation again, send a reset link, edit, delete.
- With the roles module, the role that manages users needs `users.*` (or the permissions it uses), `invitePanneauUsers` to invite, and `roles.assign` to change roles. The policy of the stub lets the invitations through to their own permission, so `invitePanneauUsers` alone decides who invites.
- A site that edits a user's email from the resource keeps their verification: the resource doesn't go through `update_profile_using`, which unverifies it. An invited user whose email changes needs the invitation again.
- The conformance app serves the resource as the command writes it, and a test checks that they stay the same.
