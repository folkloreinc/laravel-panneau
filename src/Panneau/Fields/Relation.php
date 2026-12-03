<?php

namespace Panneau\Fields;

use Closure;
use Illuminate\Support\Collection;
use Panneau\Contracts\Fields\ReferencesItems;
use Panneau\Contracts\Resources\References;
use Panneau\Forms\RuleSet;
use Panneau\Forms\ValidationContext;

/**
 * Items of another resource. A value is an item id, or an object with an `id`; with
 * `multiple()`, a list of them. The repository receives the ids.
 *
 * Items are serialized as references to the related items: `{ "id": "12", "label": "Ada" }`.
 */
class Relation extends Field implements ReferencesItems
{
    /** @internal */
    protected ?string $resource = null;

    /** @internal */
    protected bool $multiple = false;

    public function type(): string
    {
        return 'relation';
    }

    /**
     * The related resource: its class, or its id.
     */
    public function resource(string $resource): static
    {
        $this->resource = $resource;

        return $this;
    }

    /**
     * The related resource, as given to `resource()`.
     */
    public function relatedResource(): ?string
    {
        return $this->resource;
    }

    public function multiple(bool $multiple = true): static
    {
        $this->multiple = $multiple;

        return $this;
    }

    public function isMultiple(): bool
    {
        return $this->multiple;
    }

    protected function typeDefinition(): array
    {
        return array_filter([
            'resource' => $this->resource,
            'multiple' => $this->multiple ?: null,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * An item id, or a list of them: ids are strings.
     */
    public function example(): mixed
    {
        return $this->multiple ? ['1', '2'] : '1';
    }

    protected function valueRules(ValidationContext $context): array
    {
        return $this->multiple ? ['array'] : [$this->idRule($context)];
    }

    /**
     * Queues the ids of the value with its rules, so that the ids of a resource, at every level
     * of the values, are found at once when the rules run.
     */
    protected function collectNestedRules(RuleSet $rules, string $path, mixed $value, ValidationContext $context): void
    {
        $this->queueIds($value, $context);
        if ($this->multiple) {
            $rules->add($path.'.*', ['required', $this->idRule($context)]);
        }
    }

    protected function extractValue(mixed $value, ValidationContext $context): mixed
    {
        if ($value === null) {
            return null;
        }
        if ($this->multiple) {
            return is_array($value) ? array_values(array_map(self::idOf(...), $value)) : [];
        }

        return self::idOf($value);
    }

    /**
     * Turns related items read from an item into a list, or one item; the serializer turns
     * them into references.
     */
    protected function serializeValue(mixed $value): mixed
    {
        if ($value instanceof Collection) {
            return $value->values()->all();
        }

        return $value;
    }

    /**
     * Queues the related items of one value: an id, or a list of them.
     */
    public function queueReferences(mixed $value, References $references): void
    {
        $related = $this->resource !== null ? $references->resource($this->resource) : null;
        if ($related === null) {
            return;
        }
        foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $entry) {
            $id = self::idToFind($entry);
            if ($id !== null) {
                $references->queue($related, $id);
            }
        }
    }

    /**
     * One value as references: related items, and the ids kept as they are, found within the
     * scope of the related resource. An id that isn't found stays a reference with its id only.
     */
    public function withReferences(mixed $value, References $references): mixed
    {
        $related = $this->resource !== null ? $references->resource($this->resource) : null;
        $convert = function (mixed $entry) use ($related, $references): mixed {
            if (is_object($entry)) {
                return $references->reference($related, $entry);
            }
            $id = self::idToFind($entry);
            if ($id === null) {
                return $entry;
            }
            $item = $related !== null ? $references->item($related, $id) : null;

            return $item !== null ? $references->reference($related, $item) : ['id' => $id];
        };
        if ($this->multiple || (is_array($value) && array_is_list($value))) {
            return is_array($value) ? array_values(array_map($convert, $value)) : $value;
        }

        return $convert($value);
    }

    /**
     * The id of a related item to find: an id, or an object with an `id` and no `label` (a
     * reference has one already). Null for a reference, or a value without an id.
     */
    private static function idToFind(mixed $entry): ?string
    {
        if (is_array($entry) && array_key_exists('label', $entry)) {
            return null;
        }

        return self::idOf($entry);
    }

    /**
     * @return Closure(string, mixed, Closure): void
     */
    private function idRule(ValidationContext $context): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($context): void {
            $id = self::idOf($value);
            if ($id === null) {
                $fail(__('The :attribute must be an item id.'));

                return;
            }
            if ($this->resource !== null && $context->relationExists !== null
                && ! ($context->relationExists)($this->resource, $id, fn (): bool => $this->storesReference($context, $attribute, $id))) {
                $fail(__('The selected :attribute is invalid.'));
            }
        };
    }

    /**
     * Queues the ids of one value: one, or a list.
     */
    private function queueIds(mixed $value, ValidationContext $context): void
    {
        if ($this->resource === null || $context->queueRelation === null) {
            return;
        }
        foreach (is_array($value) && array_is_list($value) ? $value : [$value] as $entry) {
            $id = self::idOf($entry);
            if ($id !== null) {
                ($context->queueRelation)($this->resource, $id);
            }
        }
    }

    private static function idOf(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? null;
        }
        if (is_int($value) || is_string($value) && $value !== '') {
            return (string) $value;
        }

        return null;
    }

    protected function holdsList(): bool
    {
        return $this->multiple;
    }
}
