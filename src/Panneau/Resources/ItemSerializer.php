<?php

namespace Panneau\Resources;

use Panneau\Contracts\Repositories\PreloadsFields;
use Panneau\Fields\Field;
use Panneau\Fields\Traversal\Traversal;
use Panneau\Fields\Traversal\Visitors\ConvertReferences;
use Panneau\Fields\Traversal\Visitors\QueueReferences;
use Panneau\Media\MediaReferences;
use Panneau\Media\NoReferences;
use ReflectionMethod;

/**
 * Turns an item into its protocol form: its values, from `toItem()` (then the `toItem()` of its
 * type, in a resource with types), with `id`, `version`, `abilities` and `type`. Related items
 * become references (`{ "id": "12", "label": "Ada" }`), and the values of `media` fields media
 * references (`{ "id", "label", "media", "transform" }`). The pages and files of `link` fields
 * become references too, with their URL. The items of a media library also get their `media`.
 *
 * Values are references at every level: at the top, in groups and repeaters (with the fields
 * of each block's type), in each locale of a localized one. A related item kept as an id, as
 * repositories often store them in JSON, is found within the scope of its resource, with the
 * ids of the same resource at once: a page of items makes one query per resource.
 *
 * An item asked for some fields has those, with its title and its image. `toItem()` gets their
 * names, and reads only their values by default; a `toItem()` of the resource's own decides what
 * it reads. A type with its own `toItem()` gets every value, unless the resource has its own.
 * `preload()` loads what the values of a page of items read at once.
 *
 * @internal Operations serialize items through it. What a field type adds to an item, it adds
 * through `NestsFields` and `ReferencesItems` (decision 0034).
 */
final class ItemSerializer
{
    /**
     * Whether classes of resources and types have their own `toItem()`, by class.
     *
     * @var array<class-string, bool>
     */
    private array $ownToItem = [];

    public function __construct(private readonly ResourceRegistry $resources) {}

    /**
     * Loads at once what the values of a page of items read, before they are serialized with
     * the same fields and references: the relations of their fields, through a repository that
     * `PreloadsFields`, the media of their `media` fields and of the files of their `link`
     * fields, and the pages of their links, in one query for each library or resource.
     *
     * @param  list<object>  $items
     * @param  list<string>|null  $fields  Only these values. Null: every value.
     */
    public function preload(Resource $resource, array $items, ?array $fields, MediaReferences $references): void
    {
        $names = $this->askedFields($resource, $fields);
        $repository = $this->resources->repository($resource);
        $traversal = Traversal::current();
        // Items by type, in a resource with types: each type has its own fields
        $groups = [];
        foreach ($items as $item) {
            $type = $resource->hasTypes() ? $resource->typeOf($item) : null;
            $groups[$type ?? ''] ??= [$type, []];
            $groups[$type ?? ''][1][] = $item;
        }
        foreach ($groups as [$type, $typeItems]) {
            $typeFields = $this->fieldsToRead($resource, $type, $names, []);
            if ($repository instanceof PreloadsFields) {
                $repository->preloadFields($typeItems, $typeFields);
            }
            $queue = new QueueReferences($references);
            foreach ($typeItems as $item) {
                $values = [];
                foreach ($typeFields as $field) {
                    $values[$field->name()] = $field->resolve($item);
                }
                $traversal->walk($typeFields, $values, $queue);
            }
        }
        $references->loadQueued();
    }

