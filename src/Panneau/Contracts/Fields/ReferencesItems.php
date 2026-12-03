<?php

namespace Panneau\Contracts\Fields;

use Panneau\Contracts\Resources\References;

/**
 * A field whose values reference items: related items, media, the page of a link. The traversal
 * of nested fields calls it for each value of the field, at every level (decision 0034): both
 * methods get one value, one locale of a localized field, never the object of locales.
 */
interface ReferencesItems
{
    /**
     * Queues the items that one value references, so that those of a page of items are found
     * at once.
     */
    public function queueReferences(mixed $value, References $references): void;

    /**
     * One value, with references in place of ids and items.
     */
    public function withReferences(mixed $value, References $references): mixed;
}
