<?php

namespace Panneau\Lists\Filters;

/**
 * A filter of a list, sent as `filter[id]`. The repository receives the normalized value,
 * keyed by the filter's id.
 *
 * @phpstan-consistent-constructor
 */
abstract class Filter
{
    /** @internal */
    protected ?string $label = null;

    /** @internal */
    protected bool $hasDefault = false;

    /** @internal */
    protected mixed $default = null;

    /** @internal */
    protected ?bool $primary = null;

    /** @internal */
    protected ?string $column = null;

    /** @internal */
    protected bool $control = true;

    /** @internal */
    public function __construct(protected string $id) {}

    public static function make(string $id): static
    {
        return new static($id);
    }

    /**
     * The protocol type: `text`, `select`, `toggle`, `date`, `date-range`, `relation`, or a
     * plugin's.
     *
     * @internal
     */
    abstract public function type(): string;

    /**
     * Turns the value from the query string (a string, a list of strings, or the bounds of a
     * range) into the value given to the repository. Returns null to ignore an invalid value.
     *
     * @internal
     */
    abstract public function normalize(mixed $value): mixed;

    /** @internal */
    public function id(): string
    {
        return $this->id;
    }

    public function label(string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function default(mixed $value): static
    {
        $this->hasDefault = true;
        $this->default = $value;

        return $this;
    }

    /**
     * Shown first, in the toolbar of the list, while the others are behind "More filters".
     * Without any filter that sets it, the first 3 are shown first; `false` always puts a filter
     * behind "More filters". A filter with a value always shows it, as a chip.
     */
    public function primary(bool $primary = true): static
    {
        $this->primary = $primary;

        return $this;
    }

    /**
     * The column of the list this filter filters, by its id: while the filter has a value, the
     * header of that column says so. Without it, the column with the id of the filter.
     */
    public function column(string $column): static
    {
        $this->column = $column;

        return $this;
    }

    /**
     * A filter without a control in the toolbar of the list: it is set by a link to the list
     * (`filter[id]=…`), such as the uses of an item, and shows only as a chip while it has a value.
     * It is applied and validated as the others.
     */
    public function withoutControl(): static
    {
        $this->control = false;

        return $this;
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    public function toDefinition(): array
    {
        $definition = ['id' => $this->id, 'type' => $this->type()];
        if ($this->label !== null) {
            $definition['label'] = $this->label;
        }
        if ($this->hasDefault) {
            $definition['default'] = $this->default;
        }
        if ($this->primary !== null) {
            $definition['primary'] = $this->primary;
        }
        if ($this->column !== null) {
            $definition['column'] = $this->column;
        }
        if (! $this->control) {
            $definition['control'] = false;
        }

        return array_merge($definition, $this->typeDefinition());
    }

    /**
     * @return array<string, mixed>
     *
     * @internal
     */
    protected function typeDefinition(): array
    {
        return [];
    }
}
