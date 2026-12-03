<?php

namespace Panneau\Fields\Traversal;

use Panneau\Fields\Field;

/**
 * One level of the values of a field that holds fields: the value of a group, or one block of a
 * list (`Panneau\Contracts\Fields\NestsFields`). The top of a form is a level too.
 */
final readonly class FieldLevel
{
    /**
     * @param  list<Field>  $fields  The fields of the level.
     * @param  array<array-key, mixed>|object  $values  Their values, read with `data_get()`.
     * @param  int|null  $index  The index of the level in a list. Null: the value is the level.
     * @param  array<string, mixed>  $keeps  Keys that aren't fields and stay in the level: the
     *                                       `type` of a block, an `id`.
     */
    public function __construct(
        public array $fields,
        public array|object $values,
        public ?int $index = null,
        public array $keeps = [],
    ) {}

    /**
     * Whether the level has a value for a field, even `null`.
     */
    public function has(string $name): bool
    {
        if (is_array($this->values)) {
            return array_key_exists($name, $this->values);
        }
        if ($this->values instanceof \ArrayAccess) {
            return $this->values->offsetExists($name);
        }

        return data_get($this->values, $name) !== null;
    }

    public function get(string $name): mixed
    {
        return is_array($this->values) ? ($this->values[$name] ?? null) : data_get($this->values, $name);
    }
}
