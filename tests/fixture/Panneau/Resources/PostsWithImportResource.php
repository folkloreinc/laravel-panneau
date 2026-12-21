<?php

namespace TestApp\Panneau\Resources;

use TestApp\Panneau\Actions\ImportPosts;
use TestApp\Panneau\Actions\ReviewedPublishPosts;

/**
 * The posts, with an import and a publication reviewed before they run (panneau-js decision 0145).
 */
class PostsWithImportResource extends PostsResource
{
    public function actions(): array
    {
        return [...parent::actions(), ImportPosts::class, ReviewedPublishPosts::class];
    }
}
