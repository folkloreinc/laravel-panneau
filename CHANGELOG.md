# Changelog

All notable changes to `folklore/laravel-panneau` 5.x are documented in this file. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/). The releases of 1.3 and 1.4 are on [GitHub](https://github.com/folkloreinc/laravel-panneau/releases).

5.0 is released as pre-releases first (`5.0.0-alpha.N`, then beta and RC), each with the `@panneau/*` version it goes with. Until the release candidate, a pre-release can break the previous one: each one says how to upgrade from the previous one. The GitHub release of each version has the details and examples.

## [Unreleased]

## [5.0.0-alpha.50] - 2026-12-21

Goes with `@panneau/*` `5.0.0-alpha.88` or later, for the review step of the parameters dialog (panneau-js decision 0145). An earlier one ignores `review` in the definition, and runs the action without a review.

An action can show what it will do in a table before it runs, and read the file of a parameter sent in the request itself, without direct uploads. A flow step can remove what it kept for a run that ends without finishing.

### Added

- Actions answer reviews ([#471](https://github.com/folkloreinc/laravel-panneau/issues/471), panneau-js decision 0145): an action whose `supportsReview()` is true declares `"review": true`, and a request with `"review": true` validates its parameters and calls `review(Collection $items, ActionValues $values, ActionReview $review)` instead of `handle()`. `ActionReview` holds the columns and the rows of the table (`row()`, `failed()`, `skipped()`), the first `ActionReview::ROW_LIMIT` (500) and the rows to fix past them, with all of them counted in `total`, `blocked()` and `message()`. A review of an action that doesn't answer them, or with `dryRun`, is a `400`.
- `ActionValues::file($key)` gives the file of an action parameter as an `ActionFile` (`name`, `mime`, `size`, `readStream()`, `contents()`), whether it came as a direct upload or in a `multipart/form-data` request: an import works without direct uploads, and so without S3 storage ([#471](https://github.com/folkloreinc/laravel-panneau/issues/471)).
- `FlowStep::cancelled(FlowRun $run)` ([#467](https://github.com/folkloreinc/laravel-panneau/issues/467)), called whenever a run ends without finishing: cancelled by the user, keeping what it saved or deleting it (after `discard()`), expired (in `panneau:expire-flow-runs`, or when an expired open run is read), or cancelled by starting again a flow that can't be resumed. A step removes there what it keeps outside the database for the run, such as a file it staged. It is called once per run, on every step that declares it, the last first, after the run is saved as cancelled (and after `discard()`): the run is cancelled only while it is still open, so two requests, or a request and the command, never both cancel it, and a run that finished is never cancelled. An exception is reported and the run stays cancelled. `panneau:expire-flow-runs` cancels the runs of the flows whose steps declare it one by one, in chunks of 100, without a user (`$run->user()` is null); the others still in one update.

### Fixed

- An action whose `scope()` has `item` but not `selection` refuses a selection by query, or of more than one id, with a `422` on `selection` (`This action takes one item.`), before any item is read or the action runs ([#468](https://github.com/folkloreinc/laravel-panneau/issues/468)). It used to run on up to `actions.sync_limit` items when a request asked for them.

## [5.0.0-alpha.49] - 2026-12-18

Goes with `@panneau/*` `5.0.0-alpha.79` or later, as alpha.48: nothing new on the front. Media fields without an editor (`"transforms": false`) need 5.0.0-alpha.38 or later.

A site can turn off the image editor of its media fields by default, and a resource can give a media field its media with the transform of this use, which Panneau reads itself.

### Added

- `panneau.media.transforms` ([#462](https://github.com/folkloreinc/laravel-panneau/issues/462)), the default of the `media` and `image` fields without `transforms()`: true, as before. False, for a site whose public pages don't render the edits of an image, those fields give `"transforms": false` (no editor, panneau-js decision 0087) and keep no transform: one stored before is left out of the items and dropped on the next save. Unlike `transforms(false)`, their values keep their shape (`{ "id" }`, with the `resource` when the field allows several libraries), and their `crop()` rule and `ratios()` are ignored instead of throwing a `LogicException`: left out of the definition and never checked. A field's own `transforms()` wins. Works with any `@panneau/*` that knows `transforms` (5.0.0-alpha.38 or later).
- Media values read from an item ([#464](https://github.com/folkloreinc/laravel-panneau/issues/464)): `toItem()` or `resolveUsing()` can give a media item with its transform for this use, `{ "id": <media item>, "transform" }` (with its `resource` if it has it), which becomes a `MediaReference` with its transform when the field keeps transforms, and without it otherwise, at every level (groups, blocks, locales, multiple values). It used to give null. `{ "id": null }` is a media that is gone. Objects of the app that aren't media items are read by `Panneau\Contracts\MediaValueReader` (`read(mixed $value): ?Panneau\Media\MediaValue`), which a site binds or decorates (`$this->app->extend(MediaValueReader::class, …)`); the default, `Panneau\Media\DefaultMediaValueReader`, reads objects as media items and the shape above. `read()` must be idempotent. Validation reads what the item stores through it too, so that saving an item unchanged keeps a media held by an object of the app that the user can't view, and an object's own `id` never stands for a stored media.

### Fixed

- A `media` value that is an object of another class than the items of the field's only library (`itemClass()`) gives its `id`, or null, instead of a `500` from the library's repository, and so does one whose `resource` names a library of another class ([#464](https://github.com/folkloreinc/laravel-panneau/issues/464)). A multiple value read by a `toItem()` of the resource's own leaves out its media that are gone, as one read by the field does.

## [5.0.0-alpha.48] - 2026-12-15

Goes with `@panneau/*` `5.0.0-alpha.79` or later, which offers the items that go with an item in the confirmation of its delete. An earlier one still works: it ignores `related` on the delete, which deletes the item alone, as before.

The delete of an item offers the items that go with it: children, dependents, a parent that exists only for it.

### Added

- The items that go with an item, offered with its delete ([panneau-js decision 0137](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0137-deleting-the-items-that-go-with-an-item.md)): `Resource::deletesWith()` returns `DeletesWith` groups, found by a filter of another resource's list on the item (`DeletesWith::filter('events', 'orders')`) or by a closure (`DeletesWith::using()`, which may return a `LengthAwarePaginator` for the total of a large group), with `label()`, `checked()` and `exclusive()`, which leaves out the items that also go with an item outside the selection. The definition then declares the delete `"dryRun": true, "related": true`; its dry run lists, in `related`, the items of each group that the user may delete; a run with `related` deletes the chosen ones that still go with the selection, by the `delete` of their own resource, says why it left out the others (`results` of their group), counts as deleted those that the delete of the selection took with it (a foreign key that cascades), and its `undo` puts back those with a trash. `run_action` of agents takes `related`, and asks for a confirmation when the dry run finds related items. Needs `@panneau/*` 5.0.0-alpha.79 or later to show them; an earlier one deletes the item alone, as before.

## [5.0.0-alpha.47] - 2026-12-14

Goes with `@panneau/*` `5.0.0-alpha.76` or later, which runs guided flows, shows the help of a resource and reads how to connect an agent. An earlier one still works: it ignores the flows, the help, `agents.mcp.oauth` and `agents.mcp.helpUrl`.

Tasks in several steps that the server drives, the help of a resource behind a button, and the site's own instructions to connect an agent.

### Added

- Guided flows ([panneau-js decision 0132](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0132-guided-flows.md), [decisions/0042](docs/decisions/0042-guided-flows.md)): tasks in several steps that the server drives, registered with `Panneau::flows()`. A `Flow` lists `ResourceStep`s, which create, update or collect an item through its resource (its rules, repository, hooks and policy), and `FlowStep`s of the site's own. Runs are stored in `panneau_flow_runs` (`vendor:publish --tag=panneau-flows-migrations`), belong to their user, and expire after `panneau.flows.lifetime`; `panneau:expire-flow-runs` cancels the expired ones. A flow starts from `Widget::flow()`, `MenuItem::flow()`, `Resource::createFlows()` or a `FlowAction`. Off by default: `panneau.flows.enabled`. Needs `@panneau/*` 5.0.0-alpha.76 or later; an earlier one ignores `flows`, `createFlows`, the `flow` menu entries and widgets, and doesn't know the `flow` kind of action.
- `Resource::help(): ?string`, the protocol's `help` of a resource ([panneau-js decision 0134](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0134-the-help-of-a-resource.md)): how the resource works, for the people who use it, in plain text with paragraphs and `- ` lists. `@panneau/*` 5.0.0-alpha.76 or later shows it behind a help button in the header of the list and of the form; an earlier one ignores it. Null, the default, sends nothing.
- The definition says how to connect an agent (#456, [panneau-js decision 0135](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0135-how-to-connect-an-agent.md)): `agents.mcp.oauth` is `true` when the MCP server accepts OAuth (`panneau.agents.mcp.oauth.enabled`, with the routes `Panneau::mcpRoutes()` registered for it), and `agents.mcp.helpUrl` is the new `panneau.agents.mcp.help_url`, the site's own instructions to connect an agent, a path or an absolute URL. Neither is sent otherwise. `@panneau/*` 5.0.0-alpha.76 or later reads them: the account page offers the steps of Claude's connectors with `oauth`, and links to `helpUrl` instead of its own steps; an earlier one ignores them.

## [5.0.0-alpha.46] - 2026-12-14

Goes with `@panneau/*` `5.0.0-alpha.75` or later, which reads `siteUrl` on items, has the `visit` action, and reads `grouping` on a `number` field. An earlier one still works: it ignores both, shows no "View on site" action, and keeps the grouping of the locale.

Items link to their page on the site, a number such as a year can do without a thousands separator, and a boolean can be a switch.

### Added

- `Number::withoutGrouping()`, the protocol's `grouping: false` on a `number` field (panneau-js#693): `Number::make('year')->withoutGrouping()` writes `"settings": { "grouping": false }`, and clients write the number without a thousands separator, in the form and in lists, so a year reads `2026`, not `2,026`. An `@panneau/*` version without the setting ignores it, and keeps the grouping of the locale.
- `Resource::siteUrl(object $item): ?string`, the URL of an item's page on the site (panneau-js#689, [panneau-js decision 0131](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/decisions/0131-the-page-of-an-item-on-the-site.md)): items carry it as `siteUrl` in lists, when read alone and in their header, whatever fields are asked for, and left out when it is null, the default. The app shows a "View on site" action (`visit`) on the items that have one; the resource declares no route and no action. `siteUrl` is reserved: a request that sends it is ignored, a field named `siteUrl` throws when the fields are built, and `visit` joins `show` and `edit` as ids reserved for links. An `@panneau/*` version from before the decision ignores `siteUrl`.
- `Boolean::switch()`, the `switch` widget of a `boolean` field (#446): `Boolean::make('published')->switch()` writes `"settings": { "widget": "switch" }`, the control for a setting that is on or off, instead of `->settings(['widget' => 'switch'])` on each field. A `Boolean` without it is still a checkbox; `switch(false)` writes `"checkbox"`. `@panneau/*` already reads the setting.

## [5.0.0-alpha.45] - 2026-12-11

Goes with `@panneau/*` `5.0.0-alpha.72` or later, as 5.0.0-alpha.44 does: 5.0.0-alpha.72 already reads `collapsed` and `collapsible` on a panel of a sidebar.

A panel of a form's sidebar can start collapsed, or stay expanded under its title.

### Added

- `Sidebar::collapsed()` and `Sidebar::collapsible(false)`, the protocol's `collapsed` and `collapsible` on a panel of a form's sidebar (#442): `collapsed()` starts a panel with a label collapsed, until the user expands it, such as a `usages` panel, which reads nothing while it is collapsed; `collapsible(false)` keeps it expanded under its title. They are sent only when they differ from the defaults (`"collapsed": true`, `"collapsible": false`), and the last call wins. `@panneau/*` already reads both.

## [5.0.0-alpha.44] - 2026-12-10

Goes with `@panneau/*` `5.0.0-alpha.72` or later, as 5.0.0-alpha.43 does. `maxRows` is read from 5.0.0-alpha.71: an earlier one refuses a definition with a table of more than 8 rows.

A dashboard table can have more than 8 rows, or as many as its author gives it.

### Added

- `TableWidget::maxRows(?int)`, the most rows of a dashboard `table`, on resources (`rows()`) or in its data (`using()`) (#431, folkloreinc/panneau-js decision 0128): 8 (`Widget::TABLE_MAX_ROWS`) without it, as before; a positive number to raise or lower it; `null` for no limit, leaving the size of the table to its author. `"maxRows"` in the settings of the table, left out at 8, so existing definitions don't change. Raise it only once the app is on `@panneau/*` 5.0.0-alpha.71 or later: an earlier one refuses a whole definition with a table of more than 8 `rows` (the admin doesn't load), and draws the error of a table whose data has more than 8 rows. The rows of `rows()` are now counted when the definition is built, so `rows()` and `maxRows()` go in any order: a table of more than 8 rows without `maxRows()` throws there rather than at `rows()`, with the same `InvalidArgumentException`.

## [5.0.0-alpha.43] - 2026-12-09

Goes with `@panneau/*` `5.0.0-alpha.72` or later, which reads `control` on a filter and has the `usages` panel. An earlier one still works: it shows the control of such a filter.

Lists answer "where is this item used": a filter named after a relation is applied by that relation, media included, and a filter can do without its control in the toolbar.

### Added

- `Filter::withoutControl()`, a filter without a control in the toolbar of the list: `"control": false` in the definition. It is set by a link to the list (`filter[id]=…`), such as the uses of an item, shows only as a chip while it has a value, and is applied and validated as the others. `@panneau/*` earlier than 5.0.0-alpha.72 shows its control.
- `EloquentRepository` applies a filter named after a `BelongsTo`, `BelongsToMany` or `MorphToMany` relation of the model, declared with a return type, by that relation: `RelationFilter::make('tags')->resource(TagsResource::class)->multiple()` keeps the items related to any of the tags of its value, by their public ids, through the pivot table; `RelationFilter::make('author')` filters by the foreign key. Before, such a filter was a `where` on a column of its name, which a site had to replace in its repository. A filter applied by the site's own repository, and a filter named after a column (`author_id`), don't change.
- `MediaFilter`, a `relation` filter on a media library for a resource whose model uses `HasMedias` of laravel-mediatheque: `MediaFilter::make()->resource(MediasResource::class)` keeps the items that use any of the media of its value (`filter[medias]=med_…`), under any handle. `EloquentRepository` applies it by the model's `medias()` relation, on `medias_pivot`.

### Fixed

- `panneau:user` shows a generated password as it is. One with `<…>` in it (`Str::password()` gives `<` and `>`) was read by the console as a style, and shown without those characters: the password shown didn't work.

## [5.0.0-alpha.42] - 2026-12-09

Goes with `@panneau/*` `5.0.0-alpha.70` or later, which reads the `column` of a filter. An earlier one still works: it ignores it.

A filter can name the column of the list it filters.

### Added

- `Filter::column()`, the column of the list a filter filters, when it isn't the one with the filter's id: `"column"` in the definition. While the filter has a value, the header of that column says so (folkloreinc/panneau-js#667). `@panneau/*` earlier than 5.0.0-alpha.70 ignores it.

## [5.0.0-alpha.41] - 2026-12-08

Goes with `@panneau/*` `5.0.0-alpha.68` or later, which reads `newTab` on `link` actions. An earlier one still works: it opens those links in the same tab.

Lists resolve only the fields they read, through a `toItem()` of the resource's own too, and `link` actions can open in a new tab.

**To upgrade:** add `?array $names = null` to every `toItem(object $item)` of a resource or of a trait its resources use, by hand or with the Rector rule `ResourceToItemRector` (see below).

### Breaking changes

- `Resource::toItem()` gets the fields a list reads: `toItem(object $item, ?array $names = null)`, with the fields asked for, the item's title and image, but those the user can't see, or `null` for every field (an item read alone, a list without `fields`). The default `toItem()` reads only those. A `toItem()` of the resource's own that reads only those no longer resolves every field of every row of a list (#424). **To upgrade:** a `toItem(object $item)` of a resource, or of a trait its resources use, is now a fatal signature error: add `?array $names = null`, by hand or with the Rector rules (`ResourceToItemRector`, see `docs/migration.md`). It still reads every field; to spare lists the others, resolve only the fields of `$names` when it isn't `null`, or pass it to `parent::toItem($item, $names)`. `ResourceType::toItem()` doesn't change.

### Added

- The Rector rule `ResourceToItemRector`, which adds `?array $names = null` to the `toItem(object $item)` of resources and traits (#424).
- `LinkAction::newTab()`, which opens the link in a new tab, without access to the admin, such as the page of an item on the site: `"newTab": true` in the definition (folkloreinc/panneau-js#640). `@panneau/*` earlier than 5.0.0-alpha.68 opens the link in the same tab.

## [5.0.0-alpha.40] - 2026-12-05

Goes with `@panneau/*` `5.0.0-alpha.64` or later, as 5.0.0-alpha.39 does: the protocol doesn't change.

The users of an admin that aren't Eloquent models: 5.0.0-alpha.39 refused them, so `panneau:user`, the reset of the app, the account page and the invitations failed on a site whose users are the entities of a repository.

**To upgrade:** nothing changes for users that are Eloquent models. A site whose users are something else (entities of a repository) sets its own Fortify actions and `panneau.auth.user_store` (see below).

### Added

- `panneau.auth.user_store`, a `Panneau\Contracts\Auth\UserStore` for what Panneau does on the users of an admin that a user provider can't: list them (`panneau:user list`), delete one (`panneau:user delete`), and read their name and email (the app, the command, the invitations). Its default, `Panneau\Auth\EloquentUserStore`, does what Panneau did. With it and the site's own Fortify actions, the users of an admin can be anything a user provider returns, such as the entities of laravel-folklore's `repository` provider (decision 0041, #422).

### Fixed

- The site's own actions of `panneau.auth.reset_password_using`, `update_profile_using` and `update_password_using` get the user of the guard whatever its class: Panneau no longer refuses a user that isn't an `Illuminate\Foundation\Auth\User`, so the reset of the app, `panneau:user edit`, the account page and accepting an invitation work with users that aren't Eloquent models. After an action, a user that isn't a model is read again from the provider. A new password renews the remember token through the provider's `updateRememberToken()`, and an invitation unmarks the address with the user's own `markEmailAsUnverified()` (#422).

## [5.0.0-alpha.39] - 2026-12-05

Goes with `@panneau/*` `5.0.0-alpha.64` or later, which has the page of an invitation and the `acceptInvitation` operation of the protocol: with an earlier version, the link of an invitation opens no page.

The users of an admin: one command for them, `panneau:user`, a mailer for Panneau's emails, invitations, a resource of users from `panneau:install`, and passkeys turned on in one command. Everything but the command is off until a project turns it on.

**To upgrade:** `panneau:role` is removed: `php artisan panneau:role ada@example.com admin --grant=stats.view` becomes `php artisan panneau:user edit ada@example.com --role=admin --grant=stats.view`.

### Added

- `panneau:user`, one command for the users of an admin (decision 0036): `list`, `create`, `edit`, `delete`, and `reset`, which prints a link to the reset page of the app or emails it with `--send`. A menu without an action; every action runs without interaction when its arguments and options are given (`--generate` makes a password and shows it once). Users are read through the user provider of `panneau.auth.guard`, so a separate guard works, and saved by Fortify's actions: `update_profile_using`, `reset_password_using`, and the new `panneau.auth.create_user_using` (`CreatesNewUsers`), whose default `Panneau\Auth\CreateNewUser` creates an Eloquent user of the guard's provider, with a password that follows `Password::defaults()` and its address verified. A new password, from `edit` or from the reset of the app, renews the remember token, which logs out the browsers remembered with the old one (#409).

- `panneau.auth.mailer` and `panneau.auth.mail_from`, null by default (the site's default mailer and `mail.from`): the mailer and the sender of every email of `Panneau\Auth\Notifications`, for a project without an email service of its own that sends them through a shared mailer. The site's own emails are left alone (decision 0037, #410).
- Invitations (decision 0038, #411): with `panneau.auth.invitations`, in the `panneau` mode, `php artisan panneau:user create {email} --name=… --invite` creates the user with a random password nobody knows and emails them a link to `{path}/auth/invitation` (`Panneau\Auth\Notifications\Invitation`), where they choose their password. `POST {path}/api/auth/invitation` sets it with `reset_password_using`, verifies the address and logs them in; the definition has `auth.invitations`. A link lasts `panneau.auth.invitation_expire` minutes (7 days) and works once. `reset --send` on a user that hasn't accepted sends a new invitation. The `invitePanneauUsers` gate says who can invite from the app; the roles module answers it. Invitations need a user model that implements `MustVerifyEmail`: a user that hasn't accepted is one whose address isn't verified.
- A resource of the users of the admin (decision 0039, #412): `panneau:install --users`, or yes to its new question, writes `UsersResource` and the policy of the users, for the model of the guard's Eloquent user provider. Its list has the name, the email, the roles, when the address was verified and the last login when the model has them; its form the name, the email and, with the roles module, the `Roles` and `Grants` fields. No password is shown or set: the policy refuses `create()`, and nobody deletes themselves. Its actions are classes of the package, which a site adds to its own resource in one line: `Panneau\Auth\Actions\InviteUser` (with `panneau.auth.invitations`, behind the `invitePanneauUsers` gate), `ResendInvitation` for a user who hasn't accepted, and `SendPasswordResetLink` (with `panneau.auth.password_reset`, behind the policy). `RoleManager::forget()` removes the roles and grants of a deleted user.
- The `Roles` and `Grants` fields refuse a change to the user's own roles or grants, with a `422` (#412).
- `panneau:install --passkeys`, and a question of the interactive install in the `panneau` mode, turns the passkeys on (decision 0040, #413): it adds `PasskeyUser` and `PasskeyAuthenticatable` to the user model of `panneau.auth.guard`, publishes the migration of `laravel/passkeys` when its table doesn't exist, sets `panneau.auth.passkeys` to `true`, and shows what to check in `passkeys.relying_party_id` and `passkeys.allowed_origins`. Run again, it changes nothing.
- A warning when Panneau's emails go nowhere: with the password reset or the email verification on, outside the `local` and `testing` environments, a mailer that doesn't exist, or whose transport is `log` or `array`, is logged as a warning once, and `panneau:user reset --send` fails with a message that names the mailer (#410).

### Breaking changes

- `panneau:role` is removed: `--role` and `--grant` of `panneau:user create` and `panneau:user edit` do what it did, with the same checks (#409). **To upgrade:** replace `panneau:role {user} {roles*} --grant=…` with `panneau:user edit {user} --role=… --grant=…`, one `--role` per role.

## [5.0.0-alpha.38] - 2026-12-04

Goes with `@panneau/*` `5.0.0-alpha.63` or later, whose protocol the tests now follow: earlier versions read `"open": "show"` as a value they don't know, and open the items in their form.

The page of an item (panneau-js decision 0123): a resource whose items open a page of their own, with widgets about the item, a period and its fields or not, and the routes that serve its header and the data of its widgets, found and authorized as the item.

**To upgrade:** nothing to change. A project that opens the items of a resource on a dashboard page with one param (`Open::page()`) only to show that item's statistics can move to `show()`: see "The page of an item" in `docs/architecture.md`.

### Added

- The page of an item (panneau-js decision 0123): `Resource::open()` can return `'show'`, and `Resource::show(ResourceShow $show)` describes the page, as `list()` describes the list: `widgets()` (an array or a closure, per user), `period()` and `fields(false)`. The definition writes `"open": "show"` and the `show` of the user; untouched, it is the read-only page of the item's fields. Mistakes are reported when the definition is built: a `show()` on a resource whose items don't open their page, its widgets checked as those of a dashboard, and items that open their page without a `show` route. `Open::page()` stays, for pages that aren't the item's own (#406).
- `GET {api}/resources/{resource}/{id}/widgets/{widget}`: the data of a widget of the page of an item, with its period. The item is found and authorized as `GET {api}/resources/{resource}/{id}` finds it, and given to the widget (`WidgetRequest::$item`, `$itemId`) and to its ability, so a widget can be refused for one item (a `404`): a method of the policy of the items (`->can('viewStats')`) decides per item, and a Gate ability or a closure takes the item as optional (`?Post $post = null`, `?Post $item`), since the definition checks it without one; one that requires it fails the definition with a `LogicException`. A user who can't view the resource at all gets a `404` for any id, never a `403`. The cache of a widget is kept per item and period (#406).
- `GET {api}/resources/{resource}/{id}/header`: the header of an item, which the page reads with `fields(false)`: its `id`, `version`, `abilities`, type, title and the fields that the URLs of its link actions name, found and authorized as the item. The `show` resource route registers both new routes (#406).
- `Panneau\Contracts\Repositories\FindsItemHeaders`: a repository whose `find()` is costly gives a light `findHeader($id, $scope, $fields)`, which the header and the widgets of the page of an item use instead; its item goes through the same scope and policies. An `EloquentRepository` builds it with `findWithout($id, $scope, $columns)`, on its scoped query, which loads every column but the heavy ones it names. While the item is checked, a plain read of a column left out (`$post->body`, `$post['body']`) throws, whatever handler the app gives Eloquent, instead of reading as null; any other read (`isset()`, `??`, `toArray()`, a class cast…) may see it as missing, and the data of the widgets gets the item outside the check, so leave out no column that a policy, an ability or the data of a widget reads. The header of such an item has no `version` (#406).
- `Panneau\Exceptions\SourceUnavailableException`: a source that fails, thrown from the data of a widget or from a repository, is a `503` problem, "A source of data is unavailable for now." (#406).

## [5.0.0-alpha.37] - 2026-12-04

Goes with `@panneau/*` `5.0.0-alpha.57` or later, as 5.0.0-alpha.36 does: the protocol's schemas don't change. The two new rules are rules a client doesn't know yet, which the protocol lets it ignore: until `@panneau/*` adds them, only the server checks them.

Date rules: `beforeOrEqual()` and `afterOrEqual()`, and a partial update that checks a rule naming another field (`after(field: 'start')`, `postalCode(field: 'country')`) against the item's stored value of that field.

**To upgrade:** nothing to change. A partial update (an inline edit, a `PATCH` of one field) that puts a date out of order with the stored value of the field its rule names, or a postal code that doesn't match the stored country, is now refused with a `422`, as the full form refuses it.

### Added

- `beforeOrEqual()` and `afterOrEqual()` on fields: portable date rules like `before()` and `after()`, against a date or another field (`afterOrEqual(field: 'closes')`), with a `message` and a `mode`. The definition sends `{ "rule": "afterOrEqual", "value": { "field": "closes" } }`; the server checks them with Laravel's `after_or_equal` and `before_or_equal`. They are new to the protocol: `@panneau/*` ignores them until it knows them, so only the server checks them for now (#403).

### Fixed

- A partial update compares a date with the item's stored value of the field its rule names (`after(field: 'start')`) when the update doesn't send that field, as the protocol says for every partial update: an inline edit or a `PATCH` of one date could save it out of order. `postalCode(field: 'country')` reads the stored country the same way (#403).

## [5.0.0-alpha.36] - 2026-12-02

Goes with `@panneau/*` `5.0.0-alpha.57`, as 5.0.0-alpha.35 does: this release changes nothing in the protocol.

One traversal of nested fields (decision 0034, #341): rules, extraction, preparation, the JSON form, references and the examples of `describe` walk the values of the fields that hold fields the same way, so a field type behaves in a group, in a block or in a localized list of blocks as it does at the top of a form. A field type of a plugin says what it holds with `NestsFields`, and that its values reference items with `ReferencesItems`.

**To upgrade:** a project that only declares resources and uses the built-in fields has nothing to change. Then:

- a project that requires `folklore/laravel-folklore` needs `2.0.0-alpha.20` or later: this package conflicts with the earlier alphas of 2.0, whose `Blocks` overrides the methods that are now `final`, so Composer keeps 5.0.0-alpha.35 until then;
- a field type of the project that overrides `serialize()`, `collectRules()`, `extract()` or `prepare()` moves to the hook for one value: `serializeValue()`, `collectNestedRules()`, `extractValue()` or `prepareValue()`; a subclass of `Group` or `Repeater` deletes the loops over its own fields, its calls to `Form::rules()`, `Form::extract()` and `Form::prepare()`, and its `prepareAbsent()`;
- a field type that overrides `localized()` adds the `bool $strict = false` parameter;
- a subclass of `Repeater` that read `$this->types` or called `fieldsOfBlock()` reads `fieldSets()` or `levels()`;
- code that called `MediaReferences::references()` or `queueMedia()` calls the field's `withReferences()` and `queueReferences()` for each value, or serializes the item.

### Breaking changes

- `Field::serialize()` is `final` and runs the traversal of nested fields: each locale of a localized field, then each value of the fields it holds, at every level. `Group` and `Repeater` no longer recurse in `serializeValue()`; a field that holds fields gets its value there rebuilt from them, already serialized (decision 0034, #341). **To upgrade:** a field type that overrides `serialize()` overrides `serializeValue()` instead, which gets one value (one locale); a subclass of `Group` or `Repeater` that serialized its fields in `serializeValue()` deletes that loop. This package now conflicts with `folklore/laravel-folklore` before `2.0.0-alpha.20`, whose `Blocks` overrides `serialize()`.
- `Field::collectRules()`, `extract()` and `prepare()` are `final`: rules, extraction and preparation run the traversal of nested fields, at every level. `collectRules()` adds the rules of one value, and the object of locales of a localized field is the traversal's. `Group` and `Repeater` no longer call `Form::rules()`, `Form::extract()` and `Form::prepare()` in `collectNestedRules()`, `extractValue()` and `prepareValue()`, and no longer define `prepareAbsent()`: a field that holds fields gets its value in `extractValue()` and `prepareValue()` rebuilt from them, and the traversal tells every field under an absent value. `ValidationContext::$locale` is the locale of the value being validated. `Form::rules()`, `extract()`, `prepare()` and `validate()` keep their signatures (decision 0034, #341). **To upgrade:** a field type that overrides `collectRules()` moves its rules to `collectNestedRules()`, which gets one value and reads `$context->locale` (as `Slug` and `Relation` now do); one that overrides `extract()` or `prepare()` overrides `extractValue()` or `prepareValue()`; a subclass of `Group` or `Repeater` deletes its calls to `Form::rules()`, `Form::extract()` and `Form::prepare()` and its `prepareAbsent()`, and keeps what it does to its own value. Code that called `collectRules()` on a localized field for all its locales calls `Form::rules()`.
- References are the fields' own: `Relation`, `Media` (and `Image`) and `Link` implement `ReferencesItems`, and `ItemSerializer` runs two visitors of the traversal, the same way at the top of an item and at every level, where it had its own walk and a closed list of field types. `MediaReferences::references()` becomes `mediaReferences()`, and with `queueMedia()` takes one value, never the object of locales of a localized field; `MediaReferences::reference()` (a media) is no longer public, and `reference()` is now the reference to an item of a resource. `ItemSerializer::serialize()`, `preload()` and `reference()` keep their signatures (decision 0034, #341). **To upgrade:** code that called `MediaReferences::references()` or `queueMedia()` with the whole value of a localized field calls the field's `withReferences()` and `queueReferences()` for each locale, or serializes the item.
- `Repeater::fieldsOfBlock()`, added in 5.0.0-alpha.35 and internal since, is removed: `levels()` gives the fields of each block of a value. `Repeater::$types` is private: a subclass says what its blocks hold with `types()` or `fieldSets()` (#341, #345). **To upgrade:** a subclass that read `$this->types` or called `fieldsOfBlock()` reads `fieldSets()` or `levels()`.
- `Field::localized()` gains a second parameter: `localized(bool $localized = true, bool $strict = false)` (decision 0034, #341). **To upgrade:** a field type that overrides `localized()` adds the `bool $strict = false` parameter to its signature.

### Changed

- `Form::rules()`, `Form::extract()`, `Form::prepare()` and `ValidationContext::nested()` are internal: a field doesn't call them for the fields it holds, the traversal of nested fields walks them (decision 0034, #341). Nothing to change in a project: the traversal is documented in `docs/architecture.md` ("Fields that hold fields"), with the paths, how the values of a localized field are read, and the two contracts of a field type of a plugin.
- `describe` gives the examples of the fields that any field holds, from `NestsFields::fieldSets()`: those of a container of a plugin that is neither a `Group` nor a `Repeater` were missing. A `Repeater` reads its blocks, and the rule of their `type`, from `fieldSets()`: a subclass that builds its block types there has them in its rules, its values and its JSON form without calling `types()`; it still gives their definition in `typeDefinition()` (decision 0034, #341).
- The fields of a localized group or repeater saved as `null`, without an object of locales, are told that their values are gone at `{path}.*.{field}`, for every locale; they were told at `{path}.{field}`, where a localized group keeps nothing (#341).
- An entry of a repeater that isn't a block (a scalar) is left out when the list is serialized; it was serialized as a block without values. Validation refuses such an entry (#341).
- A value of a localized field that isn't keyed by a configured locale is serialized as one value, for every field type: a text stored before the field was localized, a list (a localized multiple `media` stored as a list was serialized entry by entry, as if each were a locale), an object with none of the locales. An empty array, and an object with a configured locale among its keys, are keyed by locale, and every key is kept. `localized(strict: true)` reads every array as keyed by locale (decision 0034, #341).
- The internals of `EloquentRepository`, `MediathequeRepository`, `ResourceRegistry` and `Filter` are marked `@internal`, with no change of behaviour. What stays public is listed under "Public API" in `docs/architecture.md`: the methods of the repositories' contracts, `EloquentRepository::for()` and the documented methods to override (`fill()`, `slugQuery()`, `searchedColumn()`, `scoutSearch()`, `searchesWithScout()`, `maxAggregatedInMemory()`, `aggregateColumn()`, `aggregatedColumns()`, `truncatedDate()`, and `ingest()` and `replace()` of `MediathequeRepository`), `all()`, `find()`, `resolve()`, `repository()` and `mediaLibraries()` of `ResourceRegistry`, and the builders of filters (#386).

### Added

- `Panneau\Contracts\Fields\ReferencesItems`: a field type whose values reference items implements `queueReferences($value, $references)` and `withReferences($value, $references)`, for one value, and gets its references at every level, found at once for a page of items. `Panneau\Contracts\Resources\References` is what it finds them with: `resource()`, `queue()`, `item()`, `reference()`, `queueMedia()`, `mediaReferences()` and `hasScope()`. A field of a plugin that holds references, and a container of a plugin (`NestsFields`) that holds a relation, a media or a link, are now converted, which only `Group` and `Repeater` were (decision 0034, #341).
- The contract of a field that holds fields, `Panneau\Contracts\Fields\NestsFields`: `fieldSets()` gives the sets of fields it can hold (`FieldSet`), and `levels($value)` those of one value (`FieldLevel`). The trait `Panneau\Fields\Concerns\WalksFieldSets` gives `levels()` from `fieldSets()`, so a container of a plugin only says what it holds. `Group` and `Repeater` implement it. The traversal that walks them (`Panneau\Fields\Traversal\Traversal`, internal) is there, and nothing uses it yet: rules, extraction, preparation, serialization and references move to it in the next pull requests (decision 0034, #341).
- `localized(strict: true)`: every array read from an item is keyed by locale, for a localized field whose value has a key that is also a configured locale (the `id` of a relation, with Indonesian). Without it, a stored value that isn't keyed by a configured locale will be read as one value. (decision 0034, #341).

### Removed

- The extensions of the upgrade from 1.x, experimental in 5.0.0-alpha.35, are removed for now: `Panneau\Upgrade\Extension`, `Panneau\Upgrade\FieldConversion` as a public class (it is internal), and the discovery under `extra.panneau.upgrade`, with what `--check` listed of them under Packages. They had no user yet; the upgrade still converts and reports the Panneau classes of laravel-folklore 1.1 itself, as before (#348). **To upgrade:** nothing, unless a package declared an extension: remove it and its `extra.panneau.upgrade`.

### Fixed

- `FieldCallsRector` leaves a TODO where it converts `isDisabled()` to `readOnly()` on a `PageSlug` or a `PageSlugLocalized` of `laravel-folklore` 1.1: a read-only slug is never saved, so the admin no longer generates it from the title. The TODO says to keep `readOnly()` when the model generates the slug, and names `Slug::disabledWhen()` for some items only (#362).
- `panneau:install --upgrade --check` lists, as manual, the other macros of 1.x: `resourceRoute()` on the URL generator (`url()`, `URL::`, `app('url')`), and `resource()` without arguments on the framework's request or route (`$request` or `$route` untyped or typed with the framework's class, `request()`, `Request::`, `app('request')`, `$request->route()`, `Route::current()`; not one typed with another package's request class), and the chains of a field class that 5.x has under the same name that still call 1.x methods (`Text::make('x')->withTransLabel('…')`), in every PSR-4 file, which the Rector rules may not have reached: they passed the check and threw once called. `ResourceIndexRector` leaves the `label` of a column, and a `component` that isn't the one of a field of 1.x or of laravel-folklore 1.1, in the TODO of `index()` instead of dropping them (#365).
- A 1.x block type that only its name tells apart (`TextBlock extends ResourceType`) becomes a block type of `laravel-folklore` 2 (`BlockTypes::register()`) in a project that requires `folklore/laravel-folklore` (`require`, `require-dev` or installed), in `--check` and in the TODO of `ClassesToMoveByHandRector`, as one that extends `BlockWithBlocks` does; elsewhere, a `BlockType` of the Repeater of the blocks (#364).
- `FieldCallsRector` converts the `PageSlug` of `laravel-folklore` 1.1, which wasn't localized, to `PageSlug->localized(false)`, in files that still have 1.x code: the `PageSlug` of `laravel-folklore` 2 is localized, and would read and write a column holding a string as an object of locales. In a file that is neither 1.x nor 5.x code (a trait), it leaves a TODO until the chain calls `localized()`, and `--check` lists where. `PageSlugLocalized` becomes `PageSlug->localized()`. The 1.1 `Block`, which `laravel-folklore` 2 doesn't have, becomes `Relation->resource('blocks')` with a TODO. (#364).

## [5.0.0-alpha.35] - 2026-12-02

Goes with `@panneau/*` `5.0.0-alpha.57`, whose protocol adds the text and no data of the built-in widgets (panneau-js decision 0119) and dashboard pages with params with items that open a page (panneau-js decision 0120). Earlier versions draw the descriptions of lists on one line, refuse a text column or a `metric` without a value as data in the wrong shape, open the form of an item whose resource opens a page, and draw a page with params without asking for it, whose widgets this package then answers with a `404`.

Widgets with text and no data, dashboard pages with params and items that open them, the upgrade from 1.x extended to other packages, and the public API of the field classes marked. Saving a related item now requires that the user may view it.

**To upgrade:** update `@panneau/*` to `5.0.0-alpha.57` or later. Then:

- a field type of the project that overrides `toDefinition()` moves what it adds to `typeDefinition()`; one that reads a protected property of a Panneau field uses its getter, `readValue()` or `notUnique()`, and one that calls `Field::filled()` calls `Values::filled()` (#345, breaking);
- every resource whose items are picked in a `relation`, a `link` to a page or a `media` needs a policy whose `view` allows the users who pick them, or saving refuses the value with a `422` (behaviour change, see Changed);
- code that read nested `media` values as `{ "id", "resource", "transform" }` reads `MediaReference`s (#117); code that called `MediaReferences::preload()` calls `ItemSerializer::preload()` (#343).

### Added

- Extensions of the upgrade from 1.x (experimental): a package declares a `Panneau\Upgrade\Extension` under `extra.panneau.upgrade` in its `composer.json`, and `panneau:install --upgrade --check` and the Rector rules convert and report its 1.x classes as its `FieldConversion`s say (docs/migration.md). An extension that can't be used is listed by `--check` and stops the Rector rules. The Panneau classes of laravel-folklore 1.1 move to a fallback, used until laravel-folklore declares an extension of its own (#348).
- `Field::readValue(object $item)`, the raw value of a field in an item, which a field type overrides to read it elsewhere; `Slug::notUnique()`; `Panneau\Testing\SubmitsFields::submit()`, which validates and prepares values as an operation does, for the tests of field types (#345).
- `requiredLocales([...])` requires a localized field in some locales only, for content that only has its main locale; the definition sends them in the rule, `{ "rule": "required", "locales": ["fr"] }`, and `isRequiredIn($locale)` tells whether a locale is required (#325).
- `Repeater::getFields()`, as on `Group` (#326).
- `Repeater::fieldsOfBlock($block)`: the fields of a block, those of its type in a repeater with types (#117).
- Text and no data in widgets (panneau-js decision 0119), with `@panneau/*` `5.0.0-alpha.57` or later: `Widget::list(...)->wrap()` shows the whole description of each item (`settings.wrap`); the data of a `table` takes columns of text (`'type' => 'text'`, cells that are strings or `null`, counted in the 6 columns); the data of a `metric` takes `'value' => null` for no data, drawn "—" with its help, where a project had to send 0 (#367).
- Dashboard pages with params (panneau-js decision 0120, with `@panneau/*` `5.0.0-alpha.57` or later): `Page::resolveItem($resource)` finds the item of the page through the repository, `scope()`, the context and the `view` policy (and by default for a page that a resource opens), `resolve()` for anything else, `params(['content' => 'integer'])` formats, `unresolved()` for params that name nothing to look up (one of them is required, and ambiguous resolvers throw when the definition is built), `can()` of the page and of its widgets with the `PageParams` once resolved, and `Page::title()`, at `GET {api}/dashboard/pages/{page}?params[...]`; a user who can't view the page gets a `404` for any params. The data of their widgets gets the params (`WidgetRequest::$params`, `param()`, `resolved()`), checked the same way and cached per params. `Resource::open()` can return `Open::page('content-stats')`, `"open": "page:content-stats"`, with `otherwise()` for a user without the page (#369).

### Changed

- **Breaking.** The public API of the field classes is marked (#345, docs/architecture.md "Public API"):
  - `Field::toDefinition()` is `final`: a type adds to its definition in `typeDefinition()`, whose `settings` now go under those set with `settings()` (`Password` and `Tel` moved there);
  - protected properties of the field types are `@internal`, except `Field::$name`; subclasses use the getters, the setters, `readValue()` and `notUnique()`. `Credits` and `Sessions` set their sub-fields with `fields()`;
  - `ItemSerializer`, the constructors of `ValidationContext` and `SaveContext`, the closures of `ValidationContext`, `Form::validate()`, `RuleSet::rules()`/`messages()`/`attributes()`, `ResourcePolicy::$roles`/`$resources`/`resourceInstance()`, `Media::idOf()`, `Select::normalizeOptions()`, `Slug::copyValue()`, `Field::regex()` and the helpers of `AcceptsFiles` and `Media` are `@internal`;
  - `Slug::suggest()`, `Field::appliesIn()` and `Field::portableLaravelRules()` are `private`.
  The members that the traversal of nested fields changes (decision 0034) are marked with it.
- **Behaviour change.** Saving a `relation`, the page of a `link` or a `media` requires that the user may view the related item, through its resource's policy (`view`, the ability the show operation checks), on top of finding it within the resource's scope: otherwise the value is a `422` on its path, as an unknown id. It applies to creating, updating and running actions, over HTTP and through the agent tools. A value the item already stores at the same place is only checked within the scope, so items that keep a related item the user can't view still save. A related resource without a policy is allowed only with `Panneau::allowWithoutPolicies()`, as its items are in the show operation: give it a policy whose `view` allows the users who pick its items. There is no setting to turn it off. The `validationContext()` of the operations takes the user, and the `relationExists` and `media` closures of `ValidationContext` take a third, optional argument.
- `docs/architecture.md` describes the `laravel-folklore` adapter as it is built: on the typed query, with its scope, version, ids and unique slugs (#116).
- `composer.json` declares a `conflict` with `folklore/laravel-mediatheque` `>=2.0.0-alpha.1 <2.0.0-alpha.8`, the alphas that can't replace a media's file or give its transform: `MediathequeResource` would fail at runtime with them. 1.x stays allowed (#103).
- Items give `relation` and `media` values, and the pages and files of `link` values, as references at every level: in groups, in the blocks of repeaters (with the fields of each block's type) and in each locale of a localized group or repeater, as at the top. A related item given as an object (an entity, a model) is a reference instead of `{}`; ids stored in JSON are found within the scope of the related resource, in one query per resource for a page of items; a media given as a model of its library is referenced by the id the library finds it with. Nested `media` values were `{ "id", "resource", "transform" }`: they are now `MediaReference`s, with `label` and `media`, which saving accepts as before. Saving an item back unchanged keeps every relation and media (#117).

### Removed

- `Field::filled()`, which nothing called; `Values::filled()` is the same (#345).
- `MediaReferences::preload()`: nothing calls it since the global search preloads its results with `ItemSerializer::preload()`, which also finds the media of `media` fields (#343).

### Fixed

- The Rector rules leave 5.x code alone: `FieldCallsRector` no longer adds its TODO to a `Password` that already says `hashed()` or `hashed(false)`, such as one written for 5.x or one whose TODO was deleted once handled, nor `hashed(false)` to a `Password` of 5.x code (5.x hashes in the field: its `hashed(false)` may have been removed on purpose). A `Password` is converted in a file of 1.x code, or when its chain is (`new`, a label as the second argument of `make()`, a 1.x method); elsewhere, such as in a trait, it gets a TODO asking for `hashed()` or `hashed(false)`. A resource type is a block type only when its short name starts with the word `Block` (`BlockImage`) or ends in `Block`, `BlockType` or `BlockResourceType` (or it extends `BlockWithBlocks`), so `BlockedUserType` or a type in an `App\Blocks` namespace stays a resource type, in `--check` too. The usage comment of `rector.php` names `app/Panneau`, as the guide does (#363).
- `ResourcePropertiesRector` writes an `id()` returning the 1.x id of a resource whose 5.x id differs (`pageCategories` for `PageCategories`, instead of `page-categories`), as `ResourceTypesRector` does for types: its admin URLs, and the fields and references that name it, no longer change silently (#361).
- `ResourcePropertiesRector` and `ResourceTypesRector` leave a TODO on the `toItem()` they write for a 1.x `$jsonResource`: it shaped items for the 1.x admin, lists read every value through it, and a nested `JsonResource` (a relation, a media) can't be serialized (#360).
- `panneau:install --upgrade` no longer offers to delete the base `Controller` of the 1.x generated controllers while controllers of the project that stay extend it: `--check` lists it as manual, with those controllers (#359).
- `FieldCallsRector` leaves a TODO on `isRequired()` in a group or a block (given to `withFields()`, or in the `fields()` of a 1.x block type): 1.x only validated the required fields at the top of a resource, and 5.x validates them at every level, so saving an item whose nested value is empty would fail (#358).
- `FieldCallsRector` converts `hideInForm()` to `notInForm()`, with a TODO only in a group or a block, where `notInForm()` doesn't apply, and `isRequired(['fr'])` to `requiredLocales(['fr'])`. It removed both with a TODO saying 5.x couldn't do it: the field showed in the form, and was required in every locale (#357).
- `FieldCallsRector` leaves a TODO on a `Telephone` it converts to `Tel`, and `panneau:install --upgrade --check` lists, as manual, the `Tel` fields of the project whose column `panneau.phones.columns` doesn't name: until `panneau:convert-phones` converts them, the forms refuse the numbers 1.x kept as typed. The reminder no longer disappears once Rector has converted the fields (#356).
- `FieldCallsRector` leaves a TODO on a field whose `withRules()` is given a closure or a first-class callable: 1.x called it with the request, 5.x calls `rules()` with a `ValidationContext`, whose `item` is the item being updated (#355).
- The reference to a related item gives the title of a related resource whose `itemTitle` is localized as a text, in the current locale (or the first locale that has one), rather than an object keyed by locale, which clients showed as the id (#344).
- `panneau:install --upgrade --check`: a class that extends or implements a 1.x contract is one finding, with the other uses of its file under it, and the lines of a flow list of branches over several lines (`branches: [\n  develop,\n  panneau-5 ]`) in a workflow's triggers are no longer reported (#126).
- `panneau:install --upgrade` no longer writes `intl.locales` to `locales` when a `LocalizedField::setLocalesResolver()` overrode it: it leaves `locales` null with a TODO naming the resolver and what it returns, and `--check` says so. `--check` reads the request macros (`isPanneau()`…) in `bootstrap/app.php` and `routes/*.php` too, and leaves out of the 1.x route names those the project's own routes declare. `FieldCallsRector` converts the fields that arrow functions make, such as in `array_map()` (#197).
- `panneau:install --upgrade` and `--check` run on a 1.x project that loads 1.x code at boot: while they run (and in `package:discover` as long as `config/panneau.php` is a 1.x config), the 1.x contracts are empty interfaces and the 1.x methods of the facade, like `Panneau::router()`, do nothing. A class resolved at boot that implements `Panneau\Contracts\ResourceItem` (#192), or a `routes/panneau.php` that `bootstrap/app.php` loads itself (#196), no longer stops `artisan`. `--check` lists the lines that load `routes/panneau.php` outside the project's Panneau provider, with the domain they mount the routes on for `panneau.domain` (#196).
- An `embed` field whose URL doesn't change keeps the value the item has, without resolving the URL again, when the item is an entity, the field is localized, or it sits in a group or a block: the field reads it as the item is serialized, with the `resolveUsing()` of the field at the root of its path. The extra keys of an embed from a provider outside `panneau.embeds.providers` are no longer lost on save. `SaveContext::previous()` gives that value to other fields (#327).
- A localized `Group` or `Repeater` is serialized, validated and prepared per locale, each locale as a group or a list of blocks: its value no longer comes out empty, nor is erased when the item is saved back (#324).
- A `relation` field at the top of a resource is serialized like one in a group or a block: a localized one keeps its locales, `{ "fr": { "id", "label" } }`, instead of a list of its values, and an id stored as is (a JSON column, a repository that isn't Eloquent) is a reference found within the scope of the related resource, `{ "id", "label" }` or `{ "id" }` when it isn't found, those of a page of items in one query per resource (#342).
- The global search (`GET /search`, and `find_items` without a `resource`) loads the values of its results as a list does: the relations of the repository, the pages and files of `link` fields, and the relations, media and links in groups and repeaters, in one query per related resource instead of one per item (#343).
- Validating `relation` values finds their ids at once, through the references of the request: the ids of every `relation` value of the input, in groups, blocks and locales, are queued before the rules run, so saving makes one query per related resource instead of one per id, and an id is found once per request. `ValidationContext` gets an optional `queueRelation` closure for it (#346).
- `describe` gives the `example` of fields at every level: in groups, in the fields of a repeater and in the fields of its block types, those of the definition's `blockTypeSets` included. The example of a localized field is keyed by locale, in the locales it requires or the first one, `{ "fr": "1" }`, as saving expects (#347).
- A localized field checks the value of each locale with every rule of its type, the rules of the parts of a value included: the ids of a multiple `relation`, the URL of an `embed`, the values of a multiple `select` or of `tags`, and the rules a site's own field adds in `collectNestedRules()`. Only `group`, `repeater`, `media`, `link` and `address` did. The `Panneau\Fields\Concerns\ValidatesEachLocale` trait, which they used for it, is removed: `Field::collectRules()` does it for every field.
- A list emptied in a form with a file is stored as `[]`, as in a JSON body: `@panneau/data` 5.0.0-alpha.57 sends an empty array in `multipart/form-data` as `''`, which Laravel turns into `null`, so a repeater or a multiple field (`select`, `country`, `tags`, `relation`, `file`, `media`), at the top or in a group or a block, was stored as `null`. A field that holds a list says so with `holdsList()`; a field that doesn't keeps `null`. An emptied localized object differs by encoding (kept in JSON, erased in multipart) and is left as it is: it is a question of the protocol (#387).

### Known differences

- A localized field emptied as an object (`{}`) differs by encoding: a JSON body keeps the locales the item has, while `multipart/form-data` (the update of a form with a file) can't tell `{}` from `null` and erases them. Which one is right is a question of the protocol; `MultipartEmptiedValuesTest` records what each encoding does today.

## [5.0.0-alpha.34] - 2026-11-30

Goes with `@panneau/*` `5.0.0-alpha.54`: the protocol doesn't change, so the API and the definition stay as they were.

Two fixes from trying several panels: no global search where it would find nothing, and the home of a panel in the guide.

**To upgrade:** nothing. A panel, or an app, whose resources aren't in the global search, or whose user can list none of them, no longer shows the search: set nothing to keep it, there was nothing to find.

- The definition announces the global search (`search.enabled`) only when a resource of the panel is in it and the user can list one of them: a panel, or an app, without one no longer shows a search that finds nothing (#319).
- `docs/panels.md` shows how to give a panel a home: a dashboard with `Page::dashboard('home')`, the widgets of `Panneau::panel('stats')->dashboard()`, or a page of the project (#320).

## [5.0.0-alpha.33] - 2026-11-30

Goes with `@panneau/*` `5.0.0-alpha.54`: the protocol doesn't change, so the API and the definition stay as they were, and the app needs no change to serve several panels.

Several panels per app: next to the admin, a panel with its own path or domain, resources, pages, menus, dashboard, context and door, as set out in [decision 0033](docs/decisions/0033-several-panels.md).

**To upgrade:** nothing for an app with one panel: its config, route names, gate and behavior are unchanged. A class of the project that implements `Panneau\Contracts\Panneau`, or code that calls `new` on one of the classes listed below, follows the breaking change below.

- The groundwork of several panels per app ([decision 0033](docs/decisions/0033-several-panels.md)): `Panneau::panel('stats')` and `panneau.panels.<id>` declare and configure another panel, which inherits the root of `config/panneau.php` section by section, but not its path, domain, resources, pages or menus. The `panneau.panel:<id>` middleware makes a panel current for a request, and `Panneau\Panels\Panels::using()` for a closure. A `Panneau` answers for its own panel, and `Panneau::current()` gives the one of the request's panel; Panneau reads its per-panel config through the current panel. Each panel has its own resources, pages, menus, dashboard and context (`Panneau::panel('stats')->resources([...])`), and its own `allowWithoutPolicies()`. `Panneau::panel('stats')->routes()` registers its routes at its own path or domain, named `panneau.stats.*`, and `resourceRoutes()` works for it too; uploads and the MCP server stay on the default panel. Another panel asks its own ability, `viewPanneau:stats` (or its `gate` key), and is closed until the project defines it; its auth settings and guard are its own, and its session keys are named by panel. In the roles module, a role opens the panels it lists in `panels`, and a role without it opens the default panel only, as before. An app with one panel sees no change. The guide is [`docs/panels.md`](docs/panels.md) (#316).
- **Breaking, for code that implements or builds Panneau's classes itself** (#316). `Panneau\Contracts\Panneau` has two more methods, `panel()` and `current()`: a class of the project that implements the contract adds them. `Panneau\Panneau::__construct()` takes the id of its panel instead of the container. The constructors of `Authorizer`, `DefinitionBuilder`, `OEmbedResolver`, `RoleManager`, `ListItems`, `RunAction`, `FindItems` and of the `Authenticate` and `AuthorizeAgentUpload` middleware take `Panneau\Panels\Panels`: resolved by the container, they need no change; code that calls `new` on them passes it (#316).

## [5.0.0-alpha.32] - 2026-11-26

Goes with `@panneau/*` `5.0.0-alpha.54`, whose protocol adds the definition's optional `logo`, and whose media picker offers the date added both ways. Earlier versions ignore the logo: upgrade both together.

The site's logo in the admin, and the media of the mediatheque sorted by the date they were added, newest first.

**To upgrade:** nothing. `panneau.logo` is null by default, so the definition doesn't change until a project sets it.

- A library on the mediatheque (`MediathequeResource`) can be sorted by the date a media was added, `createdAt`, the newest first by default: the media picker and the library page open on the latest media instead of the oldest. A list that declares its own default sort keeps it. `ResourceList::addSorts()` adds sorts besides those of `sorts()` or the columns, and `getDefaultSort()` reads the default one (#313).
- `panneau.logo`: the URL of an image of the site's logo, sent as the definition's `logo`. The admin draws it in the square of the logo, in the sidebar and the top bar, instead of the first letter of the name (#314).

## [5.0.0-alpha.31] - 2026-11-26

Goes with `@panneau/*` `5.0.0-alpha.53`: the protocol doesn't change, so the API and the definition stay as they were.

`panneau:install --agents` to set up the MCP server, named panels of a form's sidebar (`Sidebar::panel()`, with the Publish / Unpublish button), and the order of blocks kept on save.

**To upgrade:** nothing, unless your published `config/panneau.php` sets `agents.tools` to an empty list: `Panneau::mcpRoutes()` now refuses it, so remove the key or list the tools. The new key `panneau.auth.login_redirect_parameter` has a default.

- `php artisan panneau:install --agents` sets up the MCP server in an existing project: Sanctum or Passport from the users, the packages, the guard, the `agents` keys of `config/panneau.php` written in place, `Panneau::mcpRoutes()`, the migrations (with one from the `oauth_clients` table of Passport 12 to that of Passport 13 that keeps the ids of the clients), the keys and the personal client of Passport, the checks of [docs/mcp.md](docs/mcp.md), and a checklist with the `claude mcp add` command. Idempotent, and works with `--no-interaction` (#305).
- The `agents` key of a published `config/panneau.php` is merged deeply with the package's, so a project gets the new keys without republishing; a list (`tools`) is still replaced whole. An empty `agents.tools` makes `Panneau::mcpRoutes()` throw a `LogicException` instead of serving no tools (#305).
- `Panneau::mcpRoutes()` adds the login to Passport's `oauth/authorize` route even when it is called before Passport's provider boots (#305).
- `panneau.auth.login_redirect_parameter`: in the `external` mode, the query parameter of the login that gets the URL of the authorization to come back to, for a login that doesn't use `redirect()->intended()`; null by default (#305).
- The consent page names a user that isn't an Eloquent model (its email, else its name, else its id) (#305).
- `Sidebar::panel('publication', 'Publication', [...])` names a panel of a form's sidebar (panneau-js decision 0075): `save`, `errors`, `publication` with its Publish / Unpublish button, `actions`, or one of a plugin, with `props()` for its component. `label()` titles a `Sidebar` (#308).
- A form keeps the order of the blocks and items it receives: a block whose nested typed repeater started with a media was moved after the others on save (#310).

## [5.0.0-alpha.30] - 2026-11-25

Goes with `@panneau/*` `5.0.0-alpha.52`: the protocol doesn't change, so the API and the definition stay as they were.

A sixth tool for agents, `upload_file`, to add a file to a media library.

**To upgrade:** nothing, unless your published `config/panneau.php` lists `agents.tools`: add `Panneau\Agents\Tools\UploadFile::class` there to get the tool. The new keys `panneau.agents.uploads.url_ttl` and `panneau.agents.uploads.max_size` have defaults.

- A sixth tool for agents, `upload_file`, adds a file to a media library without the file going through the model: it answers a signed URL of Panneau, valid 15 minutes, that the agent sends the file to with one `PUT` (`curl -T file "$url"`), without a token. The file becomes a media as in the admin (policy, accepted types and size, scope, mediatheque ingest), and its `id` is the value of a media field in `save_item`. Served to tokens with `panneau:write`; the route, `PUT {path}/mcp/upload`, is registered by `Panneau::mcpRoutes()`. It doesn't use the direct uploads, and works on a local disk. See [decision 0032](docs/decisions/0032-upload-file-tool.md) (#303).

## [5.0.0-alpha.29] - 2026-11-25

Goes with `@panneau/*` `5.0.0-alpha.52`, whose account page shows the details of a connection to the MCP server on several lines, so they stay readable on a phone, with a French wording that agrees with a personal token as with an app; its protocol is that of `5.0.0-alpha.51`, so the API and the definition don't change. Upgrade both together: the optional keys of the definition need `@panneau/*` 5.0.0-alpha.51 or later.

The MCP server, set up and checked: OAuth connections with Passport without an `api` guard, a consent page in the user's language, a guide to set it up ([docs/mcp.md](docs/mcp.md)), and an error at boot, instead of a `401`, when the OAuth setup is incomplete.

**Breaking change:**

- **OAuth setup checked** (#300): with `panneau.agents.mcp.oauth.enabled`, `Panneau::mcpRoutes()` throws a `LogicException` that names the missing piece when `panneau.agents.mcp.guard` isn't a `passport` guard, when the users' model isn't Passport's (`OAuthenticatable`), or when `passport.guard` isn't the guard of Panneau's users. To upgrade: nothing for a project whose OAuth sign-in works; otherwise follow the message, or [docs/mcp.md](docs/mcp.md#troubleshooting).

**To upgrade:** the optional keys of the definition (#295) are sent only when set, so definitions don't change. To get the translated consent page (#298), publish the translations again with the `panneau-lang` tag if you published them.

- A guide to set up the MCP server in an existing project, with Sanctum's personal tokens, then OAuth with Passport, and troubleshooting by symptom: [docs/mcp.md](docs/mcp.md) (#300).
- With OAuth on, `Panneau::mcpRoutes()` throws a `LogicException` that names the missing piece when `panneau.agents.mcp.guard` isn't a `passport` guard, when the users' model isn't Passport's (`OAuthenticatable`), or when `passport.guard` isn't the guard of Panneau's users, instead of a `401` or a login that never comes back to the consent page (#300).
- `panneau:agent-token` and the account make no personal token that the MCP server would refuse: with Passport's `HasApiTokens` on a `sanctum` guard, or Sanctum's on a `passport` guard, the command fails with the reason and the account offers no button. Without Passport's personal access client, the error names the command that makes it (#300).
- With Passport and no `api` guard, the connections of the account list the OAuth clients of `POST /oauth/register` that the user authorized, and revoke them: they were missing, and their revocation was a `404` (#298).
- The OAuth consent page is in the language of the interface the user chose, with the package's translations in English and French (`panneau::oauth`, published with the `panneau-lang` tag) (#298).
- The optional keys of the definition of `@panneau/*` 5.0.0-alpha.51 (#295): `Resource::itemStatus()` names the field that holds the state of items, which relation pickers and cards show as a badge (`itemStatus`, panneau-js decision 0103); `Resource::languageSwitch()` gives the form one language switch for its localized fields (`form.languageSwitch`, panneau-js decision 0108); `Filter::primary()` shows a filter first in the toolbar of the list, or with `false` behind "More filters"; `BlockType::description()` and `BlockType::itemTitle()` describe a block type in the menu of types and title its blocks in their collapsed header (panneau-js decision 0109). None is sent unless set, so definitions don't change. The example of `panneau.theme` in `config/panneau.php` names `lockDensity` (panneau-js decision 0104), which the theme already passed through.

## [5.0.0-alpha.28] - 2026-11-25

Goes with `@panneau/*` `5.0.0-alpha.51`, whose protocol describes the five tools of agents (panneau-js decisions 0090 and 0106) and the connections of the account (panneau-js decision 0113), and whose account page lists, makes and revokes them when the definition has `agents.mcp`. Earlier versions show no connections: upgrade both together.

AI agents, as their user: an MCP server that outside AI clients sign in to with a personal token or with OAuth (Passport), and the five tools of the protocol (`describe`, `find_items`, `get_item`, `save_item` and `run_action`), with the user's abilities and the policies, and confirmations for the actions that need them. Users see and revoke their connections from their account. All of it is off by default (`panneau.agents.mcp.enabled`), and needs `laravel/mcp`, with `laravel/sanctum` or `laravel/passport`. The operations of resources leave the controllers, and the search of `EloquentRepository` finds every word.

**Breaking change:**

- **Search by words** (#292): a search of several words no longer finds the exact phrase only, but the items with every word, anywhere in the search fields; accents are ignored, and so is the case of a JSON path on MySQL and of a column with a case-sensitive collation. To upgrade: nothing for most projects. A repository that overrides `applySearch()` keeps its own search; override `searchedColumn()` to compare each word with the column as it is.

**To upgrade:** the `agents` section is new in `config/panneau.php`. A published `config/panneau.php` without it gets the defaults; add it to change them (`tools`, `rate_limit`, and `mcp` with `enabled`, `path`, `guard`, `token_lifetime` and `oauth`).

- A guest of the OAuth authorization in the `panneau` auth mode is sent to the app with a `next` query parameter, the path and query of the authorization, which the app follows after the login (#290, [decisions/0030](docs/decisions/0030-next-for-the-oauth-guest.md)). The `external` mode is unchanged.
- The read operations of resources (#261): `Panneau\Operations\ListItems`, `ShowItem` and `Search` do what `GET /resources/{resource}`, `GET /resources/{resource}/{id}` and `GET /search` do, for a user and parameters given as arguments, without a route. The controllers call them: the API doesn't change.
- `Panneau\Agents\ResourceDescription` (#262, [decisions/0025](docs/decisions/0025-five-tools-read-first.md)): the compact description of resources for agents, built from the definition of the user. `resources()` gives the resources they can list, with the `description()` of each; `resource()` gives the fields, the filters and sorts of the list, and the server actions they can run, with the built-in `delete`, `restore` and `duplicate`. `Resource::description()` tells an agent what a resource is for.
- The read tools of agents (#265, [decisions/0025](docs/decisions/0025-five-tools-read-first.md)): `Panneau\Agents\Tool`, called with a `ToolCall` (the user, the arguments, the request) and answering a `ToolResult` (data, or the problem the API would answer), and the tools `describe`, `find_items` and `get_item` (`Panneau\Agents\Tools`), with the arguments and results of the protocol. A wrong argument, or one of the other mode, is a `422` with `errors` by argument. The labels of the built-in actions in a resource description are translated (`Delete`, `Restore`, `Duplicate`). `Problem::body()` and `Problem::bodyFromThrowable()` give the body of a problem without a response.
- The MCP server of the agents, read only, with a personal token (#267, [decisions/0025](docs/decisions/0025-five-tools-read-first.md)): `Panneau::mcpRoutes()` serves `describe`, `find_items` and `get_item` over MCP at `{path}/mcp` with `laravel/mcp` (`^1.2`, optional), behind a bearer token of `panneau.agents.mcp.guard` (`sanctum`) with the `mcp:use` ability, the `viewPanneau` gate (and `usePanneauAgents` when defined), and the `panneau-agents` rate limiter. Off by default: `panneau.agents.mcp.enabled`, `panneau.agents.mcp.path`, `panneau.agents.mcp.guard`, `panneau.agents.rate_limit` and `panneau.agents.tools`. `php artisan panneau:agent-token {user} {--write}` creates a personal token. To upgrade: add the `agents` section to a published `config/panneau.php` to change its defaults.
- The write operations of resources (#269): `Panneau\Operations\CreateItem`, `UpdateItem`, `DuplicateItem` and `DeleteItem` do what `POST`, `PATCH`, `POST …/duplicate` and `DELETE` on a resource do, for a user and values given as arguments (and, for `UpdateItem`, the `If-Match` value), without a route. The controller calls them: the API doesn't change.
- The action operation (#271): `Panneau\Operations\RunAction` does what `POST /resources/{resource}/actions/{action}` does, built-in `delete` and `restore` included, for a user and a payload (`selection`, `values`, `dryRun`) given as arguments, without a route, and returns the body of the response. The controller calls it: the API doesn't change.
- `save_item`, the first tool of the agents that writes (#272, [decisions/0025](docs/decisions/0025-five-tools-read-first.md)): it creates an item, or changes one at the `version` the agent read (a stale one is the `412` problem with the current item), with the arguments of the protocol, and answers the item as `get_item` does. Over MCP it is served only to a token with `panneau:write`. `Panneau\Agents\AgentCaller` is the connection of the agent (a personal token's id and name): `ToolCall::$agent` and `SaveContext::$agent` carry it, and `CreateItem` and `UpdateItem` take it as an optional last argument. `Panneau\Events\AgentToolCalled` is dispatched after each call of a tool that writes that succeeds. The abstract `Tools\ReadTool` (`@internal`) is renamed `Tools\BaseTool`. To upgrade: `panneau.agents.tools` of a published `config/panneau.php` lists `SaveItem::class` to serve it.
- `run_action`, the tool that runs the actions of a resource (#275, [decisions/0022](docs/decisions/0022-agents-on-laravel-mcp-and-laravel-ai.md)): an action, `delete` and `restore` included, with the arguments of the protocol (`selection`, `values`, `dryRun`), or the built-in `duplicate` of one item, which answers the copy as `get_item` does. An action that needs a confirmation (the `confirmation` that `describe` gives it) runs nothing at first and answers `confirmation_required`, with a message, a preview (its dry run, or the count of the selection) and a `confirmation`: a token signed with the key of the app, for that user, connection and those arguments, valid 5 minutes (`Panneau\Agents\Confirmation`). Over MCP it is served only to a token with `panneau:write`. `ActionContext::$agent` is the `AgentCaller` of a run through a tool. `Operations\RunAction` takes the agent as an optional last argument, and has `count()`, the size of a selection, and `run()`, which also tells the ids of the items it succeeded on (`ActionResult::succeededIds()`). To upgrade: `panneau.agents.tools` of a published `config/panneau.php` lists `RunAction::class` to serve it.
- Agents, from a first trial with a real client (#277): `Tool::destructive()` gives the `destructiveHint` of a tool that writes over MCP (false for `save_item`, true for `run_action`; `BaseTool` answers false). The items of `find_items` come without their `abilities` (`get_item` gives them), with the fields of the list's columns by default, in the global search too: `Search::handle()` takes the fields of each resource as an optional last argument, and the API doesn't change. `describe` gives the `example` of a field whose value isn't a plain scalar, from `Field::example()` (money, date ranges, addresses, links, locations, media, embeds, durations, relations, tags, JSON, credits and sessions). The default confirmation message of an action that is destructive and not undoable says so: `Delete 2 items? This can't be undone.` To upgrade: a class that implements `Panneau\Agents\Tool` adds `destructive()`.
- The MCP server of the agents serves a Panneau with a context (#279, [decisions/0022](docs/decisions/0022-agents-on-laravel-mcp-and-laravel-ai.md)): its URL is followed by the prefix of the context, as in the app (`{path}/mcp/{name}/{value}/…`), checked for the user as the `Panneau-Context` header is, which the server ignores. A value the user can't use is the `403` context problem, an unknown param or a malformed prefix a `404`; without a prefix, the defaults apply. `ResolveContext` takes a `path` parameter that reads the values from the end of the path. `Panneau::mcpRoutes()` no longer throws for a Panneau with a context, and the `501` is gone. A confirmation of `run_action` is valid only for the context it was made on. `panneau:agent-token` prints how the URL takes the context, and the instructions of the server name the context of the connection.
- The MCP server of the agents refuses a token whose user the session would refuse (#282): a user whose address isn't verified, with `panneau.auth.email_verification`, gets the `403` `urn:panneau:problem:email-unverified`, and one who must set up two-factor authentication and hasn't gets the `403` `urn:panneau:problem:two-factor-required`, on every call. `panneau:agent-token` makes no token for such a user, and says which check fails.
- Agent tokens with an optional lifetime, and confirmations encrypted by Laravel (#284, [decisions/0027](docs/decisions/0027-token-lifetime-and-encrypted-confirmations.md)): `panneau:agent-token --days=N` makes a token that Sanctum refuses after N days (`--days=0`: never), `panneau.agents.mcp.token_lifetime` is the default (`null`: never), and the command prints when the token expires. With Passport, whose `createToken()` takes no expiry, a lifetime is an error. The `confirmation` of `run_action` is encrypted with Laravel's encrypter instead of signed with Panneau's own HMAC: the agent can't read it, it is longer (about 510 characters), and what it accepts doesn't change. Confirmations pending during the upgrade are refused: the user is asked again. To upgrade: add `token_lifetime` to `agents.mcp` of a published `config/panneau.php` to change its default.
- OAuth for the MCP server, with Passport (#286, [decisions/0028](docs/decisions/0028-oauth-for-the-mcp-server.md)): with `laravel/passport` (`^13.0`, optional) and `panneau.agents.mcp.oauth.enabled`, `Panneau::mcpRoutes()` serves the discovery and the registration of clients of `laravel/mcp`, with metadata that names both scopes, `mcp:use` and `panneau:write`. Panneau registers both with Passport, sets a consent page (`panneau::oauth.authorize`) unless the project has its own, applies `oauth.access_token_lifetime` and `oauth.refresh_token_lifetime`, and sends a guest of the authorization to the login of the auth mode. A token with `panneau:write` can use the server without `mcp:use`. To upgrade: add `oauth` to `agents.mcp` of a published `config/panneau.php` to change its defaults.
- The connections of the account to the MCP server, and the `agents` key of the definition (#288, [decisions/0029](docs/decisions/0029-account-connections.md)): `Panneau\Agents\Connections` lists, revokes and makes the connections of a user through the package of `panneau.agents.mcp.guard` (Sanctum's personal tokens with `mcp:use` or `panneau:write`; with Passport, one connection per OAuth client the user authorized, and personal access tokens). With `panneau.agents.mcp.enabled`, the `panneau` auth mode serves `GET /account/connections`, `POST /account/connections/tokens` (the token's plain text, once) and `DELETE /account/connections/{id}`, behind `usePanneauAgents` when defined; making and revoking need a recent password. The definition gives `agents.mcp.url` when the MCP server is on and the user can use it, and `agents.mcp.tokens`, whether the account can make a personal token (with Passport, it needs a personal access client); when it can't, `POST /account/connections/tokens` is a `409` problem. `panneau:agent-token` makes its token with `Connections::createToken()`: what it accepts doesn't change.
- The search of `EloquentRepository` finds every word, whatever its case and its accents (#292, [decisions/0031](docs/decisions/0031-search-words.md)): `q` is split into words on whitespace, and an item is found when it has every word, each in any of the search fields (`black dog` finds a title with "dog" and a description with "black"); at most 8 words are searched. Case and accents are ignored both ways (`etude` finds "Étude", `étude` finds "Etude") on MySQL, MariaDB, PostgreSQL and SQLite, in JSON paths (`title->fr`) too, with no extension to install: the `utf8mb4_unicode_ci` collation on MySQL and MariaDB, and the accented Latin letters of `Panneau\Query\SearchTerms` read as their base letter on PostgreSQL and SQLite. Lists, pickers, query selections, aggregates, the global search and `find_items` all search this way; a search through Scout doesn't change. `EloquentRepository::searchedColumn()` gives the SQL a field is compared with. To upgrade: a search of several words no longer finds the exact phrase only, but the items with every word, anywhere in the search fields; accents are ignored, and so is the case of a JSON path on MySQL and of a column with a case-sensitive collation. A repository that overrides `applySearch()` keeps its own search; override `searchedColumn()` to return the column as it is for the comparison of before, on each word.

## [5.0.0-alpha.27] - 2026-11-20

Goes with `@panneau/*` `5.0.0-alpha.45`, which shows the parents of pages and resources as breadcrumbs (panneau-js decision 0093), asks lists for the `fields` they show, caps `perPage` at 100, and hides the fields of hidden layout nodes in forms (panneau-js decision 0098), as this release does on the server. Earlier versions ignore `parent` and ask lists for every field: upgrade both together. `@panneau/*` 5.0.0-alpha.45 renames its built-in plugin ids and stops checking the definition `props` of layout components (panneau-js decision 0097): see its changelog for the frontend side.

A review before the API freezes: lists in a constant number of queries, abilities checked once per resource, what Panneau derives from resources kept for one request, bounded aggregates, typed widgets, the parents of pages, and the fields of hidden layout nodes neither validated nor saved.

**Breaking changes, to make together:**

- **Aggregates in memory** (#247): the definition throws a `LogicException` for the fields of `aggregates()` that the repository would aggregate in memory. To upgrade: add the fields the exception names to `aggregates(inMemory: [...])`, and the `aggregates` section to a published `config/panneau.php`.
- **Built-in actions closed** (#241): `EditAction`, `ShowAction` and `RestoreAction` are `final`, and so are the `id()`, `handle()`, `inverse()`, `supportsDryRun()` and `destructive()` of `DeleteAction`. To upgrade: replace a subclass of `EditAction` or `ShowAction` with `EditAction::make()` or `ShowAction::make()`, and a subclass of `DeleteAction` that changes what it does with an `Action` of its own, under another id.
- **`RequestCache`** (#245): `FieldCache` is renamed `RequestCache` (`@internal`). To upgrade: rename what refers to it, usually a test that flushes it.
- **`MediaReferences` required** (#245): `ItemSerializer::serialize()` no longer reads the container's request, and throws a `LogicException` for an item with `media` or `link` values without the `MediaReferences` of the request. To upgrade: pass them where an app serializes items itself, outside the controllers of Panneau.
- **Typed widgets** (#242): `Widget::stat()`, `series()`, `breakdown()`, `list()`, `metric()` and `table()` return `StatWidget`, `SeriesWidget`, `BreakdownWidget`, `ListWidget`, `MetricWidget` and `TableWidget`, with only their own methods. To upgrade: nothing for widgets declared with their named constructors; remove the calls of another type's methods, which Larastan now reports and PHP refuses.
- **Fields of hidden layout nodes** (#256): the server no longer validates nor saves the values of the fields inside a tab or a section whose `visibleWhen` is false. To upgrade: a field that must be saved while its node is hidden belongs outside that node.

### Added

- Lists load their values in a number of queries that doesn't grow with their items (#243, decision 0023). An item asked for some `fields` has those, with its title and image, and only their values are read (unless the resource or its type has its own `toItem()`). A repository that implements the new `Panneau\Contracts\Repositories\PreloadsFields` loads what those fields read before the page is serialized: `EloquentRepository` eager loads the relations named after them with `loadMissing()`. The pages of `link` fields and their files are found in one query for each resource or library, as the media of `media` fields already were. A list of 20 posts with a relation, a link to a page and a media went from 64 queries to 8. A list without `fields` still has every field. `Field::isComputed()` tells whether `resolveUsing()` reads a field's value.
- Parents of pages and resources (#35, panneau-js decision 0093): `Page::parent('activity')` names the page that a page belongs to, and `Page::parent(resource: JobsResource::class)` the resource whose list it belongs to; a resource names a page with its `parent()` method. The definition writes them as `parent`, which `@panneau/*` shows above the title of the page, as a back link or breadcrumbs. A parent that names a page that isn't declared, `home`, a page with `params`, a resource that isn't registered or the page itself, and parents that come back to where they started, throw a `LogicException` when the definition is built. Nothing changes for a definition without them.

### Changed

- The definition builds each block type once per request and locale (#246), with its fields and blocks: a list of `BlockType` instances given to several repeaters, such as those of each type of a resource and of the blocks that hold blocks, is built once rather than for each place. `GET /definition` has an `ETag`, a hash of the definition by user, context and locale. The protocol has no `304` for it yet: the definition is still sent each time.
- The built-in actions that aren't extension points are closed before the API freezes (#241): `EditAction`, `ShowAction` and `RestoreAction` are `final`, and so are the `id()`, `handle()`, `inverse()`, `supportsDryRun()` and `destructive()` of `DeleteAction`, whose subclasses still change its label, icon and confirmation. **To upgrade:** replace a subclass of `EditAction` or `ShowAction` with `EditAction::make()` or `ShowAction::make()` and their `url()`, `route()`, `label()` and `placement()`, and a subclass of `DeleteAction` that changes what it does with an `Action` of its own, declared with another id.
- The abilities of a list are checked once per resource (#244): the actions of a resource are resolved once per request, and `viewAny`, `create`, `deleteAny`, each action's `authorizeResource()` and `runAction()`, each type's `canCreate()` and the hidden fields once per request and user, rather than for each item. On each item, each ability goes through the Gate once: actions that fall back to `update` share its answer. A list of 20 posts with six actions went from 562 resolutions of the policy and 80 of actions to 83 and 4. These answers are forgotten with the fields: after a request, a login or logout, the resolution of the context, and `$resource->flushFields()`. The `create` ability behind `duplicate` was kept with the user object across requests; it is now checked again on each request.
- What Panneau derives from resources lasts one request (#245), in Octane, queue workers and tools alike. The lists of resources (`list()`, with its labels) were built once for the life of the process, in the locale and for the user of its first request: they are built once per request and locale, like the fields. The roles and grants of a user are read once per request rather than once per user object. The cache of the request, `FieldCache`, is renamed `RequestCache` (`@internal`). `ItemSerializer::serialize()` no longer reads the container's request: an item with `media` or `link` values needs the `MediaReferences` of the request whose scope applies, and throws a `LogicException` without them. The resources, their repositories and their checked `duplication()` still live as long as the process: they only depend on the config.
- Aggregates computed in memory are opt-in, bounded and rate-limited (#247, decision 0024). The definition refuses, with a `LogicException` when it is built, the fields of `aggregates()` that the repository would aggregate over every matching item in memory (with `EloquentRepository`: accessors, relations other than `BelongsTo`, columns cast to an array or a structure, and the dates of a database without a truncation of dates), unless the list names them in `aggregates(inMemory: [...])`. A repository tells which ones with the new `Panneau\Contracts\Repositories\ReportsInMemoryAggregates`. In memory, `EloquentRepository` reads only the columns the fields read, and at most `panneau.aggregates.max_in_memory` items (10,000): over it, `GET /resources/{resource}/aggregate` answers a `422` that asks to narrow the filters (`Panneau\Exceptions\TooManyItemsToAggregateException`). The route is rate-limited by the `panneau-aggregates` limiter, `panneau.aggregates.rate_limit` requests per minute (300). **To upgrade:** add to `inMemory` the fields that the exception names, and the `aggregates` section to a published `config/panneau.php`.
- The named constructors of `Widget` return builders of their type (#242): `StatWidget`, `SeriesWidget`, `BreakdownWidget`, `ListWidget`, `MetricWidget` and `TableWidget`, each with only the methods that apply to it, so that the IDE and Larastan offer only those. Widgets are declared as before, and `Widget::make()` returns the builder of a built-in type. **To upgrade:** nothing for widgets declared with their named constructors. A method of another type (`Widget::stat('a')->per(...)`), which threw an `InvalidArgumentException`, is now a call to a protected method, which Larastan reports and PHP refuses with an `Error`.

### Fixed

- The fields inside a layout node whose `visibleWhen` is false (a tab, a section, in the form of a resource or the parameters of an action) are neither validated nor saved (#256), as if they had the condition themselves, the same rule as panneau-js (folkloreinc/panneau-js#386): a required field in a hidden tab no longer refuses the save with an error on a field the form doesn't show. A field placed in several nodes applies when one of them is visible. `Form::validate()`, `rules()` and `extract()` take the layout, and `Node::getVisibleWhen()` gives the condition of a node.

## [5.0.0-alpha.26] - 2026-11-19

Goes with `@panneau/*` `5.0.0-alpha.44`, which reads the shared block types of the definition (panneau-js decision 0094). Earlier versions show the repeaters whose blocks are shared without blocks to add: upgrade both together.

Shared block types, and client actions on items.

### Changed

- The lists of block types that repeat in a definition are sent once (panneau-js decision 0094): in `blockTypeSets`, which a `repeater` names with `typeSet` rather than repeating its `types`, such as the blocks of every type of a resource, and those of the blocks that hold blocks. A list that appears once stays in its field. A site with 11 types of pages and 27 block types went from a 2.2 MB definition to 162 KB. Clients older than `@panneau/*` 5.0.0-alpha.44 don't read `typeSet`: upgrade them together.

### Fixed

- Client actions on items show again (#214): each item's `abilities` has the id of every `ClientAction` whose scope has `item` or `selection`, and the definition gives it `"abilities": { "run": … }`, as for a server action. The app shows an action that isn't built in nor a link only when the item allows it, so these actions never showed. They're authorized by the policy as server actions are: `runAction()` for the resource, and on each item the method named after the action (`copyLink`), `runAction()`, or `update`. To keep a client action on items that `update` would hide, give the policy a method named after it.

## [5.0.0-alpha.25] - 2026-11-19

Goes with `@panneau/*` `5.0.0-alpha.43`, as 5.0.0-alpha.24: nothing changes in the protocol.

The fields of a resource built once per request. Nothing to change to upgrade, unless an app overrides `MediaResource::allFields()` (`@internal`): override `buildAllFields()` instead.

### Changed

- A resource builds its fields once per request (#234): `fields()`, `types()` and the `fields()` of each type run once per request and locale, rather than for each item, each check and each part of the definition. A list of 20 items of a resource with 11 types called `fields()` 373 times. Panneau builds them again after a request, a login or logout, and the resolution of the context; `$resource->flushFields()` forgets them in the middle of a request. A media library's `file` field comes from `buildAllFields()`, which replaces its override of `allFields()` (both `@internal`).

## [5.0.0-alpha.24] - 2026-11-18

Goes with `@panneau/*` `5.0.0-alpha.43`, which draws actions in their tones (panneau-js decision 0091): a colored icon in rows and a colored outline in the header of an item. Earlier versions ignore `tone` and draw every action as before. Nothing changes for a definition without it.

Actions in their tones.

### Added

- Actions have a tone (#231, panneau-js decision 0091): `tone('info')` on a fluent action (`LinkAction`, `ClientAction`), or a `tone()` method on an `Action`, writes `tone` in its definition. It colors the action's icon in rows and its outline in the header of an item. Its name is lowercase letters, digits and dashes, or an `InvalidArgumentException`. An action that destroys is always `danger`.

## [5.0.0-alpha.23] - 2026-11-18

Goes with `@panneau/*` `5.0.0-alpha.41`, which draws combined widgets (panneau-js decision 0089): a metric, a table, a series of several lines, number formats, the change from the previous period, and widgets hidden when empty. Earlier versions show a widget of an unknown type in place of a `metric` or a `table`, and a single line in place of a series of several. Nothing changes for a definition without them.

Combined widgets, and the interface locale middleware for a project's own routes.

### Added

- The `panneau.interface-locale` middleware alias (#226): a project's own admin routes, such as an export or a link to an item's page on the site, apply the language of the interface the user chose, as Panneau's routes do. `ApplyInterfaceLocale` is no longer `@internal`.
- Combined widgets (#35, panneau-js decision 0089): `Widget::metric()`, a number with its change from the previous period, its trend and its parts, and `Widget::table()`, rows of numbers, on resources or with data of their own; a `series` of several lines, `split()` by a field or from `sources([...])`, and `stacked()`; `Source` and `Row` builders, each with its query, measure, period and `alert()`; `points()`, `by()` and `target()` on a `metric`; `format()`, `currency()`, `unit()` and `percent()`, `hideEmpty()` and `goodWhen()` on the built-in types. The definition checks them against the aggregates and the filters of the lists they read, the widget endpoint checks the data of a `metric`, a `table` and a `series` of several lines, and a `format` in the data, and `WidgetPeriod::previous()` gives the days a `metric` of its own compares its period with.

## [5.0.0-alpha.22] - 2026-11-18

Goes with `@panneau/*` `5.0.0-alpha.38`, which offers no image editor on a field without transforms (panneau-js decision 0087). Earlier versions still offer it, and the crops it makes are dropped on save, as before. Nothing changes for a field that keeps its transforms.

Image fields without transforms.

### Added

- `transforms(false)` writes `"transforms": false` in the definition of a `media` or `image` field, so that `@panneau/*` offers no image editor on a field whose values keep no transform, instead of dropping its crops on save (#223, panneau-js decision 0087). An `image` field without transforms leaves `rotate()`, `focalPoint()` and `transformBase()` out of its definition, and `ratios()` throws a `LogicException` next to it, as `crop()` does.

## [5.0.0-alpha.21] - 2026-11-17

Goes with `@panneau/*` `5.0.0-alpha.37`, which draws the overviews (panneau-js decision 0084): dashboard pages, summaries above lists, the `breakdown` widget, widgets on the aggregates of a resource, and the period. Earlier versions ignore dashboard pages, summaries and periods, and show a widget of an unknown type in place of a `breakdown`. Nothing changes for a definition without overviews.

Overviews: dashboard pages, the aggregates of a resource, summaries above lists, and a period.

### Added

- Overviews (#215, panneau-js decision 0084): numbers, curves and breakdowns of one or more resources, without code.
  - **Dashboard pages:** `Page::dashboard($id)->widgets([...])`, a page of widgets in `pages.{id}.widgets`, whose data is `GET {api}/dashboard/widgets/{widget}?page={id}`. `Page::dashboard('home')` can hold the widgets of the home page instead of `Panneau::dashboard()`, which doesn't change.
  - **Aggregates of a resource:** `$list->aggregates(sum: [...], groupBy: [...], dates: [...])`, `list.aggregates` in the definition, and `GET {api}/resources/{resource}/aggregate`, which counts or sums the items the user can list, with the list's filters and search, by a period or by a field. Repositories implement the optional `Panneau\Contracts\Repositories\Aggregates`; `EloquentRepository` does, with a `GROUP BY` on MySQL, MariaDB, PostgreSQL and SQLite, and in PHP where SQL can't group.
  - **Widgets on aggregates:** `Widget::breakdown()`, and `resource()` on a `stat`, a `series` and a `breakdown`, with `count()`, `sum()`, `per()`, `by()` and `target()`. A `stat` and a `breakdown` with data of their own can have a `target` and parts.
  - **Summaries above lists:** `Resource::summary()` returns widgets, or a `Summary` with `listCollapsed()`; `Widget::followsList(false)`; `GET {api}/dashboard/widgets/{widget}?resource={resource}` with the list's filters and search.
  - **A period:** `period()` on a dashboard page and a summary, `Widget::period()`, and `period[option]`, `period[from]` and `period[to]` at the widget endpoint.
  - The data of a widget (`WidgetData` or a closure of `using()`) gets a `Panneau\Dashboard\WidgetRequest` from the container: its page, or its summary with the list's query, and the period. `WidgetData::data()` doesn't change.

### Fixed

- `GET {api}/dashboard/widgets/{widget}` under a prefix with a parameter of its own (`tenants/{tenant}`) read the prefix's parameter as the widget (#215).

## [5.0.0-alpha.20] - 2026-11-17

Goes with `@panneau/*` `5.0.0-alpha.36`, which shows the language switcher and opens items in their form by default (panneau-js decisions 0083 and 0082). The definition now always writes `open`: earlier `@panneau/*` versions read it too, so items open in their form with them as well; they ignore `interfaceLocales`.

The languages of the interface, and items that open in their form by default.

### Added

- The languages of the interface, with a switcher in the app (#217, panneau-js decision 0083): `panneau.interface_locales` lists them, by locale with their names (`['fr' => 'Français', 'en' => 'English']`), or as locales named by the intl extension. With two or more, the definition has `interfaceLocales`, `GET {api}/locale/{locale}?next=…` keeps the choice in the session and goes back to the app, and Panneau's routes are in the language chosen. `@panneau/*` with the switcher shows it in the sidebar, the dock and "Go to…"; earlier versions ignore it.

### Changed

- **Items open in their form by default** (#216, panneau-js decision 0082): `Resource::open()` returns `'edit'` instead of `'panel'`. The title of an item opens its form, its show route redirects there, and rows show "Edit" without "View"; an item the user can't update still opens in its panel. **To keep the panel** on a resource (items read more than edited, or shown with their preview), override `open()` to return `'panel'`. The definition always writes `open`, also when it is the default.
- The upgrade tools (`ResourceIndexRector`, `panneau:install --upgrade --check`) no longer suggest `open(): 'edit'` for a 1.x list without a show button: it is the default.

## [5.0.0-alpha.19] - 2026-11-17

Goes with `@panneau/*` `5.0.0-alpha.33`, which reads collapsible groups and emphasized entries; earlier versions ignore them, and show the menus as before.

Collapsible groups and emphasized entries in menus.

### Added

- Collapsible groups and emphasized entries in menus (#211, panneau-js decision 0079): `MenuItem::group(...)->collapsible()` and `->collapsed()`, and `->emphasis()` on a `resource`, `page` or `link`. `@panneau/*` `5.0.0-alpha.33` shows them; earlier versions ignore them.

## [5.0.0-alpha.18] - 2026-11-17

Goes with `@panneau/*` `5.0.0-alpha.32`: earlier versions read the `null` `user.resource` of a user outside the resource `users` as `users`, and keep the profile link that isn't found.

The profile link of users outside the resource `users`.

### Fixed

- In the `external` mode, the user's name no longer links to a profile that isn't found when the user is outside the scope of the resource `users`, such as an admin let in by the domain of their email (#202). The definition's `user.resource` is `users` when the user is an item of it they can `view` and `update`, and `null` otherwise, which `@panneau/*` `5.0.0-alpha.32` reads as no profile (folkloreinc/panneau-js#287). Without a resource `users`, it is left out, as before.

## [5.0.0-alpha.17] - 2026-11-16

Goes with `@panneau/*` `5.0.0-alpha.29`, which it needs: resource types (panneau-js decision 0077) are new in that release, and earlier versions don't send the `type` that creating an item of a resource with types now requires.

Resource types, and the upgrade from 1.x converts them; the duration of embeds.

### Added

- Embed values have the `duration` the provider gives, in seconds (Vimeo's oEmbed does), and Dailymotion and TikTok join the default embed providers (#205). `folklore/laravel-eclair`'s `EclairEmbedResolver` resolves embeds through Eclair instead.
- Resource types (#138, [decisions/0021](docs/decisions/0021-resource-types.md), panneau-js decision 0077): `Resource::types()` lists subclasses of `ResourceType`, each with `fields()` of its own, `label()`, `description()`, `icon()` and `canCreate()`. Items have a `type` (`typeOf()`, the `type` attribute by default) and the fields of their type, which validation, saving, serialization, references and field checks use. A field of the resource can be for some types only (`onlyForTypes()`, `exceptForTypes()`, by id or by class, a class including the types that extend it): the definition gives it to those types, and without a `layout()`, a layout that keeps it where `fields()` declares it. Types can extend types, and add to the values of their items (`ResourceType::toItem()`). A create needs a `type` of the resource (`422` with `errors.type` otherwise), a type that can't be created is a `403`, and updates ignore it. A resource with types gets a `select` field `type` (`notInForm`) and a `select` filter `type`, unless it declares them. `Field::isNotInForm()` reads `notInForm()`.
- The upgrade from 1.x converts resource types: the `ResourceTypesRector` rule makes subclasses of `Panneau\Support\ResourceType` 5.x types (their 1.x id, `label()`, `canCreate()`), `$types` becomes `types()` without a TODO, `onlyForTypes()` and `exceptForTypes()` are kept, the `$jsonResource` of a type becomes its `toItem()`, and `panneau:install --upgrade --check` no longer reports them as manual. A TODO that earlier rules left on types is removed.

## [5.0.0-alpha.16] - 2026-11-09

Goes with `@panneau/*` `5.0.0-alpha.28`, which it needs: `notInForm` and the `filter[ids][]` of lists are new in that release.

Fields that items give but forms leave out (`notInForm()`), and lists filtered by ids.

### Added

- `Field::notInForm()`: a field that items give, but that forms leave out, even when the layout names it, such as the URL of a page used as `itemSubtitle()`. The definition gives it `"notInForm": true`, and the field is never validated nor saved from a request (panneau-js decision 0071, #199). Needs `@panneau/*` with `notInForm`; earlier versions show the field in the form.
- Lists read `filter[ids][]`, a filter of every list: they keep the items with those ids, at most 100, with the other filters, the search and the sort (panneau-js decision 0069, #199). The "Show" of the items an action changed uses it, and the conformance kit checks it (`list.filter-ids`).

## [5.0.0-alpha.15] - 2026-11-06

Goes with `@panneau/*` `5.0.0-alpha.27`, whose file field shows the thumbnail this release sends.

The subtitle of items (`itemSubtitle()`), shown on the card of a selected relation, and the thumbnail of a mediatheque media's file.

### Added

- `Resource::itemSubtitle()`: the field shown under the title of an item. Definitions give it, and references to related items give its value as `description`, which the card of a selected relation shows (panneau-js decision 0067).
- The `file` of a mediatheque media gives the media's thumbnail (`thumbnailUrl`: the image, or the poster or first thumbnail of other types), which the file field of `@panneau/fields` shows on the edit form.

## [5.0.0-alpha.14] - 2026-11-05

Goes with `@panneau/*` `5.0.0-alpha.19`, which it needs: compound fields and the `in_use` reason of skipped items are new in that release.

Compound fields (`Credits`, `Sessions` as a type, `Layout\Publication`), and deleting an item that something else uses no longer answers a `500`.

### Breaking changes

- `Sessions` describes `"type": "sessions"` with `multiple`, instead of `"type": "repeater"` (panneau-js decision 0065, #187). Values and validation don't change. Without the `sessions` plugin of `@panneau/fields`, the app shows the same repeater; `@panneau/*` before compound fields shows a placeholder instead.

### Added

- Compound fields (panneau-js decision 0065, #187): a subclass of `Group` or `Repeater` whose `type()` isn't built in describes a type of a plugin with its `fields` (and `multiple` for a repeater), validated and saved as the group or the repeater it is. `Credits` is one: a person (`people()`, with `name` for a person who isn't in the resource, unless `names(false)`), roles (text, or a relation with `roles()`), `featured`, and `append()`. `Layout\Component` takes children, which the app gives to the component, and `Layout\Publication` frames the publication fields with the `publication` component of `@panneau/forms`. Needs `@panneau/*` with compound fields.

### Fixed

- Deleting an item that something else uses no longer answers a `500` (#189). A repository that can't delete an item because it is in use throws the new `Panneau\Exceptions\ItemInUseException`: `delete` skips that item with the reason `in_use` (folkloreinc/panneau-js#240) and deletes the others, whose `undo` lists only them, and a `DELETE` of the item answers a `409` problem. `MediathequeRepository` throws it for a media that a model uses (`MediaInUse`). `@panneau/*` with the `in_use` reason names the item in its toast; earlier versions count it as skipped.

## [5.0.0-alpha.13] - 2026-11-05

Goes with `@panneau/*` `5.0.0-alpha.18`, which it needs: the dashboard widgets, undo, the `muted` tone and the thumbnails of media libraries are new in that release.

The dashboard of the home page, undo instead of a confirmation, thumbnails in the lists of media libraries, and a fix of the upgrade audit on first-class callables.

### Breaking changes

- `delete` on a model with `SoftDeletes` no longer asks for a confirmation: it runs, and the toast offers to undo it with the new `restore` action. A run on more than 100 items still asks.

### Added

- The dashboard of the home page (panneau-js decision 0064, #178): `Panneau::dashboard()` declares its widgets, per user, with `Widget::stat()`, `Widget::series()`, `Widget::list()` and `Widget::make()` for the widgets of plugins. A `stat` or a `list` can read the list of a resource (`resource()`, checked when the definition is built); the others get their data from a `WidgetData` class or a closure (`using()`), at `GET {path}/api/dashboard/widgets/{id}`, which answers the widgets of the user's dashboard only, checks the shape of their data (a `500` that names the wrong keys in the log), and keeps it for `cache($seconds)` per user, locale and context. With widgets, the home page is the dashboard. Needs `@panneau/*` with the dashboard widgets.
- Undo instead of a confirmation (folkloreinc/panneau-js#230, #179). `delete` on a model with `SoftDeletes` is declared `undoable`: the app runs it without a confirmation, and its result carries `"undo": { "action": "restore", "items": [...] }` with the ids it deleted, which the new built-in `restore` (`RestoreAction`) puts back. `undoneBy('unarchive')` (or `$undoneBy`) declares the inverse of an action, run on the items that succeeded, and `hidden()` offers that inverse nowhere. A run on more than 100 items (`Action::UNDO_LIMIT`) carries no `undo`. Needs `@panneau/*` with undo; earlier versions ignore `undoable` and `undo`, and keep confirming.

### Changed

- The docs of the options' `tone` give what each tone means for a state, with the new `muted` for what is over (Archived, Cancelled), which needs `@panneau/*` with that tone (folkloreinc/panneau-js#226).
- The image of the items of a media library (`MediaResource::itemImage()`) is their `media`: its list offers the gallery, and the table shows their thumbnails, with the clients that don't default to it yet (panneau-js decision 0061, folkloreinc/panneau-js#231). A library can return another field.

### Fixed

- `panneau:install --upgrade --check` and the Rector rules no longer crash on a project that uses first-class callables (`foo(...)`, PHP 8.1): they read no arguments from them (#184).

## [5.0.0-alpha.12] - 2026-11-04

Goes with `@panneau/*` `5.0.0-alpha.17` (`5.0.0-alpha.16` works too: the sortable column headers are already in it).

Lists that declare no sorts can now be sorted by their columns.

### Breaking changes

- A list without `sorts()` now accepts the `sort` param for the sortable fields of its columns, and its headers sort them. To keep a list unsortable, call `sorts([])`.

### Changed

- A list that doesn't declare its sorts (`sorts()`) sorts by the fields of its columns whose values sort as they are stored, and its column headers sort: text, numbers, dates, durations, amounts, booleans and single choices, in one locale, and not computed by `resolveUsing()` (`Field::isSortable()`). `EloquentRepository` leaves out accessors, relations, and ranges and amounts without their casts (the new `SortsFields` contract). `sorts([])` turns sorting off, and a column marked `sortable()` now adds its field to the sorts the query accepts (#176).

## [5.0.0-alpha.11] - 2026-11-04

Goes with `@panneau/*` `5.0.0-alpha.16`, which it needs: the `daterange`, `money`, `address` and `link` types, the `postalCode` and `providers` rules, and the new settings of `duration`, `tel`, `country` and `color` are new in that release.

New field types and better versions of existing ones, all additive: date ranges and money, addresses and links, durations in a declared unit, phone extensions, several countries, the providers of an embed and color palettes.

### Added

- `DateRange` and `Money` fields, the `daterange` and `money` types of the protocol (panneau-js decision 0053, folkloreinc/panneau-js#198, folkloreinc/panneau-js#200). A range is `{ start, end }`, days or with `time()` date-times, with `allDay()`, `open('start'|'end'|'both')`, `timeZone()` and `chooseTimeZone()`; an amount is `{ amount, currency }`, an integer in the minor unit of an ISO 4217 currency, with `currency()` or `currencies()`. The types imply the `daterange` and `money` rules, which the server enforces with a message for each failure (a missing start or end, an end before the start, an amount that isn't an integer, a currency that isn't allowed); `min()` and `max()` of a `Money` apply to the amount, in minor units.
- The `AsDateRange` cast (`AsDateRange::class.':starts_at,ends_at'`, with optional columns of the zone and of `allDay`, or `AsDateRange::columns()`) and the `AsMoney` cast (`AsMoney::class.':price_cents,currency'`, or a fixed currency, `':price_cents,CAD'`), and `Panneau\Money\Money`, a value object with `fromDecimal()` rounded to the digits of ISO 4217 (`Panneau\Money\Currency`, the table of `@panneau/protocol`), `toDecimal()` and `format()`.
- On an attribute with the `AsDateRange` cast, `EloquentRepository` reads a `date-range` filter as an overlap of ranges, open bounds included, and sorts by the start column; it sorts an `AsMoney` attribute by its amount. Lists show `daterange` and `money` fields by default, and calendars take a `daterange` field.
- The `Sessions` preset: a `Repeater` of `dates` (a `DateRange` with `time()`) and, with `venues()`, a `venue` relation, to which `append()` adds fields.
- `php artisan panneau:convert-money`, which turns the amounts that a project kept in major units (floats, decimals) into minor units: from a column to an integer column, or a key of a JSON column into a money value, in the currency of `panneau.money.currency` (`--currency`), with `--dry-run` and `-v`. `panneau:install` writes `DateRange` and `Money` fields for the attributes of these casts, and `--check` suggests them for two date fields named as a start and an end, and for a `Number` with a currency in its strings.
- The `Address` field, the `address` type of panneau-js decision 0054: `{ street, unit, city, region, postalCode, country }`, and `point` with `point()`, with `country()`, `countries()`, `preferred()` and `requiredParts()`. Once a street, a unit, a city, a region or a postal code is filled (a country alone is no address, and saves as `null`), the backend checks the required parts, the country and a postal code of the address's country, each on the path of its part (`address.postalCode`), and saving normalizes the parts (the country in capitals, the regions of Canada and the United States as codes, the postal code in the format of its country) (folkloreinc/panneau-js#199).
- The protocol's `postalCode` rule (`Panneau\Rules\PostalCode`, `Text::postalCode()`), with a country code or another field of the form: Canadian and US postal codes, once normalized (panneau-js decision 0054).
- `php artisan panneau:convert-addresses` turns the parts of addresses kept in separate columns (`panneau.addresses.columns`, `panneau.addresses.country`) into address values in a JSON column, and the upgrade from 1.x points the groups of a street, a city and a postal code to `Address` (panneau-js decision 0054).
- The `Link` field, the `link` type of panneau-js decision 0055: `url`, `page`, `email`, `tel`, `file` and a site's types (`types()`), with `pages()`, `libraries()`, `newTab()`, `linkLabel()` and `resolvePageUrlUsing()`. The backend checks the parts of the type on their paths (`link.url`, `link.page`), keeps only those, sets `newTab`, and items give the reference and the URL of the page or the file of the links at the top of a resource. The upgrade from 1.x points the groups of a label, a URL and a new tab toggle, and the `Url` fields that accepted `mailto:`, to it (folkloreinc/panneau-js#202).
- Lists without columns show `address` fields, with the other simple types.
- `Duration::unit()` and `Duration::largestUnit()`, and `Duration::precision()` takes `hours` and `days` too (panneau-js decision 0056): a duration is a whole number of its unit, `seconds` (the default), `minutes`, `hours` or `days`, and the admin's input can show days. The three refuse another unit with an `InvalidArgumentException`. The server still checks a whole number, 0 or more (folkloreinc/panneau-js#211).
- Phone extensions (folkloreinc/panneau-js#212, panneau-js decision 0057): `Tel::extension()` allows an extension after `;ext=`, `+15145550199;ext=123`, and the `tel` rule with `extension` accepts it. `PhoneNumber::toE164()` keeps the extension typed after a number when asked (`ext. 123`, `x123`, `poste 123`), and `splitExtension()`, `withoutExtension()` and `extension()` read them. In `panneau.phones.columns`, `'table.column' => ['extension' => true]` makes `panneau:convert-phones` keep those extensions, and `['extension' => 'its_column']` merges an extension kept in another column.
- Several countries, the providers of an embed, and color palettes (panneau-js decision 0058): `Country::multiple()`, a list of distinct allowed codes in their order (folkloreinc/panneau-js#213); `Embed::providers([...])`, the portable `providers` rule, which resolves the URL during validation and refuses one it can't resolve or whose provider isn't listed (folkloreinc/panneau-js#214); `Color::palette([...])`, the colors to pick from, whose values are the only ones accepted (folkloreinc/panneau-js#215).

## [5.0.0-alpha.10] - 2026-11-04

Goes with `@panneau/*` `5.0.0-alpha.15`, which it needs: the pages of the app for password reset, email verification, two-factor authentication, the account and passkeys, and the buttons of OAuth providers, are new in that release.

The whole auth of the `panneau` mode, each part off by default: password reset and email verification, two-factor authentication that a site can require by config, ability or role, the account page, passkeys and OAuth providers.

### Breaking changes

- Requires `@panneau/*` `5.0.0-alpha.15` or later (see above).
- `laravel/passkeys` (`^0.2`) is now a requirement, as Fortify requires it.

### Added

- OAuth providers on the login page of the `panneau` auth mode (panneau-js decision 0052, decision 0020), with Socialite (suggested): `panneau.auth.providers` (label, allowed `domains`, `scopes`, `with`, `driver`), and `auth.providers` in the definition with the URL of their `GET auth/providers/{provider}/redirect`. The callback needs a verified email (Google's `email_verified`), in an allowed domain and, for Google, with its `hd` claim in it, and the user with this email (or the one of a `Panneau\Contracts\Auth\ResolvesProviderUsers` in `panneau.auth.provider_users`) allowed in by the gate. It goes to `next`, or back to the app with `authError` (#34).
- Passkeys in the `panneau` auth mode (panneau-js decision 0051, decision 0019), with `panneau.auth.passkeys`, on `laravel/passkeys` (now required, `^0.2`, as Fortify requires it) without its routes: `POST auth/passkeys/options` and `POST auth/passkeys/login` log in with a passkey, without a second factor; `GET` and `POST account/passkeys`, `POST account/passkeys/options` and `DELETE account/passkeys/{passkey}` list, add and remove the passkeys of the account, behind a password confirmation. The user implements `PasskeyUser` with `PasskeyAuthenticatable` (#163).
- The account of the current user in the `panneau` auth mode (panneau-js decision 0050, decision 0018): `GET` and `PATCH account` (the name and the email) and `PUT account/password` (with `currentPassword`), and `auth.account` in the definition. They run the Fortify actions of `panneau.auth.update_profile_using` and `panneau.auth.update_password_using`; Panneau's defaults save an Eloquent user, and send Panneau's verification link to a new email with `email_verification` (#161).
- Two-factor authentication in the `panneau` auth mode (panneau-js decision 0049, decision 0017), with `panneau.auth.two_factor`, on Fortify's `TwoFactorAuthenticatable` trait, actions and TOTP provider, without Fortify's routes: a password login answers `202` for a user who has it, and `POST auth/two-factor/challenge` ends it with a code or a recovery code; `GET`, `POST` and `DELETE account/two-factor`, `POST account/two-factor/confirm` and `POST account/two-factor/recovery-codes` set it up, confirm it, make new recovery codes and turn it off. `panneau.auth.two_factor_required` (`true` or a Gate ability) and the roles of the roles module with `'two_factor' => true` require it: those users get a `403` problem of type `urn:panneau:problem:two-factor-required` until it is on. Its changes need a recent password: a `423` problem of type `urn:panneau:problem:password-confirmation`, and `POST auth/password/confirm` (`panneau.auth.password_timeout`) (#160).
- Password reset and email verification in the `panneau` auth mode (panneau-js decision 0048, decision 0016), off by default. `panneau.auth.password_reset` adds `POST auth/password/forgot` and `POST auth/password/reset`: the link is sent with `Panneau\Auth\Notifications\ResetPassword` to users that the `viewPanneau` gate allows in, opens the page of the app (`{path}/auth/reset-password`), and the new password is set by the Fortify action of `panneau.auth.reset_password_using` (`Panneau\Auth\ResetUserPassword` by default) on the broker of `panneau.auth.passwords`. `panneau.auth.email_verification` refuses users whose address isn't verified (`MustVerifyEmail`) with a `403` problem of type `urn:panneau:problem:email-unverified`, serves them the page of the app without the definition, and adds `POST auth/email/verification` (sends `Panneau\Auth\Notifications\VerifyEmail`, whose link opens `{path}/auth/verify-email`) and `POST auth/email/verify`. The site's own notifications, their URLs and Fortify's routes are left alone. Both are throttled by `panneau.auth.rate_limit` (#158).

## [5.0.0-alpha.9] - 2026-11-03

Goes with `@panneau/*` `5.0.0-alpha.13`, which it needs: the pages and menus, the current context, the abilities of pages and fields, hidden columns, the calendar and the `country`, `region` and E.164 `tel` types are new in the protocol of that release.

What the contests platform needs for its app shell, its roles and its lists: pages and menus in the definition, a current context with values fixed by the request (the client of its domain), abilities of fields and pages, an optional roles module, hidden columns, inline editing, the calendar and the gallery, and the `Country` and `Region` fields with phone numbers in E.164.

### Breaking changes

- Requires `@panneau/*` `5.0.0-alpha.13` or later (see above).
- `Tel` values are phone numbers in E.164 (`+15145550199`): the type implies the protocol's new `tel` rule, and the server refuses any other value. Convert the numbers kept as typed, or their forms refuse them until they are retyped (folkloreinc/panneau-js decision 0047).

### Added

- Pages and menus of the app shell in the definition, as `pages` and `menus`: declared in `config/panneau.php` (`pages`, `menus`, in the protocol's shape) or in a service provider with `Panneau::pages([...])` and `Panneau::menu('main', [...])`, which take the builders `Panneau\Navigation\Page` and `Panneau\Navigation\MenuItem` (`resources()`, `resource()`, `page()`, `link()`, `separator()`, `group()`, and `make()` for the types of plugins) or arrays, or a closure called through the container with the user as `$user` each time the definition is built, for labels in the request's locale and menus that depend on the user. The service provider wins over the config, for a page of the same id or a menu of the same name. Resource classes in menus become ids, and an entry that names a resource that isn't registered, a page that isn't declared or a page with `params` throws a `LogicException` when the definition is built. Without pages or menus, the definition is unchanged (#33).
- A current context, such as a client then a contest (panneau-js decision 0045): declared with `Panneau::context([...])`, `Panneau\Context\ContextParam` builders (`label()`, `required()`, `allLabel()`, and `resource()`, `options()`, or `search()` and `find()`, `default()`, and `fixed()` for a value that the request fixes, such as the client of its domain, which another value in the header can't widen) or a closure. The `ResolveContext` middleware (`panneau.context`), on every route of the API, checks each value of the `Panneau-Context` header for the user, in order (a param of a resource through its repository, its scope and its `view` policy), and answers a `403` problem of type `urn:panneau:problem:context` with its `param` for a value the user can't use. Resources read the values in `scope()` with `$this->context()` (`Panneau\Context\Context`: `get()`, `getOrFail()`, `has()`, `all()`, `label()`, `item()`), and menus and pages declared as closures get them. The definition has `context`, built for the values; `GET /context/{param}/options?q=` gives the choices of a param; the page of the app inlines the definition for the values in the prefix of its path, and `Panneau::bootConfig()` takes a `path`. Responses vary with the header. Without a context, nothing changes (#147).
- Abilities of fields: `canSee()` and `canUpdate()` take a Gate ability or a closure, and give the field `"abilities": { "view": false }` or `{ "update": false }` in the definition of the users without it. Items leave out the values of the fields the user can't see, in lists, items and the search, and saving ignores those of the fields they can't see or edit (panneau-js decision 0046, #148).
- A policy with `deleteAny()` hides the built-in `delete` when it refuses: the definition declares it with `"abilities": { "run": false }`, and its route answers `403` (#148).
- A policy with `runAction($user, ?object $item, string $action)` answers every action of its resource, on items and on the resource (#148).
- An optional roles module (decision 0014, #149), off by default (`panneau.roles.enabled`): roles and their permissions in config (`contests.update`, `contests.*`, `*`), roles and grants of users in a `RoleStore` (two tables by default, `panneau-roles-migrations`), the `Roles` and `Grants` fields and `panneau:role` to assign them, a `Gate::before()` that answers the permissions of Panneau and nothing else, `ResourcePolicy` as the base of the policies of resources, and ownership: users whose roles are all `owned` reach only the items of `OwnedResource::ownerScope()`, on every route. `panneau:install` generates a `ResourcePolicy` when the module is on.
- `Field::isStored()`: a field that keeps its value elsewhere returns false, and saves it from `prepare()` (#149).
- `Page::can()` takes a Gate ability or a closure: a page the user can't open has `"abilities": { "view": false }` in the definition, and the app hides it (panneau-js decision 0046, #149).
- `Column::hidden()`, a column the list doesn't show until the user shows it, and `Column::hideable(false)`, one the user can't hide (panneau-js decision 0042, #150).
- `ResourceList::calendar()`: the items on the days of a date field, in the `calendar` layout of the list, with the list's `date-range` filter on that field; and `Resource::itemImage()`, the field shown as the image of an item, in the `gallery` layout (panneau-js decision 0044, #150).
- `php artisan panneau:convert-phones` turns the phone numbers that a project kept as typed into E.164, in the columns and JSON keys of `panneau.phones.columns`, without a library of numbering plans; `Panneau\Fields\PhoneNumber` converts and formats them, and `panneau.phones.country` is the country of the `Tel` fields without `country()` (folkloreinc/panneau-js decision 0047).
- `Country` and `Region` fields, the `country` and `region` types: a country is an ISO 3166-1 alpha-2 code (`Country::CODES`, with `XK`), limited with `countries()` and ordered with `preferred()`; a region is a string, whose country comes from the field that `from()` names or from `country()`. `Tel::country()` sets the country of a new number. Lists show `country` and `region` fields without columns (folkloreinc/panneau-js decision 0047).

### Fixed

- A partial update reads the `visibleWhen` of a field with the item's values of the fields it doesn't send: a field shown when `status` is `published`, sent alone, as a list edits it in place, was dropped without an error. It is now saved on a published item (panneau-js decision 0043, #150).

## [5.0.0-alpha.8] - 2026-11-02

Goes with `@panneau/*` `5.0.0-alpha.10`, which it needs: earlier admins ignore the rules limited to a mode and would require a `Password` on every update.

The built-in item actions of panneau-js decision 0040 (show, edit, delete and, for resources that opt in, duplicate, shown by each item's abilities), `Resource::open()`, rules limited to create or update with the `Password` field, and fixes to the upgrade from 1.3 and 1.4 found on a second project.

### Breaking changes

- Every resource now has the built-in `delete`, and lists show the built-in item actions by each item's abilities, from the resource's policy: a policy that allows `delete` now shows a Delete button where alpha.7 showed none. Restrict it in the policy, or hide it with `itemActions()`.
- Requires `@panneau/*` `5.0.0-alpha.10` or later (see above).

Needs `@panneau/*` 5.0.0-alpha.10 or later, for the rules limited to a mode: an older admin applies them in both modes, and requires the password of a user on update.

### Added

- Portable rules limited to a mode of the form: `required()`, `min()`, `max()`, `pattern()`, `in()`, `before()` and `after()` take a `mode` (`required(mode: FormMode::Create)`), sent as `{ "rule": "required", "mode": "create" }`, and the server applies them only in that mode; in the other, the field accepts no value. `isRequired()` takes a mode (folkloreinc/panneau-js#165, #140).
- In the `panneau` auth mode, guests get the page of the app, without the definition, instead of a redirect: the app shows its login page when the API answers `401` (panneau-js decision 0037). `POST /auth/login` logs in with an email and a password on the guard of `panneau.auth.guard` (a session guard), throttled, and only for users the `viewPanneau` gate allows in; `POST /auth/logout` logs out. Password reset, two-factor and OAuth providers come later (#132).
- The boot config has `auth`, the `auth` of the definition, so the login page knows which logins to offer before the definition is loaded (#132).
- `panneau.auth.logout_url`, sent as `auth.logoutUrl` in the `external` mode: where the browser goes to log out, the site's own logout, which has to accept a `GET`. The app shows a "Log out" button only when it is set (#132).
- The `file` field of a `MediathequeResource` gets the mediatheque's size limit as its `maxSize`: the largest `max_size` of the library's types (or `ingest.max_size`), none when one has no limit. An explicit `maxSize()` in `file()` wins. `MediaResource::maxFileSize()` gives the default of other libraries, none by default (#136).
- A `Password` field, for users resources: a `text` field with `settings.secret` and `{ "rule": "required", "mode": "create" }` in the definition, so the admin marks it required on create only. It is never sent, required to create the item only (`required()` included; `required(mode: FormMode::Update)` on update too), optional to update it (an empty value keeps the current password), checked with `Password::defaults()`, and hashed once, unless it is already a hash that the app's hasher accepts (`Hash::isHashed()` and `Hash::verifyConfiguration()`, as Eloquent's `hashed` cast); `hashed(false)` leaves the hashing to the repository. `Field::omits()` lets a field leave a value out of the values saved. The Rector rules convert the 1.x `Password` to `Password->hashed(false)`, with a TODO, since 1.x projects hash in their repository, and `--check` lists the `Password` fields that say neither `hashed()` nor `hashed(false)`, in every source folder; the 1.x confirmation is gone (#128, #140, #141).
- `Text::secret()`, sent as `settings.secret`: the value is a secret, typed in a password input and shown as dots. `Text::writeOnly()` never sends the stored value back (items have `null`), and an update that leaves it out or sends it empty keeps it, for a secret the project keeps encrypted (folkloreinc/panneau-js#143).
- A `tone` on the options of `Select`, `Tags` and `SelectFilter`, which colors them as badges in lists and details: a key of an option, or the `tone()` method of an enum case, as `label()` (folkloreinc/panneau-js#144).
- Lists paged with cursors: `$list->cursorPagination()`, sent as `list.pagination: "cursor"` when the repository is `CursorPaginated`, as `EloquentRepository` is (`cursorPaginate()`). The list then reads `cursor` instead of `page` (`ResourceQuery::$cursor`), calls `cursorQuery()`, and answers `meta: { perPage, nextCursor, previousCursor }` without a total; an unreadable cursor is a `422` with `errors.cursor`. A Scout search pages by number behind its cursors. Numbered pages stay the default (panneau-js decision 0039, folkloreinc/panneau-js#150).
- The built-in item actions of panneau-js decision 0040: `show`, `edit`, `duplicate` and `delete` exist on every resource without being declared, and the app shows each one by the abilities of each item. Items now have `duplicate` next to `view`, `update` and `delete`: the policy's `duplicate()`, or else `create`, and `false` unless the resource opts in with `duplication()`, the repository is `Duplicable`, the app has the duplicate route, and the user can view the item. `Resource::itemActions()` says which ones the app shows, in which order (`null`, the default, for the four, left out of the definition); it only hides buttons, and an unknown id throws. The built-in `delete` answers `POST /resources/{resource}/actions/delete` for every resource, authorized by the policy's `delete`; `DeleteAction` is only declared to replace it. Needs `@panneau/*` with decision 0040 (#142).
- Duplicating, for the resources that opt in: `Resource::duplication()` returns what a copy includes, `Duplication::make()->relations([...])`, and `null` by default, which leaves `duplicate` off. `POST /resources/{resource}/{id}/duplicate` copies the item through its `Duplicable` repository and answers `201` with the copy and its `ETag`. `EloquentRepository` copies the attributes (`replicate()`) and the listed relations: `BelongsToMany` and `MorphToMany` with their pivot values, `HasOne`/`HasMany` and their morph versions by copying the children, and the relations of the children with dot paths. Unique slugs get a free value (`-copy`, `-copy-2`…); another unique value is a `409` problem. The resource's new `duplicating($item, $copy, $request)` hook changes the copy before it is saved, and `duplicated($item, $copy, $request)` runs after, all in one transaction. A relation the repository can't copy throws when the definition is built (`Duplicable::checkDuplication()`), not on a click. Duplicating needs `view` on the item. `resourceRoutes(only: [...])` takes `duplicate` (#142).
- `EditAction` and `ShowAction`, to replace the built-in links: `EditAction::make()->url(...)`, `->route(...)`, `->label(...)`. The ids `show` and `edit` are reserved for links (#142).
- `Resource::open()`: `'panel'` (the default, left out of the definition), or `'edit'`, sent as `"open": "edit"`, so that the title of an item opens its form, and its show route redirects there; another value throws (#142).
- The page of the app writes `<meta property="csp-nonce">` when the request has a CSP nonce of Vite (`Vite::useCspNonce()`), so that `@panneau/app` and React Aria use it; views get it as `$nonce` (folkloreinc/panneau-js#152).

### Changed

- `panneau:install` writes `@panneau/app` `^5.0.0-alpha.10` in `package.json`, the first alpha that applies the rules limited to a mode (#140).

### Fixed

- `Panneau::routes()` moves the routes of the site registered before it, outside Panneau's path, after its own: a page route of the site such as `/{page}`, loaded first by a `RouteServiceProvider` listed before the provider that loads `routes/panneau.php`, caught `/panneau`. The site's routes under Panneau's path keep their precedence (#131).
- The definition's `user` has the name and email of users that expose them as methods (`name()`, `email()`), as the entities of laravel-folklore, instead of an empty name (#135).
- `panneau:install --upgrade --check` lists only what is left of 1.x on a resource that already extends a 5.x resource, instead of every method as `manual`; and once `package.json` has only `@panneau/*` 5, it no longer lists the files that import 5.x modules (#129).
- Each run of the Rector rules gets a cache of its own: Rector's shared cache skipped the files it had seen unchanged, after a fix by hand of a parent class or with a newer release of the rules (#130).
- The Rector rules keep the row buttons of a 1.x `index()`: the `show`, `edit`, `duplicate` and `delete` of its `actions` column (on the column of a field too) become `itemActions()`, in their order, so that the list shows what it showed in 1.x, and no `duplicate` it didn't have; `withoutActionsColumn` gives `[]`. Nothing is written for what the 5.x default shows (`show`, `edit` and `delete`, with `duplicate` or not, since it needs `duplication()`), nor without an `actions` column, and a column whose buttons aren't a literal list gets a TODO. The rules no longer write `DeleteAction` in `actions()`, and no longer drop `show` and `edit`. Without `show`, a TODO suggests `open(): 'edit'`, and a 1.x list with a duplicate button gets a TODO to opt in with `duplication()`. `--check` says what the buttons become, and lists the duplicate of a 1.x list once, as `manual` (#142).
- `--check` lists a concrete 1.x base of resource types that no resource lists, and an indented `on:` key of a workflow (a step's `with:`) no longer hides the `branches:` under it (#126).

## [5.0.0-alpha.7] - 2026-10-30

Goes with `@panneau/*` `5.0.0-alpha.7`.

### Fixed

- `panneau:install --upgrade --check` lists the references to 1.x contracts that 5.x doesn't have (`Panneau\Contracts\ResourceItem`, `Repository`…) anywhere in the project, with their file and line: an entity contract that extends `ResourceItem` breaks the site, not only the admin, once 5.x is installed. Files that another section lists (resource types, controllers, files to delete) are left out, and the other uses are counted by file (#122).
- `panneau:install --upgrade` writes the JS entry in the project's JS directory, `resources/assets/js/panneau.tsx` when the project's JS is there, with the same path in the Vite config and `app.entry`. The directory is the one with the entry of an earlier run, the most `@panneau/*` imports, or the one `package.json` or `tsconfig.json` names (#123).
- `--check` no longer reports a workflow branch named after Panneau (`branches:` and `tags:` under `on:`), and the Rector rules replace `translationsNamespace()`, which 5.x never calls, with a TODO that names its keys for `pluralLabel()` and `singularLabel()`, or keep it with the TODO when the resource calls it (#124).

## [5.0.0-alpha.6] - 2026-10-30

Goes with `@panneau/*` `5.0.0-alpha.7`.

### Added

- `php artisan panneau:install --upgrade` migrates a 1.3 or 1.4 project: it converts `config/panneau.php`, writes the service provider, routes file and JS entry (Vite next to the site's bundler), moves a 1.x override of the page aside, keeps what it changes as `{file}.1x.bak` (never overwriting a backup), and lists what to move by hand and the files the package now provides. `--upgrade --check` reports what the project has and what each part becomes, without writing: resources, types, fields, controllers, routes, resolvers, request macros, build and deployment files. It reads the project without running it ([decisions/0013](docs/decisions/0013-upgrade-from-1x.md), [migration guide](docs/migration.md), #114, #118).
- Rector rules for 1.x resources and fields, in `rector.php`: static properties to methods, `index()` to `list()`, field classes and builder methods to 5.x, and `// TODO(panneau-5)` comments where they can't convert (overridden `make*()` methods, methods the 5.x class doesn't have), which `--check` lists ([migration guide](docs/migration.md#5-run-the-rector-rules), #115, #119).
- `RichText` settings, for the rich text field of `@panneau/editor`: `toolbar()`, `headings()`, `style()` for block styles (a class on an element, `<p class="big">`), and `linksInNewTab()`, which refuse what the protocol refuses (folkloreinc/panneau-js#128, #120).

### Changed

- `folklore/laravel-panneau` requires `nikic/php-parser` ^5.0, for the upgrade (#114, #118).

## [5.0.0-alpha.5] - 2026-10-27

Goes with `@panneau/*` `5.0.0-alpha.6`.

### Added

- Seven field types: `Tel`, `Range`, `Duration`, `Json`, `Tags`, `Embed` (`GET /embeds`, on an allowlist of oEmbed providers, resolved again at save) and `Location` ([decisions/0012](docs/decisions/0012-embeds-and-more-field-types.md), #100, #101). They go with `@panneau/*` `5.0.0-alpha.6`.
- A `media` field can allow several libraries: `resource([Images::class, Documents::class])`, or every library of the definition without `resource()`. Its values carry the `resource` of each media, which requests need when the field allows several libraries, and references give it always (panneau-js decision 0027, #95).
- The `Image` field, a `media` field for images: `ratios()`, `rotate()`, `focalPoint()`, `transformBase()`, and `accept` `image/*` by default (panneau-js decision 0031, #98).
- The `crop` portable rule on `media` and `image` fields, `crop(ratios: [...], required: true)`, checked on the transform of each media (#98).
- `MediaInfo.error` on the mediatheque: why a failed media failed (`{ code, message }`), from its latest failed run or the rendition that failed (#108).
- Transforms keep `base` and `baseTransform`, for a transform made over the media's own, and the keys of editor tools (#98).
- The media's own transform in `MediaInfo.transform`, and so in references: `MediaResource::mediaTransform()`, from the library's `transform` field or the mediatheque's `transform` (#98).

### Changed

- `MediaTransform::normalize()` keeps the keys it doesn't know instead of dropping them (#98).
- References of `media` values have a `resource`, the media's library. A `media` field without `resource()` allows every library, instead of finding none when the definition has several. `ValidationContext` has a `libraries` closure, given by the controllers (#95).

### Breaking changes

- `MediathequeResource` needs `laravel-mediatheque` 2.0.0-alpha.8 or later, which has the media's `transform` (#98).
- A `media` field that allows several libraries stores `{ id, resource, transform }`: a value saved without `resource` before the field allowed several libraries isn't resolved, and needs migrating (#95).

## [5.0.0-alpha.4] - 2026-10-23

Goes with `@panneau/*` `5.0.0-alpha.5`.

### Added

- Global search: `GET {panneau.path}/api/search`, through the repositories, or Laravel Scout for searchable models; `q`, `limit` and `resources`; the `panneau-search` rate limiter; `panneau.search.enabled` ([decisions/0010](docs/decisions/0010-global-search.md), #96, #97).
- Slugs that check their value: `Slug::unique()`, `url()`, `disabledWhen()`, `POST resources/{resource}/fields/{field}/check`, and `ChecksSlugs` for repositories that aren't Eloquent ([decisions/0011](docs/decisions/0011-slug-checks.md), #99).
- Replacing the file of a media on the mediatheque with `Mediatheque::replaceOriginal()`; `replace()` lets a library allow type changes. Needs `laravel-mediatheque` 2.0.0-alpha.5 or later (#93, #94).
- Parts of the API: `Panneau::uploadRoutes()` and `Panneau::resourceRoutes($resources, only: [...])`, without the app page (#87).
- Routes under a prefix with its own parameter: the controllers read their route parameters by name (#88, #90).

### Changed

- A media library explains why it refuses the media of `Mediatheque::fake()` (#89, #91).
- The search route is on by default.

## [5.0.0-alpha.3] - 2026-10-22

Goes with `@panneau/*` `5.0.0-alpha.4`.

### Added

- Direct uploads to an S3-compatible disk, signed by Panneau (Uppy 6): `POST uploads/sign` and `POST uploads/{upload}/complete`, off by default, behind the `uploadPanneauFiles` gate; the `panneau_uploads` table and `panneau:prune-uploads`; `ActionValues::upload()` ([decisions/0007](docs/decisions/0007-direct-uploads.md), #82).
- The `File` field, and `Field::prepare()` with `SaveContext` ([decisions/0008](docs/decisions/0008-field-preparation.md), #83).
- Media libraries are resources: `MediaResource` on an Eloquent model, or `MediathequeResource` on `laravel-mediatheque` 2; the `Media` field, with a per-use `transform` ([decisions/0009](docs/decisions/0009-media-libraries.md), #86).
- Dry runs of actions (#77, #78).

### Breaking changes

- The protocol has no `/media` endpoints any more: media are items of a `media` resource.
- `Media` fields name a library (optional with a single one) and store `{ id, transform }`, or ids with `->transforms(false)`.
- A list in a resource's `scope()` is a `whereIn` constraint, and isn't set on created items.

## [5.0.0-alpha.2] - 2026-10-20

Goes with `@panneau/*` `5.0.0-alpha.2`.

### Added

- The theme of `config('panneau.theme')` in the definition (#74, #75).
- `DateRangeFilter` reads the bounds of a range (`filter[published_at][from]`, `[to]`) (#73, #76).

### Breaking changes

- Repositories other than `EloquentRepository` receive a date-range filter as `['from' => …, 'to' => …]`, and `ResourceQuery` keeps the `from` and `to` keys of a filter value.

## [5.0.0-alpha.1] - 2026-10-16

Goes with `@panneau/*` `5.0.0-alpha.1`. A rewrite: the reference implementation of the Panneau protocol. PHP 8.3+, Laravel 12 or 13.

### Added

- The `ResourceRepository` contract, `EloquentRepository`, adapters registered by contract, and `ResourceQuery` (#61, #62).
- Resource, field, layout, list and action builders that produce the protocol's definition (#63, #64).
- The HTTP API of the protocol: opt-in routes with middleware, definition, list, show, create, update, delete, actions, `ETag`/`If-Match`, `application/problem+json`, required Policies, validated data only (#65, #66).
- Contract tests against the protocol's OpenAPI document, and its conformance kit in CI (#67, #68).
- `php artisan panneau:install`, and the admin page with its JS entry (#69, #70, #71, #72).

[Unreleased]: https://github.com/folkloreinc/laravel-panneau/compare/v5.0.0-alpha.50...v5.x
[5.0.0-alpha.50]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.50
[5.0.0-alpha.49]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.49
[5.0.0-alpha.48]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.48
[5.0.0-alpha.47]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.47
[5.0.0-alpha.46]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.46
[5.0.0-alpha.45]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.45
[5.0.0-alpha.44]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.44
[5.0.0-alpha.43]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.43
[5.0.0-alpha.42]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.42
[5.0.0-alpha.41]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.41
[5.0.0-alpha.40]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.40
[5.0.0-alpha.39]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.39
[5.0.0-alpha.38]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.38
[5.0.0-alpha.37]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.37
[5.0.0-alpha.36]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.36
[5.0.0-alpha.20]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.20
[5.0.0-alpha.19]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.19
[5.0.0-alpha.18]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.18
[5.0.0-alpha.17]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.17
[5.0.0-alpha.16]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.16
[5.0.0-alpha.15]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.15
[5.0.0-alpha.14]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.14
[5.0.0-alpha.13]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.13
[5.0.0-alpha.12]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.12
[5.0.0-alpha.11]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.11
[5.0.0-alpha.10]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.10
[5.0.0-alpha.9]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.9
[5.0.0-alpha.8]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.8
[5.0.0-alpha.7]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.7
[5.0.0-alpha.6]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.6
[5.0.0-alpha.5]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.5
[5.0.0-alpha.4]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.4
[5.0.0-alpha.3]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.3
[5.0.0-alpha.2]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.2
[5.0.0-alpha.1]: https://github.com/folkloreinc/laravel-panneau/releases/tag/v5.0.0-alpha.1
