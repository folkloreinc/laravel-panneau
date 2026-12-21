<?php

namespace TestApp\Panneau\Resources;

use TestApp\Panneau\Actions\ImportPosts;

/**
 * The posts, with an import reviewed before it runs (panneau-js decision 0144).
 */
class PostsWithImportResource extends PostsResource
{
    public function actions(): array
    {
        return [...parent::actions(), ImportPosts::class];
    }
}