    /**
     * @param  list<string>|null  $fields  Only these values. Null: every value.
     * @param  array<string, bool>  $abilities
     * @param  MediaReferences|null  $references  Finds the media of `media` values and the pages
     *                                            of `link` values, within the scope of their
     *                                            resource for the request it was made with. Needed
     *                                            when the item has such values: the serializer
     *                                            never reads the request the container holds.
     * @param  list<string>  $hidden  Fields the user can't see: their values are left out.
     * @return array<string, mixed>
     */
    public function serialize(Resource $resource, object $item, ?array $fields = null, array $abilities = [], ?MediaReferences $references = null, array $hidden = []): array
    {
        $repository = $this->resources->repository($resource);
        $type = $resource->hasTypes() ? $resource->typeOf($item) : null;
        $names = $this->askedFields($resource, $fields);
        $values = $this->values($resource, $item, $type, $names, $hidden);
        if ($names !== null) {
            $values = array_intersect_key($values, array_flip($names));
        }
        if ($hidden !== []) {
            $values = array_diff_key($values, array_flip($hidden));
        }
        if ($resource->hasTypes()) {
            // Like its id, an item says its type, whatever the fields asked for (panneau-js
            // decision 0077): none when it has none
            unset($values[Resource::ITEM_TYPE]);
            if ($type !== null && ! in_array(Resource::ITEM_TYPE, $hidden, true)) {
                $values[Resource::ITEM_TYPE] = $type;
            }
        }
        // The related items, the media and the pages that the values name, at every level:
        // queued, found at once, then put in place of their ids
        $itemFields = array_values(array_filter(
            $resource->itemFields($item),
            fn (Field $field): bool => array_key_exists($field->name(), $values),
        ));
        $traversal = Traversal::current();
        if ($references !== null) {
            $traversal->walk($itemFields, $values, new QueueReferences($references));
            $references->loadQueued();
        }
        $values = $traversal->map($itemFields, $values, new ConvertReferences($references ?? new NoReferences($this->resources)));
        if ($resource instanceof MediaResource) {
            $values[MediaResource::MEDIA] = $resource->media($item);
        }

        // The page of the item on the site, whatever the fields asked for (panneau-js decision
        // 0131): left out for an item without one
        $siteUrl = $resource->siteUrl($item);

        return [
            'id' => $repository->id($item),
            'version' => $repository->version($item),
            'abilities' => count($abilities) > 0 ? $abilities : (object) [],
            ...($siteUrl !== null ? [Resource::SITE_URL => $siteUrl] : []),
            ...array_diff_key($values, ['id' => true, 'version' => true, 'abilities' => true, Resource::SITE_URL => true]),
        ];
    }

    /**
     * A reference to a related item: its id, its title, and its subtitle (`itemSubtitle`) as
     * `description`, which the card of a selected relation shows.
     *
     * @return array{id: string, label?: string|null, description?: string}|null
     */
    public function reference(?Resource $related, object $item): ?array
    {
        return ItemReference::of($this->resources, $related, $item);
    }

    /**
     * The fields asked for, with the title and the image of the item. Null: every field.
     *
     * @param  list<string>|null  $fields
     * @return list<string>|null
     */
    private function askedFields(Resource $resource, ?array $fields): ?array
    {
        if ($fields === null) {
            return null;
        }

        return array_values(array_unique([
            ...$fields,
            ...array_filter([$resource->itemTitle(), $resource->itemImage()], fn (?string $name): bool => $name !== null),
        ]));
    }

    /**
     * The fields of the items of a type whose values are read: those asked for, or every one,
     * but those the user can't see.
     *
     * @param  list<string>|null  $names
     * @param  list<string>  $hidden
     * @return list<Field>
     */
    private function fieldsToRead(Resource $resource, ?string $type, ?array $names, array $hidden): array
    {
        return array_values(array_filter(
            $resource->typeFields($type),
            fn (Field $field): bool => ($names === null || in_array($field->name(), $names, true))
                && ! in_array($field->name(), $hidden, true),
        ));
    }

    /**
     * The values of an item: those of `toItem()`, then the `toItem()` of its type. The resource's
     * gets the names of the fields to read, or null for every value: when a list asks for every
     * field, and when the type has its own `toItem()` but the resource doesn't, since the type
     * may compute a value from any other (decision 0023).
     *
     * @param  list<string>|null  $names
     * @param  list<string>  $hidden
     * @return array<string, mixed>
     */
    private function values(Resource $resource, object $item, ?string $type, ?array $names, array $hidden): array
    {
        $resourceType = $resource->resourceType($type);
        $everyValue = $names === null || ($resourceType !== null
            && $this->hasOwnToItem($resourceType, ResourceType::class)
            && ! $this->hasOwnToItem($resource, Resource::class));
        $values = $resource->toItem($item, $everyValue ? null : array_map(
            fn (Field $field): string => $field->name(),
            $this->fieldsToRead($resource, $type, $names, $hidden),
        ));

        // The type of the item adds its own values, before what the user can't see is left out
        return $resourceType?->toItem($item, $values) ?? $values;
    }

    /**
     * Whether a resource or a type overrides the `toItem()` of its base class.
     *
     * @param  class-string  $base
     */
    private function hasOwnToItem(object $object, string $base): bool
    {
        return $this->ownToItem[$object::class] ??= (new ReflectionMethod($object, 'toItem'))->getDeclaringClass()->getName() !== $base;
    }
}
