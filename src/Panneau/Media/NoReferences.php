<?php

namespace Panneau\Media;

use LogicException;
use Panneau\Contracts\Resources\References;
use Panneau\Fields\Media;
use Panneau\Resources\ItemReference;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;

/**
 * The references of an item serialized without a request: nothing is looked up, so an id stays
 * an id, and a value that needs the scope of a request (a media) is refused.
 *
 * @internal
 */
final class NoReferences implements References
{
    public function __construct(private readonly ResourceRegistry $resources) {}

    public function hasScope(): bool
    {
        return false;
    }

    public function resource(string $resource): ?Resource
    {
        return $this->resources->resolve($resource);
    }

    public function queue(Resource $resource, string $id): void {}

    public function item(Resource $resource, string $id): ?object
    {
        return null;
    }

    public function reference(?Resource $resource, object $item): ?array
    {
        return ItemReference::of($this->resources, $resource, $item);
    }

    public function queueMedia(Media $field, mixed $value): void {}

    public function mediaReferences(Media $field, mixed $value): mixed
    {
        throw self::needsScope($field->name());
    }

    /**
     * The scope of the resources of media and pages is the request's (#245): none is guessed.
     */
    public static function needsScope(string $field): LogicException
    {
        return new LogicException(sprintf(
            'The value of the field "%s" references media or pages: serialize it with the MediaReferences of the request whose scope applies.',
            $field,
        ));
    }
}
