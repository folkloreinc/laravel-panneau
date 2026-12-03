<?php

namespace TestApp\Fields;

use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\Concerns\WalksFieldSets;
use Panneau\Fields\Field;
use Panneau\Fields\Traversal\FieldSet;
use Panneau\Forms\ValidationContext;

/**
 * A container of a plugin: an object of fields, laid out in columns. It extends neither `Group`
 * nor `Repeater`: it says what it holds (`NestsFields`), and the traversal of nested fields does
 * the rest (decision 0034).
 */
class Columns extends Field implements NestsFields
{
    use WalksFieldSets;

    /** @var list<Field> */
    private array $columns = [];

    public function type(): string
    {
        return 'columns';
    }

    /**
     * @param  list<Field>  $fields
     */
    public function fields(array $fields): static
    {
        $this->columns = $fields;

        return $this;
    }

    public function fieldSets(): array
    {
        return [new FieldSet($this->columns)];
    }

    protected function typeDefinition(): array
    {
        return ['fields' => array_map(fn (Field $field): array => $field->toDefinition(), $this->columns)];
    }

    protected function valueRules(ValidationContext $context): array
    {
        return ['array'];
    }
}
