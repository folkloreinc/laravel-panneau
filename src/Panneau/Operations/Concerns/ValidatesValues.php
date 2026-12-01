<?php

namespace Panneau\Operations\Concerns;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Panneau\Forms\FormMode;
use Panneau\Forms\ValidationContext;
use Panneau\Media\MediaReferences;
use Panneau\Resources\MediaResource;
use Panneau\Resources\Resource;
use Panneau\Uploads\Upload;

/**
 * The context to validate values in, with the uploads of the user. The class that uses it has
 * `$resources`, `$definition`, `$uploads` and `$authorizer`, and uses `ResolvesItems`.
 *
 * @internal
 */
trait ValidatesValues
{
    /**
     * @param  Closure(mixed): ?Upload  $uploads  From `uploadResolver()`.
     * @param  MediaReferences|null  $media  From `mediaReferences()`.
     * @param  (Closure(string, string, ?string, ?Closure): bool)|null  $valueExists  For unique
     *                                                                                slugs, from `FieldChecks::lookup()`.
     */
    protected function validationContext(?Authenticatable $user, Request $request, FormMode $mode, Closure $uploads, bool $partial = false, ?object $item = null, ?MediaReferences $media = null, ?Closure $valueExists = null): ValidationContext
    {
        $media ??= $this->mediaReferences($request);

        return new ValidationContext(
            mode: $mode,
            locales: $this->definition->locales(),
            partial: $partial,
            item: $item,
            relationExists: $this->relationExists($user, $media),
            uploads: $uploads,
            media: $this->viewableMedia($user, $media),
            valueExists: $valueExists,
            libraries: fn (array $libraries): array => array_map(
                fn (MediaResource $library): string => $library->id(),
                $this->resources->mediaLibraries($libraries),
            ),
            resourceId: fn (string $resource): ?string => $this->resources->resolve($resource)?->id(),
            queueRelation: $this->queueRelation($media),
        );
    }

    /**
     * Resolves upload references (`{ "upload": "upl_…" }`) to completed uploads of the user,
     * once per upload: validation and saving ask for the same uploads.
     *
     * @return Closure(mixed): ?Upload
     */
    protected function uploadResolver(?Authenticatable $user): Closure
    {
        $resolved = [];

        return function (mixed $value) use ($user, &$resolved): ?Upload {
            $uid = is_array($value) ? ($value['upload'] ?? null) : null;
            if (! is_string($uid)) {
                return null;
            }
            if (! array_key_exists($uid, $resolved)) {
                $resolved[$uid] = $this->uploads->resolve($value, $user);
            }

            return $resolved[$uid];
        };
    }

    /**
     * Whether an id is of an item of a resource, within its scope, that the user may reference:
     * found with the ids queued for the same resource, once per request.
     *
     * @return Closure(string, string, (Closure(): bool)|null=): bool
     */
    private function relationExists(?Authenticatable $user, MediaReferences $media): Closure
    {
        return function (string $resource, string $id, ?Closure $stored = null) use ($user, $media): bool {
            $related = $this->resources->resolve($resource);
            $item = $related !== null ? $media->item($related, $id) : null;

            return $related !== null && $item !== null && $this->mayReference($user, $related, $item, $stored);
        };
    }

    /**
     * Queues an id of a resource, which `relationExists()` finds with the others.
     *
     * @return Closure(string, string): void
     */
    private function queueRelation(MediaReferences $media): Closure
    {
        return function (string $resource, string $id) use ($media): void {
            $related = $this->resources->resolve($resource);
            if ($related !== null) {
                $media->queue($related, $id);
            }
        };
    }

    /**
     * The `MediaInfo` of a media of a library, within its scope, that the user may reference.
     *
     * @return Closure(string|null, string, (Closure(): bool)|null=): (array<string, mixed>|null)
     */
    private function viewableMedia(?Authenticatable $user, MediaReferences $media): Closure
    {
        return function (?string $library, string $id, ?Closure $stored = null) use ($user, $media): ?array {
            $resource = $this->resources->library($library);
            $item = $resource !== null ? $media->find($resource, $id) : null;

            return $resource !== null && $item !== null && $this->mayReference($user, $resource, $item, $stored)
                ? $resource->media($item)
                : null;
        };
    }

    /**
     * Whether a value may reference a related item, found within the scope of its resource: the
     * user may view it (the `view` of its policy, as the show operation checks), or the item
     * being updated already stores it at the value's place.
     *
     * @param  (Closure(): bool)|null  $stored
     */
    private function mayReference(?Authenticatable $user, Resource $related, object $item, ?Closure $stored): bool
    {
        return $this->authorizer->allowsItem($user, $related, 'view', $item)
            || ($stored !== null && $stored());
    }
}
