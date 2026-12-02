<?php

namespace Panneau\Resources;

use InvalidArgumentException;

/**
 * Where an item opens when `open()` returns a page of the app instead of `edit` or `panel`
 * (panneau-js decision 0118): `Open::page('content-stats')`, a page of `Panneau::pages()` with one
 * param, which gets the item's id. Every link to an item goes there: its row in the list, the
 * global search, the recent items and the `list` widgets, with the query string of the list.
 */
final class Open
{
    private function __construct(private readonly string $page)
    {
        if ($page === '') {
            throw new InvalidArgumentException('An item opens a page: give its id.');
        }
    }

    /**
     * A page with one param, which gets the item's id: usually a dashboard page about the item
     * (`Page::dashboard('content-stats')->params(['content'])`).
     */
    public static function page(string $page): self
    {
        return new self($page);
    }

    public function getPage(): string
    {
        return $this->page;
    }

    /**
     * @internal
     *
     * @return array{page: string}
     */
    public function toDefinition(): array
    {
        return ['page' => $this->page];
    }
}
