<?php

namespace Panneau\Fields;

use Closure;
use Illuminate\Support\Collection;
use Panneau\Forms\RuleSet;
use Panneau\Forms\ValidationContext;

/**
 * Items of another resource. A value is an item id, or an object with an `id`; with
 * `multiple()`, a list of them. The repository receives the ids.
 *
 * Items are serialized as references to the related items: `{ "id": "12", "label": "Ada" }`.
 */
class Relation extends Field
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
     * Queues the ids of the value before its rules, so that the ids of a resource, at every
     * level of the values, are found at once when the rules run.
     */
    public function collectRules(RuleSet $rules, string $path, mixed $value, array $siblings, string $prefix, ValidationContext $context): void
    {
        $this->queueIds($value, $context);
        parent::collectRules($rules, $path, $value, $siblings, $prefix, $context);
    }

    protected function collectNestedRules(RuleSet $rules, string $path, mixed $value, ValidationContext $context): void
    {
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
     * Queues the ids of a value: one, a list, or those of every locale.
     */
    private function queueIds(mixed $value, ValidationContext $context): void
    {
        if ($this->resource === null || $context->queueRelation === null) {
            return;
        }
        $values = $this->localized && is_array($value) && ! array_is_list($value) && ! array_key_exists('id', $value)
            ? array_values($value)
            : [$value];
        foreach ($values as $localized) {
            foreach (is_array($localized) && array_is_list($localized) ? $localized : [$localized] as $entry) {
                $id = self::idOf($entry);
                if ($id !== null) {
                    ($context->queueRelation)($this->resource, $id);
                }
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
