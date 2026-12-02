<?php

namespace Panneau\Upgrade\Legacy;

use Panneau\Upgrade\Extension;
use Panneau\Upgrade\FieldConversion;

/**
 * The Panneau classes of laravel-folklore 1.1, as the upgrade converted them before extensions
 * (#348). It applies until an installed laravel-folklore declares an extension that loads: then
 * it is left out, and it goes with the release that requires that version.
 *
 * @internal
 *
 * @deprecated laravel-folklore converts its own classes through an extension.
 */
final class LaravelFolklore extends Extension
{
    public const PACKAGE = 'folklore/laravel-folklore';

    private const FIELDS = 'Folklore\\Panneau\\Fields\\';

    /**
     * @param  bool  $required  whether the project requires laravel-folklore
     */
    public function __construct(public readonly bool $required = false) {}

    public function name(): string
    {
        return 'laravel-folklore';
    }

    public function fields(): array
    {
        return [
            new FieldConversion(self::FIELDS.'Page', 'item', 'the Page field of laravel-folklore 2 (a relation to the pages)'),
            // laravel-folklore 2 has no Block (#364)
            new FieldConversion(self::FIELDS.'Block', 'resource-item', "Relation->resource('blocks'), with a TODO: laravel-folklore 2 has no Block", convertTo: 'Panneau\\Fields\\Relation', calls: ['resource' => ['blocks']], todo: "a 1.x Block, which laravel-folklore 2 doesn't have: a relation to the blocks resource (check the id given to resource()), or a block type of its Blocks field"),
            new FieldConversion(self::FIELDS.'Blocks', 'items', 'the Blocks field of laravel-folklore 2 (a repeater of block types)', keeps: ['onlyTypes', 'exceptTypes']),
            // Localized in laravel-folklore 2, not in 1.1: localized(false), in 1.x code only (#364)
            new FieldConversion(self::FIELDS.'PageSlug', 'page-slug', 'the PageSlug field of laravel-folklore 2 (a slug with unique() and url()), localized there: ->localized(false) keeps a column that holds a string', calls: ['localized' => [false]]),
            // localized() is the default in laravel-folklore 2: said, so that the result isn't
            // taken for a 1.1 PageSlug on a later run
            new FieldConversion(self::FIELDS.'PageSlugLocalized', 'page-slug-localized', 'the PageSlug field of laravel-folklore 2, ->localized()', convertTo: self::FIELDS.'PageSlug', calls: ['localized' => []]),
        ];
    }

    public function namespaces(): array
    {
        return ['Folklore\\Panneau'];
    }

    public function blockTypeBases(): array
    {
        return ['Folklore\\Panneau\\Resources\\BlockWithBlocks'];
    }

    public function blockTypeTarget(): string
    {
        return 'a BlockType of the Repeater of the blocks (BlockTypes::register() of laravel-folklore 2)';
    }

    /**
     * What a block type that only its name tells apart (`TextBlock extends ResourceType`)
     * becomes, in a project that requires laravel-folklore: a block type of laravel-folklore 2
     * too, rather than the default. Null in other projects.
     */
    public function namedBlockTypeTarget(): ?string
    {
        return $this->required ? $this->blockTypeTarget() : null;
    }

    public function staticSetters(): array
    {
        return [
            self::FIELDS.'PageSlug::setRoutesResolver' => "'site.pages.routes' of laravel-folklore 2, or url() on the PageSlug field",
        ];
    }

    public function requires(): array
    {
        return [self::PACKAGE => '^2.0@alpha'];
    }

    /**
     * What replaces 1.x contracts in Folklore projects. Not part of the extensions: what
     * laravel-folklore says of contracts belongs to its own upgrade.
     *
     * @return array<string, string>
     */
    public function contracts(): array
    {
        return [
            'Panneau\\Contracts\\ResourceItem' => 'Folklore\\Contracts\\Entities\\Entity in Folklore projects, or nothing: 5.x items are any object',
            'Panneau\\Contracts\\Repository' => 'Folklore\\Contracts\\Repositories\\Entities in Folklore projects; a resource reads a Panneau\\Contracts\\ResourceRepository',
        ];
    }

    /**
     * What to do with a 1.x contract when the class also extends or implements a Folklore
     * contract, by 1.x contract, then by that contract.
     *
     * @return array<string, array<string, string>>
     */
    public function contractsWith(): array
    {
        return [
            'Panneau\\Contracts\\ResourceItem' => [
                'Folklore\\Contracts\\Entities\\Entity' => 'remove it: Entity, which it extends too, declares id()',
            ],
        ];
    }
}
