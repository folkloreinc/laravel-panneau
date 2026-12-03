<?php

namespace Panneau\Fields\Traversal\Visitors;

use Closure;
use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\Field;
use Panneau\Fields\Traversal\FieldNode;
use Panneau\Fields\Traversal\Traversal;
use Panneau\Fields\Traversal\Visitor;
use Panneau\Forms\SaveContext;

/**
 * Turns validated values into the values the repository receives: each value through the
 * `prepareValue()` of its field, a value that holds fields once they are prepared.
 *
 * A group and a list of blocks are saved whole, so the fields they hold that have no value
 * there are told with `prepareAbsent()`: with their path when the group is known, with `*` for
 * the index of a block and for a locale that isn't known.
 *
 * @internal
 */
final class PrepareValues extends Visitor
{
    /**
     * @param  Closure(Field, mixed, string, SaveContext): mixed  $prepare  Calls the field's
     *                                                                      `prepareValue()`.
     * @param  bool  $nested  The values at the top are those of a group or a block.
     */
    public function __construct(
        private readonly Closure $prepare,
        private readonly SaveContext $context,
        private readonly Traversal $traversal,
        private readonly bool $nested = false,
    ) {}

    public function absent(Field $field, string $path, ?FieldNode $parent, ?string $locale = null): bool
    {
        if ($parent !== null || $this->nested) {
            $this->tellAbsent([$field], substr($path, 0, strlen($path) - strlen($field->name())));
        }

        return false;
    }

    public function keepsUndeclared(): bool
    {
        // The values are validated: a key that isn't a field was put there by a field type
        return true;
    }

    public function stores(Field $field): bool
    {
        // Kept elsewhere: the field saved it with the context
        return $field->isStored();
    }

    public function leave(FieldNode $node): mixed
    {
        $value = ($this->prepare)($node->field, $node->value, $node->path, $this->context);
        $field = $node->field;
        // A list replaces the previous one, and a group without a value has none of its fields
        if ($field instanceof NestsFields && (($field->fieldSets()[0] ?? null)?->list === true || ! is_array($node->value))) {
            // A localized value that isn't an object of locales: those of every locale
            $this->tellAbsentBelow($field, $field->isLocalized() && ! $node->ofLocale ? $node->path.'.*' : $node->path);
        }

        return $value;
    }

    /**
     * Tells the fields that a field holds that their values under a path may be gone.
     */
    private function tellAbsentBelow(Field $field, string $path): void
    {
        if (! $field instanceof NestsFields) {
            return;
        }
        foreach ($field->fieldSets() as $set) {
            $this->tellAbsent($set->fields, $path.($set->list ? '.*.' : '.'));
        }
    }

    /**
     * @param  list<Field>  $fields
     */
    private function tellAbsent(array $fields, string $prefix): void
    {
        $this->traversal->fields($fields, function (Field $field, string $path): void {
            $field->prepareAbsent($path, $this->context);
        }, $prefix);
    }
}
