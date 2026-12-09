<?php

namespace Panneau\Lists\Filters;

/**
 * The items that use media of a library: a `relation` filter on a media library, for a resource
 * whose model uses `HasMedias` of laravel-mediatheque. `EloquentRepository` applies it by the
 * model's `medias()` relation, on `medias_pivot`, whatever the handle the media is attached under.
 * Its value is the public ids of the media, as the library gives them.
 *
 * ```php
 * MediaFilter::make()->resource(MediasResource::class)->withoutControl(),
 * ```
 */
final class MediaFilter extends RelationFilter
{
    public static function make(string $id = 'medias'): static
    {
        return new self($id);
    }
}
