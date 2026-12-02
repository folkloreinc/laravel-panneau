<?php

namespace App\Panneau\Resources;

use Panneau\Fields\Text;
use Panneau\Resources\Resource;

// The TODO of index() says it was converted: without list() (deleted, or never written), it
// stays as it is
class Pages extends Resource
{
    // TODO(panneau-5): the rest of the 1.x index, then delete it: the label of the column title ('Title'), which 5.x takes from the field
    public function index(): ?array
    {
        return [
            'columns' => [
                ['id' => 'title', 'label' => 'Title'],
                ['id' => 'actions', 'actions' => ['show', 'edit', 'delete']],
            ],
        ];
    }

    public function fields(): array
    {
        return [
            Text::make('title'),
        ];
    }
}

?>
