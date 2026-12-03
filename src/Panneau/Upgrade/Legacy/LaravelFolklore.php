<?php

namespace Panneau\Upgrade\Legacy;

use Panneau\Upgrade\FieldConversion;
use Panneau\Upgrade\V1;

/**
 * The Panneau classes of laravel-folklore 1.1, and what each becomes with laravel-folklore 2:
 * `--check` and the Rector rules convert and report them with those of 1.x. They are the only
 * `Folklore\` names of the upgrade, kept here until laravel-folklore converts its own classes
 * (#348).
 *
 * @internal
 */
final class LaravelFolklore
{
    public const PACKAGE = 'folklore/laravel-folklore';

    /**
     * The group of its fields in `--check`.
     */
    public const GROUP = 'laravel-folklore';

    /**
     * The namespace of its classes: `FieldCallsRector` doesn't treat them as the project's own
     * classes, and `--check` reports their static setters.
     */
    public const NAMESPACE = 'Folklore\\Panneau';

    /**
     * Its 1.x base classes of block types: their subclasses are block types, which become
     * `BlockType`s of a `Repeater` rather than resource types.
     */
    public const BLOCK_TYPE_BASES = ['Folklore\\Panneau\\Resources\\BlockWithBlocks'];

    /**
     * The version of laravel-folklore that works with 5.x: the major, and the constraint.
     */
    public const REQUIRES = [2, '^2.0@alpha'];

    /**
     * Its static setters that configure 1.x classes at boot, and what replaces each.
     *
     * @var array<string, string>
     */
    public const STATIC_SETTERS = [
        self::FIELDS.'PageSlug::setRoutesResolver' => "'site.pages.routes' of laravel-folklore 2, or url() on the PageSlug field",
    ];

    /**
     * What replaces 1.x contracts in Folklore projects.
     *
     * @var array<string, string>
     */
    public const CONTRACTS = [
        'Panneau\\Contracts\\ResourceItem' => 'Folklore\\Contracts\\Entities\\Entity in Folklore projects, or nothing: 5.x items are any object',
        'Panneau\\Contracts\\Repository' => 'Folklore\\Contracts\\Repositories\\Entities in Folklore projects; a resource reads a Panneau\\Contracts\\ResourceRepository',
    ];

    /**
     * What to do with a 1.x contract when the class also extends or implements a Folklore
     * contract, by 1.x contract, then by that contract.
     *
     * @var array<string, array<string, string>>
     */
    public const CONTRACTS_WITH = [
        'Panneau\\Contracts\\ResourceItem' => [
            'Folklore\\Contracts\\Entities\\Entity' => 'remove it: Entity, which it extends too, declares id()',
        ],
    ];

    private const FIELDS = 'Folklore\\Panneau\\Fields\\';

    /**
     * Its slug field, whose `isDisabled()` gets a TODO in `FieldCallsRector`: `readOnly()` also
     * stops the admin from generating the slug (#362).
     */
    public const SLUG = self::FIELDS.'PageSlug';

    /**
     * Its 1.x field classes, and what each becomes. A class that keeps its name gets its calls
     * and its TODO in 1.x code only.
     *
     * @return list<FieldConversion>
     */
    public static function fields(): array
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

    /**
     * The field classes of 1.x and of laravel-folklore 1.1: their component, what they become,
     * and their group.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function withV1Fields(): array
    {
        $fields = [];
        foreach (self::fields() as $field) {
            $fields[$field->class] = [$field->component, $field->target, self::GROUP];
        }

        return [...$fields, ...V1::FIELDS];
    }

    /**
     * The conversion of one of its field classes.
     */
    public static function conversion(string $class): ?FieldConversion
    {
        foreach (self::fields() as $field) {
            if ($field->class === ltrim($class, '\\')) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Its field classes that a 5.x class of another name replaces.
     *
     * @return list<string>
     */
    public static function renamedFields(): array
    {
        return array_values(array_map(
            fn (FieldConversion $field): string => $field->class,
            array_filter(self::fields(), fn (FieldConversion $field): bool => $field->convertTo !== null && $field->convertTo !== $field->class),
        ));
    }

    /**
     * Its field classes that keep their name and get calls in 1.x code: the methods of those
     * calls, by class (`PageSlug` => `['localized']`).
     *
     * @return array<string, list<string>>
     */
    public static function callsOfKeptFields(): array
    {
        $calls = [];
        foreach (self::fields() as $field) {
            if (($field->convertTo === null || $field->convertTo === $field->class) && $field->calls !== []) {
                $calls[$field->class] = array_keys($field->calls);
            }
        }

        return $calls;
    }

    /**
     * Methods of a 5.x class that have the name of a 1.x builder method.
     *
     * @return list<string>
     */
    public static function keptMethods(string $class): array
    {
        foreach (self::fields() as $field) {
            if (($field->convertTo ?? $field->class) === ltrim($class, '\\') && $field->keeps !== []) {
                return $field->keeps;
            }
        }

        return [];
    }

    /**
     * Whether a class is one of laravel-folklore's.
     */
    public static function owns(string $class): bool
    {
        return str_starts_with(ltrim($class, '\\'), self::NAMESPACE.'\\');
    }

    /**
     * What a 1.x block type becomes: a `BlockType` of laravel-folklore 2 when it extends one of
     * its bases, or when the project requires laravel-folklore (#364); otherwise a `BlockType` of
     * the repeater of the blocks, for one that its name tells apart.
     */
    public static function blockTypeTarget(bool $extendsBase, bool $required = false): string
    {
        return $extendsBase || $required
            ? 'a BlockType of the Repeater of the blocks (BlockTypes::register() of laravel-folklore 2)'
            : 'a BlockType of the Repeater of the blocks';
    }

    /**
     * Whether a project requires laravel-folklore: in the `require` or `require-dev` of its
     * `composer.json`, or installed (`vendor/composer/installed.json`, Composer 1 or 2).
     */
    public static function isRequiredBy(string $basePath): bool
    {
        $read = function (string $path): array {
            $json = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

            return is_array($json) ? $json : [];
        };
        $root = $read(rtrim($basePath, '/').'/composer.json');
        foreach (['require', 'require-dev'] as $key) {
            if (is_array($root[$key] ?? null) && isset($root[$key][self::PACKAGE])) {
                return true;
            }
        }
        $installed = $read(rtrim($basePath, '/').'/vendor/composer/installed.json');
        // Composer 2 wraps the packages, Composer 1 doesn't
        $packages = is_array($installed['packages'] ?? null) ? $installed['packages'] : (array_is_list($installed) ? $installed : []);
        foreach ($packages as $package) {
            if (is_array($package) && ($package['name'] ?? null) === self::PACKAGE) {
                return true;
            }
        }

        return false;
    }

    /**
     * What to do with a 1.x contract that a class extends or implements with other classes.
     *
     * @param  list<string>  $others
     */
    public static function contractWith(string $contract, array $others): ?string
    {
        foreach (self::CONTRACTS_WITH[$contract] ?? [] as $class => $target) {
            if (in_array($class, $others, true)) {
                return $target;
            }
        }

        return null;
    }
}
