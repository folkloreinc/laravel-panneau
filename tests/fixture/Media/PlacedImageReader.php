<?php

namespace TestApp\Media;

use Panneau\Contracts\MediaValueReader;
use Panneau\Media\MediaValue;

/**
 * Reads the app's `PlacedImage`, and leaves the rest to the reader it decorates.
 */
final class PlacedImageReader implements MediaValueReader
{
    public function __construct(private readonly MediaValueReader $reader) {}

    public function read(mixed $value): ?MediaValue
    {
        if ($value instanceof PlacedImage) {
            return new MediaValue($value->asset(), $value->edits());
        }

        return $this->reader->read($value);
    }
}
