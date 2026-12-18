<?php

namespace Panneau\Panels;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use LogicException;
use Panneau\Http\Middleware\SetCurrentPanel;

/**
 * A panel of the app, and its configuration (decision 0033). The root of `config/panneau.php`
 * is the default panel's; another panel reads `panneau.panels.<id>` first, then the root.
 *
 * - **Sections are merged one level deep.** A section (`auth`, `app`, `list`, `search`,
 *   `aggregates`, `embeds`, `actions`, `files`) is merged key by key with the root's, and must
 *   be an array. A value inside a section replaces the root's whole, lists and maps alike.
 * - **Other values are replaced whole**: `name`, `logo`, `locales`, `interface_locales`,
 *   `middleware`, `theme`.
 * - **Not inherited**: `path` (the id by default), `domain`, `api` (its `base_url`), `gate`,
 *   `resources`, `pages` and `menus`. A panel doesn't get the admin's content, address or door.
 * - **App-wide**: `panels`, `roles`, `uploads`, `agents`, `phones`, `money`, `addresses` and `media`
 *   are read from the root, and are an error under `panneau.panels.<id>`.
 *
 * The config is read on each call, so a value set at runtime is seen.
 */
final class Panel
{
    /**
     * The id of the default panel, the one of the root of the config.
     */
    public const DEFAULT = 'default';

    /**
     * Ids another panel can't have: the default panel's, the segments of its route names
     * (`panneau.api.*`, `panneau.app`, `panneau.mcp`), and of its keys of the session
     * (`panneau.auth.*`, `panneau.locale`), which another panel's are named after.
     */
    public const RESERVED = [self::DEFAULT, 'api', 'app', 'mcp', 'auth', 'locale'];

    /**
     * Sections of the config that are the app's, the same for every panel.
     */
    public const SHARED = ['panels', 'roles', 'uploads', 'agents', 'phones', 'money', 'addresses', 'media'];

    /**
     * The sections a panel merges key by key with the root's.
     */
    public const SECTIONS = ['auth', 'app', 'list', 'search', 'aggregates', 'embeds', 'actions', 'files'];

    /**
     * Keys a panel doesn't inherit from the root, with their value when the panel sets none.
     * `null` for `path` stands for the panel's id.
     */
    private const OWN = ['path' => null, 'domain' => null, 'gate' => null, 'api' => ['base_url' => null], 'resources' => [], 'pages' => [], 'menus' => []];

    /**
     * @param  Config|null  $config  The config to read, or null for the config of the current
     *                               container, read on each call (a clone of the app under Octane).
     */
    public function __construct(
        public readonly string $id,
        private readonly ?Config $config = null,
    ) {}

    private function repository(): Config
    {
        return $this->config ?? Container::getInstance()->make('config');
    }

    public function isDefault(): bool
    {
        return $this->id === self::DEFAULT;
    }

    /**
     * The name of one of the panel's routes: `panneau.{name}` for the default panel,
     * `panneau.{id}.{name}` for another one, such as `panneau.stats.api.definition`.
     */
    public function routeName(string $name): string
    {
        return 'panneau.'.($this->isDefault() ? '' : $this->id.'.').$name;
    }

    /**
     * The ability the Gate must allow for a user to get in: `viewPanneau` for the default
     * panel, as always; `viewPanneau:{id}` for another one, or the ability of its `gate` key.
     * Nobody defines it at first, so a new panel is closed until the project opens it.
     */
    public function gate(): string
    {
        if ($this->isDefault()) {
            return 'viewPanneau';
        }
        $gate = $this->config('gate');

        return is_string($gate) && $gate !== '' ? $gate : 'viewPanneau:'.$this->id;
    }

    /**
     * The key of a value of the session, such as `panneau.auth.password_confirmed_at`, for the
     * panel: the same for the default panel, `panneau.{id}.auth.…` for another one, so that a
     * password confirmed or a login pending in one panel doesn't count in another one that
     * shares the session.
     */
    public function sessionKey(string $key): string
    {
        if ($this->isDefault()) {
            return $key;
        }

        return str_starts_with($key, 'panneau.') ? 'panneau.'.$this->id.'.'.substr($key, strlen('panneau.')) : 'panneau.'.$this->id.'.'.$key;
    }

    /**
     * The middleware that makes the panel current, first in the groups of its routes.
     */
    public function middleware(): string
    {
        return SetCurrentPanel::class.':'.$this->id;
    }

    /**
     * Whether a route is one of the panel's: a route of another panel has the middleware that
     * makes it current, and a route of the default panel has none.
     */
    public function owns(Route $route): bool
    {
        $owner = self::DEFAULT;
        foreach ($route->middleware() as $middleware) {
            foreach ([SetCurrentPanel::class.':', 'panneau.panel:'] as $prefix) {
                if (str_starts_with($middleware, $prefix)) {
                    $owner = substr($middleware, strlen($prefix));
                }
            }
        }

        return $owner === $this->id;
    }

    /**
     * A key of the panel's config, such as `auth.guard`, without the `panneau.` prefix.
     */
    public function config(string $key, mixed $default = null): mixed
    {
        $section = explode('.', $key, 2)[0];
        if ($this->isDefault() || in_array($section, self::SHARED, true)) {
            return $this->repository()->get('panneau.'.$key, $default);
        }
        $own = $this->overrides();
        if (array_key_exists($section, self::OWN)) {
            // `null`, such as an `env()` that isn't set, is no value: the panel's own default
            $value = Arr::get($own, $key);
            if ($value !== null) {
                return $value;
            }
            $defaults = [...self::OWN, 'path' => $this->id];

            return Arr::get($defaults, $key, $default);
        }
        if (! array_key_exists($section, $own)) {
            return $this->repository()->get('panneau.'.$key, $default);
        }

        $value = $own[$section];
        if (! in_array($section, self::SECTIONS, true)) {
            // Replaced whole
            return $key === $section ? $value : Arr::get(is_array($value) ? $value : [], substr($key, strlen($section) + 1), $default);
        }
        if (! is_array($value)) {
            throw new LogicException(sprintf('panneau.panels.%s.%s must be an array of the keys of `%2$s` the panel changes, such as [\'enabled\' => false].', $this->id, $section));
        }
        if ($key === $section) {
            $root = $this->repository()->get('panneau.'.$section);

            return is_array($root) ? array_replace($root, $value) : $value;
        }
        $rest = substr($key, strlen($section) + 1);
        $first = explode('.', $rest, 2)[0];
        if (array_key_exists($first, $value)) {
            return Arr::get($value, $rest, $default);
        }

        return $this->repository()->get('panneau.'.$key, $default);
    }

    /**
     * What the panel sets under `panneau.panels.<id>`.
     *
     * @return array<string, mixed>
     */
    private function overrides(): array
    {
        $panels = $this->repository()->get('panneau.panels', []);
        $own = is_array($panels) ? ($panels[$this->id] ?? []) : [];
        if (! is_array($own)) {
            throw new LogicException(sprintf('panneau.panels.%s must be an array of the keys the panel changes.', $this->id));
        }
        $shared = array_values(array_intersect(array_keys($own), self::SHARED));
        if ($shared !== []) {
            throw new LogicException(sprintf(
                'panneau.panels.%s sets "%s", which is the app\'s: set it at the root of config/panneau.php.',
                $this->id,
                implode('", "', $shared),
            ));
        }

        /** @var array<string, mixed> $own */
        return $own;
    }
}
