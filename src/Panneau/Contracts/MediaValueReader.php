<?php

namespace Panneau\Contracts;

use Panneau\Media\MediaValue;

/**
 * Reads the media in the values that an item gives for its `media` and `image` fields (from
 * `toItem()`, or a field's `resolveUsing()`): the media item, or its id, with the edits of the
 * image for this use. The default, `Panneau\Media\DefaultMediaValueReader`, reads an object as a
 * media item (a model of a library) and `{ "id": <item|null>, "transform", "resource" }`. Ids and
 * stored references (`{ "id": "12", "transform" }`) are read by the field itself.
 *
 * Bind another implementation, or decorate the default with the container's `extend()`, so
 * that objects of the app that aren't media items, such as an entity that holds a media and its
 * transform, become one.
 */
interface MediaValueReader
{
    /**
     * One media of a value: one value of a field, one locale of a localized one, one entry of a
     * multiple one. Null when the value holds no media this reader reads: the field then reads
     * it as an id or a stored reference. A `MediaValue` without a media is a media that is gone,
     * which the item gives as null.
     *
     * Reading must be idempotent: the field reads a value again once read (to find its media, and
     * to check what an item stores), so a media item it gets back, or the
     * `{ "id": <item>, "transform", "resource" }` it read, must read as the same media. It is
     * called for each entry: an object of the app should hold its media already, rather than
     * query it here (one query per entry).
     */
    public function read(mixed $value): ?MediaValue;
}
