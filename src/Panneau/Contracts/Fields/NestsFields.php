<?php

namespace Panneau\Contracts\Fields;

use Panneau\Fields\Traversal\FieldLevel;
use Panneau\Fields\Traversal\FieldSet;

/**
 * A field whose value holds the values of other fields: a group, a list of blocks, a compound
 * field of a plugin. It says what it holds, and the traversal of nested fields walks it
 * (decision 0034): the field never walks its fields itself.
 *
 * The sets are what the field's definition says (`fields`, `fields` with `multiple`, `types`):
 * clients walk the definition, so `levels()` may only differ from
 * `Panneau\Fields\Concerns\WalksFieldSets` in how it reads a value, never in the fields it finds.
 */
interface NestsFields
{
    /**
     * Every set of fields the field can hold, whatever its value: the `fields` of a group, the
     * `fields` of each block of a repeater, the fields of each of its `types`.
     *
     * @return list<FieldSet>
     */
    public function fieldSets(): array;

    /**
     * The levels of one value (one locale of a localized field): the value of a group is one
     * level, each block of a list is one, with the fields of its type.
     *
     * @return iterable<FieldLevel>
     */
    public function levels(mixed $value): iterable;
}
