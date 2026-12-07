<?php

namespace App\Panneau\Resources;

use Panneau\Contracts\ResourceItem;
use Panneau\Support\Resource;

class Pages extends Resource
{
    public static $repository = \App\Contracts\Repositories\Pages::class;

    public static $jsonResource = \App\Http\Resources\PageResource::class;

    public static $jsonCollection = \App\Http\Resources\PagesCollection::class;

    public function makeRepository(): \Panneau\Contracts\Repository
    {
        return app(static::$repository)->setGlobalQuery(['with_drafts' => true]);
    }

    public function makeJsonResource(ResourceItem $item): \JsonSerializable
    {
        $resource = static::$jsonResource;

        return (new $resource($item))->isFull();
    }

    public function fields(): array
    {
        return [];
    }
}

?>
-----
<?php

namespace App\Panneau\Resources;

use Panneau\Resources\Resource;
use App\Http\Resources\PageResource;
use Panneau\Contracts\Repository;
use Panneau\Contracts\ResourceItem;

class Pages extends Resource
{
    public static $repository = \App\Contracts\Repositories\Pages::class;
    // TODO(panneau-5): makeRepository() still uses the 1.x $repository: move it to repository(), then delete the property
    public function repository(): ?string
    {
        return \App\Contracts\Repositories\Pages::class;
    }

    public static $jsonResource = PageResource::class;

    // TODO(panneau-5): this toItem() resolves the 1.x JsonResource, which shaped items for the 1.x admin. 5.x reads the value of each field without it; with a toItem() of its own, lists read every value, relations included, and relations and media are referenced from what it returns, which should be the stored values (ids, not nested JsonResources). Keep it for computed values only, or delete it
    // TODO(panneau-5): makeJsonResource() still uses the 1.x $jsonResource: move it to toItem(), then delete the property
    public function toItem(object $item, ?array $names = null): array
    {
        return PageResource::make($item)->resolve();
    }

    // TODO(panneau-5): a 1.x method that 5.x doesn't call: move what it does to repository(), then delete it
    public function makeRepository(): Repository
    {
        return app(static::$repository)->setGlobalQuery(['with_drafts' => true]);
    }

    // TODO(panneau-5): a 1.x method that 5.x doesn't call: move what it does to toItem(), then delete it
    public function makeJsonResource(ResourceItem $item): \JsonSerializable
    {
        $resource = static::$jsonResource;

        return (new $resource($item))->isFull();
    }

    public function fields(): array
    {
        return [];
    }
}

?>
