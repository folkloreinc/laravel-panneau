<?php

namespace Panneau\Panels;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use LogicException;
use Panneau\Http\Middleware\SetCurrentPanel;

/**
 * A panel of the app, and its configuration (decision 0033). The root of `config/panneau.php`
 * is the default panel's; another panel reads `panneau.panels.<id>` first, then the root.
 *
 * - **Merged one section deep.** A section of the root (`auth`, `app`, `list`…) is merged key by
 *   key with the panel's. A value inside a section replaces the root's whole, lists and maps
 *   alike.
 * - **Not inherited**: `path` (the id by default), `domain`, `gate`, `resources`, `pages` and
 *   `menus`. A panel doesn't get the admin's content, path or door.
 * - **App-wide**: `panels`, `roles`, `uploads`, `agents`, `phones`, `money` and `addresses`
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
     * Ids another panel can't have: the default panel's, and the segments of its route names
     * (`panneau.api.*`, `panneau.app`, `panneau.mcp`).
     */
    public const RESERVED = [self::DEFAULT, 'api', 'app', 'mcp'];

    /**
     * Sections of the config that are the app's, the same for every panel.
     */
    public const SHARED = ['panels', 'roles', 'uploads', 'agents', 'phones', 'money', 'addresses'];

    /**
     * Keys a panel doesn't inherit from the root, with their value when the panel sets none.
     * `null` for `path` stands for the panel's id.
     */
    private const OWN = ['path' => null, 'domain' => null, 'gate' => null, 'resources' => [], 'pages' => [], 'menus' => []];

    public function __construct(
        public readonly string $id,
        private readonly Config $config,
    ) {}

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
            return $this->config->get('panneau.'.$key, $default);
        }
        $own = $this->overrides();
        if (array_key_exists($section, self::OWN)) {
            if (Arr::has($own, $key)) {
                return Arr::get($own, $key);
            }
            $defaults = [...self::OWN, 'path' => $this->id];

            return Arr::get($defaults, $key, $default);
        }
        if (! array_key_exists($section, $own)) {
            return $this->config->get('panneau.'.$key, $default);
        }

        $value = $own[$section];
        if ($key === $section) {
            $root = $this->config->get('panneau.'.$section);

            return self::isMap($value) && self::isMap($root) ? array_replace($root, $value) : $value;
        }
        $rest = substr($key, strlen($section) + 1);
        $first = explode('.', $rest, 2)[0];
        if (is_array($value) && array_key_exists($first, $value)) {
            return Arr::get($value, $rest, $default);
        }

        return self::isMap($value) ? $this->config->get('panneau.'.$key, $default) : $default;
    }

    /**
     * What the panel sets under `panneau.panels.<id>`.
     *
     * @return array<string, mixed>
     */
    private function overrides(): array
    {
        $panels = $this->config->get('panneau.panels', []);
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

    /**
     * A section merged key by key: an array with keys, or an empty one.
     *
     * @phpstan-assert-if-true array<mixed> $value
     */
    private static function isMap(mixed $value): bool
    {
        return is_array($value) && ($value === [] || ! array_is_list($value));
    }
}
