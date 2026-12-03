<?php

namespace Panneau\Fields;

use Illuminate\Validation\Rule as LaravelRule;
use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\Concerns\WalksFieldSets;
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
    use WalksFieldSets;

    /**
     * @var list<Field>
     *
     * @internal
     */
    protected array $fields = [];

    /**
     * A subclass says what its blocks hold with `types()`, or by overriding `fieldSets()` and
     * `levels()`.
     *
     * @var list<BlockType>|null
     */
    private ?array $types = null;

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
     * One set per block type, or the fields of every block. The blocks of a value (`levels()`)
     * and the rule of their `type` come from it.
     */
    public function fieldSets(): array
    {
        if ($this->types === null) {
            return [new FieldSet($this->fields, list: true)];
        }

        return array_map(fn (BlockType $type): FieldSet => new FieldSet($type->getFields(), list: true, type: $type->id()), $this->types);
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
        // The types are those of `fieldSets()`: a subclass that builds them there has their rule
        $types = array_values(array_filter(array_map(fn (FieldSet $set): ?string => $set->type, $this->fieldSets()), is_string(...)));
        if ($types !== [] || $this->types !== null) {
            $rules->add($path.'.*.type', ['required', LaravelRule::in($types)]);
        }
    }

    protected function holdsList(): bool
    {
        return true;
    }
}
