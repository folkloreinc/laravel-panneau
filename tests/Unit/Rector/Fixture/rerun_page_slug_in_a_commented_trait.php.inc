<?php

namespace App\Panneau\Concerns;

use Folklore\Panneau\Fields\PageSlug;

/**
 * The slug of a page (see Panneau\Resources\Resource): a comment doesn't make this file 5.x code.
 */
trait HasSlug
{
    public function slugField(): PageSlug
    {
        // TODO(panneau-5): This PageSlug ('commented') may be 1.x code: add ->localized(false) if it is, or call localized() as 5.x code wants, to settle it. In 5.x it is the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string
        return PageSlug::make('commented');
    }
}
?>
-----
<?php

namespace App\Panneau\Concerns;

use Folklore\Panneau\Fields\PageSlug;

/**
 * The slug of a page (see Panneau\Resources\Resource): a comment doesn't make this file 5.x code.
 */
trait HasSlug
{
    public function slugField(): PageSlug
    {
        // TODO(panneau-5): This PageSlug ('commented') may be 1.x code: add ->localized(false) if it is, or call localized() as 5.x code wants, to settle it. In 5.x it is the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string
        return PageSlug::make('commented');
    }
}
?>
