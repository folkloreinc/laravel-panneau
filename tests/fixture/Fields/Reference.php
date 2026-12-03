<?php

namespace TestApp\Fields;

use Panneau\Contracts\Fields\ReferencesItems;
use Panneau\Contracts\Resources\References;
use Panneau\Fields\Field;
use Panneau\Forms\ValidationContext;

/**
 * A field of a plugin that keeps the id of an item of a resource under `item`, next to a note:
 * `{ "item": "3", "note": "…" }`. It extends neither `Relation` nor `Media`: it says that its
 * values reference items (`ReferencesItems`), and gets them at every level (decision 0034).
 */
class Reference extends Field implements ReferencesItems
{
    private ?string $resource = null;

    public function type(): string
    {
        return 'reference';
    }

    public function resource(string $resource): static
    {
        $this->resource = $resource;

        return $this;
    }

    public function example(): mixed
    {
        return ['item' => '1', 'note' => 'A note'];
    }

    protected function valueRules(ValidationContext $context): array
    {
        return ['array'];
    }

    /**
     * Only the id and the note are kept: a reference sent back is its id again.
     */
    protected function extractValue(mixed $value, ValidationContext $context): mixed
    {
        if (! is_array($value)) {
            return null;
        }

        return array_filter(['item' => self::idOf($value), 'note' => $value['note'] ?? null], fn (mixed $part): bool => $part !== null);
    }

    public function queueReferences(mixed $value, References $references): void
    {
        $related = $this->resource !== null ? $references->resource($this->resource) : null;
        $id = self::idOf($value);
        if ($related !== null && $id !== null) {
            $references->queue($related, $id);
        }
    }

    public function withReferences(mixed $value, References $references): mixed
    {
        $related = $this->resource !== null ? $references->resource($this->resource) : null;
        $id = self::idOf($value);
        if ($related === null || $id === null || ! is_array($value)) {
            return $value;
        }
        $item = $references->item($related, $id);

        return [...$value, 'item' => $item !== null ? $references->reference($related, $item) : ['id' => $id]];
    }

    private static function idOf(mixed $value): ?string
    {
        $item = is_array($value) ? ($value['item'] ?? null) : null;
        if (is_array($item)) {
            $item = $item['id'] ?? null;
        }

        return is_string($item) || is_int($item) ? (string) $item : null;
    }
}
