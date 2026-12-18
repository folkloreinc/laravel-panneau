<?php

use Panneau\Agents\Tools\Describe;
use Panneau\Agents\Tools\FindItems;
use Panneau\Agents\Tools\GetItem;
use Panneau\Agents\Tools\RunAction;
use Panneau\Agents\Tools\SaveItem;
use Panneau\Agents\Tools\UploadFile;
use Panneau\Auth\CreateNewUser;
use Panneau\Auth\EloquentUserStore;
use Panneau\Auth\ResetUserPassword;
use Panneau\Auth\UpdateUserPassword;
use Panneau\Auth\UpdateUserProfileInformation;
use Panneau\Roles\DatabaseRoleStore;

return [
    // Name of the admin, in the definition. Defaults to the app's name.
    'name' => null,

    // URL of the image of the site's logo, a path (`/images/logo.svg`) or an absolute URL. The
    // admin draws it in the square of the logo, instead of the first letter of the name. A square
    // image fits best, such as an SVG with its own margins.
    'logo' => null,

    // Locales of localized fields. Defaults to the app's locale.
    'locales' => null,

    // Languages of the interface, which the user can switch to: labels by locale, the name of
    // each language in that language, or a list of locales, named by the intl extension. With
    // two or more, the app has a language switcher, and the choice is kept in the session for
    // Panneau's routes. Without a choice, the app's locale stays. Unlike "locales", these are
    // not the languages of the content.
    //
    //     'interface_locales' => ['fr' => 'Français', 'en' => 'English'],
    'interface_locales' => null,

    // Resource classes, registered at boot. Resources can also be registered with
    // Panneau::resources([...]) in a service provider.
    'resources' => [],

    // Pages of the app shell, by id, in the shape of the protocol's pages: a component that a JS
    // plugin registers, at {path}/pages/{id} (or its own "path"). The page "home" is the home
    // page of the app. The canonical form is Panneau::pages([...]) in a service provider, with
    // the builders of Panneau\Navigation\Page, or with a closure, for labels in the request's
    // locale or pages that depend on the user. A page declared there replaces the one of the
    // same id here.
    //
    //     'pages' => [
    //         'reports' => ['component' => 'reports', 'label' => 'Reports', 'props' => ['period' => 'month']],
    //         'post-stats' => ['component' => 'post-stats', 'params' => ['id']], // {path}/pages/post-stats/{id}
    //     ],
    'pages' => [],

    // Menus of the app shell, by name, in the shape of the protocol's menu items. "main" is the
    // sidebar: without it, the app lists every resource, then the pages without params. Types:
    // "resources" (every resource), "resource" (a class or an id), "page" (an id of "pages",
    // without params), "link" (a "url", "external" or not), "separator" and "group" (with
    // "children"); other types are a plugin's. The canonical form is Panneau::menu('main', [...])
    // in a service provider, with the builders of Panneau\Navigation\MenuItem, or with a
    // closure, for labels in the request's locale or menus that depend on the user. A menu
    // declared there replaces the one of the same name here.
    //
    //     'menus' => [
    //         'main' => [
    //             ['type' => 'resources'],
    //             ['type' => 'separator'],
    //             ['type' => 'page', 'page' => 'reports', 'icon' => 'chart-line'],
    //             ['type' => 'link', 'label' => 'Site', 'url' => '/', 'external' => true],
    //         ],
    //     ],
    'menus' => [],

    // Path of the admin. The API is under {path}/api. Routes are only registered when the
    // project calls Panneau::routes().
    'path' => 'panneau',

    'domain' => null,

    // Middleware of every Panneau route. "panneau.auth" checks that the user is logged in on
    // the guard of auth.guard, and that the "viewPanneau" gate allows them in. Removing it
    // exposes the admin.
    'middleware' => ['web', 'panneau.auth'],

    'auth' => [
        // "external": the site handles login, and unauthenticated users are sent to
        // login_url. "panneau": the app shows its own login page, which logs in with an email
        // and a password on the guard (a session guard). Two-factor, passkeys and OAuth
        // providers come in a later version.
        'mode' => 'external',

        // Guard of the admin users. Null: the default guard.
        'guard' => null,

        // "external" mode: where guests are sent to log in.
        'login_url' => '/login',

        // "external" mode: a query parameter of login_url that says where to go once logged in,
        // as `next` in a login that answers in JSON. Panneau sets it to the relative path of the
        // OAuth authorization of an agent. Null: the site's login follows the intended URL of the
        // session (`redirect()->intended()`).
        'login_redirect_parameter' => null,

        // "external" mode: where the browser goes to log out, the site's own logout. It has to
        // accept a GET navigation (a route that logs out and redirects). Null: the app has no
        // "Log out" button.
        'logout_url' => null,

        // "panneau" mode: a "Forgot your password?" link on the login page. The link of the
        // email opens the page of the app ({path}/auth/reset-password), and is sent with
        // Panneau's own notification (Panneau\Auth\Notifications\ResetPassword), only to users
        // that the viewPanneau gate allows in. The site's reset emails are left alone.
        'password_reset' => false,

        // "panneau" mode: invitations. A user is created without a password anyone knows, and
        // gets an email (Panneau\Auth\Notifications\Invitation) whose link opens the page of the
        // app ({path}/auth/invitation), where they choose theirs and are logged in. Through
        // `php artisan panneau:user create --invite`, and users allowed the invitePanneauUsers
        // gate. Users that haven't accepted are those whose address isn't verified: the user
        // model must implement MustVerifyEmail, with the email_verified_at column.
        'invitations' => false,

        // Minutes that the link of an invitation lasts: 7 days.
        'invitation_expire' => 10080,

        // The mailer of Panneau's emails (the reset, the verification and the invitations), a
        // name of the mailers of config/mail.php. Null: the site's default mailer. For a project
        // without an email service of its own, a shared mailer (a Mailgun domain). Outside the
        // local and testing environments, a mailer that doesn't exist, or whose transport is
        // "log" or "array", is logged as a warning once, and `panneau:user reset --send` fails.
        'mailer' => null,

        // The sender of Panneau's emails: ['address' => …, 'name' => …], as mail.from. Null: the
        // site's mail.from. A shared mailer sends from its own domain, with the name of the site;
        // without a name, mail.from.name.
        'mail_from' => null,

        // The password broker of the reset (auth.passwords). Null: the default broker.
        'passwords' => null,

        // The Fortify action that sets the new password (Laravel\Fortify\Contracts\
        // ResetsUserPasswords), such as the site's App\Actions\Fortify\ResetUserPassword. The
        // default follows Password::defaults() and saves an Eloquent user.
        'reset_password_using' => ResetUserPassword::class,

        // "panneau" mode: users whose address isn't verified (MustVerifyEmail) are refused by
        // the API until they open the link of a verification email. The app has a page that
        // sends a new link (Panneau\Auth\Notifications\VerifyEmail), which opens the page of
        // the app ({path}/auth/verify-email). Its expiry is auth.verification.expire.
        'email_verification' => false,

        // "panneau" mode: two-factor authentication on Fortify, with its TwoFactorAuthenticatable
        // trait on the user model and its two_factor_* columns (php artisan vendor:publish
        // --tag=fortify-migrations). A password login asks for a code of the authenticator app
        // or a recovery code, and users set it up from the app. It is on once confirmed with a
        // code, whatever the site's Fortify features say.
        'two_factor' => false,

        // Who must have it: false, true for everyone, or a Gate ability that those who must have
        // it are allowed. The roles of the roles module can require it too ('two_factor' => true).
        // Until they set it up, the API refuses them and the app shows the setup.
        'two_factor_required' => false,

        // "panneau" mode: logins with a passkey (WebAuthn), on laravel/passkeys: its
        // PasskeyAuthenticatable trait and PasskeyUser contract on the user model, its passkeys
        // table (php artisan vendor:publish --tag=passkeys-migrations) and its config
        // (passkeys.relying_party_id, passkeys.allowed_origins). Users add and remove them on the
        // account page. A passkey login doesn't ask for the second factor.
        'passkeys' => false,

        // "panneau" mode: OAuth providers, with Socialite (composer require laravel/socialite),
        // each a button of the login page. Their credentials are Socialite's, in
        // config/services.php ('google' => ['client_id' => …, 'client_secret' => …,
        // 'redirect' => null]): Panneau sets the redirect to its callback,
        // {path}/api/auth/providers/{provider}/callback, which the provider must allow. The
        // user is the one with the provider's verified email, allowed in by the viewPanneau gate:
        // nobody is created, unless provider_users does it.
        //
        //     'google' => [
        //         'label' => 'Google',
        //         // Allowed email domains, and Google's hd claim (Workspace). Empty: any.
        //         'domains' => ['example.com'],
        //         'scopes' => [],
        //         // Parameters of the provider's authorization request
        //         'with' => ['prompt' => 'select_account'],
        //         // The Socialite driver, when it isn't the id
        //         'driver' => null,
        //     ],
        'providers' => [],

        // A Panneau\Contracts\Auth\ResolvesProviderUsers that finds, links or creates the user of
        // a provider login. Null: the user with its email, and nobody created.
        'provider_users' => null,

        // "panneau" mode: the Fortify actions of the account page, which save the name and the
        // email (Laravel\Fortify\Contracts\UpdatesUserProfileInformation) and change the
        // password (UpdatesUserPasswords), such as the site's App\Actions\Fortify actions. The
        // defaults save an Eloquent user, and send Panneau's verification link to a new email
        // with email_verification.
        'update_profile_using' => UpdateUserProfileInformation::class,
        'update_password_using' => UpdateUserPassword::class,

        // The Fortify action that creates a user of the admin (Laravel\Fortify\Contracts\
        // CreatesNewUsers), for `php artisan panneau:user create`, such as the site's
        // App\Actions\Fortify\CreateNewUser. It gets a name, an email and a password. The default
        // follows Password::defaults() and saves an Eloquent user of the guard's provider, with
        // its address verified.
        'create_user_using' => CreateNewUser::class,

        // What Panneau does itself on the users of the admin, beyond the user provider and the
        // actions above (Panneau\Contracts\Auth\UserStore): list them (`panneau:user list`),
        // delete them (`panneau:user delete`), and read their name and email. The default
        // lists and deletes the Eloquent models of an `eloquent` user provider, and reads the
        // name and the email of any user. Users that aren't Eloquent models (entities of a
        // repository) need a store of their own, and the actions above of their own.
        'user_store' => EloquentUserStore::class,

        // Seconds that a confirmed password lasts, for the changes that need it (two-factor
        // authentication). Null: auth.password_timeout, 3 hours by default.
        'password_timeout' => null,

        // Requests per minute to each route of the password reset, the email verification, the
        // two-factor challenge and the password confirmation, per user or IP address. Define the
        // `panneau-auth` limiter with RateLimiter::for() to limit differently.
        'rate_limit' => 6,
    ],

    // The page of the app, served for every path under {path} except the API.
    'app' => [
        // The Vite entry that mounts @panneau/app, written by panneau:install.
        'entry' => 'resources/js/panneau.tsx',

        // Vite's build directory, in public/. Null: Vite's default ("build").
        'build_directory' => null,

        // Puts the definition in the page, so the app renders without fetching it first.
        'inline_definition' => true,

        // The Blade view of the page. Its data: $boot, $title, $entry and $buildDirectory.
        'view' => 'panneau::app',
    ],

    // Theme of the admin, sent in the definition as the protocol's DefinitionTheme: keys are
    // the protocol's (colorScheme, tokens, tones…). "extends" names themes registered by JS
    // plugins. Null: the default theme of @panneau/ui.
    //
    //     'theme' => [
    //         'extends' => 'brand',
    //         'colorScheme' => 'auto',
    //         'tokens' => ['panneau-color-accent' => '#0055ff'],
    //         // The density of the definition only: users can't choose theirs
    //         'density' => 'comfortable',
    //         'lockDensity' => true,
    //     ],
    'theme' => null,

    'api' => [
        // Base URL of the API, in the definition. Null: /{path}/api.
        'base_url' => null,
    ],

    'list' => [
        'per_page' => 20,
        'max_per_page' => 100,
    ],

    // The global search, `GET {path}/api/search`: the resources whose list has a search, or
    // whose features() set `search`, that the user can list. Each one is searched through its
    // repository, within its scope, like the `q` of its list.
    'search' => [
        // Off: the route doesn't exist, and the definition tells the app not to search.
        'enabled' => true,

        // Searches per minute for a user (or an IP address), through the `panneau-search` rate
        // limiter. Over it, a 429 with Retry-After. Null or 0: no limit. Define your own
        // `panneau-search` limiter with RateLimiter::for() to limit differently.
        'rate_limit' => 60,
    ],

    // The aggregates of the lists, `GET {path}/api/resources/{resource}/aggregate`, which the
    // series, breakdown, metric and stat widgets on a resource read: one request per aggregate.
    'aggregates' => [
        // Requests per minute for a user (or an IP address), through the `panneau-aggregates`
        // rate limiter. Over it, a 429 with Retry-After. Null or 0: no limit. Define your own
        // `panneau-aggregates` limiter with RateLimiter::for() to limit differently.
        'rate_limit' => 300,

        // The most items that EloquentRepository reads to compute an aggregate in memory (the
        // fields of `aggregates(inMemory: [...])`). Over it, the aggregate is a 422 that asks to
        // narrow the filters. Null or 0: no limit.
        'max_in_memory' => 10000,
    ],

    // What URLs embed, for `embed` fields: `GET {path}/api/embeds?url=`. The default resolver
    // asks the oEmbed endpoint of the provider whose schemes match the URL; other URLs can't be
    // embedded. Bind Panneau\Contracts\EmbedResolver to use another service.
    'embeds' => [
        // Off: the route doesn't exist. Saving still resolves the URLs of embed fields.
        'enabled' => true,

        // Requests per minute for a user (or an IP address), through the `panneau-embeds` rate
        // limiter. Null or 0: no limit.
        'rate_limit' => 60,

        // Seconds a provider's answer is kept in the cache. 0: not cached.
        'cache_ttl' => 86400,

        // Seconds to wait for a provider.
        'timeout' => 5,

        // `schemes` are the URLs of the provider, with `*` as a wildcard. `type` replaces the
        // oEmbed type (`video`, `audio`, `photo`, `rich` or `link`).
        'providers' => [
            [
                'name' => 'YouTube',
                'schemes' => ['https://www.youtube.com/*', 'https://youtube.com/*', 'https://m.youtube.com/*', 'https://youtu.be/*'],
                'endpoint' => 'https://www.youtube.com/oembed',
            ],
            [
                'name' => 'Vimeo',
                'schemes' => ['https://vimeo.com/*', 'https://player.vimeo.com/video/*'],
                'endpoint' => 'https://vimeo.com/api/oembed.json',
            ],
            [
                'name' => 'Dailymotion',
                'schemes' => ['https://www.dailymotion.com/video/*', 'https://dailymotion.com/video/*', 'https://dai.ly/*'],
                'endpoint' => 'https://www.dailymotion.com/services/oembed',
            ],
            [
                'name' => 'TikTok',
                'schemes' => ['https://www.tiktok.com/@*/video/*', 'https://tiktok.com/@*/video/*'],
                'endpoint' => 'https://www.tiktok.com/oembed',
                'type' => 'video',
            ],
            [
                'name' => 'SoundCloud',
                'schemes' => ['https://soundcloud.com/*', 'https://on.soundcloud.com/*'],
                'endpoint' => 'https://soundcloud.com/oembed',
                'type' => 'audio',
            ],
            [
                'name' => 'Spotify',
                'schemes' => ['https://open.spotify.com/*'],
                'endpoint' => 'https://open.spotify.com/oembed',
                'type' => 'audio',
            ],
        ],
    ],

    'actions' => [
        // Largest selection an action runs on in the request. Larger selections are refused
        // until queued actions are supported.
        'sync_limit' => 500,
    ],

    // Guided flows (panneau-js decision 0132): tasks of several steps, each a form, declared with
    // Panneau::flows(). Off by default: the routes, the `flows` of the definition and the
    // migration of `panneau_flow_runs` exist only when enabled.
    'flows' => [
        'enabled' => false,
        // Seconds an open run lives after its last step, before `panneau:expire-flow-runs`
        // cancels it, keeping what it saved; and a finished or cancelled run, before it removes
        // it. 30 days.
        'lifetime' => 30 * 86400,
    ],

    // Direct uploads: the browser sends files to an S3-compatible disk itself, in parts for
    // large ones, with URLs that Panneau signs (Uppy 6). Values reference them as
    // { "upload": "upl_…" }: a media, an import, a file field. Off by default: the routes exist
    // only when enabled, and the `uploadPanneauFiles` gate authorizes them.
    'uploads' => [
        'enabled' => false,
        // An S3-compatible disk (driver `s3`, with `league/flysystem-aws-s3-v3`).
        'disk' => null,
        // Where uploads go on the disk: {path}/{upl_…}.
        'path' => 'panneau-uploads',
        // Seconds a signed URL lives.
        'url_ttl' => 900,
        // Seconds an upload lives before `panneau:prune-uploads` removes it, used or not.
        'lifetime' => 86400,
        // Largest file, in bytes, checked when the upload completes. Null: no limit.
        'max_size' => null,
    ],

    // Phone numbers (Panneau\Fields\Tel), kept in E.164: `+15145550199`.
    'phones' => [
        // The country of a number typed without its calling code (`CA`): the country of the `Tel`
        // fields without `country()`, and of `panneau:convert-phones`. Null: the field takes the
        // region of the user's locale.
        'country' => null,
        // Where a project kept numbers as typed, for `panneau:convert-phones`: `table.column`,
        // or `table.column:path.in.json` for a key of a JSON column (`orders.data:contact.phone`).
        // For a `Tel` field with `extension()`, `'contacts.phone' => ['extension' => true]` keeps
        // the extension typed after a number (`ext. 123`), and `['extension' => 'phone_ext']`
        // also merges the one kept in another column of the table (`column:path.in.json` too).
        'columns' => [],
    ],

    // Amounts of money (Panneau\Fields\Money), kept in minor units: `1250` cents for 12.50 $.
    'money' => [
        // The ISO 4217 currency of the amounts that `panneau:convert-money` converts (`CAD`).
        'currency' => null,
        // Where a project kept amounts in major units (floats, decimals), for
        // `panneau:convert-money`: `table.column:target_column`, an integer column of the
        // table that receives the amount in minor units (`products.price:price_cents`), or
        // `table.column:path.in.json` for a key of a JSON column, which becomes a money value
        // (`orders.data:total`).
        'columns' => [],
    ],

    // Postal addresses (Panneau\Fields\Address), kept as one value: `{ "street", "unit", "city",
    // "region", "postalCode", "country" }` in a JSON column.
    'addresses' => [
        // The country of an address without one (`CA`), for `panneau:convert-addresses`.
        'country' => null,
        // Where a project kept the parts of addresses in separate columns, for
        // `panneau:convert-addresses`: the JSON column that receives the address (`table.column`),
        // and the source of each part, a column of the same table, or `column:path.in.json` for a
        // key of a JSON column (`city:fr` for a localized column).
        //
        // 'venues.address' => ['street' => 'address', 'unit' => 'address2', 'city' => 'city',
        //     'region' => 'province', 'postalCode' => 'postal_code', 'country' => 'country'],
        'columns' => [],
    ],

    // File fields (Panneau\Fields\File): files that belong to an item, stored on the field's
    // disk. Private files get temporary URLs.
    'files' => [
        // Seconds a temporary URL of a private file lives.
        'url_ttl' => 3600,
    ],

    // Media and image fields (Panneau\Fields\Media, Panneau\Fields\Image).
    'media' => [
        // Whether the fields without transforms() keep the edits of an image for each use
        // (crop, rotation, flips, focal point), with the image editor. False, for a site whose
        // pages don't render them: those fields have no editor, their values keep no transform
        // (one stored before is dropped on the next save), and their ratios() and crop() rule
        // are ignored. A field's own transforms() wins.
        'transforms' => true,
    ],

    // The agents (decisions 0022 and 0025): tools that a model calls as the signed-in user.
    'agents' => [
        // The tools of the agents, Panneau\Agents\Tool classes resolved by the container. A
        // project adds its own, or leaves one out. The tools that write, `save_item`,
        // `run_action` and `upload_file`, are only served to a token with `panneau:write`.
        'tools' => [Describe::class, FindItems::class, GetItem::class, SaveItem::class, RunAction::class, UploadFile::class],

        // The files of the `upload_file` tool (decision 0032): the tool answers a signed URL of
        // Panneau, at `{path}/{agents.mcp.path}/upload`, where the agent sends the file with one
        // `PUT`, which makes a media of a library.
        'uploads' => [
            // Seconds the URL lives. It needs no token, and each `PUT` to it makes a media.
            'url_ttl' => 900,
            // Largest file, in bytes, that the route reads: over it, a 413. The `maxSize` of the
            // file of the library, and the limit of the web server, still apply. Null: no limit.
            'max_size' => 100 * 1024 * 1024,
        ],

        // The MCP server, at `{path}/{agents.mcp.path}`, registered by Panneau::mcpRoutes().
        // It needs laravel/mcp, and a token guard: laravel/sanctum, or laravel/passport for OAuth.
        'mcp' => [
            // Off: Panneau::mcpRoutes() registers nothing.
            'enabled' => false,
            // Path of the server, under panneau.path.
            'path' => 'mcp',
            // The token guard of the clients, on the users of panneau.auth.guard. Tokens need
            // the `mcp:use` ability, and `panneau:write` for the tools that write.
            'guard' => 'sanctum',
            // Days until a token made by `panneau:agent-token` expires, when its --days isn't
            // given. Null: tokens made on the command line never expire, unless this or --days
            // says so. Sanctum's own `sanctum.expiration` still applies on top.
            'token_lifetime' => null,
            // OAuth for the clients that can't take a pasted token (decision 0028), with
            // laravel/passport: the guard above is then a `passport` guard. Passport's own
            // lifetimes are a year for both tokens. The two lifetimes below are Passport's: they
            // apply to every Passport token of the application, not only to the MCP server's.
            'oauth' => [
                'enabled' => false,
                // Minutes until an access token expires. Null: Passport's own. 60 is
                // recommended: the client refreshes it.
                'access_token_lifetime' => null,
                // Days until a refresh token expires. Null: Passport's own.
                'refresh_token_lifetime' => null,
            ],
            // The site's own instructions to connect an agent, a path or an absolute URL. Set,
            // the "How to connect" section of the account page links to it instead of the
            // app's steps for each client. Null: the app's steps.
            'help_url' => null,
        ],

        // Calls per minute for a user, through the `panneau-agents` rate limiter. Over it, a 429
        // with Retry-After. Null or 0: no limit.
        'rate_limit' => 60,
    ],

    // The roles module (decision 0014). Off by default: projects with their own policies or
    // roles leave it off. On, users get roles and grants, the Gate answers the permissions of
    // Panneau, and resources use Panneau\Roles\ResourcePolicy as the base of their policies.
    'roles' => [
        'enabled' => false,
        // Where the roles and grants of users are kept (a Panneau\Roles\Contracts\RoleStore).
        'store' => DatabaseRoleStore::class,
        // The database connection of the default store. Null: the default connection.
        'connection' => null,
        // The roles, by id: a label, permissions (`contests.update`, `contests.*`, `*`), and
        // `owned` for a role that reaches only the items its users own (OwnedResource), and
        // `two_factor` for a role whose users must have two-factor authentication (with
        // panneau.auth.two_factor), and `panels` for the panels the role opens (decision 0033),
        // the default panel only without it: ['default', 'stats'].
        'roles' => [
            // 'admin' => ['label' => 'Admin', 'permissions' => ['*']],
            // 'client' => ['label' => 'Client', 'permissions' => ['contests.viewAny', 'contests.view'], 'owned' => true],
        ],
        // Permissions given to one user on top of their roles, with the Grants field.
        'grantable' => [],
        // Other permissions the Gate answers, for pages, fields and the project's own checks.
        'permissions' => [],
    ],

    // Other panels of the app (decision 0033), by id, with the keys each one changes. A panel
    // reads its own value first, then the one at the root of this file: a section (`auth`,
    // `app`, `list`…) is merged key by key, and a value inside it replaces the root's whole.
    // A panel doesn't inherit `path` (its id by default), `domain`, `resources`, `pages` or
    // `menus`. `roles`, `uploads`, `agents`, `phones`, `money`, `addresses` and `media` are the app's,
    // set at the root only. The root is the default panel's. Another panel lets in the users
    // that the `viewPanneau:<id>` gate allows (or the ability of its `gate` key): nobody until
    // the project defines it.
    //
    //     'panels' => [
    //         'stats' => [
    //             'domain' => 'stats.example.com',
    //             'path' => '',
    //             'name' => 'Stats',
    //             'auth' => ['guard' => 'stats'],
    //         ],
    //     ],
    'panels' => [],
];
