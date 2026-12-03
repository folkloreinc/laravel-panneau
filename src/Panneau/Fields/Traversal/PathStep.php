<?php

namespace Panneau\Fields\Traversal;

use Panneau\Fields\Field;

/**
 * One segment of a dot path, as `Traversal::steps()` reads it.
 *
 * @internal
 */
final readonly class PathStep
{
    public const FIELD = 'field';

    public const LOCALE = 'locale';

    public const INDEX = 'index';

    public const PART = 'part';

    /**
     * @param  string  $kind  `field`, `locale`, `index` or `part`.
     * @param  string|int  $key  The name, the locale, the index or `*`, the part.
     * @param  Field|null  $field  For a field step.
     * @param  string|null  $type  For an index step in a list with types, when the block is known.
     */
    public function __construct(
        public string $kind,
        public string|int $key,
        public ?Field $field = null,
        public ?string $type = null,
    ) {}
}
