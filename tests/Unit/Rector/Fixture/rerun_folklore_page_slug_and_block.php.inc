<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Panneau\Fields\Relation;
use Folklore\Panneau\Fields\PageSlug;

class Pages extends Resource
{
    public function fields(): array
    {
        return [
            PageSlug::make('slug')->localized(false)->label(__('fields.slug')),
            PageSlug::make('handle')->localized(),
            PageSlug::make('path')->localized(),
            // TODO(panneau-5): 'block' is a 1.x Block, which laravel-folklore 2 doesn't have: a relation to the blocks resource (check the id given to resource()), or a block type of its Blocks field
            Relation::make('block')->resource('blocks'),
            // TODO(panneau-5): 'header' is a 1.x Block, which laravel-folklore 2 doesn't have: a relation to the blocks resource (check the id given to resource()), or a block type of its Blocks field
            Relation::make('header')->resource('page-blocks'),
        ];
    }
}
?>
-----
<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Panneau\Fields\Relation;
use Folklore\Panneau\Fields\PageSlug;

class Pages extends Resource
{
    public function fields(): array
    {
        return [
            PageSlug::make('slug')->localized(false)->label(__('fields.slug')),
            PageSlug::make('handle')->localized(),
            PageSlug::make('path')->localized(),
            // TODO(panneau-5): 'block' is a 1.x Block, which laravel-folklore 2 doesn't have: a relation to the blocks resource (check the id given to resource()), or a block type of its Blocks field
            Relation::make('block')->resource('blocks'),
            // TODO(panneau-5): 'header' is a 1.x Block, which laravel-folklore 2 doesn't have: a relation to the blocks resource (check the id given to resource()), or a block type of its Blocks field
            Relation::make('header')->resource('page-blocks'),
        ];
    }
}
?>
