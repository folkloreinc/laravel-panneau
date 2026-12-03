<?php

namespace Panneau\Fields;

use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\Concerns\WalksFieldSets;
use Panneau\Fields\Traversal\FieldSet;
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
}
