# Several panels

An app can serve more than one panel: an admin, and next to it a stats portal on its own domain, opened to people who must never see the admin. Each panel has its own path or domain, its own resources, pages, menus, dashboard and context, and its own door. The design is in [decision 0033](decisions/0033-several-panels.md).

An app with one panel needs none of this: the panel of `config/panneau.php` and of the `Panneau` facade is the **default panel**, and it works as it always has.

## Declare a panel

Give the panel an id (lowercase letters, digits and dashes; not `default`, `api`, `app` or `mcp`) and the settings it changes, under `panneau.panels` in `config/panneau.php`:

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

## What a panel inherits

A panel reads its own settings first, then those at the root of `config/panneau.php`:

- **A section is merged key by key.** `'auth' => ['guard' => 'stats']` keeps the root's `auth.mode`, `auth.login_url` and the rest.
- **A value inside a section replaces the root's whole.** `'auth' => ['providers' => ['google' => [...]]]` is the panel's list of providers, not added to the admin's.
- **Not inherited:** `path` (the panel's id by default), `domain`, `gate`, `resources`, `pages` and `menus`. A new panel starts with none of the admin's content.
- **The app's, set at the root only:** `roles`, `uploads`, `agents`, `phones`, `money` and `addresses`. One of them under a panel is an error.

Everything else is per panel: `name`, `logo`, `locales`, `interface_locales`, `middleware`, `auth`, `app`, `theme`, `api`, `list`, `search`, `aggregates`, `embeds`, `actions`, `files`.

## Routes

`Panneau::panel('stats')->routes()` registers the panel's routes at its path and domain, named `panneau.stats.*`: `panneau.stats.app`, `panneau.stats.api.definition`, `panneau.stats.api.resources.index`… The default panel keeps `panneau.*`. A panel on its own domain can be at its root (`'path' => ''`): its API is then at `/api`.

`Panneau::panel('stats')->resourceRoutes()` registers the routes of its resources in your own group, as for the default panel. Two panels can't have their routes at the same domain and path.

The `@panneau/*` app needs nothing more: it reads its `basePath` and the URL of the API from the page, so the same entry (`app.entry`) can serve both panels. Give the panel its own `app.entry` to load other plugins.

## Who gets in

Each panel asks its own ability of the Gate. The default panel asks `viewPanneau`; another panel asks `viewPanneau:stats`. Nobody defines it at first, so **a new panel is closed until you open it**:

```php
Gate::define('viewPanneau:stats', fn (User $user): bool => $user->can_see_stats);
```

The panel's `gate` key names another ability. Every check of the auth asks it: the routes of the panel, the login (with a password, a passkey or a provider), the password reset, the email verification and the password confirmation.

The settings of the auth are the panel's: mode, guard, login and logout URLs, password reset, email verification, two-factor, passkeys and providers. Two panels may share a guard, and then a login: someone logged in to the admin is logged in to the stats panel, but only gets in if its ability allows them. Logging out of one logs out of both. A panel that wants its own login sets its own guard:

```php
'panels' => [
    'stats' => [
        'auth' => ['mode' => 'panneau', 'guard' => 'stats'],
    ],
],
```

The values of the session of the auth (a password confirmed, a two-factor login pending, the options of a passkey) are named by panel: one panel's don't count in another's.

### With the roles module

Roles are the app's. A role lists the panels it opens in `panels`; a role without it opens the default panel only, as before:

```php
'roles' => [
    'admin' => ['label' => 'Admin', 'permissions' => ['*']],
    'analyst' => ['label' => 'Analyst', 'permissions' => ['runs.viewAny', 'runs.view'], 'panels' => ['stats']],
    'lead' => ['label' => 'Lead', 'permissions' => ['*'], 'panels' => ['default', 'stats']],
],
```

A permission, even `*`, opens no panel: only `panels` does. If you define `viewPanneau:stats` yourself, your definition wins.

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

The current panel ends with the request. What runs after the response is sent, a `terminate()` of a middleware, `defer()`, a job dispatched `afterResponse()`, and queued jobs, runs in the default panel: keep the id of the panel and call `Panels::using()`. The body of a streamed response (an export) is written in the panel of the request.

## Known limits

- A relation of a resource of a panel to a resource that only another panel registers gives the definition the class of that resource instead of its id, as for any resource that isn't registered. Register the resources a panel's relations need in that panel.
- Queued actions aren't built yet; they will carry the panel they were run in.
