<?php

namespace Panneau\Fields\Traversal;

use Closure;
use Illuminate\Container\Container;
use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\Field;

/**
 * The one walk of the values of fields that hold fields (decision 0034): a localized field once
 * per locale, then the levels of a field that nests fields, depth first. Every purpose is a
 * `Visitor` of it.
 *
 * Paths are `field`, then its locale when it is localized, then the index when it is a list,
 * then the child field: `blocks.fr.2.image`. Without a value, a locale or an index is `*`.
 *
 * @internal
 */
final class Traversal
{
    /**
     * @param  list<string>  $locales  The locales of the panel.
     */
    public function __construct(private readonly array $locales) {}

    /**
     * The traversal of the current panel, with its locales.
     */
    public static function current(): self
    {
        $container = Container::getInstance();

        return $container->bound(self::class) ? $container->make(self::class) : new self([]);
    }

    /**
     * Visits each value of each field.
     *
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>|object  $values
     */
    public function walk(array $fields, array|object $values, Visitor $visitor, string $prefix = ''): void
    {
        $this->level(new FieldLevel($fields, $values), $visitor, $prefix, null, null, 0);
    }

    /**
     * The same walk, returning the values rebuilt from what the visitor returns.
     *
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>|object  $values
     * @return array<array-key, mixed>
     */
    public function map(array $fields, array|object $values, Visitor $visitor, string $prefix = ''): array
    {
        $level = new FieldLevel($fields, $values);

        return $this->rebuild($level, $this->level($level, $visitor, $prefix, null, null, 0), $visitor);
    }

    /**
     * A level rebuilt from the values of its fields: with its `keeps`, or, for a visitor that
     * keeps them, with every key that isn't a field, in the order of the level.
     *
     * @param  array<string, mixed>  $mapped
     * @return array<array-key, mixed>
     */
    private function rebuild(FieldLevel $level, array $mapped, Visitor $visitor): array
    {
        if (! $visitor->keepsUndeclared() || ! is_array($level->values)) {
            return $level->keeps + $mapped;
        }
        $values = $level->values;
        foreach ($level->fields as $field) {
            if (array_key_exists($field->name(), $mapped)) {
                $values[$field->name()] = $mapped[$field->name()];
            } else {
                unset($values[$field->name()]);
            }
        }

        return $values;
    }

    /**
     * The value of one field, rebuilt from what the visitor returns.
     */
    public function value(Field $field, mixed $value, Visitor $visitor, string $path = ''): mixed
    {
        $level = new FieldLevel([$field], [$field->name() => $value]);

        $path = $path !== '' ? $path : $field->name();
        $prefix = str_ends_with($path, '.'.$field->name()) ? substr($path, 0, -strlen($field->name())) : '';

        return $this->field($field, $value, $path, $prefix, $level, $visitor, null, 0);
    }

    /**
     * Visits every field of the tree without values, through `fieldSets()`, with `*` paths.
     *
     * @param  list<Field>  $fields
     * @param  Closure(Field, string, list<PathStep>): void  $visit
     * @param  list<PathStep>  $steps  The steps to the fields.
     */
    public function fields(array $fields, Closure $visit, string $prefix = '', array $steps = []): void
    {
        foreach ($fields as $field) {
            $path = $prefix.$field->name();
            $fieldSteps = [...$steps, new PathStep(PathStep::FIELD, $field->name(), $field)];
            $visit($field, $path, $fieldSteps);
            if (! $field instanceof NestsFields) {
                continue;
            }
            if ($field->isLocalized()) {
                $path .= '.*';
                $fieldSteps[] = new PathStep(PathStep::LOCALE, '*');
            }
            foreach ($field->fieldSets() as $set) {
                $this->fields(
                    $set->fields,
                    $visit,
                    $path.($set->list ? '.*.' : '.'),
                    $set->list ? [...$fieldSteps, new PathStep(PathStep::INDEX, '*', type: $set->type)] : $fieldSteps,
                );
            }
        }
    }

    /**
     * The steps from the fields to a path: null when the path names no field. With values, a
     * block gives the fields of its type; without, a field found in any type.
     *
     * @param  list<Field>  $fields
     * @param  array<array-key, mixed>|object|null  $values
     * @return list<PathStep>|null
     */
    public function steps(array $fields, string $path, array|object|null $values = null): ?array
    {
        return $this->stepsOf($fields, explode('.', $path), $values);
    }

