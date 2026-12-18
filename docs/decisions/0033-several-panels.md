# 0033: Several panels per app, declared with `Panneau::panel()`, configured under `panneau.panels`, and read through the current panel

- Status: accepted; every step shipped in 5.0.0-alpha.33. #316 stays open for what this decision leaves for later: the MCP server, direct uploads and the console commands on another panel, and the [open question](#open-questions)
- Date: 2026-11-30
- Issue: [#316](https://github.com/folkloreinc/laravel-panneau/issues/316)

## Context

A Laravel app serves one panel: one path or domain, one set of resources, pages, menus and dashboard, one authentication. The first use for more is a second panel next to an existing admin: a stats portal on its own domain, later opened to people who must never see the admin. Two domains for one panel isn't enough: the second panel needs its own resources and its own door.

What is global today (`v5.x`, 5.0.0-alpha.32):

- **The config.** `src/` reads `panneau.*` from the config repository: 121 reads in 47 files, and 5 keys of rate limits read by the service provider.
- **The registries.** 11 bindings of `ServiceProvider`: `ResourceRegistry`, `Navigation`, `Dashboard`, `ContextRegistry`, `Context` (scoped), `RequestCache` (scoped), `ItemSerializer`, `Authorizer`, `Uploads`, `RepositoryAdapters`, `RoleManager`.
- **The routes.** `Panneau::routes()` registers one group from `panneau.path`, `panneau.domain` and `panneau.middleware`, named `panneau.*`. The names are read back in the code (`panneau.api.account.two-factor*`, `panneau.mcp`, `panneau.app`…).
- **The authentication.** `panneau.auth.*` and the `viewPanneau` gate, one of each per app.

Projects use this package in production with one panel. They must see no change: same config, same route names, same gate.

## Decision

### Declaration

- **A panel is named by an id**, such as `stats`: lowercase letters, digits and dashes, starting with a letter. The panel of today is the **default panel**, whose id is `default`. `default`, `api`, `app`, `mcp`, `auth` and `locale` can't name another panel: the first is taken, the next three are segments of the route names of the default panel (`panneau.api.*`, `panneau.app`, `panneau.mcp`), and the last two of its keys of the session (`panneau.auth.*`, `panneau.locale`), which another panel's are named after.
- **`Panneau::panel('stats')` returns a `Panneau` for that panel**, with the same contract: `Panneau::panel('stats')->resources([...])->pages([...])->dashboard([...])`, then `->routes()`. The facade, and every `Panneau` the container gives, is the default panel. So every call that exists today, `Panneau::resources()`, `pages()`, `menu()`, `dashboard()`, `context()`, `routes()`, `resourceRoutes()`, keeps declaring the default panel, and an app with one panel doesn't name it.
- **An instance answers for its own panel, for everything.** `resources()`, `pages()` and `routes()` declare for it, and `resource()`, `definition()` and `bootConfig()` answer for it, whichever panel the request is in: `Panneau::resource('users')` is always the default panel's, and `Panneau::panel('stats')->definition($user)` builds the stats panel's definition, in a request of the admin or in a job.
- **`Panneau::current()`** is the `Panneau` of the panel of the request (the default panel outside one). Code that serves a request and wants its panel says so: the page of the app calls `Panneau::current()->bootConfig()`.
  - Rejected: `resource()`, `definition()` and `bootConfig()` reading the current panel. The same call on the facade would answer for the admin or for the stats panel depending on the request, which is hard to see in a review and wrong in a job or a command. What would change our mind: nothing, as long as `current()` makes the request's panel one call away.
- **A panel exists when it is declared**, by `Panneau::panel()` or by a key of `panneau.panels`. Reading a panel that isn't is a `LogicException`, not the default panel.
- `repositoryAdapter()` is app-wide on any instance: adapters are about repositories, not panels.

Rejected: a provider class per panel, as some admin packages do (`StatsPanelProvider extends PanelProvider`). It hides the default panel behind a class that apps of today don't have, and the existing calls would need a new home. What would change our mind: panels that need more setup than a few calls, or a panel shipped by a package.

### Config

- **The root of `config/panneau.php` is the default panel.** Nothing moves: `panneau.path`, `panneau.auth.guard`… are the default panel's, as today.
- **`panneau.panels.<id>` holds what another panel changes.** The panel reads its own value first, then the root's: it inherits what it doesn't set.
- **Sections are merged one level deep.** The sections are `auth`, `app`, `list`, `search`, `aggregates`, `embeds`, `actions` and `files`, the groups of settings of the config. A section is merged key by key with the root's: `'panels' => ['stats' => ['auth' => ['guard' => 'stats']]]` keeps the root's `auth.mode`, `auth.login_url` and the rest. A value inside a section replaces the root's whole, lists and maps alike: `auth.providers` of a panel is its list of providers, not added to the admin's. A deep merge would add the admin's providers, and the admin's embed providers, to a panel that lists fewer: a list a panel writes is the list it gets. A section a panel sets must be an array: `'search' => false` is a `LogicException`, not the root's search.
- **Other values are replaced whole**: `name`, `logo`, `locales`, `interface_locales`, `middleware`, `theme`. They are values, not groups of settings: a panel's `interface_locales` or `theme` is its own, and `[]` empties it.
- **Not inherited: what makes the panel itself.** `path` (default: the id), `domain` (default: none), `api.base_url` (default: under the panel's path), and `resources`, `pages`, `menus` (default: none). `null`, such as an `env()` that isn't set, is no value: the panel's own default, not the root of the domain. A panel that inherited the admin's resources or pages would show them, which is the leak this issue is about; one that inherited the admin's path would collide with it. The gate (below) isn't inherited either.
- **App-wide: set at the root only.** `panels`, `roles`, `uploads`, `agents`, `phones`, `money`, `addresses` and `media`. Roles are the app's (the tables don't change); uploads and agents stay on the default panel (below); phones, money and addresses describe the columns of the app's data and its console commands, which are the same whichever panel shows them. One of these keys under `panneau.panels.<id>` is a `LogicException` when the panel is read: a setting that would be silently ignored is worse than an error.
- **Every other key is per panel**, as one of the above.
- **Read when asked, not when booted.** The panel reads the config repository on each read, so `config()->set()` at runtime, as tests do, is seen, and a cached config works as before.

Rejected: a panel that starts from the package's defaults rather than the root's. The second panel would then repeat the guard, the app entry, the locales and the theme of the admin, the values two panels of one app share the most. What would change our mind: panels of one app that share nearly nothing.

### The current panel

- **`Panneau\Panels\Panels`** (a singleton) knows the declared panels: `get('stats')`, `default()`, `all()`, and the **current panel**, `current()`, the default panel when none is set. `Panels::config('auth.guard')` reads a key of the current panel, `Panel::config()` a key of a given one.
- **The current panel is held by the current container**, as an instance of its own key, with the default panel's services set aside (below). Not by a scoped binding: `forgetScopedInstances()`, which a queue worker run inside a request calls, would forget the panel while the container still gives its services. Not by `Panels` either: Octane serves each request from a clone of the app, made the current container, and a clone must neither see nor change another one's panel. `Panels` and `Panneau` read `Container::getInstance()`, never the container they were built with.
- **It is set by the `SetCurrentPanel` middleware** (alias `panneau.panel`, `panneau.panel:stats`), the first middleware of every route that `routes()` and `resourceRoutes()` register for another panel, before the middleware of the caller's groups: a `panneau.auth` in the project's group asks the door of the routes' panel, with its guard. The default panel's routes don't get it: without a current panel, the current panel is the default one, so their middleware stay as they are. The middleware restores the panel it found when the response is made, in a `finally`.
- **`Panels::using('stats', fn)`** runs a closure in a panel and restores the previous one, for code outside a request: a job, a command, a test.
- **Code reads the current panel, not `config('panneau.*')`,** for every per-panel key: classes take `Panels` in their constructor and call `$this->panels->config('list.per_page', 20)`, which reads the current panel of the current container on each call, so that a singleton that reads the config (`Navigation`, `Uploads`) doesn't keep the panel of the request that built it.
- **What is cached or counted is per panel**: the data of a widget with `cache()`, the embeds, and the buckets of the rate limits (search, embeds, aggregates, auth) of another panel have their own keys. The default panel's keys are as they were.
- **App-wide keys are read as today**, from `config('panneau.roles.enabled')`. A project's own `config('panneau.path')` keeps reading the default panel.
- **What runs for the default panel only reads it by name** (`Panels::default()`): the MCP server, its OAuth, its signed upload route, and the console commands. They read the default panel's guard and path even when a panel is current.

### The 11 bindings

| Binding | Per panel or app-wide |
|---|---|
| `ResourceRegistry`, `Navigation`, `Dashboard`, `ContextRegistry` | Per panel: what the panel shows. |
| `Authorizer`, `ItemSerializer` | Per panel: each holds the registry of its panel. `allowWithoutPolicies()` is per panel too, so that relaxing a test panel doesn't relax the admin. |
| `Context` | Per request (scoped), as today. A request is in one panel; the params checked are those of its panel's `ContextRegistry`. |
| `RequestCache` | Per request (scoped), as today, keyed by panel as well as by locale, for a request that builds another panel's definition with `Panels::using()`. |
| `RepositoryAdapters` | App-wide: adapters are about repositories. |
| `RoleManager` | App-wide: roles are the app's. A permission `{resource}.{ability}` is one of Panneau's when the resource is in any panel. |
| `Uploads` | App-wide, on the default panel only. |

A per-panel service is resolved through the container, as before: `ResourceRegistry::class` is the current panel's.

- **The default panel's services are singletons of the container**, as they always were, built from the root's `panneau.resources`. `forgetInstance()`, `instance()` and the like work on them as before.
- **Another panel's are built once, in that panel, and kept in the container under a key of their own** (`panneau.panels.stats:{class}`), with that panel's `resources` for the registry. In the container, not in `Panels`: under Octane, those built for a request go with its clone, as the default panel's do, and those built when the app boots are copied to every clone. A service built in a panel gets that panel's registry: the stats panel's `Authorizer` checks the stats panel's resources.
- **While another panel is current, the container gives its services.** `Panels::using()` sets the default panel's resolved services aside, makes the container resolve them again, and puts them back when the panel isn't current any more, in a `finally`. The middleware goes through `using()`.
- **Switching panels builds nothing.** It moves the instances the container holds, read without resolving them, and forgets the classes: a service that fails to build can't fail in the `finally` that restores the panel.
- **The default panel's services set aside are held by the container** (its own key), not by the call of `using()` that set them aside, and are never replaced while they are aside. So the default panel, read from inside another panel (`Panneau::resource()`, `RoleManager`, `Panels::resolve($panels->default(), …)`), gets the same instances, with what the app declared on them in its providers, not new ones built from the config.
- Code that holds a service for longer than a panel is current asks `Panels` for it instead (`Panels::resolve($panel, ResourceRegistry::class)`): `RoleManager`, a singleton, does.
- Rejected: a binding that asks `Panels` on every `make()`, with no instance in the container. `forgetInstance()` would stop giving a new registry, as the tests of the package and maybe of projects expect, and `instance()` would stop replacing it. What would change our mind: a container that resolves bindings by scope, which Laravel's doesn't.

### Route names

- **The default panel keeps `panneau.*`**: `panneau.app`, `panneau.api.definition`, `panneau.api.resources.index`…
- **Another panel's are `panneau.<id>.*`**: `panneau.stats.app`, `panneau.stats.api.definition`. A project that checks `routeIs('panneau.api.*')` for the admin doesn't match the stats panel by accident.
- **The code reads names through the panel** (`Panel::routeName('api.account.two-factor')`), not as literals. The names of the MCP server (`panneau.mcp`, `panneau.mcp.upload`) are the default panel's, and stay literal.

### Routes

- **`Panneau::panel('stats')->routes()`** registers the panel's routes at its `path` and `domain`, with its `middleware`, as `routes()` does for the default panel. A panel on its own domain can be at its root (`'path' => ''`): its API is then at `/api`.
- **`SetCurrentPanel` is first in each group of another panel**, before `web` and `panneau.auth`, which read the panel's guard. The default panel's routes don't get it, and their middleware stay as they are.
- **`resourceRoutes()` of another panel** registers in the caller's group, named `panneau.<id>.api.resources.*`, with the middleware that makes the panel current after the caller's. `uploadRoutes()` and `mcpRoutes()` stay the default panel's, and `routes()` of another panel registers no upload routes.
- **Two panels can't have their routes at one address**, the same path on the same domain: the one registered first would catch the requests of the other. A panel without a domain answers on every domain, so it collides with a panel at the same path on any domain. `routes()` throws.
- **A panel without a domain answers on every domain.** With the stats panel on `stats.example.com` and the admin without `panneau.domain`, `stats.example.com/panneau` reaches the admin. Its door still asks `viewPanneau`, so nobody the admin refuses gets in; but a protection set on the admin's host only, an IP filter or a VPN, is bypassed. Set `panneau.domain` when the admin has its own host. Panneau doesn't refuse a default panel without a domain next to a panel with one: many apps serve the admin on every host on purpose, and the door is the protection that Panneau owns.
- **A route belongs to one panel**: the one its `SetCurrentPanel` names, or the default panel without one (`Panel::owns()`). The `Authorizer` looks for the `duplicate` route of its own panel only.

### Authentication and the gate

- **`auth.*` is per panel**: mode, guard, login and logout URLs, password reset, email verification, two-factor, passkeys, providers, actions. Panels may share a guard, and then share the login: on one domain, someone logged in to the admin is logged in to the stats panel too. That is accepted. The gate of each panel decides who gets in, so a shared login gives no access by itself. A panel that wants its own login sets its own guard. Logging out of a panel ends the session (`invalidate()`), so a shared login ends in both panels. **A shared login is as strong as the weakest of the panels**: if the stats panel doesn't ask for two-factor authentication, a login there opens the session the admin uses, without its second factor. Panels that share a guard must ask for the same factors; one that asks for less gets its own guard.
- **Session keys of the auth are named by panel** for another panel (`Panel::sessionKey()`: `panneau.stats.auth.password_confirmed_at`…), so that a password confirmed, a pending two-factor login, the options of a passkey or the `next` of a provider in one panel doesn't count in the other when they share a session. The default panel's keys don't change. The language of the interface (`panneau.locale`) is the user's, shared by the panels.
- **Each panel asks its own ability.** The default panel asks `viewPanneau`, as today. Another panel asks `viewPanneau:<id>` (`viewPanneau:stats`), or the ability of its `gate` key (`Panel::gate()`). An ability nobody defines is refused: a new panel is closed until the project opens it. Every check of the auth asks it: the middleware, the login (with a password, a passkey or a provider), the password reset, the email verification and the password confirmation.
  - Rejected: `viewPanneauStats`, closer to Laravel's own names. `viewPanneau:stats` reads as `viewPanneau` for one panel, and can't clash with a permission such as `stats.view`.
  - Rejected: `viewPanneau` with the panel as an argument. Gates of today take only the user, and PHP lets them ignore the argument: the admin's rule would then open the stats panel. Worse, the roles module defines `viewPanneau` as "has a role": a role made for the stats portal would open the admin. What would change our mind: nothing that keeps existing gates safe.
- **Passkeys of another panel need the user model of laravel/passkeys.** A passkey keeps the id of a user of that model, and the login looks it up among the users of the panel's guard: another panel with `auth.passkeys` whose guard has another model would log in the user of the same id in another table. `routes()` refuses it. The default panel is left as it was.
- **The roles module** lets a user into another panel when one of their roles lists it (`'panels' => ['stats']` on the role, in config). A role without `panels` opens the default panel only, as today; a role that opens both lists `['default', 'stats']`. `viewPanneau` of the roles module is now "has a role that opens the default panel", which is "has a role" for every role of today. A permission, even `*`, opens no panel: only `panels` does, and the `gate` of a panel that is a permission of the roles (`partners.view`) is an error rather than an ability that any role with it, or with `*`, would have. `panels` that isn't a list of declared panels is an error too, rather than the default panel. The ability of another panel is answered by a `before` of the Gate, since panels can be declared after the Gate is resolved, and only when the project doesn't define it. Permissions are named per panel by the project (`stats.view`); the role tables don't change.
- **The MCP server, its OAuth and its tokens** stay on the default panel's guard and gate (`viewPanneau`, and `usePanneauAgents`).

### On the default panel only, in the first version

- **The MCP server and the agents.** `mcpRoutes()` on another panel throws. The definition of another panel has no `agents` key, and its account no connections.
- **Direct uploads.** `uploadRoutes()` on another panel throws, and its definition has no `uploads`. A `File` field that needs direct uploads belongs in the default panel; media libraries work in any panel.
- **Console commands** read the default panel. A `--panel` option can come later.

### Long-lived workers

- **The current panel belongs to the current container.** Under Octane, each request is served from a clone of the app: the panel it sets, and the services built for it, go with the clone. A test reproduces it with `clone $app` and `Container::setInstance()`. A queued job starts in the default panel: no request has set one, and `using()` always restores the panel it found.
- **The middleware restores the panel it found**, in a `finally`, so that a process that serves several requests from the same container (tests, a worker that handles a request by hand) doesn't keep it either.
- **What runs after the middleware.** An exception is rendered inside it, by the routing pipeline, so in the panel of the request. The body of a streamed response (`StreamedResponse`, an export) is written when the response is sent, after the middleware: the middleware wraps its callback in `Panels::using()`, so it is written in the panel too.
- **Known limit: what runs once the response is sent** (`terminate()` of a middleware, `defer()`, a job dispatched `afterResponse()`) runs in the default panel. Code there that needs the panel of the request keeps its id and calls `Panels::using()`, as a queued job does.
- **A queued job doesn't inherit the panel of the request that dispatched it.** A job that needs its panel carries the id and calls `Panels::using()`. Queued actions aren't built yet: when they are, their job will have to carry the id of its panel.
  - Rejected for now: carrying the panel in Laravel's `Context` facade, which travels with jobs. It would make every job run in a panel without saying so, and Panneau doesn't otherwise use that facade. What would change our mind: more than one kind of queued work that needs the panel.

## Steps

1. This decision.
2. `Panels`, `Panel` and the middleware; every per-panel read of `panneau.*` in `src/` through the current panel.
3. Per-panel registries: resources, pages, menus, dashboard, context, `Authorizer`, `ItemSerializer`, `RequestCache` keyed by panel. Until step 4, another panel's `Panneau` refuses to register routes, rather than register them for the default panel.
4. Per-panel routes: path, domain, names, and the middleware that makes the panel current.
5. Per-panel authentication: guard, session keys, the gate, the roles module's `panels`.
6. Contract tests with two panels: the feature tests check every response of another panel's API against `openapi.json`, as they do `/panneau/api`, and CI runs the conformance kit against a second panel of the fixture app too, which may skip only the checks of the agents and the uploads. Documentation ([`panels.md`](../panels.md)), and an alpha.

## Consequences

- An app with one panel changes nothing: same config, same route names, same middleware, same gate, same behavior.
- A second panel inherits the admin's look and auth settings, but none of its content, path, gate or roles.
- Code that reads a per-panel key with `config('panneau.*')` reads the default panel's: new code in `src/` reads `Panels` instead, and a review checks it.
- `panneau-js` builds the app from the definition and its `basePath`, which come from the panel: no change is expected there. Step 6 checks it with a two-panel test app.

## Open questions

The guard shared between panels, the name of the ability, the panel of `Panneau::resource()` and the panel of queued actions were settled in the review of this decision.

- **A relation to a resource of another panel.** A resource of the stats panel with a `Relation` to `AuthorsResource`, which only the default panel registers, gets a definition with the class of that resource instead of an id, as for any resource that isn't registered. Should the definition refuse it, or should the panel register the resources its relations need, read only?
