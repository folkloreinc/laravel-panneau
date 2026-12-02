<?php

namespace Panneau\Upgrade\Legacy;

use Panneau\Upgrade\Extension;

/**
 * The Panneau classes of laravel-folklore 1.1, as the upgrade converted them before extensions
 * (#348). It applies until laravel-folklore declares an extension of its own: then it is left
 * out, and it goes with the release that requires that version.
 *
 * @internal
 *
 * @deprecated laravel-folklore converts its own classes through an extension.
 */
final class LaravelFolklore extends Extension
{
    public const PACKAGE = 'folklore/laravel-folklore';

    private const FIELDS = 'Folklore\\Panneau\\Fields\\';

    public function name(): string
    {
        return 'laravel-folklore';
    }

    public function fields(): array
    {
        return [
            self::FIELDS.'Page' => ['item', 'the Page field of laravel-folklore 2 (a relation to the pages)'],
            self::FIELDS.'Block' => ['resource-item', 'manual: a block type of the Blocks field of laravel-folklore 2'],
            self::FIELDS.'Blocks' => ['items', 'the Blocks field of laravel-folklore 2 (a repeater of block types)'],
            self::FIELDS.'PageSlug' => ['page-slug', 'the PageSlug field of laravel-folklore 2 (a slug with unique() and url())'],
            self::FIELDS.'PageSlugLocalized' => ['page-slug-localized', 'the PageSlug field of laravel-folklore 2, localized by default'],
        ];
    }

    public function fieldCalls(): array
    {
        return [
            self::FIELDS.'PageSlugLocalized' => [self::FIELDS.'PageSlug', []],
        ];
    }

    public function keptMethods(): array
    {
        return [
            self::FIELDS.'Blocks' => ['onlyTypes', 'exceptTypes'],
        ];
    }

    public function namespaces(): array
    {
        return ['Folklore\\Panneau\\'];
    }

    public function blockTypeBases(): array
    {
        return ['Folklore\\Panneau\\Resources\\BlockWithBlocks'];
    }

    public function blockTypeTarget(): string
    {
        return 'a BlockType of the Repeater of the blocks (BlockTypes::register() of laravel-folklore 2)';
    }

    public function resolvers(): array
    {
        return [
            self::FIELDS.'PageSlug::setRoutesResolver' => "'site.pages.routes' of laravel-folklore 2, or url() on the PageSlug field",
        ];
    }

    public function contracts(): array
    {
        return [
            'Panneau\\Contracts\\ResourceItem' => 'Folklore\\Contracts\\Entities\\Entity in Folklore projects, or nothing: 5.x items are any object',
            'Panneau\\Contracts\\Repository' => 'Folklore\\Contracts\\Repositories\\Entities in Folklore projects; a resource reads a Panneau\\Contracts\\ResourceRepository',
        ];
    }

    public function contractsWith(): array
    {
        return [
            'Panneau\\Contracts\\ResourceItem' => [
                'Folklore\\Contracts\\Entities\\Entity' => 'remove it: Entity, which it extends too, declares id()',
            ],
        ];
    }

    public function packages(): array
    {
        return [
            self::PACKAGE => [2, 'folklore/laravel-folklore ^2.0@alpha: its Panneau adapter maps resources to Folklore repositories'],
        ];
    }
}
