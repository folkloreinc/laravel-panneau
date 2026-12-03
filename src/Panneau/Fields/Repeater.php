<?php

namespace Panneau\Fields;

use Illuminate\Validation\Rule as LaravelRule;
use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\Traversal\FieldLevel;
use Panneau\Fields\Traversal\FieldSet;
use Panneau\Forms\Form;
use Panneau\Forms\RuleSet;
use Panneau\Forms\SaveContext;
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
     * whose type isn't one of the repeater's has no fields.
     */
    public function levels(mixed $value): iterable
    {
        if (! is_iterable($value)) {
            return [];
        }
        $levels = [];
        $position = 0;
        foreach ($value as $key => $block) {
            $block = is_array($block) || is_object($block) ? $block : [];
            $index = is_int($key) ? $key : $position;
            $position++;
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
        if (! is_array($value)) {
            return;
        }
        foreach ($value as $index => $block) {
            if (is_array($block)) {
                Form::rules($this->blockFields($block), $block, $context->nested(), $path.'.'.$index.'.', $rules);
            }
        }
    }

    protected function extractValue(mixed $value, ValidationContext $context): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        return array_values(array_map(function (mixed $block) use ($context): mixed {
            if (! is_array($block)) {
                return $block;
            }
            $values = Form::extract($this->blockFields($block), $block, $context->nested());

            return $this->types !== null ? ['type' => $block['type'] ?? null, ...$values] : $values;
        }, $value));
    }

    /**
     * Prepares each block. The blocks replace the previous ones, so every field of the blocks
     * is also told that its values at `{path}.*` may be gone.
     */
    protected function prepareValue(mixed $value, string $path, SaveContext $context): mixed
    {
        if (is_array($value)) {
            foreach ($value as $index => $block) {
                if (is_array($block)) {
                    $value[$index] = Form::prepare($this->blockFields($block), $block, $context, $path.'.'.$index.'.', nested: true);
                }
            }
        }
        $this->prepareAbsentAt($path, $context);

        return $value;
    }

    public function prepareAbsent(string $path, SaveContext $context): void
    {
        $this->prepareAbsentAt($this->localized ? $path.'.*' : $path, $context);
    }

    /**
     * Tells the fields of the blocks that their values in one list (one locale of a localized
     * repeater) may be gone.
     */
    private function prepareAbsentAt(string $path, SaveContext $context): void
    {
        foreach ($this->allFields() as $field) {
            $field->prepareAbsent($path.'.*.'.$field->name(), $context);
        }
    }

    /**
     * The fields of every type of block.
     *
     * @return list<Field>
     */
    private function allFields(): array
    {
        if ($this->types === null) {
            return $this->fields;
        }

        return array_merge(...array_map(fn (BlockType $type): array => $type->getFields(), $this->types));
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
