<?php

namespace Panneau\Actions;

/**
 * Replaces the built-in `show` link, which opens the item's panel, next to its list, or its page
 * when the resource has one (`open()` returns `show`, from the item's form only): with another
 * `label()` or `placement()`. Shown on the items that can be viewed, only when the resource opens
 * its items in the panel or on their page. For a link to the item on the site, declare a link of
 * its own, `LinkAction::make('site')->url(...)`.
 */
final class ShowAction extends BuiltInLink
{
    public function id(): string
    {
        return 'show';
    }
}
