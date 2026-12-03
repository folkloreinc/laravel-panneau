<?php

namespace Panneau\Fields\Concerns;

use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\Field;
use Panneau\Fields\Traversal\FieldLevel;
use Panneau\Fields\Traversal\FieldSet;

/**
 * `NestsFields::levels()` from `fieldSets()`: the value is the level, or, when the sets are
 * lists, each entry of the value is one, with the fields of the set of its `type`.
 *
 * @phpstan-require-implements NestsFields
 */
trait WalksFieldSets
{
    /**
     * @return iterable<FieldLevel>
     */
    public function levels(mixed $value): iterable
    {
        $sets = $this->fieldSets();
        if (count($sets) === 0) {
            return [];
        }
        if (! $sets[0]->list) {
            return is_array($value) || is_object($value) ? [new FieldLevel($sets[0]->fields, $value)] : [];
        }
        if (! is_iterable($value)) {
            return [];
        }
        $typed = $sets[0]->type !== null;
        $levels = [];
        $position = 0;
        foreach ($value as $key => $block) {
            // Not a block: it has no fields
            if (! is_array($block) && ! is_object($block)) {
                $position++;

                continue;
            }
            $type = $typed ? data_get($block, 'type') : null;
            $levels[] = new FieldLevel(
                self::fieldsOfType($sets, $typed, $type),
                $block,
                is_int($key) ? $key : $position,
                $typed ? ['type' => $type] : [],
            );
            $position++;
        }

        return $levels;
    }

    /**
     * The fields of a block: none when its type isn't one of the sets.
     *
     * @param  list<FieldSet>  $sets
     * @return list<Field>
     */
    private static function fieldsOfType(array $sets, bool $typed, mixed $type): array
    {
        if (! $typed) {
            return $sets[0]->fields;
        }
        foreach ($sets as $set) {
            if ($set->type === $type) {
                return $set->fields;
            }
        }

        return [];
    }
}
