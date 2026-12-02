<?php

namespace TestApp\UpgradeExtensions;

use Panneau\Upgrade\Extension;
use Panneau\Upgrade\FieldConversion;

/**
 * An extension declared by laravel-folklore itself: the upgrade then leaves out what it knew of
 * laravel-folklore 1.1 (#348).
 */
class FolkloreExtension extends Extension
{
    public function name(): string
    {
        return 'laravel-folklore';
    }

    public function fields(): array
    {
        return [
            new FieldConversion('Folklore\\Panneau\\Fields\\PageSlug', 'page-slug', 'PageSlug->localized(false), as laravel-folklore converts it', calls: ['localized' => [false]]),
        ];
    }

    public function namespaces(): array
    {
        return ['Folklore\\Panneau'];
    }
}
