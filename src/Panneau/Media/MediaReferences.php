<?php

namespace Panneau\Media;

use Illuminate\Http\Request;
use Panneau\Contracts\Resources\References;
use Panneau\Fields\Media;
use Panneau\Query\ResourceQuery;
use Panneau\Resources\ItemReference;
use Panneau\Resources\MediaResource;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;

/**
 * Finds the media that `media` values reference, through the repository of their library and
 * within its scope for a request, and turns them into the protocol's `MediaReference`. The
 * library of a value is the `resource` it keeps, or the field's library when it allows one only.
 * Media are found once, and the media of a page of items in one query per library. It finds
 * the pages of `link` values the same way, in one query per resource (`item()`, `queue()`).
 *
 * @internal
 */
final class MediaReferences implements References
{
    /**
     * The items found, media or pages, by resource id and item id. Null when an id is not in
     * the resource.
     *
     * @var array<string, array<string, object|null>>
     */
    private array $found = [];

    /**
     * The ids to find at once with `loadQueued()`, by resource id.
     *
     * @var array<string, list<string>>
     */
    private array $queued = [];

    /**
     * The resources of the queued ids, by id.
     *
     * @var array<string, \Panneau\Resources\Resource>
     */
    private array $queuedResources = [];

    public function __construct(
        private readonly ResourceRegistry $resources,
        private readonly Request $request,
    ) {}

    /**
     * The `MediaInfo` of a media of a library (by id or class, or null for the only library),
     * or null when the library has no such media in its scope.
     *
     * @return array<string, mixed>|null
     */
    public function media(?string $library, string $id): ?array
    {
        $resource = $this->resources->library($library);
        $item = $resource !== null ? $this->find($resource, $id) : null;

        return $resource !== null && $item !== null ? $resource->media($item) : null;
    }

    /**
     * A media of a library, within its scope.
     */
    public function find(MediaResource $library, string $id): ?object
    {
        return $this->item($library, $id);
    }

    /**
     * An item of a resource, such as the page of a link, within its scope for the request: found
     * once, with the ids queued for its resource.
     */
    public function item(Resource $resource, string $id): ?object
    {
        $this->queue($resource, $id);
        $this->loadQueued();

        return $this->found[$resource->id()][$id] ?? null;
    }

    /**
     * Queues the id of an item of a resource, which `loadQueued()` finds with the others.
     */
    public function queue(Resource $resource, string $id): void
    {
        $key = $resource->id();
        if (array_key_exists($id, $this->found[$key] ?? [])) {
            return;
        }
        $this->queuedResources[$key] = $resource;
        $this->queued[$key][] = $id;
    }

    /**
     * Queues the media of one value of a `media` field.
     */
    public function queueMedia(Media $field, mixed $value): void
    {
        $libraries = $this->libraries($field);
        foreach (self::entries($field, $value) as $entry) {
            $entry = $field->readMedia($entry);
            $id = is_array($entry) ? Media::idOf($entry) : null;
            $library = is_array($entry) ? self::libraryOf($libraries, $entry) : null;
            if ($id !== null && $library !== null) {
                $this->queue($library, $id);
            }
        }
    }

    /**
     * Finds the queued items: one query for each resource.
     */
    public function loadQueued(): void
    {
        $queued = $this->queued;
        $resources = $this->queuedResources;
        $this->queued = [];
        $this->queuedResources = [];
        foreach ($queued as $key => $ids) {
            $this->load($resources[$key], $ids);
        }
    }

    /**
     * One value of a `media` field as references: `{ id, resource, label, media, transform }`,
     * or a list of them. A media that isn't in its library anymore keeps its id, library and
     * transform.
     */
    public function mediaReferences(Media $field, mixed $value): mixed
    {
        return $this->convert($field, $this->libraries($field), $value);
    }

    public function hasScope(): bool
    {
        return true;
    }

    public function resource(string $resource): ?Resource
    {
        return $this->resources->resolve($resource);
    }

    public function reference(?Resource $resource, object $item): ?array
    {
        return ItemReference::of($this->resources, $resource, $item);
    }

    /**
     * A reference to a media item of a library.
     *
     * @return array{id: string, resource: string, label?: string, media: array<string, mixed>}
     */
    private function mediaReference(MediaResource $library, object $item): array
    {
        $reference = ['id' => $this->resources->repository($library)->id($item), 'resource' => $library->id()];
        $label = $library->mediaLabel($item);
        if ($label !== null) {
            $reference['label'] = $label;
        }
        $reference['media'] = $library->media($item);

        return $reference;
    }

    /**
     * The libraries a field allows, by id.
     *
     * @return array<string, MediaResource>
     */
    private function libraries(Media $field): array
    {
        $libraries = [];
        foreach ($this->resources->mediaLibraries($field->libraries()) as $library) {
            $libraries[$library->id()] = $library;
        }

        return $libraries;
    }

