<?php

namespace Panneau\Forms;

use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Validation\ValidationException;
use Panneau\Fields\Field;
use Panneau\Fields\Traversal\Traversal;
use Panneau\Fields\Traversal\Visitors\CollectRules;
use Panneau\Fields\Traversal\Visitors\ExtractValues;
use Panneau\Fields\Traversal\Visitors\PrepareValues;
use Panneau\Layout\Node;

/**
 * Validates values against fields, and keeps only the declared values.
 *
 * At each level (the form, a group, a repeater block), a field applies when it is editable in
 * this mode (not read-only, create-only or update-only), visible (`visibleWhen`), and, for a
 * partial update, present in the values. A partial update reads the conditions, and the rules
 * that name another field (`after(field: 'start')`), with the item's values of the fields it
 * doesn't send.
 *
 * At the top of a form, a field inside a layout node with `visibleWhen` (a tab, a section) is
 * visible when the conditions of every node that contains it are true, as if the field had them
 * itself; a field placed in several nodes is visible when one of its places is (panneau-js
 * `resolveFields()`, folkloreinc/panneau-js#386). A field that no node places has no conditions
 * of the layout.
 */
final class Form
{
    /**
     * Validates the input and returns the declared values only: hidden, read-only and unknown
     * values are dropped, and those a field omits (an empty password).
     *
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>  $input
     * @param  list<Node>  $layout  The layout of the form, whose nodes can hide fields.
     * @return array<string, mixed>
     *
     * @throws ValidationException
     *
     * @internal Called by operations. Tests submit values with `Panneau\Testing\SubmitsFields`.
     */
    public static function validate(ValidationFactory $factory, array $fields, array $input, ValidationContext $context, array $layout = []): array
    {
        $rules = self::rules($fields, $input, $context, layout: $layout);
        // The values that rules naming another field read: those not sent, from the item
        $data = $context->partial && $context->item !== null
            ? self::storedValues($fields, $input, $context->item, array_merge(...array_map(
                fn (Field $field): array => array_key_exists($field->name(), $input) ? $field->referencedFields() : [],
                $fields,
            )))
            : $input;
        $validated = $factory
            ->make($data, $rules->rules(), $rules->messages(), $rules->attributes())
            ->validate();

        return self::extract($fields, self::inOrderOf($validated, $input), $context, $layout);
    }

    /**
     * Puts the validated values back in the order of the input. Laravel rebuilds them in the
     * order of the rules, which puts a block whose nested rules come first before the others.
     *
     * @param  array<array-key, mixed>  $validated
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private static function inOrderOf(array $validated, array $input): array
    {
        $ordered = [];
        foreach ($input as $key => $value) {
            if (array_key_exists($key, $validated)) {
                $ordered[$key] = is_array($validated[$key]) && is_array($value)
                    ? self::inOrderOf($validated[$key], $value)
                    : $validated[$key];
            }
        }

        return $ordered + $validated;
    }

    /**
     * The Laravel rules of the fields that apply to these values.
     *
     * @internal A field never calls it for the fields it holds: the traversal walks them.
     *
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>  $values
     * @param  list<Node>  $layout  The layout of the form, whose nodes can hide fields.
     */
    public static function rules(array $fields, array $values, ValidationContext $context, string $prefix = '', ?RuleSet $rules = null, array $layout = []): RuleSet
    {
        $rules ??= new RuleSet;
        (new Traversal($context->locales))->walk($fields, $values, new CollectRules($rules, $context, $layout), $prefix);

        return $rules;
    }

    /**
     * The declared values of the fields that apply to these values.
     *
     * @internal A field never calls it for the fields it holds: the traversal walks them.
     *
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>  $values
     * @param  list<Node>  $layout  The layout of the form, whose nodes can hide fields.
     * @return array<string, mixed>
     */
    public static function extract(array $fields, array $values, ValidationContext $context, array $layout = []): array
    {
        return (new Traversal($context->locales))->map($fields, $values, new ExtractValues(Field::extractsValue(), $context, $layout));
    }

