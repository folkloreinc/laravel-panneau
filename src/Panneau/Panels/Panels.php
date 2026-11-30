<?php

namespace Panneau\Panels;

use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use LogicException;

/**
 * The panels of the app (decision 0033): the default panel, those declared with
 * `Panneau::panel()`, and those of `panneau.panels`. And the current panel: the one of the
 * request, set by the `SetCurrentPanel` middleware or by `using()`, the default panel otherwise.
 *
 * Code that reads a key of the config that is per panel reads it here, with `config()`, rather
 * than from `config('panneau.*')`. A singleton: it keeps no state of the request, the current
 * panel is held by the scoped `CurrentPanel`.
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

    public function __construct(
        private readonly Container $container,
        private readonly Config $config,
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
        $current->set($panel);
        try {
            return $callback($panel);
        } finally {
            $current->set($previous);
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
