<?php

namespace Panneau\Fields\Traversal;

use Panneau\Fields\Field;

/**
 * One value of a field, as the traversal visits it.
 *
 * @internal
 */
final readonly class FieldNode
{
    /**
     * @param  mixed  $value  One value: one locale of a localized field.
     * @param  string  $path  The dot path of the value: `blocks.fr.2.image`.
     * @param  string|null  $locale  The locale of this value, or of the nearest localized field
     *                               above.
     * @param  FieldLevel  $level  The level the field is in: its siblings.
     * @param  int  $depth  0 at the top.
     * @param  string  $prefix  The path of the level the field is in, with its final dot:
     *                          `blocks.fr.2.` for `blocks.fr.2.image`, empty at the top.
     * @param  bool  $ofLocale  The value is that of one locale of its field.
     */
    public function __construct(
        public Field $field,
        public mixed $value,
        public string $path,
        public ?string $locale,
        public FieldLevel $level,
        public int $depth,
        public string $prefix = '',
        public bool $ofLocale = false,
    ) {}

    public function with(mixed $value): self
    {
        return new self($this->field, $value, $this->path, $this->locale, $this->level, $this->depth, $this->prefix, $this->ofLocale);
    }
}
