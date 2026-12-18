# Several panels

An app can serve more than one panel: an admin, and next to it a stats portal on its own domain, opened to people who must never see the admin. Each panel has its own path or domain, its own resources, pages, menus, dashboard and context, and its own door. The design is in [decision 0033](decisions/0033-several-panels.md).

> **Before you start.** A panel without a domain answers on every domain. If the admin has no `panneau.domain` and the stats panel is on `stats.example.com`, then `stats.example.com/panneau` reaches the admin: its door still refuses whoever `viewPanneau` refuses, but a protection set on the admin's host only (an IP filter, a VPN) is bypassed. Give the admin its own `panneau.domain` when it has its own host.

An app with one panel needs none of this: the panel of `config/panneau.php` and of the `Panneau` facade is the **default panel**, and it works as it always has.

## Declare a panel

Give the panel an id (lowercase letters, digits and dashes; not `default`, `api`, `app`, `mcp`, `auth` or `locale`) and the settings it changes, under `panneau.panels` in `config/panneau.php`:

```php
'panels' => [
    'stats' => [
        'domain' => 'stats.example.com',
        'path' => '',
        'name' => 'Stats',
    ],
],
```

Then declare its content and its routes in a service provider, on `Panneau::panel('stats')`, as you do for the default panel on the facade:

```php
use Panneau\Support\Facade as Panneau;

Panneau::panel('stats')
    ->resources([ReportsResource::class, RunsResource::class])
    ->pages([Page::dashboard('activity')->widgets([...])])
    ->menu('main', [MenuItem::resources(), MenuItem::page('activity')])
    ->dashboard([...])
    ->routes();
```

`Panneau::panel('stats')` returns a `Panneau` for that panel, with every method of the facade. The facade itself is the default panel's: `Panneau::resources()` keeps declaring the admin's resources, and `Panneau::resource('users')` always finds the admin's. In code that serves a request, `Panneau::current()` is the panel of the request.

## The home of a panel

The app opens a panel on its home page: `pages.home` of the panel's definition, or, without one, the cards of the panel's resources. A panel with only pages and no resources would open on an empty page, so give it a home.

A dashboard, with its widgets and a period:

```php
use Panneau\Dashboard\Widget;
use Panneau\Navigation\Page;

Panneau::panel('stats')->pages([
    Page::dashboard('home')->label('Overview')->period(['7d', '30d', '90d'], default: '30d')->widgets([
        Widget::stat('revenue')->label('Revenue')->using(RevenueWidget::class),
        Widget::series('visits')->label('Visits')->using(VisitsWidget::class),
    ]),
    Page::make('reports', 'reports')->label('Reports'),
]);
```

`Panneau::panel('stats')->dashboard([...])` gives the home page its widgets too; declare them there or in `Page::dashboard('home')->widgets()`, not both (a `LogicException`). Or make another page the home: `Page::make('home', 'stats-home')`, a component of your plugin. A user who can't see `pages.home` (its `can()` refuses them) gets the cards of the resources instead.

## What a panel inherits

A panel reads its own settings first, then those at the root of `config/panneau.php`:

