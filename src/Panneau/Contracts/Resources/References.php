<?php

namespace Panneau\Contracts\Resources;

use Panneau\Fields\Media;
use Panneau\Resources\Resource;

/**
 * What a field that holds references (`Panneau\Contracts\Fields\ReferencesItems`) needs to find
 * the items its values name: within the scope of their resource for the request, once, and those
 * of a page of items at once.
 */
interface References
{
    /**
     * Whether items are found within the scope of a request. False when an item is serialized
     * without one: nothing is looked up, `item()` finds nothing, and a value that can't do
     * without its item (a media, the page of a link) is refused.
     */
    public function hasScope(): bool;

    /**
     * A resource of the panel, by id or class. Null when there is none.
     */
    public function resource(string $resource): ?Resource;

    /**
     * Queues the id of an item of a resource: it is found with the others of the resource, in
     * one query.
     */
    public function queue(Resource $resource, string $id): void;

    /**
     * An item of a resource, within its scope for the request. Null when it isn't found.
     */
    public function item(Resource $resource, string $id): ?object;

    /**
     * A reference to an item: its id, its title as `label` and its subtitle as `description`.
     *
     * @return array{id: string, label?: string|null, description?: string}|null
     */
    public function reference(?Resource $resource, object $item): ?array;

    /**
     * Queues the media of one value of a `media` field.
     */
    public function queueMedia(Media $field, mixed $value): void;

    /**
     * One value of a `media` field as references: `{ id, resource, label, media, transform }`,
     * or a list of them. A media that isn't in its library anymore keeps its id, library and
     * transform.
     */
    public function mediaReferences(Media $field, mixed $value): mixed;
}
