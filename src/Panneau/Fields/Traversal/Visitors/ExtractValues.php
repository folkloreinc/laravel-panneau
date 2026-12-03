<?php

namespace Panneau\Fields\Traversal\Visitors;

use Closure;
use Panneau\Fields\Field;
use Panneau\Fields\Traversal\FieldLevel;
use Panneau\Fields\Traversal\FieldNode;
use Panneau\Fields\Traversal\Visitor;
use Panneau\Forms\ValidationContext;
use Panneau\Layout\Node;

/**
 * Keeps the declared part of validated values: the fields that apply at each level, the
 * configured locales of a localized field, and what each field keeps of one value.
 *
 * @internal
 */
final class ExtractValues extends Visitor
{
    use AppliesFields;

    /**
     * @param  Closure(Field, mixed, ValidationContext): mixed  $extract  Calls the field's
     *                                                                    `extractValue()`.
     * @param  list<Node>  $layout  The layout of the form, whose nodes can hide fields at the top.
     */
    public function __construct(
        private readonly Closure $extract,
        private readonly ValidationContext $context,
        private readonly array $layout = [],
    ) {}

    public function writes(): bool
    {
        return true;
    }

    public function fieldsOf(FieldLevel $level, ?FieldNode $parent): array
    {
        $context = $parent === null ? $this->context : $this->nestedContext();

        return array_values(array_filter(
            $this->applicable($level, $parent),
            fn (Field $field): bool => ! $level->has($field->name()) || ! $field->omits($level->get($field->name()), $context),
        ));
    }

    public function absent(Field $field, string $path, ?FieldNode $parent, ?string $locale = null): bool
    {
        return false;
    }

    public function leave(FieldNode $node): mixed
    {
        return ($this->extract)($node->field, $node->value, $this->contextOf($node)->withLocale($node->locale));
    }
}