- **A section is merged key by key.** The sections are `auth`, `app`, `list`, `search`, `aggregates`, `embeds`, `actions` and `files`. `'auth' => ['guard' => 'stats']` keeps the root's `auth.mode`, `auth.login_url` and the rest. A section must be an array: `'search' => ['enabled' => false]`, not `'search' => false`.
- **A value inside a section replaces the root's whole.** `'auth' => ['providers' => ['google' => [...]]]` is the panel's list of providers, not added to the admin's.
- **Other values are replaced whole:** `name`, `logo`, `locales`, `interface_locales`, `middleware`, `theme`.
- **Not inherited:** `path` (the panel's id by default, also when it is `null`), `domain`, `api.base_url`, `gate`, `resources`, `pages` and `menus`. A new panel starts with none of the admin's content.
- **The app's, set at the root only:** `roles`, `uploads`, `agents`, `phones`, `money`, `addresses` and `media`. One of them under a panel is an error.

## Routes

`Panneau::panel('stats')->routes()` registers the panel's routes at its path and domain, named `panneau.stats.*`: `panneau.stats.app`, `panneau.stats.api.definition`, `panneau.stats.api.resources.index`… The default panel keeps `panneau.*`. A panel on its own domain can be at its root (`'path' => ''`): its API is then at `/api`.

`Panneau::panel('stats')->resourceRoutes()` registers the routes of its resources in your own group, as for the default panel. The panel is made current before the middleware of your group, so a `panneau.auth` there asks the stats panel's door. Two panels can't have their routes at the same path on the same domain; a panel without a domain collides with any panel at its path.

The `@panneau/*` app needs nothing more: it reads its `basePath` and the URL of the API from the page, so the same entry (`app.entry`) can serve both panels. Give the panel its own `app.entry` to load other plugins.

## Who gets in

Each panel asks its own ability of the Gate. The default panel asks `viewPanneau`; another panel asks `viewPanneau:stats`. Nobody defines it at first, so **a new panel is closed until you open it**:

```php
Gate::define('viewPanneau:stats', fn (User $user): bool => $user->can_see_stats);
```

The panel's `gate` key names another ability. Every check of the auth asks it: the routes of the panel, the login (with a password, a passkey or a provider), the password reset, the email verification and the password confirmation.

The settings of the auth are the panel's: mode, guard, login and logout URLs, password reset, email verification, two-factor, passkeys and providers. Two panels may share a guard, and then a login: someone logged in to the admin is logged in to the stats panel, but only gets in if its ability allows them. Logging out of one logs out of both. **A shared login is as strong as the weakest panel**: if the stats panel doesn't ask for two-factor authentication and the admin does, a login on the stats panel opens the session the admin uses without the second factor. Panels that share a guard must ask for the same factors. A panel that wants its own login sets its own guard:

```php
'panels' => [
    'stats' => [
        'auth' => ['mode' => 'panneau', 'guard' => 'stats'],
    ],
],
```

The values of the session of the auth (a password confirmed, a two-factor login pending, the options of a passkey) are named by panel: one panel's don't count in another's.

Passkeys of another panel need a guard on the user model of laravel/passkeys (`Passkeys::useUserModel()`): a passkey keeps the id of a user of that model. `routes()` refuses a panel with passkeys and a guard on another model.

### With the roles module

Roles are the app's. A role lists the panels it opens in `panels`; a role without it opens the default panel only, as before:

```php
'roles' => [
    'admin' => ['label' => 'Admin', 'permissions' => ['*']],
    'analyst' => ['label' => 'Analyst', 'permissions' => ['runs.viewAny', 'runs.view'], 'panels' => ['stats']],
    'lead' => ['label' => 'Lead', 'permissions' => ['*'], 'panels' => ['default', 'stats']],
],
```

A permission, even `*`, opens no panel: only `panels` does. `panels` must be a list of declared panels, and a panel's `gate` can't be a permission of the roles: both are errors. If you define `viewPanneau:stats` yourself, your definition wins.

## What stays on the default panel

- **The MCP server and the agents.** `mcpRoutes()` is the default panel's; another panel's definition has no `agents`.
- **Direct uploads.** `uploadRoutes()` is the default panel's, and another panel's definition has no `uploads`. Media libraries work in any panel.
- **Console commands** read the default panel.

## The current panel

During a request of a panel's routes, that panel is current: its settings and its resources are the ones Panneau reads. Code of your own reads them the same way:

```php
use Panneau\Panels\Panels;

$panels = app(Panels::class);
$panels->current()->id;              // 'stats'
$panels->config('list.per_page');    // the setting of the current panel
$panels->using('stats', fn () => Panneau::current()->definition($user));
```

`config('panneau.*')` reads the default panel's settings.

Cached widgets, embeds and rate limits are counted per panel.

The current panel belongs to the request: with Octane, to the clone of the app that serves it. It ends with the request. What runs after the response is sent, a `terminate()` of a middleware, `defer()`, a job dispatched `afterResponse()`, and queued jobs, runs in the default panel: keep the id of the panel and call `Panels::using()`. The body of a streamed response (an export) is written in the panel of the request.

## Known limits

- A relation of a resource of a panel to a resource that only another panel registers gives the definition the class of that resource instead of its id, as for any resource that isn't registered. Register the resources a panel's relations need in that panel.
- Queued actions aren't built yet: when they are, their job will have to carry its panel.
