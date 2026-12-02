<?php

namespace Panneau\Navigation;

use InvalidArgumentException;

/**
 * The values of the params of a page, from its path (`{basePath}/pages/content-stats/42`), and
 * what the page's `resolve()` found for them (panneau-js decision 0120). A dashboard page with
 * params gives them to its title, its ability, and the data of its widgets
 * (`WidgetRequest::$params`).
 */
final readonly class PageParams
{
    /**
     * @param  array<string, string>  $values  The value of each param, by name.
     * @param  mixed  $resolved  What `Page::resolve()` returned: the item the params name, or
     *                           null for a page without a resolver.
     */
    public function __construct(private array $values, private mixed $resolved = null) {}

    /**
     * The value of a param, as it is in the path.
     */
    public function get(string $name): string
    {
        if (! array_key_exists($name, $this->values)) {
            throw new InvalidArgumentException(sprintf('The page has no param "%s": it has "%s".', $name, implode('", "', array_keys($this->values))));
        }

        return $this->values[$name];
    }

    /**
     * @return array<string, string>
     */
    public function all(): array
    {
        return $this->values;
    }

    /**
     * What `Page::resolve()` found for the params, such as the item of the page.
     */
    public function resolved(): mixed
    {
        return $this->resolved;
    }

    /**
     * The same values, with what the page found for them.
     *
     * @internal
     */
    public function withResolved(mixed $resolved): self
    {
        return new self($this->values, $resolved);
    }
}
