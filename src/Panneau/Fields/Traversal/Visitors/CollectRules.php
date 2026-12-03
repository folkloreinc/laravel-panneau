<?php

namespace Panneau\Fields\Traversal\Visitors;

use Panneau\Fields\Traversal\FieldLevel;
use Panneau\Fields\Traversal\FieldNode;
use Panneau\Fields\Traversal\Visitor;
use Panneau\Forms\Form;
use Panneau\Forms\RuleSet;
use Panneau\Forms\ValidationContext;
use Panneau\Layout\Node;

/**
 * Adds the Laravel rules of the fields that apply to the values sent, at every level.
 *
 * @internal
 */
final class CollectRules extends Visitor
{
    use AppliesFields;

    /**
     * @param  list<Node>  $layout  The layout of the form, whose nodes can hide fields at the top.
     */
    public function __construct(
        private readonly RuleSet $rules,
        private readonly ValidationContext $context,
        private readonly array $layout = [],
    ) {}

    public function writes(): bool
    {
        return true;
    }

    public function fieldsOf(FieldLevel $level, ?FieldNode $parent): array
    {
        return $this->applicable($level, $parent);
    }

    public function localized(FieldNode $node): void
    {
        $node->field->collectLocalesRules($this->rules, $node->path, $this->contextOf($node));
    }

    public function enter(FieldNode $node): bool
    {
        $siblings = $node->level->values;
        $node->field->collectRules(
            $this->rules,
            $node->path,
            $node->value,
            is_array($siblings) ? $siblings : [],
            $node->prefix,
            $this->contextOf($node)->withLocale($node->locale),
        );

        return true;
    }
}
