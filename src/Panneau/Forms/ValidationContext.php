<?php

namespace Panneau\Forms;

use Closure;
use Panneau\Uploads\Upload;

/**
 * What field rules depend on: create or update, the content locales, a partial update, the
 * item being updated.
 */
final readonly class ValidationContext
{
    /**
     * @param  list<string>  $locales  Locales of localized fields.
     * @param  bool  $partial  Only the fields present in the values are validated (`PATCH`).
     * @param  object|null  $item  The item being updated.
     * @param  (Closure(string, string, (Closure(): bool)|null=): bool)|null  $relationExists
     *                                                                                         Whether an id is of an item of a resource, within its scope,
     *                                                                                         that the user may view (its policy's `view`), for relation
     *                                                                                         fields and the pages of link fields. The third argument tells
     *                                                                                         whether the item being updated already stores the id at the
     *                                                                                         value's place: it is asked only when the user may not view the
     *                                                                                         related item, and such a value is accepted.
     * @param  (Closure(mixed): ?Upload)|null  $uploads  Resolves an upload reference
     *                                                   (`{ "upload": "upl_…" }`) for the user,
     *                                                   for file fields.
     * @param  (Closure(string|null, string, (Closure(): bool)|null=): (array<string, mixed>|null))|null  $media
     *                                                                                                            The media of an id in a library (by id or class, or null for the only
     *                                                                                                            library), within its scope, that the user may view, for media fields:
     *                                                                                                            the protocol's `MediaInfo`, or null. The third argument is as for
     *                                                                                                            `$relationExists`.
     * @param  (Closure(string, string, ?string, ?Closure): bool)|null  $valueExists  Whether
     *                                                                                another item of the resource, within its scope, has a value
     *                                                                                of a field at the top of the resource (name, value, locale),
     *                                                                                for `Slug::unique()`. The item being updated doesn't count.
     *                                                                                The closure narrows the query of an `EloquentRepository`.
     *                                                                                Null in nested values and actions: nothing is checked.
     * @param  (Closure(list<string>): list<string>)|null  $libraries  The ids of the libraries
     *                                                                 a media field allows, from
     *                                                                 those it names (by id or
     *                                                                 class): those, in that
     *                                                                 order, or every library
     *                                                                 when it names none.
     * @param  (Closure(string): ?string)|null  $resourceId  The id of a resource named by id
     *                                                       or class, or null when there is
     *                                                       none, for the pages of link fields.
     *                                                       Without it, names are ids.
     * @param  (Closure(string, string): void)|null  $queueRelation  Queues an id of a resource
     *                                                               (by id or class), which
     *                                                               `relationExists` then finds
     *                                                               with the others of the
     *                                                               same resource, at once.
     * @param  string|null  $locale  The locale of the value being validated: that of the nearest
     *                               localized field, the field itself or one that holds it. Null
     *                               outside localized values.
     *
     * @internal Built by Panneau's operations. Tests submit values with
     * `Panneau\Testing\SubmitsFields`.
     */
    public function __construct(
        public FormMode $mode = FormMode::Create,
        public array $locales = [],
        public bool $partial = false,
        public ?object $item = null,
        /** @internal */
        public ?Closure $relationExists = null,
        /** @internal */
        public ?Closure $uploads = null,
        /** @internal */
        public ?Closure $media = null,
        /** @internal */
        public ?Closure $valueExists = null,
        /** @internal */
        public ?Closure $libraries = null,
        /** @internal */
        public ?Closure $resourceId = null,
        /** @internal */
        public ?Closure $queueRelation = null,
        public ?string $locale = null,
    ) {}

    /**
     * The same context, for nested values: groups and repeater blocks are never partial, and
     * their values are never unique within the resource.
     *
     * @internal The traversal of nested fields makes it.
     */
    public function nested(): self
    {
        return new self($this->mode, $this->locales, false, $this->item, $this->relationExists, $this->uploads, $this->media, libraries: $this->libraries, resourceId: $this->resourceId, queueRelation: $this->queueRelation, locale: $this->locale);
    }

    /**
     * The same context, for the value of a locale.
     *
     * @internal
     */
    public function withLocale(?string $locale): self
    {
        if ($locale === $this->locale) {
            return $this;
        }

        return new self($this->mode, $this->locales, $this->partial, $this->item, $this->relationExists, $this->uploads, $this->media, $this->valueExists, $this->libraries, $this->resourceId, $this->queueRelation, $locale);
    }
}
