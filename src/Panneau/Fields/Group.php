<?php

namespace Panneau\Fields;

use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\Concerns\WalksFieldSets;
use Panneau\Fields\Traversal\FieldSet;
use Panneau\Forms\Form;
use Panneau\Forms\RuleSet;
use Panneau\Forms\SaveContext;
use Panneau\Forms\ValidationContext;

/**
 * A nested object, with its own fields.
 *
 * A subclass whose `type()` isn't `group` is a compound field (panneau-js decision 0065): a type
 * of a plugin, with `fields`, that clients without the plugin render as a group.
 *
 * A localized group has a group per locale: `{ "fr": { … }, "en": null }`, each serialized,
 * validated and prepared as a group.
 */
class Group extends Field implements NestsFields
{
    use WalksFieldSets;

    /**
     * @var list<Field>
     *
     * @internal
     */
    protected array $fields = [];

    public function type(): string
    {
        return 'group';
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
     * @return list<Field>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    public function fieldSets(): array
    {
        return [new FieldSet($this->fields)];
    }

    protected function typeDefinition(): array
    {
        return ['fields' => array_map(fn (Field $field): array => $field->toDefinition(), $this->fields)];
    }

    protected function valueRules(ValidationContext $context): array
    {
        return ['array'];
    }

    protected function collectNestedRules(RuleSet $rules, string $path, mixed $value, ValidationContext $context): void
    {
        if (is_array($value)) {
            Form::rules($this->fields, $value, $context->nested(), $path.'.', $rules);
        }
    }

    protected function extractValue(mixed $value, ValidationContext $context): mixed
    {
        return is_array($value) ? Form::extract($this->fields, $value, $context->nested()) : $value;
    }

    protected function prepareValue(mixed $value, string $path, SaveContext $context): mixed
    {
        if (is_array($value)) {
            return Form::prepare($this->fields, $value, $context, $path.'.', nested: true);
        }
        $this->prepareAbsentAt($path, $context);

        return $value;
    }

    public function prepareAbsent(string $path, SaveContext $context): void
    {
        $this->prepareAbsentAt($this->localized ? $path.'.*' : $path, $context);
    }

    /**
     * Tells the fields that their values in one group (one locale of a localized group) are gone.
     */
    private function prepareAbsentAt(string $path, SaveContext $context): void
    {
        foreach ($this->fields as $field) {
            $field->prepareAbsent($path.'.'.$field->name(), $context);
        }
    }

    protected function serializeValue(mixed $value): mixed
    {
        if (! is_array($value) && ! is_object($value)) {
            return $value;
        }
        $serialized = [];
        foreach ($this->fields as $field) {
            $serialized[$field->name()] = $field->serialize(data_get($value, $field->name()));
        }

        return $serialized;
    }
}
