<?php

namespace App\Panneau\Concerns;

use Folklore\Panneau\Fields\PageSlug;

trait HasPageFields
{
    public function pageFields(string $name): array
    {
        return [
            // TODO(panneau-5): This PageSlug ('slug') may be 1.x code: add ->localized(false) if it is, or call localized() as 5.x code wants, to settle it. In 5.x it is the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string
            PageSlug::make('slug'),
            // TODO(panneau-5): This PageSlug ('slug2') may be 1.x code: add ->localized(false) if it is, or call localized() as 5.x code wants, to settle it. In 5.x it is the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string
            PageSlug::make('slug2')->label('Slug'),
            PageSlug::make('path')->localized(),
            // TODO(panneau-5): This PageSlug may be 1.x code: add ->localized(false) if it is, or call localized() as 5.x code wants, to settle it. In 5.x it is the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string
            PageSlug::make($name),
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
    public function pageFields(string $name): array
    {
        return [
            // TODO(panneau-5): This PageSlug ('slug') may be 1.x code: add ->localized(false) if it is, or call localized() as 5.x code wants, to settle it. In 5.x it is the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string
            PageSlug::make('slug'),
            // TODO(panneau-5): This PageSlug ('slug2') may be 1.x code: add ->localized(false) if it is, or call localized() as 5.x code wants, to settle it. In 5.x it is the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string
            PageSlug::make('slug2')->label('Slug'),
            PageSlug::make('path')->localized(),
            // TODO(panneau-5): This PageSlug may be 1.x code: add ->localized(false) if it is, or call localized() as 5.x code wants, to settle it. In 5.x it is the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string
            PageSlug::make($name),
        ];
    }
}
?>
