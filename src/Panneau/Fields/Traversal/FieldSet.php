<?php

namespace Panneau\Fields\Traversal;

use Panneau\Fields\Field;

/**
 * A set of fields that a field holds (`Panneau\Contracts\Fields\NestsFields`).
 */
final readonly class FieldSet
{
    /**
     * @param  list<Field>  $fields
     * @param  bool  $list  The value is a list of levels: paths have an index before the fields.
     * @param  string|null  $type  The id of the block type, in a list with types.
     */
    public function __construct(
        public array $fields,
        public bool $list = false,
        public ?string $type = null,
    ) {}
}
