<?php

namespace Panneau\Actions;

use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Stringable;

/**
 * What an action will do with the values of its parameters, as rows in a table, before it runs
 * (panneau-js decision 0145): an import says what it read, one row per line, with the lines that
 * will fail or be skipped. `Action::review()` fills it, and nothing runs.
 *
 * ```php
 * $review->columns(['line' => 'Line', 'title' => 'Title']);
 * $review->row(['line' => 2, 'title' => 'The long shore']);
 * $review->failed(['line' => 3, 'title' => ''], 'The title is required.');
 * $review->skipped(['line' => 4, 'title' => 'Harbour'], 'Already there.');
 * ```
 */
final class ActionReview
{
    /**
     * The rows a review sends at most. Those above are counted, in `total` and the summary, but
     * not sent, except the rows that will fail or be skipped, which are sent up to as many again:
     * the person sees what to fix, wherever it is in the file.
     */
    public const ROW_LIMIT = 500;

    /**
     * @var array<string, string>
     */
    private array $columns = [];

    /**
     * @var list<array{values: array<string, string|int|float|bool|null>|stdClass, status?: string, message?: string}>
     */
    private array $rows = [];

    private int $succeeded = 0;

    private int $failed = 0;

    private int $skipped = 0;

    private bool $blocked = false;

    private ?string $message = null;

    /**
     * The columns of the table, in order: their labels by id. Set them before the rows, which
     * keep only the values of these columns.
     *
     * @param  array<string, string>  $columns
     */
    public function columns(array $columns): static
    {
        foreach ($columns as $id => $label) {
            if ((string) $id === '') {
                throw new InvalidArgumentException('The id of a column must not be empty.');
            }
        }
        $this->columns = $columns;

        return $this;
    }

    /**
     * A row that will succeed. Its values are given by column id: a string, a number, a
     * boolean or null; an enum, a date or a stringable object is written as a string.
     *
     * @param  array<string, mixed>  $values
     */
    public function row(array $values): static
    {
        $this->succeeded++;

        return $this->add($values, null, null);
    }

    /**
     * A row that will fail, and why.
     *
     * @param  array<string, mixed>  $values
     */
    public function failed(array $values, string $message): static
    {
        $this->failed++;

        return $this->add($values, 'failed', $message);
    }

    /**
     * A row that will be skipped, such as one already there, and why.
     *
     * @param  array<string, mixed>  $values
     */
    public function skipped(array $values, ?string $message = null): static
    {
        $this->skipped++;

        return $this->add($values, 'skipped', $message);
    }

    /**
     * The action won't run as reviewed, such as an import that a failed row stops: the app
     * disables its button, and shows the message next to it.
     */
    public function blocked(bool $blocked = true): static
    {
        $this->blocked = $blocked;

        return $this;
    }

    /**
     * What the action read, above the table, or why it is blocked.
     */
    public function message(?string $message): static
    {
        $this->message = $message;

        return $this;
    }

    /**
     * The action result that answers the review.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws LogicException When the review has rows but no columns.
     */
    public function toArray(): array
    {
        if ($this->columns === [] && $this->rows !== []) {
            throw new LogicException('A review with rows needs its columns().');
        }
        $total = $this->succeeded + $this->failed + $this->skipped;
        $review = [
            'columns' => array_map(
                fn (string|int $id, string $label): array => ['id' => (string) $id, 'label' => $label],
                array_keys($this->columns),
                array_values($this->columns),
            ),
            'rows' => $this->rows,
        ];
        if ($total > count($this->rows)) {
            $review['total'] = $total;
        }
        if ($this->blocked) {
            $review['blocked'] = true;
        }

        return array_filter([
            'message' => $this->message,
            'summary' => ['succeeded' => $this->succeeded, 'failed' => $this->failed, 'skipped' => $this->skipped],
            'review' => $review,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function add(array $values, ?string $status, ?string $message): static
    {
        // Checked for every row, sent or not: a wrong value shows whatever the size of the file
        $cells = [];
        foreach ($values as $column => $value) {
            $cell = self::cell((string) $column, $value);
            if ($this->columns === [] || array_key_exists($column, $this->columns)) {
                $cells[(string) $column] = $cell;
            }
        }
        $shown = count($this->rows);
        if ($shown >= self::ROW_LIMIT && ($status === null || $shown >= 2 * self::ROW_LIMIT)) {
            return $this;
        }
        // An object, even without cells: `values` is a record in the protocol
        $row = ['values' => $cells === [] ? new stdClass : $cells];
        if ($status !== null) {
            $row['status'] = $status;
        }
        if ($message !== null) {
            $row['message'] = $message;
        }
        $this->rows[] = $row;

        return $this;
    }

    private static function cell(string $column, mixed $value): string|int|float|bool|null
    {
        return match (true) {
            $value === null, is_string($value), is_int($value), is_bool($value) => $value,
            is_float($value) => is_finite($value) ? $value : throw new InvalidArgumentException(sprintf('The value of the column "%s" is not a finite number.', $column)),
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => $value->format(DATE_ATOM),
            $value instanceof Stringable => (string) $value,
            default => throw new InvalidArgumentException(sprintf('The value of the column "%s" must be a string, a number, a boolean or null.', $column)),
        };
    }
}