    /**
     * The library of a value: the `resource` it keeps, among the libraries, or the only one.
     *
     * @param  array<string, MediaResource>  $libraries
     * @param  array<array-key, mixed>  $entry
     */
    private static function libraryOf(array $libraries, array $entry): ?MediaResource
    {
        $named = $entry['resource'] ?? null;
        if (is_string($named)) {
            return $libraries[$named] ?? null;
        }

        return count($libraries) === 1 ? reset($libraries) : null;
    }

    /**
     * The library of a media item, such as the model of a relation: the first of the libraries
     * whose items are of its class, or the only one when it doesn't say the class of its items.
     * An object of another class (an object of the app that no `MediaValueReader` read) is in
     * none.
     *
     * @param  array<string, MediaResource>  $libraries
     */
    private static function libraryOfItem(array $libraries, object $item): ?MediaResource
    {
        foreach ($libraries as $library) {
            $class = $library->itemClass();
            if ($class !== null && $item instanceof $class) {
                return $library;
            }
        }
        $only = count($libraries) === 1 ? reset($libraries) : null;

        return $only !== null && $only->itemClass() === null ? $only : null;
    }

    /**
     * @param  array<string, MediaResource>  $libraries
     */
    private function convert(Media $field, array $libraries, mixed $value): mixed
    {
        if (! $field->isMultiple()) {
            return $this->convertEntry($field, $libraries, $value);
        }

        if (! is_array($value)) {
            return [];
        }
        // A media that is gone is left out, as the field leaves it out of the values it reads
        $references = array_map(fn (mixed $entry): mixed => $this->convertEntry($field, $libraries, $entry), $value);

        return array_values(array_filter($references, fn (mixed $reference): bool => $reference !== null));
    }

    /**
     * One media of a value: a media item, `{ "id", "resource", "transform" }` whose `id` is an
     * item or an id, or what the field's `MediaValueReader` reads. The transform is kept when
     * the field keeps transforms.
     *
     * @param  array<string, MediaResource>  $libraries
     */
    private function convertEntry(Media $field, array $libraries, mixed $entry): mixed
    {
        $entry = $field->readMedia($entry);
        if (is_object($entry)) {
            $entry = ['id' => $entry];
        }
        if (! is_array($entry)) {
            return $entry;
        }
        $transform = $field->keepsTransforms() ? MediaTransform::normalize($entry['transform'] ?? null) : null;
        if (is_object($entry['id'] ?? null)) {
            $item = $entry['id'];
            $library = is_string($entry['resource'] ?? null) ? ($libraries[$entry['resource']] ?? null) : null;
            $class = $library?->itemClass();
            if ($class !== null && ! $item instanceof $class) {
                // The library named holds items of another class: chosen by the item's class
                $library = null;
            }
            $library ??= self::libraryOfItem($libraries, $item);
            if ($library === null) {
                // Not a media of the field's libraries: its id only, never the object
                $id = Media::idOf(data_get($item, 'id'));

                return $id !== null ? ['id' => $id] : null;
            }
        } else {
            $id = Media::idOf($entry);
            $library = self::libraryOf($libraries, $entry);
            $item = $id !== null && $library !== null ? $this->find($library, $id) : null;
            if ($library === null || $item === null) {
                // Not in its library anymore: its id, library and transform
                unset($entry['transform']);

                return $transform !== null ? $entry + ['transform' => $transform] : $entry;
            }
        }
        $reference = $this->mediaReference($library, $item);
        if ($transform !== null) {
            $reference['transform'] = $transform;
        }

        return $reference;
    }

    /**
     * @param  list<string>  $ids
     */
    private function load(Resource $resource, array $ids): void
    {
        $key = $resource->id();
        $missing = array_values(array_unique(array_filter(
            $ids,
            fn (string $id): bool => ! array_key_exists($id, $this->found[$key] ?? []),
        )));
        if (count($missing) === 0) {
            return;
        }
        foreach ($missing as $id) {
            $this->found[$key][$id] = null;
        }
        $repository = $this->resources->repository($resource);
        $query = (new ResourceQuery(perPage: count($missing), scope: $resource->repositoryScope($this->request)))->withIds($missing);
        foreach ($repository->query($query)->items() as $item) {
            $id = $repository->id($item);
            if (array_key_exists($id, $this->found[$key])) {
                $this->found[$key][$id] = $item;
            }
        }
    }

    /**
     * The entries of one serialized value: one, or a list.
     *
     * @return list<mixed>
     */
    private static function entries(Media $field, mixed $value): array
    {
        if (! $field->isMultiple()) {
            return [$value];
        }

        return is_array($value) ? array_values($value) : [];
    }
}
