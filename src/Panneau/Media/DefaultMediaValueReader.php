<?php

namespace Panneau\Media;

use ArrayObject;
use Panneau\Contracts\MediaValueReader;

/**
 * Reads an object as a media item (a model of a library, as a relation gives it), and
 * `{ "id": <item|null>, "transform", "resource" }`, the value of a cast that resolves the media
 * of a stored reference. Leaves ids and stored references (`{ "id": "12", "transform" }`) to the
 * field.
 */
final class DefaultMediaValueReader implements MediaValueReader
{
    public function read(mixed $value): ?MediaValue
    {
        if ($value instanceof ArrayObject) {
            $value = $value->getArrayCopy();
        }
        if (is_object($value)) {
            return new MediaValue($value);
        }
        if (! is_array($value) || ! array_key_exists('id', $value) || ! (is_object($value['id']) || $value['id'] === null)) {
            return null;
        }
        $transform = $value['transform'] ?? null;
        $resource = $value['resource'] ?? null;

        return new MediaValue(
            $value['id'],
            is_array($transform) ? $transform : null,
            is_string($resource) && $resource !== '' ? $resource : null,
        );
    }
}
