<?php

namespace Panneau\Resources;

use InvalidArgumentException;

/**
 * Where an item opens when `open()` returns a page of the app instead of `edit` or `panel`
 * (panneau-js decision 0120): `Open::page('content-stats')`, a page of `Panneau::pages()` with one
 * param, which gets the item's id. In the definition, `"open": "page:content-stats"`: a client
 * older than the decision reads it as `edit`.
 *
 * The rows of its list, the global search, the recent items, the `list` widgets, the item just
 * created and the links of `relation` fields go to the page, with the period of the list. The
 * show action still opens the details in the panel. For a user who doesn't have the page, or
 * can't view it, the resource opens its items with `otherwise()`.
 */
final class Open
{
    public const PREFIX = 'page:';

    /**
     * How the items open without the page.
     */
    private const OTHERWISE = ['panel', 'edit'];

    private string $otherwise = 'edit';

    private function __construct(private readonly string $page)
    {
        if ($page === '') {
            throw new InvalidArgumentException('An item opens a page: give its id.');
        }
    }

    /**
     * A page with one param, which gets the item's id: usually a dashboard page about the item,
     * `Page::dashboard('content-stats')->params(['content' => 'integer'])->resolveItem(...)`.
     */
    public static function page(string $page): self
    {
        return new self($page);
    }

    /**
     * How the items open for a user who doesn't have the page or can't view it: `edit` (the
     * default) or `panel`.
     */
    public function otherwise(string $open): self
    {
        if (! in_array($open, self::OTHERWISE, true)) {
            throw new InvalidArgumentException(sprintf('The items of the page "%s" otherwise open with %s: give "%s".', $this->page, json_encode($open), implode('" or "', self::OTHERWISE)));
        }
        $this->otherwise = $open;

        return $this;
    }

    public function getPage(): string
    {
        return $this->page;
    }

    /**
     * @internal
     */
    public function getOtherwise(): string
    {
        return $this->otherwise;
    }

    /**
     * @internal
     */
    public function toDefinition(): string
    {
        return self::PREFIX.$this->page;
    }
}
