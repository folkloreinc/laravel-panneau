<?php

namespace Panneau\Fields;

use Closure;

/**
 * The sessions of a performance or a screening (panneau-js decisions 0053 and 0065): a compound
 * field, `sessions` with `multiple`, whose items have `dates`, a `DateRange` with `time()`, and,
 * with `venues()`, `venue`, a relation to the resource of the venues. The `sessions` plugin of
 * `@panneau/fields` lays them out; without it, clients show a repeater. `append()` adds fields to
 * each session (a price, a link to the tickets), and the `daterange` rule applies to each one.
 *
 * ```php
 * Sessions::make('sessions')->venues(VenuesResource::class)->append([Money::make('price')->currency('CAD')]);
 * ```
 *
 * Sessions are kept as the repeater's value (a JSON column with the `array` cast), or in rows of
 * their own by the project's repository.
 */
class Sessions extends Repeater
{
    public function __construct(string $name)
    {
        parent::__construct($name);
        $this->fields([DateRange::make('dates')->time()]);
    }

    public function type(): string
    {
        return 'sessions';
    }

    /**
     * Adds `venue`, a relation to the resource of the venues (its id or class), after `dates`.
     */
    public function venues(string $resource): static
    {
        $venue = Relation::make('venue')->resource($resource);
        $fields = array_values(array_filter($this->getFields(), fn (Field $field): bool => $field->name() !== 'venue'));
        $index = array_search('dates', array_map(fn (Field $field): string => $field->name(), $fields), true);
        array_splice($fields, $index === false ? 0 : $index + 1, 0, [$venue]);
        $this->fields($fields);

        return $this;
    }

    /**
     * Changes the `dates` field of the sessions: `->dates(fn (DateRange $dates) => $dates->allDay())`.
     *
     * @param  Closure(DateRange): mixed  $configure
     */
    public function dates(Closure $configure): static
    {
        foreach ($this->getFields() as $field) {
            if ($field instanceof DateRange && $field->name() === 'dates') {
                $configure($field);
            }
        }

        return $this;
    }

    /**
     * One session, with the fields that give an example: its dates, its venue.
     */
    public function example(): mixed
    {
        $session = [];
        foreach ($this->getFields() as $field) {
            if ($field->example() !== null) {
                $session[$field->name()] = $field->example();
            }
        }

        return [$session];
    }

    /**
     * Adds fields to each session, after `dates` and `venue`.
     *
     * @param  list<Field>  $fields
     */
    public function append(array $fields): static
    {
        $this->fields([...$this->getFields(), ...$fields]);

        return $this;
    }
}
