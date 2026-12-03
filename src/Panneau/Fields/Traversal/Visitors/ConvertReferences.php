<?php

namespace Panneau\Fields\Traversal\Visitors;

use Panneau\Contracts\Fields\ReferencesItems;
use Panneau\Contracts\Resources\References;
use Panneau\Fields\Field;
use Panneau\Fields\Traversal\FieldNode;
use Panneau\Fields\Traversal\Visitor;

/**
 * Turns the ids and items in serialized values into references, at every level.
 *
 * @internal
 */
final class ConvertReferences extends Visitor
{
    public function __construct(private readonly References $references) {}

    public function absent(Field $field, string $path, ?FieldNode $parent, ?string $locale = null): bool
    {
        return false;
    }

    public function keepsUndeclared(): bool
    {
        // The values are serialized: what a `toItem()` adds to them stays
        return true;
    }

    public function leave(FieldNode $node): mixed
    {
        return $node->field instanceof ReferencesItems
            ? $node->field->withReferences($node->value, $this->references)
            : $node->value;
    }
}
