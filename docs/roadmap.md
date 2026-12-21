# Roadmap of 5.0 (Laravel)

The Laravel side of Panneau 5. The overall plan, the protocol and the shared decisions are in [`panneau-js/docs/roadmap.md`](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/roadmap.md) and [folkloreinc/panneau-js#6](https://github.com/folkloreinc/panneau-js/issues/6).

5.0 is built on the `v5.x` branch in slices named by theme. Pre-releases (`v5.0.0-alpha.N`, then beta and RC) are tagged when a part is ready, each with the `@panneau/*` version it goes with, and each item says the release that shipped it; what each release contains is in the [CHANGELOG](../CHANGELOG.md). The pilots pull the slices: Niche for the pieces (fields, forms, lists, data), the contests platform for the full admin of phase 2 (auth, roles, actions, media, the `laravel-folklore` plugin). 1.3 and 1.4 stay maintained on `v1.3` and `v1.4` until their projects migrate.

Index: [#35](https://github.com/folkloreinc/laravel-panneau/issues/35). Each item becomes a sub-issue of it when its work starts.

## Rules

- **The protocol is the contract.** A change the package needs in the definition or the API is made in `panneau-js`'s protocol first, and the contract tests and the conformance kit check it here.
- **Each pre-release is usable end to end** for what it contains, with docs.
- Until the release candidate, an alpha can break the previous one: the CHANGELOG says how to upgrade.
- **Beta:** `5.0.0-beta.1` is tagged when the protocol and the public API are frozen. From then on, only additions, and nothing breaking without a deprecation. The remaining features of phase 2 can still land in the betas.

## Foundations and core (done)

- [x] Tooling on `v5.x`: GitHub Actions CI (PHP 8.3 to 8.5 × Laravel 12 and 13), Pint, Larastan, PHPUnit with Testbench, `AGENTS.md`; PHP 8.3+ and Laravel 12+ ([decisions/0006](decisions/0006-supported-versions.md), #45) — before the alphas
- [x] `ResourceRepository`, `EloquentRepository`, `ResourceQuery` (#61) — 5.0.0-alpha.1
- [x] Resource, field, layout, list and action builders that emit the definition; portable validation rules (#63) — 5.0.0-alpha.1
- [x] The HTTP API of the protocol: definition, resources, actions with selections, `ETag`/`If-Match`, problem+json, Policies, abilities on items (#65) — 5.0.0-alpha.1
- [x] Contract tests against `openapi.json`, and the conformance kit in CI (#67) — 5.0.0-alpha.1
- [x] `panneau:install` and the page of the app (#69, #71) — 5.0.0-alpha.1

## What the pieces' pilot needed (done)

- [x] Theme in the definition (#74) — 5.0.0-alpha.2
- [x] Date-range filters read as bounds (#73) — 5.0.0-alpha.2
- [x] Dry runs of actions (#77) — 5.0.0-alpha.3
- [x] Direct uploads, owned by Panneau ([decisions/0007](decisions/0007-direct-uploads.md), #81) and the `File` field ([decisions/0008](decisions/0008-field-preparation.md)) — 5.0.0-alpha.3
- [x] Media libraries are resources: `MediaResource`, `MediathequeResource`, the `Media` field ([decisions/0009](decisions/0009-media-libraries.md)) — 5.0.0-alpha.3
- [x] Replacing a media's file on the mediatheque (#93) — 5.0.0-alpha.4
- [x] Parts of the API, and routes under a prefix with its own parameter (#87, #88) — 5.0.0-alpha.4
- [x] Global search, through the repositories or Scout ([decisions/0010](decisions/0010-global-search.md), #96) — 5.0.0-alpha.4
- [x] Slugs that check their value ([decisions/0011](decisions/0011-slug-checks.md), #99) — 5.0.0-alpha.4
- [x] More field types: `Tel`, `Range`, `Duration`, `Json`, `Tags`, `Embed`, `Location` ([decisions/0012](decisions/0012-embeds-and-more-field-types.md), #100) — 5.0.0-alpha.5
- [x] `RichText` settings for the rich text field of `@panneau/editor`: toolbar, headings, block styles, links in a new tab (folkloreinc/panneau-js#128, #120) — 5.0.0-alpha.6
- [x] `DateRange` and `Money`, with the `AsDateRange` and `AsMoney` casts, the `Money` value object, the `Sessions` preset, ranges in `date-range` filters and calendars, and `panneau:convert-money` (folkloreinc/panneau-js#198, folkloreinc/panneau-js#200, panneau-js decision 0053) — 5.0.0-alpha.11
- [x] `Address` and `Link`, the `postalCode` rule and `panneau:convert-addresses` (folkloreinc/panneau-js#199, folkloreinc/panneau-js#202, panneau-js decisions 0054 and 0055), and durations in a declared unit, phone extensions, several countries, the providers of an embed and color palettes (folkloreinc/panneau-js#211 to #215, panneau-js decisions 0056 to 0058) — 5.0.0-alpha.11
- [x] Compound fields: `Credits`, `Sessions` as the `sessions` type, components with children and `Layout\Publication` (folkloreinc/panneau-js#238, #187, panneau-js decision 0065) — 5.0.0-alpha.14
- [x] Named panels of a form's sidebar: `Sidebar::panel()`, with `label()` and `props()` (panneau-js decision 0075, [#308](https://github.com/folkloreinc/laravel-panneau/issues/308)) — 5.0.0-alpha.31

## Media (next)

- [x] The `Image` field: the crop rule, the base of a transform, and the media's own transform ([#98](https://github.com/folkloreinc/laravel-panneau/issues/98)), with `laravel-image` 2 and the mediatheque (folkloreinc/laravel-image#88, folkloreinc/laravel-mediatheque#107) — 5.0.0-alpha.5
- [x] The `Media` field on several libraries, and references resolved with their library ([#95](https://github.com/folkloreinc/laravel-panneau/issues/95)) — 5.0.0-alpha.5

## App and content (phase 2, with the contests platform)

In the order the contests platform moves its admin ([its tranches](https://github.com/folkloreinc/panneau-js/blob/v5.x/docs/roadmap.md)):

- [x] Pages and menus in the definition, for the app shell: declared in `config/panneau.php` or with `Panneau::pages()` and `Panneau::menu()`, and closures that get the user ([#33](https://github.com/folkloreinc/laravel-panneau/issues/33)) — 5.0.0-alpha.9
- [x] A current context that the user picks in the app, sent in `Panneau-Context` and applied in the scope of resources: `Panneau::context()` with params of a resource, inline options or closures, defaults, values fixed by the request (the client of its domain), `GET /context/{param}/options`, and the definition built for the values ([#147](https://github.com/folkloreinc/laravel-panneau/issues/147), panneau-js decision 0045) — 5.0.0-alpha.9
- [x] The login page of the app in the `panneau` auth mode, with a login by email and password and a logout, and `auth.logoutUrl` in the `external` mode ([#132](https://github.com/folkloreinc/laravel-panneau/issues/132), panneau-js decision 0037) — 5.0.0-alpha.8
- [x] What Eclair asked of the protocol: secret text fields, tones of options, lists paged with cursors, and the CSP nonce of Vite in the page of the app (folkloreinc/panneau-js#143, #144, #150, #152, panneau-js decision 0039) — 5.0.0-alpha.8
- [x] Auth: password, reset, 2FA, passkeys, email verification (Fortify), OAuth providers (Socialite, [#34](https://github.com/folkloreinc/laravel-panneau/issues/34)), with a separate guard or the site's existing auth ([decisions/0005](decisions/0005-auth.md)) — 5.0.0-alpha.10
    - [x] Password reset and email verification, with Panneau's own emails to pages of the app ([#158](https://github.com/folkloreinc/laravel-panneau/issues/158), [decisions/0016](decisions/0016-password-reset-and-email-verification.md), panneau-js decision 0048) — 5.0.0-alpha.10
    - [x] Two-factor authentication on Fortify, a password confirmation for its changes, and requiring it by config, ability or role ([#160](https://github.com/folkloreinc/laravel-panneau/issues/160), [decisions/0017](decisions/0017-two-factor-authentication.md), panneau-js decision 0049) — 5.0.0-alpha.10
    - [x] The account endpoints of the account page: name, email and password, on Fortify's actions ([#161](https://github.com/folkloreinc/laravel-panneau/issues/161), [decisions/0018](decisions/0018-account-endpoints.md), panneau-js decision 0050) — 5.0.0-alpha.10
    - [x] Passkeys on `laravel/passkeys`: the login and the passkeys of the account ([#163](https://github.com/folkloreinc/laravel-panneau/issues/163), [decisions/0019](decisions/0019-passkeys.md), panneau-js decision 0051) — 5.0.0-alpha.10
    - [x] OAuth providers with Socialite: allowed domains and Google's `hd` claim, users linked by their verified email, a resolver to create or link them ([#34](https://github.com/folkloreinc/laravel-panneau/issues/34), [decisions/0020](decisions/0020-oauth-providers.md), panneau-js decision 0052) — 5.0.0-alpha.10
    - [x] `panneau:user`, one command for the users of an admin: list, create, edit, delete and a password reset link, on the guard's user provider, with `panneau.auth.create_user_using`; it replaces `panneau:role` ([#409](https://github.com/folkloreinc/laravel-panneau/issues/409), [decisions/0036](decisions/0036-user-command.md)) — 5.0.0-alpha.39
    - [x] `panneau.auth.mailer` and `panneau.auth.mail_from` for Panneau's emails, and a warning when they go nowhere ([#410](https://github.com/folkloreinc/laravel-panneau/issues/410), [decisions/0037](decisions/0037-mailer-of-panneaus-emails.md)) — 5.0.0-alpha.39
    - [x] Invitations: a user is created with a link to choose their password, `panneau:user create --invite`, and the `invitePanneauUsers` gate ([#411](https://github.com/folkloreinc/laravel-panneau/issues/411), [decisions/0038](decisions/0038-invitations.md), panneau-js [#647](https://github.com/folkloreinc/panneau-js/issues/647)) — 5.0.0-alpha.39
    - [x] A resource of users from `panneau:install --users`, with the actions `InviteUser`, `ResendInvitation` and `SendPasswordResetLink` of the package ([#412](https://github.com/folkloreinc/laravel-panneau/issues/412), [decisions/0039](decisions/0039-users-resource.md)) — 5.0.0-alpha.39
    - [x] `panneau:install --passkeys`: the contract and the trait on the user model, the migration and `panneau.auth.passkeys` in one command ([#413](https://github.com/folkloreinc/laravel-panneau/issues/413), [decisions/0040](decisions/0040-install-passkeys.md), panneau-js [#648](https://github.com/folkloreinc/panneau-js/issues/648)) — 5.0.0-alpha.39
    - [x] Users that aren't Eloquent models: the site's own Fortify actions get any user of the guard, and `panneau.auth.user_store` (`UserStore`) lists, deletes and names them ([#422](https://github.com/folkloreinc/laravel-panneau/issues/422), [decisions/0041](decisions/0041-users-that-are-not-eloquent-models.md)) — 5.0.0-alpha.40
- [x] Optional roles module, and permissions in the UI: abilities of fields and pages (`canSee()`, `canUpdate()`, `Page::can()`), `deleteAny()` and `runAction()` in policies (panneau-js decision 0046, [#148](https://github.com/folkloreinc/laravel-panneau/issues/148)), and the roles module ([decisions/0014](decisions/0014-roles-module.md), [#149](https://github.com/folkloreinc/laravel-panneau/issues/149)) — 5.0.0-alpha.9
- [x] Built-in item actions shown by the abilities of each item: `show`, `edit`, `duplicate` (`POST /resources/{resource}/{id}/duplicate`) and `delete`, `itemActions()` and `open()` (panneau-js decision 0040, [#142](https://github.com/folkloreinc/laravel-panneau/issues/142)) — 5.0.0-alpha.8
- [x] The languages of the interface, with the switcher of the app: `panneau.interface_locales`, `interfaceLocales` in the definition and `GET /locale/{locale}` ([#217](https://github.com/folkloreinc/laravel-panneau/issues/217), panneau-js decision 0083) — 5.0.0-alpha.20
- [x] Items open in their form by default: `open()` returns `edit`, and `panel` keeps the panel (panneau-js decision 0082, folkloreinc/panneau-js#307, [#216](https://github.com/folkloreinc/laravel-panneau/issues/216)) — 5.0.0-alpha.20
- [ ] Actions: queued runs with progress; built-in export and import
    - [x] the built-in `restore`, the undo of `delete` on a `Restorable` repository (panneau-js decision 0063, [#179](https://github.com/folkloreinc/laravel-panneau/issues/179)) — 5.0.0-alpha.13
    - [x] reviews before a run, and the file of a parameter without direct uploads (`ActionValues::file()`) (panneau-js decision 0145, [#471](https://github.com/folkloreinc/laravel-panneau/issues/471), [decisions/0043](decisions/0043-actions-answer-reviews.md)) — 5.0.0-alpha.50
- [x] Resource types: `types()` and `ResourceType`, items with a `type` and the fields of their type, the `type` field and filter, and the upgrade of 1.x `$types` ([#138](https://github.com/folkloreinc/laravel-panneau/issues/138), [decisions/0021](decisions/0021-resource-types.md), panneau-js decision 0077) — 5.0.0-alpha.17
- [x] Lists of the contests platform ([#150](https://github.com/folkloreinc/laravel-panneau/issues/150)): columns hidden by default or that can't be hidden (panneau-js decision 0042), inline editing with partial updates that read conditions with the item's values (panneau-js decision 0043), and the calendar and the image of items for the gallery (panneau-js decision 0044) — 5.0.0-alpha.9
- [x] The `laravel-folklore` plugin, built in `laravel-folklore` 2 ([its decision 0018](https://github.com/folkloreinc/laravel-folklore/blob/v2.x/docs/decisions/0018-panneau-plugin-php-only.md)): a repository adapter on its typed query, and the `Page`, `Pages`, `Blocks` and `PageSlug` fields in PHP on the built-in types (`relation`, `repeater`, `slug`), in `laravel-folklore` 2.0.0-alpha.6. Here: what the adapter needs, and `ChecksSlugs` — 5.0.0-alpha.4
- [x] `panneau:install --upgrade`, with a `--check` audit of 1.3 and 1.4 projects ([decisions/0013](decisions/0013-upgrade-from-1x.md), [#114](https://github.com/folkloreinc/laravel-panneau/issues/114)) — 5.0.0-alpha.6; the fixes found on a second project, vini-vins.com: references to 1.x contracts anywhere in the project, the JS entry in the project's JS directory ([#122](https://github.com/folkloreinc/laravel-panneau/issues/122), [#123](https://github.com/folkloreinc/laravel-panneau/issues/123), [#124](https://github.com/folkloreinc/laravel-panneau/issues/124)) — 5.0.0-alpha.7
- [x] Rector rules for 1.x resources and fields ([#115](https://github.com/folkloreinc/laravel-panneau/issues/115)) — 5.0.0-alpha.6
- [ ] Migration guide, `panneau:install --upgrade` and Rector rules, validated on the contests platform. The upgrade is capped: it changes only for patterns seen in a project being migrated, and is removed once the 1.x projects are migrated ([decisions/0035](decisions/0035-capped-upgrade-and-small-public-api.md))

## 5.0.0

- [ ] Released together with `@panneau/*` 5.0.0

## 5.x (minor releases)

- [x] Dashboard widgets: the built-in `stat`, `series` and `list`, on the list of a resource or with data of their own, widgets of plugins, per user, and a cache per widget (panneau-js decision 0064, [#178](https://github.com/folkloreinc/laravel-panneau/issues/178)) — 5.0.0-alpha.13
- [x] Overviews: dashboard pages, the aggregates of a resource and the widgets that read them (`breakdown`), summaries above lists, and a period (panneau-js decision 0084, [#215](https://github.com/folkloreinc/laravel-panneau/issues/215)) — 5.0.0-alpha.21
- [x] Combined widgets: `Widget::metric()`, `Widget::table()`, a `series` of several lines (`split()`, `sources()`), number formats, `hideEmpty()`, `goodWhen()` and `WidgetPeriod::previous()` (panneau-js decision 0089, [#228](https://github.com/folkloreinc/laravel-panneau/pull/228)) — 5.0.0-alpha.23
- [x] Actions in their tones: `tone()` on an action colors its icon in rows and its outline in the header of an item (panneau-js decision 0091, [#231](https://github.com/folkloreinc/laravel-panneau/issues/231)) — 5.0.0-alpha.24
- [x] The fields of a resource built once per request, by locale, rather than for each item and each check ([#234](https://github.com/folkloreinc/laravel-panneau/issues/234)) — 5.0.0-alpha.25
- [x] The abilities of a list checked once per resource, and each ability once per item ([#244](https://github.com/folkloreinc/laravel-panneau/issues/244)) — 5.0.0-alpha.27
- [x] One lifetime for what is derived from resources: the request, by locale; serializing without reading the container's request ([#245](https://github.com/folkloreinc/laravel-panneau/issues/245)) — 5.0.0-alpha.27
- [x] Shared block types: the lists of block types that repeat in a definition are sent once, in `blockTypeSets` (panneau-js decision 0094, [#237](https://github.com/folkloreinc/laravel-panneau/pull/237)) — 5.0.0-alpha.26
- [x] A search that finds every word, in any search field, whatever its case and its accents ([decisions/0031](decisions/0031-search-words.md), [#292](https://github.com/folkloreinc/laravel-panneau/issues/292)) — 5.0.0-alpha.28
- [x] The optional keys of the definition of `@panneau/*` 5.0.0-alpha.51: the status of items, the language switch of the form, primary filters, and the description and title of block types (panneau-js decisions 0103, 0108 and 0109, [#295](https://github.com/folkloreinc/laravel-panneau/issues/295)) — 5.0.0-alpha.29
- [x] Dashboard pages with params (`Page::resolve()`, `title()`, `WidgetRequest::$params`) and items that open a page (`Open::page()`) (panneau-js decision 0120, [#369](https://github.com/folkloreinc/laravel-panneau/issues/369)) — 5.0.0-alpha.35
- [x] The page of an item: `Resource::show()` (`ResourceShow`), `"open": "show"`, the data of its widgets under the item, its header, `FindsItemHeaders` and `SourceUnavailableException` (panneau-js decision 0123, [#406](https://github.com/folkloreinc/laravel-panneau/issues/406)) — 5.0.0-alpha.38
- [x] A sixth tool for agents, `upload_file`: a signed URL of Panneau that adds a file to a media library ([decisions/0032](decisions/0032-upload-file-tool.md), [#303](https://github.com/folkloreinc/laravel-panneau/issues/303)) — 5.0.0-alpha.30
- [x] Text and no data in widgets: `wrap()` on a list, columns of text in a table, a metric without a value (panneau-js decision 0119, [#367](https://github.com/folkloreinc/laravel-panneau/issues/367)) — 5.0.0-alpha.35
- [x] One traversal of nested fields: rules, extraction, preparation, the JSON form, references and the examples of `describe` walk the fields that hold fields the same way, with `NestsFields` and `ReferencesItems` for the field types of plugins ([decisions/0034](decisions/0034-one-traversal-of-nested-fields.md), [#341](https://github.com/folkloreinc/laravel-panneau/issues/341)) — 5.0.0-alpha.36
- [x] Lists read only the fields they show, through a `toItem()` of the resource's own too: `toItem(object $item, ?array $names = null)`, and the Rector rule `ResourceToItemRector` ([#424](https://github.com/folkloreinc/laravel-panneau/issues/424)) — 5.0.0-alpha.41
- [x] `link` actions that open in a new tab, `LinkAction::newTab()` (folkloreinc/panneau-js#640) — 5.0.0-alpha.41
- [x] The column a filter filters, `Filter::column()` (folkloreinc/panneau-js#667, [#429](https://github.com/folkloreinc/laravel-panneau/pull/429)) — 5.0.0-alpha.42
- [x] Where an item is used: filters without a control (`Filter::withoutControl()`), filters named after a relation applied by that relation in `EloquentRepository`, and `MediaFilter`, which the `usages` panel of a form reads (panneau-js decisions 0129 and 0130, [#433](https://github.com/folkloreinc/laravel-panneau/pull/433), [#434](https://github.com/folkloreinc/laravel-panneau/pull/434), [#435](https://github.com/folkloreinc/laravel-panneau/pull/435)) — 5.0.0-alpha.43
- [ ] The items that go with an item, offered with its delete: `Resource::deletesWith()`, `DeletesWith` (panneau-js decision 0137)
- [x] Dashboard tables of more than 8 rows, `TableWidget::maxRows()` (panneau-js decision 0128, [#431](https://github.com/folkloreinc/laravel-panneau/issues/431)) — 5.0.0-alpha.44
- [x] Several panels per app: each with its domain or path, its resources, pages, menus and dashboard, and its authentication ([decisions/0033](decisions/0033-several-panels.md), [#316](https://github.com/folkloreinc/laravel-panneau/issues/316))
    - the decision, the current panel and the config of each panel — 5.0.0-alpha.33;
    - per-panel registries: resources, pages, menus, dashboard, context — 5.0.0-alpha.33;
    - per-panel routes: path, domain, names `panneau.<id>.*` — 5.0.0-alpha.33;
    - per-panel authentication: guard, session keys, the ability `viewPanneau:<id>`, and roles that open panels — 5.0.0-alpha.33;
    - contract tests with two panels, and the conformance kit on a second panel in CI — 5.0.0-alpha.33;
    - documentation: [`panels.md`](panels.md) — 5.0.0-alpha.33;
    - left for later (#316 is still open): the MCP server, direct uploads and the console commands on another panel (a `--panel` option), queued actions that carry their panel, and the open question of [decisions/0033](decisions/0033-several-panels.md#open-questions), a relation to a resource that only another panel registers
- [ ] Preview, drafts and revisions
- [ ] Realtime collaboration support (signed tokens for a Yjs server)
- [ ] AI agents, with the user's abilities and the policies: the five tools of the protocol, built once, read first (panneau-js decision 0090, [decisions/0022](decisions/0022-agents-on-laravel-mcp-and-laravel-ai.md), amended by [decisions/0025](decisions/0025-five-tools-read-first.md), [decisions/0026](decisions/0026-agents-as-built.md), [decisions/0027](decisions/0027-token-lifetime-and-encrypted-confirmations.md), [decisions/0028](decisions/0028-oauth-for-the-mcp-server.md) and [decisions/0029](decisions/0029-account-connections.md); a sixth tool, `upload_file`, in [decisions/0032](decisions/0032-upload-file-tool.md))
    - first, the operations out of the controllers (`Panneau\Operations`), with no change of the API;
    - an MCP server on `laravel/mcp`, for outside AI clients signed in as the user with OAuth 2.1 (Passport) or a personal token; read only, with a personal token: [#267](https://github.com/folkloreinc/laravel-panneau/issues/267) — 5.0.0-alpha.28; `save_item`, the first tool that writes: [#272](https://github.com/folkloreinc/laravel-panneau/issues/272) — 5.0.0-alpha.28; `run_action`, with signed confirmations: [#275](https://github.com/folkloreinc/laravel-panneau/issues/275) — 5.0.0-alpha.28; fixes from a first trial with a real client (destructive hints, lighter lists, examples of values, confirmation messages): [#277](https://github.com/folkloreinc/laravel-panneau/issues/277) — 5.0.0-alpha.28; the context in the URL of the server, as in the app: [#279](https://github.com/folkloreinc/laravel-panneau/issues/279) — 5.0.0-alpha.28; the connections of the account and the `agents` key of the definition: [#288](https://github.com/folkloreinc/laravel-panneau/issues/288) — 5.0.0-alpha.28; the install command, `panneau:install --agents`: [#305](https://github.com/folkloreinc/laravel-panneau/issues/305) — 5.0.0-alpha.31;
    - an assistant inside Panneau on the Laravel AI SDK (`laravel/ai`), on the same tools, with streamed answers

## Maintenance of 1.x

`v1.3` and `v1.4` stay maintained (fixes and security) until their projects migrate. Older branches that projects still require (`v0`, `v1`, `v1.2`) get no fixes.
