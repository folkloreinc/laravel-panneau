<?php

namespace Panneau\Panels;

use Closure;
use Illuminate\Container\Container;
use LogicException;
use ReflectionProperty;

/**
 * The panels of the app (decision 0033): the default panel, those declared with
 * `Panneau::panel()`, and those of `panneau.panels`. And the current panel: the one of the
 * request, set by the `SetCurrentPanel` middleware or by `using()`, the default panel otherwise.
 *
 * Code that reads a key of the config that is per panel reads it here, with `config()`, rather
 * than from `config('panneau.*')`.
 *
 * It also gives the services that are per panel, such as the registry of the resources. The
 * default panel's are singletons of the container, as they always were. Another panel's are
 * built once, in that panel, and kept in the container under a key of their own: while that
 * panel is current, the container gives them for their class, and the default panel's are set
 * aside until it isn't.
 *
 * A singleton that keeps only what is declared when the app boots. What belongs to a request,
 * the current panel, the services set aside and those built for another panel, is kept in the
 * current container (`Container::getInstance()`), not in the one the singleton was built with:
 * Octane serves each request from a clone of the app, and a clone must neither see nor change
 * another one's.
 */
final class Panels
{
    /**
     * The key of the id of the current panel in the container.
     */
    private const CURRENT = 'panneau.panels.current';

    /**
     * The key of the default panel's services set aside while another panel is current.
     */
    private const ASIDE = 'panneau.panels.aside';

    /**
     * The panels declared with `Panneau::panel()`.
     *
     * @var array<string, true>
     */
    private array $declared = [];

    /**
     * @var array<string, Panel>
     */
    private array $panels = [];

    /**
     * The panel whose routes are at each path, and the domain of each, `{path}` => [domain, id].
     *
     * @var array<string, list<array{?string, string}>>
     */
    private array $addresses = [];

    /**
     * @param  array<class-string, (Closure(Container, Panel): object)|null>  $perPanel  The services that are per panel, each with the closure that builds it, or null for the container to build it
     */
    public function __construct(private readonly array $perPanel = []) {}

    /**
     * Declares a panel, and gives it.
     */
    public function declare(string $id): Panel
    {
        if ($id !== Panel::DEFAULT) {
            self::checkId($id);
            $this->declared[$id] = true;
        }

        return $this->get($id);
    }

    public function has(string $id): bool
    {
        return $id === Panel::DEFAULT || isset($this->declared[$id]) || array_key_exists($id, $this->configured());
    }

    /**
     * A declared panel. Another id is an error, not the default panel.
     */
    public function get(string $id): Panel
    {
        if (! $this->has($id)) {
            throw new LogicException(sprintf('No panel "%s": declare it with Panneau::panel(\'%1$s\') or under panneau.panels.', $id));
        }
        if ($id !== Panel::DEFAULT) {
            self::checkId($id);
        }

        return $this->panels[$id] ??= new Panel($id);
    }

    public function default(): Panel
    {
        return $this->get(Panel::DEFAULT);
    }

    /**
     * Every panel, the default one first.
     *
     * @return array<string, Panel>
     */
    public function all(): array
    {
        $ids = array_unique([Panel::DEFAULT, ...array_keys($this->declared), ...array_keys($this->configured())]);

        return array_combine($ids, array_map($this->get(...), $ids));
    }

    /**
     * The panel of the current request, or the default panel.
     */
    public function current(): Panel
    {
        $container = self::container();
        $id = $container->bound(self::CURRENT) ? $container->make(self::CURRENT) : null;

        return is_string($id) ? $this->get($id) : $this->default();
    }

    /**
     * A key of the current panel's config, such as `auth.guard`, without the `panneau.` prefix.
     */
    public function config(string $key, mixed $default = null): mixed
    {
        return $this->current()->config($key, $default);
    }

