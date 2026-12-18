<?php

namespace Panneau\Media;

/**
 * One media of a value read from an item, as a `MediaValueReader` gives it: the media item (an
 * item of its library, such as a model) or its id, the edits of the image for this use (the
 * protocol's `MediaTransform`) and the id of its library. The field keeps the transform when
 * it keeps transforms, normalized, and finds the library of an item by its class when the value
 * doesn't name it.
 */
final class MediaValue
{
    /**
     * @param  object|string|int|null  $media  The media item, or its id. Null: a media that is
     *                                         gone, which the item gives as null.
     * @param  array<string, mixed>|null  $transform
     * @param  string|null  $resource  The id of the media's library, among the field's.
     */
    public function __construct(
        public readonly object|string|int|null $media,
        public readonly ?array $transform = null,
        public readonly ?string $resource = null,
    ) {}
}