    /**
     * @param  list<Field>  $fields
     * @param  list<string>  $segments
     * @param  array<array-key, mixed>|object|null  $values
     * @return list<PathStep>|null
     */
    private function stepsOf(array $fields, array $segments, array|object|null $values): ?array
    {
        $name = array_shift($segments);
        $field = null;
        foreach ($fields as $candidate) {
            if ($candidate->name() === $name) {
                $field = $candidate;
                break;
            }
        }
        if ($field === null) {
            return null;
        }
        $steps = [new PathStep(PathStep::FIELD, $field->name(), $field)];
        $value = $values !== null ? data_get($values, $field->name()) : null;
        $known = $values !== null;

        if ($field->isLocalized() && count($segments) > 0) {
            $localized = $known ? $this->localeValues($field, $value) : null;
            if ($known ? $localized !== null : ($segments[0] === '*' || in_array($segments[0], $this->locales, true))) {
                $locale = array_shift($segments);
                $steps[] = new PathStep(PathStep::LOCALE, $locale);
                $value = $localized[$locale] ?? null;
                $known = $known && $locale !== '*';
            }
        }
        if (count($segments) === 0) {
            return $steps;
        }
        if (! $field instanceof NestsFields) {
            return [...$steps, ...array_map(fn (string $part): PathStep => new PathStep(PathStep::PART, $part), $segments)];
        }

        $sets = $field->fieldSets();
        $children = array_merge(...array_map(fn (FieldSet $set): array => $set->fields, $sets));
        $level = null;
        if (count($sets) > 0 && $sets[0]->list) {
            $index = array_shift($segments);
            if ($index !== '*' && ! ctype_digit($index)) {
                return null;
            }
            if ($known && $index !== '*') {
                foreach ($field->levels($value) as $candidate) {
                    if ($candidate->index === (int) $index) {
                        $level = $candidate;
                        break;
                    }
                }
            }
            $type = $level?->keeps['type'] ?? null;
            $steps[] = new PathStep(PathStep::INDEX, $index === '*' ? '*' : (int) $index, type: is_string($type) ? $type : null);
        } elseif ($known) {
            foreach ($field->levels($value) as $candidate) {
                $level = $candidate;
                break;
            }
        }
        if (count($segments) === 0) {
            return $steps;
        }
        $nested = $this->stepsOf($level !== null ? $level->fields : $children, $segments, $level?->values);

        return $nested !== null ? [...$steps, ...$nested] : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function level(FieldLevel $level, Visitor $visitor, string $prefix, ?FieldNode $parent, ?string $locale, int $depth): array
    {
        $values = [];
        foreach ($visitor->fieldsOf($level, $parent) as $field) {
            $name = $field->name();
            $path = $prefix.$name;
            if (! $level->has($name) && ! $visitor->absent($field, $path, $parent)) {
                continue;
            }
            $value = $this->field($field, $level->get($name), $path, $prefix, $level, $visitor, $locale, $depth);
            if ($visitor->stores($field)) {
                $values[$name] = $value;
            }
        }

        return $values;
    }

    /**
     * One field of a level: each of its locales, or its value.
     */
    private function field(Field $field, mixed $value, string $path, string $prefix, FieldLevel $level, Visitor $visitor, ?string $locale, int $depth): mixed
    {
        if (! $field->isLocalized()) {
            return $this->node(new FieldNode($field, $value, $path, $locale, $level, $depth, $prefix), $visitor);
        }

        if ($visitor->writes()) {
            $whole = new FieldNode($field, $value, $path, $locale, $level, $depth, $prefix);
            $visitor->localized($whole);
            $given = is_array($value) ? $value : [];
            $localized = [];
            foreach ($this->locales as $configured) {
                $localePath = $path.'.'.$configured;
                if (! array_key_exists($configured, $given) && ! $visitor->absent($field, $localePath, $whole, $configured)) {
                    continue;
                }
                $localized[$configured] = $this->node(new FieldNode($field, $given[$configured] ?? null, $localePath, $configured, $level, $depth, $prefix, true), $visitor);
            }

            return $visitor->leaveLocalized($whole->with(is_array($value) ? $localized : $value));
        }

        $values = $this->localeValues($field, $value);
        if ($values === null) {
            return $this->node(new FieldNode($field, $value, $path, $locale, $level, $depth, $prefix), $visitor);
        }
        $whole = new FieldNode($field, $values, $path, $locale, $level, $depth, $prefix);
        $visitor->localized($whole);
        foreach ($values as $key => $localized) {
            $values[$key] = $this->node(new FieldNode($field, $localized, $path.'.'.$key, (string) $key, $level, $depth, $prefix, true), $visitor);
        }

        return $visitor->leaveLocalized($whole->with($values));
    }

    /**
     * The values of a localized field read from an item, by locale. Null: the value isn't keyed
     * by locale, and is read as one value.
     *
     * A `stdClass` or an `ArrayObject` is read as an array. The value is keyed by locale when it
     * is an empty array, or an array that isn't a list and has a configured locale among its
     * keys; with `localized(strict: true)`, every array is. Without configured locales (a field
     * used outside a panel), every array that isn't a list is.
     *
     * @return array<array-key, mixed>|null
     */
    public function localeValues(Field $field, mixed $value): ?array
    {
        if (! $field->isLocalized()) {
            return null;
        }
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        } elseif ($value instanceof \ArrayObject) {
            $value = $value->getArrayCopy();
        }
        if (! is_array($value)) {
            return null;
        }
        if ($value === [] || $field->hasStrictLocales()) {
            return $value;
        }
        if (array_is_list($value)) {
            return null;
        }
        // Outside a panel, no locales are known: an object is one of locales
        if ($this->locales === []) {
            return $value;
        }
        foreach ($this->locales as $locale) {
            if (array_key_exists($locale, $value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * One value: the visitor enters it, its levels are walked, and the visitor leaves it with the
     * value rebuilt from them.
     */
    private function node(FieldNode $node, Visitor $visitor): mixed
    {
        $field = $node->field;
        if (! $visitor->enter($node) || ! $field instanceof NestsFields) {
            return $visitor->leave($node);
        }

        $rebuilt = [];
        $list = null;
        foreach ($field->levels($node->value) as $level) {
            $list = $level->index !== null;
            $prefix = $list ? $node->path.'.'.$level->index.'.' : $node->path.'.';
            $values = $this->rebuild($level, $this->level($level, $visitor, $prefix, $node, $node->locale, $node->depth + 1), $visitor);
            if (! $list) {
                $rebuilt = $values;
                break;
            }
            $rebuilt[] = $values;
        }
        // No level: the value isn't one of the field, unless it is a list without blocks
        if ($list === null && ! (is_iterable($node->value) && ($field->fieldSets()[0] ?? null)?->list === true)) {
            return $visitor->leave($node);
        }

        return $visitor->leave($node->with($rebuilt));
    }
}
