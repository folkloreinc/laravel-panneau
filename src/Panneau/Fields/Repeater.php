<?php

namespace Panneau\Fields;

use Illuminate\Validation\Rule as LaravelRule;
use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\Traversal\FieldLevel;
use Panneau\Fields\Traversal\FieldSet;
use Panneau\Forms\RuleSet;
use Panneau\Forms\ValidationContext;

/**
 * A list of blocks: with `fields()`, each block has the same fields; with `types()`, each
 * block has a `type` and the fields of that type.
 *
 * A subclass whose `type()` isn't `repeater` is a compound field (panneau-js decision 0065): a
 * type of a plugin, with `fields` and `multiple`, that clients without the plugin render as a
 * repeater. `Credits` and `Sessions` are two.
 *
 * A localized repeater has a list of blocks per locale: `{ "fr": [ … ], "en": [] }`, each
 * serialized, validated and prepared as a list.
 */
class Repeater extends Field implements NestsFields
{
    /**
     * @var list<Field>
     *
     * @internal
     */
    protected array $fields = [];

    /**
     * @var list<BlockType>|null
     */
    protected ?array $types = null;

    public function type(): string
    {
        return 'repeater';
    }

    /**
     * The fields of each block, when the repeater has no types.
     *
     * @return list<Field>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * @param  list<Field>  $fields
     */
    public function fields(array $fields): static
    {
        $this->fields = $fields;

        return $this;
    }

    /**
     * @param  list<BlockType>  $types
     */
    public function types(array $types): static
    {
        $this->types = $types;

        return $this;
    }

    /**
     * One set per block type, or the fields of every block.
     */
    public function fieldSets(): array
    {
        if ($this->types === null) {
            return [new FieldSet($this->fields, list: true)];
        }

        return array_map(fn (BlockType $type): FieldSet => new FieldSet($type->getFields(), list: true, type: $type->id()), $this->types);
    }

    /**
     * One level per block, with the fields of its type and, with types, its `type`. A block
     * whose type isn't one of the repeater's has no fields. An entry that isn't a block has no
     * level.
     */
    public function levels(mixed $value): iterable
    {
        if (! is_iterable($value)) {
            return [];
        }
        $levels = [];
        $position = 0;
        foreach ($value as $key => $block) {
            $index = is_int($key) ? $key : $position;
            $position++;
            // Not a block: it has no fields, and validation refuses it
            if (! is_array($block) && ! is_object($block)) {
                continue;
            }
            if ($this->types === null) {
                $levels[] = new FieldLevel($this->fields, $block, $index);

                continue;
            }
            $type = data_get($block, 'type');
            $levels[] = new FieldLevel($this->blockFields(['type' => $type]), $block, $index, ['type' => $type]);
        }

        return $levels;
    }

    protected function typeDefinition(): array
    {
        if ($this->types !== null) {
            // Each block type is built once per request (#246). The repeater isn't: it would keep
            // the definition of a block type changed after it, and has little to build
            return ['types' => array_map(fn (BlockType $type): array => $type->toDefinition(), $this->types)];
        }

        $definition = ['fields' => array_map(fn (Field $field): array => $field->toDefinition(), $this->fields)];
        if ($this->type() !== 'repeater') {
            $definition['multiple'] = true;
        }

        return $definition;
    }

    protected function valueRules(ValidationContext $context): array
    {
        return ['array', 'list'];
    }

    protected function collectNestedRules(RuleSet $rules, string $path, mixed $value, ValidationContext $context): void
    {
        $rules->add($path.'.*', ['array']);
        if ($this->types !== null) {
            $rules->add($path.'.*.type', ['required', LaravelRule::in(array_map(fn (BlockType $type): string => $type->id(), $this->types))]);
        }
    }

    /**
     * The fields of a block: the repeater's, or those of the block's type. None for a block
     * whose type isn't one of the repeater's.
     *
     * @param  array<array-key, mixed>  $block
     * @return list<Field>
     */
    public function fieldsOfBlock(array $block): array
    {
        return $this->blockFields($block);
    }

    /**
     * @param  array<array-key, mixed>  $block
     * @return list<Field>
     */
    private function blockFields(array $block): array
    {
        if ($this->types === null) {
            return $this->fields;
        }
        foreach ($this->types as $type) {
            if ($type->id() === ($block['type'] ?? null)) {
                return $type->getFields();
            }
        }

        return [];
    }

    protected function holdsList(): bool
    {
        return true;
    }
}
