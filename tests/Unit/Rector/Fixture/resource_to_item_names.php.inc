<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;

trait ReadsStoredValues
{
    public function toItem(object $item): array
    {
        return $item->toArray();
    }
}

class Pages extends Resource
{
    public function fields(): array
    {
        return [];
    }

    public function toItem(object $page): array
    {
        return ['title' => $page->title()];
    }
}

class Posts extends Resource
{
    public function fields(): array
    {
        return [];
    }

    public function toItem(object $item, ?array $names = null): array
    {
        return parent::toItem($item, $names);
    }
}

class Report
{
    public function toItem(object $item): array
    {
        return [];
    }
}

?>
-----
<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;

trait ReadsStoredValues
{
    public function toItem(object $item, ?array $names = null): array
    {
        return $item->toArray();
    }
}

class Pages extends Resource
{
    public function fields(): array
    {
        return [];
    }

    public function toItem(object $page, ?array $names = null): array
    {
        return ['title' => $page->title()];
    }
}

class Posts extends Resource
{
    public function fields(): array
    {
        return [];
    }

    public function toItem(object $item, ?array $names = null): array
    {
        return parent::toItem($item, $names);
    }
}

class Report
{
    public function toItem(object $item): array
    {
        return [];
    }
}

?>
