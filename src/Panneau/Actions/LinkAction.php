<?php

namespace Panneau\Actions;

use LogicException;

/**
 * An action that navigates: to a URL template (`/pages/{id}/preview`), or to a named route of
 * the definition. The built-in `edit` and `show` need no declaration: `EditAction` and
 * `ShowAction` replace them.
 */
final class LinkAction extends FluentAction
{
    private ?string $url = null;

    private ?string $route = null;

    private bool $newTab = false;

    /**
     * A URL template, with `{id}` for the item.
     */
    public function url(string $url): self
    {
        $this->url = $url;

        return $this;
    }

    /**
     * The name of a route in the definition.
     */
    public function route(string $route): self
    {
        $this->route = $route;

        return $this;
    }

    /**
     * Opens in a new tab, without access to the admin, such as the page of the item on the site.
     */
    public function newTab(bool $newTab = true): self
    {
        $this->newTab = $newTab;

        return $this;
    }

    public function toDefinition(): array
    {
        if ($this->url === null && $this->route === null) {
            throw new LogicException(match ($this->id) {
                'edit', 'show' => sprintf('The link action "%s" needs a url() or a route(): the built-in one needs no declaration, and %s replaces it.', $this->id, $this->id === 'edit' ? EditAction::class : ShowAction::class),
                'visit' => 'The link action "visit" needs a url() or a route(): the built-in one needs no declaration, and opens the siteUrl() of the resource.',
                default => sprintf('The link action "%s" needs a url() or a route().', $this->id),
            });
        }

        return array_filter(
            [...$this->baseDefinition('link'), 'url' => $this->url, 'route' => $this->route, 'newTab' => $this->newTab ?: null],
            fn (mixed $value): bool => $value !== null,
        );
    }
}
