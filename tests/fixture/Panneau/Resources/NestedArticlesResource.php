<?php

namespace TestApp\Panneau\Resources;

use Panneau\Fields\BlockType;
use Panneau\Fields\Group;
use Panneau\Fields\Media;
use Panneau\Fields\Relation;
use Panneau\Fields\Repeater;
use Panneau\Fields\Text;
use Panneau\Resources\Resource;
use TestApp\Models\Article;

/**
 * Articles with relations and media in groups and blocks, at several levels, as repositories
 * store them in JSON: ids (#117).
 */
class NestedArticlesResource extends Resource
{
    public function model(): string
    {
        return Article::class;
    }

    public function fields(): array
    {
        return [
            Text::make('title')->required(),
            // Relations at the top, kept as ids (#342)
            Relation::make('editor')->resource(AuthorsResource::class),
            Relation::make('byline')->resource(AuthorsResource::class)->localized(),
            Relation::make('contributors')->resource(AuthorsResource::class)->localized()->multiple(),
            Group::make('credits')->fields([
                Relation::make('author')->resource(AuthorsResource::class),
                Media::make('portrait')->resource(ImagesResource::class),
            ]),
            Repeater::make('sections')->types([
                BlockType::make('people', 'People', [
                    Relation::make('people')->resource(AuthorsResource::class)->multiple(),
                    Group::make('lead')->localized()->fields([
                        Relation::make('author')->resource(AuthorsResource::class),
                    ]),
                ]),
                BlockType::make('image', 'Image', [
                    Media::make('image')->resource(ImagesResource::class),
                    Repeater::make('credits')->fields([Relation::make('author')->resource(AuthorsResource::class)]),
                ]),
            ]),
        ];
    }
}
