# 0037: Panneau's emails go through the site's mailer, or one of their own, and say when they go nowhere

- Status: proposed
- Date: 2026-12-04
- Issue: [#410](https://github.com/folkloreinc/laravel-panneau/issues/410)

## Context

Panneau's emails, the password reset and the email verification ([decision 0016](0016-password-reset-and-email-verification.md)), and the invitations to come, go through the site's default mailer. A site that sends email has nothing to set up. But small projects have no email service of their own: their default mailer in production is `log`, or isn't configured, and the reset email is never sent, without a word.

## Decision

- **`panneau.auth.mailer`**, null by default: the site's default mailer. A name of the mailers of `config/mail.php` sends Panneau's emails through that one: a small project points it to a shared mailer (a Mailgun domain).
- **`panneau.auth.mail_from`**, null by default: the site's `mail.from`. An address and a name (`mail.from.name` without one), since a shared mailer sends from its own domain, with the name of the site.
- **Every notification of `Panneau\Auth\Notifications` uses them,** through one trait on their `toMail()`, `SendsThroughPanneauMailer`, which a notification added later uses too. A `Mailable` returned by `toMailUsing()` gets the mailer, and the sender when it has none. The site's own emails, mailers and `mail.from` are left alone.
- **Emails that go nowhere are reported:** with the password reset or the email verification on, outside the `local` and `testing` environments, a mailer that doesn't exist, or whose transport is `log` or `array`. `panneau:user reset --send` fails with a message that names the mailer and why ([decision 0036](0036-user-command.md)), and the first email of a process logs it as a warning. The email is still handed to that mailer: the warning doesn't stop anything.

## Consequences

- A small project sends Panneau's emails with two keys and a mailer in `config/mail.php`, without changing its own mail setup.
- A misconfigured mailer shows in the logs, and `panneau:user reset --send` is the test of the email of a site.
- Only the configured transport is checked: a `failover` or `roundrobin` mailer whose mailers are all `log` isn't reported.
