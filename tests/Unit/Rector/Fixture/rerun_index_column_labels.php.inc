<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Panneau\Lists\ResourceList;
use Panneau\Fields\Boolean;
use Panneau\Fields\Text;

class Logs extends Resource
{
    public function repository(): ?string
    {
        return \App\Repositories\Logs::class;
    }

    // TODO(panneau-5): the rest of the 1.x index, then delete it: the label of the column message ('Message'), which 5.x takes from the field, the component of the column level (level-badge): a JS plugin
    public function index(): ?array
    {
        return [
            'columns' => [
                ['id' => 'message', 'label' => 'Message', 'component' => 'text'],
                ['id' => 'level', 'component' => 'level-badge'],
                ['id' => 'read', 'component' => 'toggle'],
            ],
            'withoutActionsColumn' => true,
        ];
    }
    public function list(ResourceList $list): ResourceList
    {
        return $list->columns(['message', 'level', 'read']);
    }
    public function itemActions(): array
    {
        return [];
    }

    public function fields(): array
    {
        return [
            Text::make('message'),
            Text::make('level'),
            Boolean::make('read'),
        ];
    }
}
?>
-----
<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use Panneau\Lists\ResourceList;
use Panneau\Fields\Boolean;
use Panneau\Fields\Text;

class Logs extends Resource
{
    public function repository(): ?string
    {
        return \App\Repositories\Logs::class;
    }

    // TODO(panneau-5): the rest of the 1.x index, then delete it: the label of the column message ('Message'), which 5.x takes from the field, the component of the column level (level-badge): a JS plugin
    public function index(): ?array
    {
        return [
            'columns' => [
                ['id' => 'message', 'label' => 'Message', 'component' => 'text'],
                ['id' => 'level', 'component' => 'level-badge'],
                ['id' => 'read', 'component' => 'toggle'],
            ],
            'withoutActionsColumn' => true,
        ];
    }
    public function list(ResourceList $list): ResourceList
    {
        return $list->columns(['message', 'level', 'read']);
    }
    public function itemActions(): array
    {
        return [];
    }

    public function fields(): array
    {
        return [
            Text::make('message'),
            Text::make('level'),
            Boolean::make('read'),
        ];
    }
}
?>