    /**
     * Turns validated values into the values the repository receives, with each field's
     * `prepare()`: a file field stores the files it received, for example.
     *
     * At a nested level (a group, a block), which is saved whole, the fields without a value
     * are told with `prepareAbsent()`: their previous value is gone.
     *
     * @internal A field never calls it for the fields it holds: the traversal walks them.
     *
     * @template TKey of array-key
     *
     * @param  list<Field>  $fields
     * @param  array<TKey, mixed>  $values  Validated values, from `validate()`.
     * @return array<TKey, mixed>
     */
    public static function prepare(array $fields, array $values, SaveContext $context, string $prefix = '', bool $nested = false): array
    {
        if ($prefix === '' && ! $nested) {
            $context->readWith($fields);
        }
        // The validated values say which locales they have: none are needed to read them
        $traversal = new Traversal([]);

        return $traversal->map($fields, $values, new PrepareValues(Field::preparesValue(), $context, $traversal, $nested), $prefix);
    }

    /**
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>  $values
     * @param  list<Node>  $layout
     * @return list<Field>
     *
     * @internal
     */
    public static function applicable(array $fields, array $values, ValidationContext $context, array $layout): array
    {
        $placed = self::layoutConditions($layout);
        $visibility = $context->partial && $context->item !== null
            ? self::visibilityValues($fields, $values, $context->item, $placed)
            : $values;

        return array_values(array_filter(
            $fields,
            fn (Field $field): bool => $field->isEditable($context->mode)
                && $field->isVisible($visibility)
                && ($placed[$field->name()] ?? null)?->evaluate($visibility) !== false
                && (! $context->partial || array_key_exists($field->name(), $values)),
        ));
    }

    /**
     * The conditions the layout puts on the fields it places, by name: for each place, the
     * conditions of the nodes that contain it, from the root, all true; for a field in several
     * places, one of them. A field with a place without conditions has none.
     *
     * @param  list<Node>  $layout
     * @return array<string, Condition>
     */
    private static function layoutConditions(array $layout): array
    {
        /** @var array<string, list<Condition>|null> $places Null: a place without conditions. */
        $places = [];
        $visit = function (Node $node, array $conditions) use (&$visit, &$places): void {
            $condition = $node->getVisibleWhen();
            if ($condition !== null) {
                $conditions[] = $condition;
            }
            $children = $node->children();
            if (count($children) > 0) {
                foreach ($children as $child) {
                    $visit($child, $conditions);
                }

                return;
            }
            foreach ($node->fieldNames() as $name) {
                if (array_key_exists($name, $places) && $places[$name] === null) {
                    continue;
                }
                if (count($conditions) === 0) {
                    $places[$name] = null;

                    continue;
                }
                $places[$name] ??= [];
                $places[$name][] = count($conditions) === 1 ? $conditions[0] : Condition::all($conditions);
            }
        };
        foreach ($layout as $node) {
            $visit($node, []);
        }

        $conditions = [];
        foreach ($places as $name => $alternatives) {
            if ($alternatives !== null) {
                $conditions[$name] = count($alternatives) === 1 ? $alternatives[0] : Condition::any($alternatives);
            }
        }

        return $conditions;
    }

    /**
     * What the conditions of a partial update read: the values sent, and the item's values of
     * the fields they name that aren't sent. A field shown when `status` is `published`, sent
     * alone, applies to a published item (panneau-js decision 0043).
     *
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>  $values
     * @param  array<string, Condition>  $placed  The conditions of the layout.
     * @return array<array-key, mixed>
     */
    private static function visibilityValues(array $fields, array $values, object $item, array $placed): array
    {
        $conditions = [...array_map(fn (Field $field): ?Condition => $field->getVisibleWhen(), $fields), ...array_values($placed)];
        $names = [];
        foreach ($conditions as $condition) {
            array_push($names, ...($condition?->fields() ?? []));
        }

        return self::storedValues($fields, $values, $item, $names);
    }

    /**
     * The values sent, with the item's values of the fields named that aren't sent.
     *
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $names
     * @return array<array-key, mixed>
     */
    private static function storedValues(array $fields, array $values, object $item, array $names): array
    {
        $byName = [];
        foreach ($fields as $field) {
            $byName[$field->name()] = $field;
        }
        foreach ($names as $name) {
            if (! array_key_exists($name, $values) && isset($byName[$name])) {
                $values[$name] = $byName[$name]->resolve($item);
            }
        }

        return $values;
    }
}
