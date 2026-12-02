<?php

namespace App\Panneau\Resources;

use Panneau\Fields\Text;
use Panneau\Lists\ResourceList;
use Panneau\Resources\Resource;

// list() is written: the index() left beside it, without its TODO, stays as it is
class Pages extends Resource
{
    public function index(): ?array
    {
        return [
            'columns' => [
                'title',
                ['id' => 'actions', 'actions' => ['show', 'edit', 'delete']],
            ],
        ];
    }

    public function list(ResourceList $list): ResourceList
    {
        return $list->columns(['title']);
    }

    public function fields(): array
    {
        return [
            Text::make('title'),
        ];
    }
}

?>
