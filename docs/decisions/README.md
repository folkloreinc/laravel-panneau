# Decisions (Laravel)

Laravel-specific decision records for Panneau 5. Shared decisions (versioning, protocol, validation, permissions, auth, migration…) are in [`panneau-js/docs/decisions`](https://github.com/folkloreinc/panneau-js/tree/v5.x/docs/decisions).

A decision is proposed in its pull request, and `accepted` when that pull request is merged, or, when the code comes in later pull requests, once what it decides is merged. A later decision that amends one is named on the earlier record ("Amended by"), and a correction or a precision can be a short dated note in place (a `Note:` line, with its date).

| # | Decision | Status |
|---|---|---|
| [0001](0001-reference-implementation.md) | `laravel-panneau` is the reference implementation of the protocol | Accepted |
| [0002](0002-secure-by-default.md) | Secure by default | Accepted |
| [0003](0003-resources.md) | Resources are backed by repositories, with no item contract | Accepted; a note of 2026-12-10 corrects the `laravel-folklore` adapter and `jsonResource()` |
| [0004](0004-install-command.md) | `panneau:install` replaces the generated boilerplate | Accepted |
| [0005](0005-auth.md) | Auth modes and guards | Accepted; a note of 2026-12-10: `panneau:install` doesn't create a guard |
| [0006](0006-supported-versions.md) | PHP 8.3+ and Laravel 12+ | Accepted |
| [0007](0007-direct-uploads.md) | Panneau owns direct uploads | Accepted; media items from an upload are settled by 0009 |
| [0008](0008-field-preparation.md) | Fields prepare their values before the repository saves them | Accepted |
| [0009](0009-media-libraries.md) | Media libraries are resources | Accepted; a `media` field on several libraries follows [panneau-js decision 0027](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0027-media-picker.md) ([#95](https://github.com/folkloreinc/laravel-panneau/issues/95)) |
| [0010](0010-global-search.md) | The global search goes through the repositories, and through Scout for searchable models | Accepted |
| [0011](0011-slug-checks.md) | Slugs check their value through the repository, and saving checks it again | Accepted |
| [0012](0012-embeds-and-more-field-types.md) | Embeds come from an allowlist of oEmbed providers, and saving resolves them again | Accepted |
| [0013](0013-upgrade-from-1x.md) | The upgrade from 1.x reads the project without running it, and never loses a file | Accepted; amended by [0035](0035-capped-upgrade-and-small-public-api.md) |
| [0014](0014-roles-module.md) | An optional roles module on Policies and the Gate, without spatie/laravel-permission | Accepted; amended by [0033](0033-several-panels.md) and [0036](0036-user-command.md) |
| [0015](0015-current-context.md) | The context is checked param by param, through the repositories, on every request | Accepted |
| [0016](0016-password-reset-and-email-verification.md) | Password reset and email verification send Panneau's own emails, to pages of the app | Accepted |
| [0017](0017-two-factor-authentication.md) | Two-factor authentication on Fortify's trait and actions, required by config, ability or role | Accepted |
| [0018](0018-account-endpoints.md) | The account is saved by Fortify's profile and password actions | Accepted |
| [0019](0019-passkeys.md) | Passkeys on laravel/passkeys | Accepted |
| [0020](0020-oauth-providers.md) | OAuth providers with Socialite, linked to users by their verified email | Accepted |
| [0021](0021-resource-types.md) | Resource types are classes the resource lists, and the item's type picks its fields | Accepted |
| [0022](0022-agents-on-laravel-mcp-and-laravel-ai.md) | Agents on laravel/mcp and laravel/ai, over operations shared with the controllers | Proposed: the assistant isn't built; amended by [0025](0025-five-tools-read-first.md), [0026](0026-agents-as-built.md), [0027](0027-token-lifetime-and-encrypted-confirmations.md), [0028](0028-oauth-for-the-mcp-server.md) and [0029](0029-account-connections.md) |
| [0023](0023-preloading-list-values.md) | Lists read the fields they ask for, and repositories preload what those fields read | Accepted; a note of 2026-12-10 for the `toItem()` of a resource ([#424](https://github.com/folkloreinc/laravel-panneau/issues/424)) |
| [0024](0024-bounded-aggregates.md) | Aggregates computed in memory are opt-in, bounded and rate-limited | Accepted |
| [0025](0025-five-tools-read-first.md) | Five tools for agents, built on one operation each, shipped read first | Proposed: the assistant isn't built; amended by [0026](0026-agents-as-built.md) and [0032](0032-upload-file-tool.md) |
| [0026](0026-agents-as-built.md) | The agents as built: laravel/mcp 1, Sanctum first, plain JSON Schema, and examples | Accepted; amended by [0027](0027-token-lifetime-and-encrypted-confirmations.md), [0028](0028-oauth-for-the-mcp-server.md) and [0029](0029-account-connections.md) |
| [0027](0027-token-lifetime-and-encrypted-confirmations.md) | Agent tokens can expire through Sanctum, and confirmations are encrypted by Laravel | Accepted |
| [0028](0028-oauth-for-the-mcp-server.md) | OAuth for the MCP server, with Passport, beside personal tokens | Accepted; amended by [0029](0029-account-connections.md) and [0030](0030-next-for-the-oauth-guest.md) |
| [0029](0029-account-connections.md) | The connections of the account, and the agents key of the definition | Accepted |
| [0030](0030-next-for-the-oauth-guest.md) | A guest of the OAuth authorization goes to the app with `next` | Accepted |
| [0031](0031-search-words.md) | A search finds every word, in any field, whatever its case and its accents | Accepted |
| [0032](0032-upload-file-tool.md) | A sixth tool, `upload_file`, sends the files of agents to a media library by a signed URL | Accepted |
| [0033](0033-several-panels.md) | Several panels per app, declared with `Panneau::panel()`, configured under `panneau.panels`, and read through the current panel | Accepted; #316 stays open for what it leaves for later |
| [0034](0034-one-traversal-of-nested-fields.md) | One traversal of nested fields, on the server and on the client: fields say what they hold, and every purpose is a visitor | Accepted |
| [0035](0035-capped-upgrade-and-small-public-api.md) | The upgrade from 1.x is capped, and the public API of 5.0 is small | Accepted |
| [0036](0036-user-command.md) | One command for the users of an admin, on the guard's user provider and Fortify's actions | Accepted; amended by [0041](0041-users-that-are-not-eloquent-models.md) |
| [0037](0037-mailer-of-panneaus-emails.md) | Panneau's emails go through the site's mailer, or one of their own, and say when they go nowhere | Accepted |
| [0038](0038-invitations.md) | Invitations, with a link where the user chooses their password | Accepted; amended by [0041](0041-users-that-are-not-eloquent-models.md) |
| [0039](0039-users-resource.md) | A resource of users from `panneau:install`, with the actions of the package | Accepted |
| [0040](0040-install-passkeys.md) | `panneau:install --passkeys` turns passkeys on in one command | Accepted |
| [0041](0041-users-that-are-not-eloquent-models.md) | The users of an admin can be anything a user provider returns, with a `UserStore` for what a provider can't do | Accepted |
| [0042](0042-guided-flows.md) | Guided flows store their runs in a table of Panneau, and each step saves through its resource | Proposed |
| [0043](0043-actions-answer-reviews.md) | Actions answer reviews from `review()`, and read their files with `ActionValues::file()` | Proposed |