    /**
     * The current panel's service of a class that is per panel: what the container's binding of
     * the class builds.
     *
     * @internal
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function instance(string $class): object
    {
        $panel = $this->current();

        return $panel->isDefault() ? $this->build($panel, $class) : $this->resolve($panel, $class);
    }

    /**
     * A panel's service of a class that is per panel, built once, in that panel.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function resolve(Panel $panel, string $class): object
    {
        if (! array_key_exists($class, $this->perPanel)) {
            throw new LogicException(sprintf('%s isn\'t a service of a panel.', $class));
        }
        if ($panel->isDefault() || $this->current()->id !== $panel->id) {
            $instance = $this->using($panel, fn (): mixed => self::container()->make($class));
        } else {
            $container = self::container();
            $key = 'panneau.panels.'.$panel->id.':'.$class;
            if (! $container->bound($key)) {
                $container->instance($key, $this->build($panel, $class));
            }
            $instance = $container->make($key);
        }
        if (! $instance instanceof $class) {
            throw new LogicException(sprintf('The %s of the panel "%s" is a %s.', $class, $panel->id, get_debug_type($instance)));
        }

        return $instance;
    }

    private function build(Panel $panel, string $class): object
    {
        $factory = $this->perPanel[$class] ?? null;

        return $factory !== null ? $factory(self::container(), $panel) : self::container()->build($class);
    }

    /**
     * Records the address of a panel's routes: two panels can't have their routes at the same
     * path on the same domain, where the first one would catch the requests of the other. A
     * panel without a domain answers on every domain, so it collides with a panel at the same
     * path on any domain.
     *
     * @internal
     */
    public function claimAddress(Panel $panel, ?string $domain, string $path): void
    {
        $path = trim($path, '/');
        foreach ($this->addresses[$path] ?? [] as [$otherDomain, $owner]) {
            if ($owner !== $panel->id && ($domain === null || $otherDomain === null || $domain === $otherDomain)) {
                throw new LogicException(sprintf(
                    'The panels "%s" and "%s" both have their routes at %s/%s: give one of them its own path, or both their own domains.',
                    $owner,
                    $panel->id,
                    $domain ?? $otherDomain ?? '',
                    $path,
                ));
            }
        }
        $this->addresses[$path][] = [$domain, $panel->id];
    }

    /**
     * Runs a closure in a panel, and makes the panel that was current before current again,
     * whatever happens.
     *
     * @template T
     *
     * @param  Closure(Panel): T  $callback
     * @return T
     */
    public function using(string|Panel $panel, Closure $callback): mixed
    {
        $panel = $panel instanceof Panel ? $this->get($panel->id) : $this->get($panel);
        $from = $this->current();
        if ($from->id === $panel->id) {
            return $callback($panel);
        }

        $this->leave($from);
        $this->setCurrent($panel);
        $this->enter($panel);
        try {
            return $callback($panel);
        } finally {
            // Nothing is built here: only instances are moved
            $this->leave($panel);
            $this->setCurrent($from);
            $this->enter($from);
        }
    }

    private function setCurrent(Panel $panel): void
    {
        $container = self::container();
        if ($panel->isDefault()) {
            $container->forgetInstance(self::CURRENT);
        } else {
            $container->instance(self::CURRENT, $panel->id);
        }
    }

    /**
     * Before another panel becomes current: the default panel's services are the container's,
     * and are set aside; another panel's are kept under their own keys.
     */
    private function leave(Panel $panel): void
    {
        $container = self::container();
        if ($panel->isDefault() && ! $container->bound(self::ASIDE)) {
            $container->instance(self::ASIDE, $this->resolvedServices());
        }
        foreach (array_keys($this->perPanel) as $class) {
            $container->forgetInstance($class);
        }
    }

    /**
     * Once a panel is current: the default panel's services set aside go back to the container.
     * Another panel's are given by the container's bindings when they are asked for.
     */
    private function enter(Panel $panel): void
    {
        $container = self::container();
        if (! $panel->isDefault() || ! $container->bound(self::ASIDE)) {
            return;
        }
        $aside = $container->make(self::ASIDE);
        foreach (is_array($aside) ? $aside : [] as $class => $instance) {
            $container->instance($class, $instance);
        }
        $container->forgetInstance(self::ASIDE);
    }

    /**
     * The services of the current panel that the container holds, without building any.
     *
     * @return array<class-string, mixed>
     */
    private function resolvedServices(): array
    {
        $instances = (new ReflectionProperty(Container::class, 'instances'))->getValue(self::container());
        $instances = is_array($instances) ? $instances : [];

        return array_intersect_key($instances, $this->perPanel);
    }

    private static function container(): Container
    {
        return Container::getInstance();
    }

    /**
     * The panels of `panneau.panels`, by id.
     *
     * @return array<string, mixed>
     */
    private function configured(): array
    {
        $panels = self::container()->make('config')->get('panneau.panels', []);
        if (! is_array($panels)) {
            return [];
        }
        if (array_key_exists(Panel::DEFAULT, $panels)) {
            throw new LogicException('panneau.panels.default can\'t be set: the root of config/panneau.php is the default panel\'s.');
        }

        /** @var array<string, mixed> $panels */
        return $panels;
    }

    private static function checkId(string $id): void
    {
        if (in_array($id, Panel::RESERVED, true)) {
            throw new LogicException(sprintf('"%s" can\'t name a panel: %s are taken.', $id, implode(', ', Panel::RESERVED)));
        }
        if (preg_match('/^[a-z][a-z0-9-]*$/', $id) !== 1) {
            throw new LogicException(sprintf('"%s" can\'t name a panel: use lowercase letters, digits and dashes, starting with a letter.', $id));
        }
    }
}
