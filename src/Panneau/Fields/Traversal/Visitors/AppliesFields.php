<?php

namespace Panneau\Fields\Traversal\Visitors;

use Panneau\Fields\Field;
use Panneau\Fields\Traversal\FieldLevel;
use Panneau\Fields\Traversal\FieldNode;
use Panneau\Forms\Form;
use Panneau\Forms\ValidationContext;

/**
 * The fields of a level that apply to the values sent, for the visitors of validated values:
 * the context of the form at the top, and its nested one below.
 *
 * @internal
 */
trait AppliesFields
{
    private ?ValidationContext $nested = null;

    private function contextOf(?FieldNode $node): ValidationContext
    {
        return $node === null || $node->depth === 0 ? $this->context : $this->nestedContext();
    }

    private function nestedContext(): ValidationContext
    {
        return $this->nested ??= $this->context->nested();
    }

    /**
     * @return list<Field>
     */
    private function applicable(FieldLevel $level, ?FieldNode $parent): array
    {
        return Form::applicable(
            $level->fields,
            is_array($level->values) ? $level->values : [],
            $parent === null ? $this->context : $this->nestedContext(),
            $parent === null ? $this->layout : [],
        );
    }
}
