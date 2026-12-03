<?php

namespace Panneau\Fields\Traversal\Visitors;

use Closure;
use Panneau\Fields\Field;
use Panneau\Fields\Traversal\FieldNode;
use Panneau\Fields\Traversal\Visitor;

/**
 * Turns values read from an item into their JSON form: each value through the
 * `serializeValue()` of its field, a value that holds fields once they are serialized.
 *
 * @internal
 */
final class SerializeValues extends Visitor
{
    /**
     * @param  Closure(Field, mixed): mixed  $serialize  Calls the field's `serializeValue()`.
     */
    public function __construct(private readonly Closure $serialize) {}

    public function leave(FieldNode $node): mixed
    {
        return ($this->serialize)($node->field, $node->value);
    }
}
