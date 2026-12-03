<?php

namespace Panneau\Fields\Traversal;

use Panneau\Fields\Field;

/**
 * What one purpose (rules, extraction, serialization…) does at each value of the traversal.
 *
 * @internal
 */
abstract class Visitor
{
    /**
     * Whether the values are those sent to be saved: the value of a localized field is then
     * keyed by the configured locales. Otherwise they are read from an item, and a value that
     * isn't keyed by locale is visited once, without a locale.
     */
    public function writes(): bool
    {
        return false;
    }

    /**
     * The fields of a level to visit.
     *
     * @return list<Field>
     */
    public function fieldsOf(FieldLevel $level, ?FieldNode $parent): array
    {
        return $level->fields;
    }

    /**
     * A field of a level that has no value there, or, with a locale, a configured locale that
     * the value of a localized field doesn't have. True: visit it with a null value.
     */
    public function absent(Field $field, string $path, ?FieldNode $parent, ?string $locale = null): bool
    {
        return true;
    }

    /**
     * Whether a level is rebuilt with its keys that aren't fields, in their order: for values
     * that were already reduced to what is declared. Otherwise a level is rebuilt from its
     * `keeps` and its fields only.
     */
    public function keepsUndeclared(): bool
    {
        return false;
    }

    /**
     * Whether the value of a field stays in the values rebuilt by `Traversal::map()`.
     */
    public function stores(Field $field): bool
    {
        return true;
    }

    /**
     * A localized field, before its locales: `$node->value` is the whole value.
     */
    public function localized(FieldNode $node): void {}

    /**
     * A localized field, after its locales: `$node->value` is rebuilt from them, or the value as
     * it was when it isn't keyed by locale. Returns the value.
     */
    public function leaveLocalized(FieldNode $node): mixed
    {
        return $node->value;
    }

    /**
     * One value, before its levels. False: don't go in.
     */
    public function enter(FieldNode $node): bool
    {
        return true;
    }

    /**
     * One value, after its levels: `$node->value` is rebuilt from them. Returns the value.
     */
    public function leave(FieldNode $node): mixed
    {
        return $node->value;
    }
}
