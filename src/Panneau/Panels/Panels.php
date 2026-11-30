<?php

namespace Panneau\Panels;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository as Config;
use LogicException;

/**
 * The panels of the app (decision 0033): the default panel, those declared with
 * `Panneau::panel()`, and those of `panneau.panels`. And the current panel: the one of the
 * request, set by the `SetCurrentPanel` middleware or by `using()`, the default panel otherwise.
 *
 * Code that reads a key of the config that is per panel reads it here, with `config()`, rather
 * than from `config('panneau.*')`. A singleton: it keeps no state of the request, the current
 * panel is held by the scoped `CurrentPanel`.
 *
 * It also holds the services that are per panel, such as the registry of the resources. The
 * default panel's are singletons of the container, as they always were. Another panel's are
 * built once, in that panel, and kept here: while it is current, the container gives them, and
 * the default panel's are set aside until it isn't.
 */
final class Panels
{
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
     * The panel whose routes are at each address, `{domain}|{path}`.
     *
     * @var array<string, string>
     */
    private array $addresses = [];

    /**
     * The services of each panel other than the default one, by panel and by class.
     *
     * @var array<string, array<class-string, object>>
     */
    private array $instances = [];

    /**
     * The default panel's services that the container had resolved, set aside while another
     * panel is current, by class. Held here, not by the frame of `using()` that set them
     * aside, so that a `using()` of the default panel inside another panel finds them.
     *
     * @var array<class-string, mixed>
     */
    private array $aside = [];

    /**
     * @param  array<class-string, (Closure(Container, Panel): object)|null>  $perPanel  The services that are per panel, each with the closure that builds it, or null for the container to build it
     */
    public function __construct(
        private readonly Container $container,
        private readonly Config $config,
        private readonly array $perPanel = [],
    ) {}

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

        return $this->panels[$id] ??= new Panel($id, $this->config);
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
        return $this->container->make(CurrentPanel::class)->get() ?? $this->default();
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
            $instance = $this->using($panel, fn (): mixed => $this->container->make($class));
        } else {
            $instance = $this->instances[$panel->id][$class] ??= $this->build($panel, $class);
        }
        if (! $instance instanceof $class) {
            throw new LogicException(sprintf('The %s of the panel "%s" is a %s.', $class, $panel->id, get_debug_type($instance)));
        }

        return $instance;
    }

    private function build(Panel $panel, string $class): object
    {
        $factory = $this->perPanel[$class] ?? null;

        return $factory !== null ? $factory($this->container, $panel) : $this->container->build($class);
    }

    /**
     * Records the address of a panel's routes: two panels can't have their routes at the same
     * domain and path, where the first one would catch the requests of the other.
     *
     * @internal
     */
    public function claimAddress(Panel $panel, ?string $domain, string $path): void
    {
        $address = ($domain ?? '').'|'.trim($path, '/');
        $owner = $this->addresses[$address] ?? null;
        if ($owner !== null && $owner !== $panel->id) {
            throw new LogicException(sprintf(
                'The panels "%s" and "%s" both have their routes at %s/%s: give one of them its own path or domain.',
                $owner,
                $panel->id,
                $domain ?? '',
                trim($path, '/'),
            ));
        }
        $this->addresses[$address] = $panel->id;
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
        $current = $this->container->make(CurrentPanel::class);
        $previous = $current->get();
        $from = $previous ?? $this->default();
        if ($from->id === $panel->id) {
            $current->set($panel);
            try {
                return $callback($panel);
            } finally {
                $current->set($previous);
            }
        }

        $this->leave($from);
        $current->set($panel);
        $this->enter($panel);
        try {
            return $callback($panel);
        } finally {
            $this->leave($panel);
            $current->set($previous);
            $this->enter($from);
        }
    }

    /**
     * Before another panel becomes current: the default panel's services are the container's,
     * and are set aside; another panel's are kept by `resolve()`.
     */
    private function leave(Panel $panel): void
    {
        if ($panel->isDefault()) {
            $this->aside = $this->resolvedServices();
        }
        $this->forgetServices();
    }

    /**
     * Once a panel is current: the default panel's services set aside go back to the container.
     * Another panel's are given by the container's bindings when they are asked for.
     */
    private function enter(Panel $panel): void
    {
        if (! $panel->isDefault()) {
            return;
        }
        foreach ($this->aside as $class => $instance) {
            $this->container->instance($class, $instance);
        }
        $this->aside = [];
    }

    /**
     * The services of the current panel that the container has resolved.
     *
     * @return array<class-string, mixed>
     */
    private function resolvedServices(): array
    {
        $services = [];
        foreach (array_keys($this->perPanel) as $class) {
            if ($this->container->resolved($class)) {
                $services[$class] = $this->container->make($class);
            }
        }

        return $services;
    }

    /**
     * Makes the container resolve the services of a panel again, for the panel that becomes
     * current.
     */
    private function forgetServices(): void
    {
        foreach (array_keys($this->perPanel) as $class) {
            $this->container->forgetInstance($class);
        }
    }

    /**
     * The panels of `panneau.panels`, by id.
     *
     * @return array<string, mixed>
     */
    private function configured(): array
    {
        $panels = $this->config->get('panneau.panels', []);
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
