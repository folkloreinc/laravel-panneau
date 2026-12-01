<?php

namespace Panneau\Operations\Concerns;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Panneau\Forms\FormMode;
use Panneau\Forms\ValidationContext;
use Panneau\Media\MediaReferences;
use Panneau\Resources\MediaResource;
use Panneau\Uploads\Upload;

/**
 * The context to validate values in, with the uploads of the user. The class that uses it has
 * `$resources`, `$definition` and `$uploads`, and uses `ResolvesItems`.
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
    protected function validationContext(Request $request, FormMode $mode, Closure $uploads, bool $partial = false, ?object $item = null, ?MediaReferences $media = null, ?Closure $valueExists = null): ValidationContext
    {
        $media ??= $this->mediaReferences($request);

        return new ValidationContext(
            mode: $mode,
            locales: $this->definition->locales(),
            partial: $partial,
            item: $item,
            relationExists: $this->relationExists($media),
            uploads: $uploads,
            media: fn (?string $library, string $id): ?array => $media->media($library, $id),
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
     * Whether an id exists in a resource, within its scope: found with the ids queued for the
     * same resource, once per request.
     *
     * @return Closure(string, string): bool
     */
    private function relationExists(MediaReferences $media): Closure
    {
        return function (string $resource, string $id) use ($media): bool {
            $related = $this->resources->resolve($resource);

            return $related !== null && $media->item($related, $id) !== null;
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
}
