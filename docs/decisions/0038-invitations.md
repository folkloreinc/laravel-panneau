# 0038: Invitations, with a link where the user chooses their password

- Status: accepted
- Date: 2026-12-04
- Issue: [#411](https://github.com/folkloreinc/laravel-panneau/issues/411), with [folkloreinc/panneau-js#647](https://github.com/folkloreinc/panneau-js/issues/647) for the protocol and the page of the app
- Amended by: [0041](0041-users-that-are-not-eloquent-models.md): the address is unmarked by the user's own `markEmailAsUnverified()`, so users that aren't Eloquent models can be invited

## Context

Adding someone to an admin means creating their user with a password ([decision 0036](0036-user-command.md)) and telling them what it is, by another channel. A user should rather get an email with a link where they choose their password, as the password reset does ([decision 0016](0016-password-reset-and-email-verification.md)). The command does it now; the resource of users, with an "Invite" action, comes next.

Two questions decide the design: how to tell a user that hasn't accepted from one that has, without a column on the sites' users, and what the token of the link is.

## Decision

- **`panneau.auth.invitations`**, off by default, in the `panneau` mode: the definition has `auth.invitations: true`, and `POST {path}/api/auth/invitation` exists, only then. `panneau.auth.invitation_expire` is the life of a link, in minutes: 7 days by default.
- **One operation, `Panneau\Auth\Invitations`** (internal), which the command and the action of the resource call: `invite(email, name, ?inviter, ?roles, ?grants)` creates the user with the action of `panneau.auth.create_user_using` and a random password nobody knows, gives the roles and grants, and sends `Panneau\Auth\Notifications\Invitation`: who invited them, the name of the admin, a link to `{path}/auth/invitation?token=…&email=…`, and when it expires. Inviting a user that hasn't accepted sends them a new link; one that has accepted is an error that says to send a reset link. The email goes through `panneau.auth.mailer` and `mail_from` ([decision 0037](0037-mailer-of-panneaus-emails.md)).
- **A user that hasn't accepted is one whose address isn't verified,** on `MustVerifyEmail` and Laravel's `email_verified_at` column: no column of Panneau's. The invitation unmarks the address of the new user (the default creation marks it, since whoever creates a user typed it), and accepting marks it, since the link proved it. Invitations need a user model that implements `MustVerifyEmail`, and say so otherwise.
- **The token is encrypted with the key of the app, like the email verification's, not a token of the password broker.** It holds the id of the user, a hash of their address, a hash of the hash of their password, and its expiry. Accepting sets the password, so a link works once. The issue asked for a token of the broker, with its own expiry, but the broker's tokens share one table, one row per address: a "Forgot your password?" of the invited user would replace their invitation, the reset's link would be good for the 7 days of an invitation, and `auth:clear-resets`, which some sites schedule, deletes every token older than the reset's expiry, invitations included. An encrypted token needs no table, has its own expiry, and is checked only by the invitation.
- **A second invitation doesn't end the first:** each link works until it expires, or until one of them is accepted. Ending them would mean changing the user's password, and a user whose address isn't verified may have one, on a site without email verification.
- **`POST {path}/api/auth/invitation`** takes `{ "token", "email", "password" }`, outside the authentication and the context, limited by the `panneau-auth` limiter. It sets the password with the action of `panneau.auth.reset_password_using` (`AdminUsers::setPassword()`), marks the address as verified (and dispatches `Verified`), logs the user in on the session of the guard, and answers `204`. A link that expired, was used, is for another address, or is for a user the `viewPanneau` gate refuses, gets what an invalid token of the reset gets: a `422` with the error on `email`. Its message is the invitation's own, "This invitation link is invalid or has expired.". A password the rules of the action refuse is a `422` on `password`, and the link still works.
- **Who invites:** the command, and from the app the users that the `invitePanneauUsers` gate allows (`Invitations::allows()`), which the action of the resource of users will check. The project defines it; the roles module answers it for the roles with that permission, or `*`; otherwise nobody can.
- **No new command:** `panneau:user create --invite` invites rather than asks for a password, and `panneau:user reset --send` on a user that hasn't accepted sends a new invitation, even without the password reset.

## Consequences

- A site creates its first admin with `php artisan panneau:user create ada@example.com --name=Ada --role=admin --invite`, who chooses their password from the link.
- On a site without email verification, the users whose address was never verified count as not having accepted: `reset --send` sends them an invitation rather than a reset link, and inviting their address again sends one. Accepting it sets their password and verifies their address, as a reset by email would.
- The protocol's part, the key of the definition and the operation, is [folkloreinc/panneau-js#647](https://github.com/folkloreinc/panneau-js/issues/647). The contract tests follow the `openapi.json` of `@panneau/protocol`, so they need that operation.
