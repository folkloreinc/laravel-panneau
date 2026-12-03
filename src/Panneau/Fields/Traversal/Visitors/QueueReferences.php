<?php

namespace Panneau\Fields\Traversal\Visitors;

use Panneau\Contracts\Fields\ReferencesItems;
use Panneau\Contracts\Resources\References;
use Panneau\Fields\Field;
use Panneau\Fields\Traversal\FieldNode;
use Panneau\Fields\Traversal\Visitor;

/**
 * Queues the items that serialized values reference, at every level.
 *
 * @internal
 */
final class QueueReferences extends Visitor
{
    public function __construct(private readonly References $references) {}

    public function absent(Field $field, string $path, ?FieldNode $parent, ?string $locale = null): bool
    {
        return false;
    }

    public function enter(FieldNode $node): bool
    {
        if ($node->field instanceof ReferencesItems) {
            $node->field->queueReferences($node->value, $this->references);
        }

        return true;
    }
}
