<?php

namespace App\Panneau\Concerns;

use Folklore\Panneau\Fields\PageSlug;

trait HasPageFields
{
    public function pageFields(): array
    {
        return [
            // TODO(panneau-5): 'slug' may be a 1.x PageSlug: add ->localized(false) if it is 1.x code (the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string), or call localized() as 5.x code wants, to settle it
            PageSlug::make('slug'),
            // TODO(panneau-5): 'slug2' may be a 1.x PageSlug: add ->localized(false) if it is 1.x code (the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string), or call localized() as 5.x code wants, to settle it
            PageSlug::make('slug2')->label('Slug'),
            PageSlug::make('path')->localized(),
        ];
    }
}
?>
-----
<?php

namespace App\Panneau\Concerns;

use Folklore\Panneau\Fields\PageSlug;

trait HasPageFields
{
    public function pageFields(): array
    {
        return [
            // TODO(panneau-5): 'slug' may be a 1.x PageSlug: add ->localized(false) if it is 1.x code (the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string), or call localized() as 5.x code wants, to settle it
            PageSlug::make('slug'),
            // TODO(panneau-5): 'slug2' may be a 1.x PageSlug: add ->localized(false) if it is 1.x code (the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string), or call localized() as 5.x code wants, to settle it
            PageSlug::make('slug2')->label('Slug'),
            PageSlug::make('path')->localized(),
        ];
    }
}
?>
