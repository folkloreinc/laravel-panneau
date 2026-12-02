<?php

namespace Panneau\Upgrade;

/**
 * What another package adds to the upgrade from 1.x: its own 1.x classes, and what each becomes
 * with its 5.x-compatible release. `panneau:install --upgrade --check` and the Rector rules read
 * it, so that the package that owns the classes converts and reports them, rather than this one.
 *
 * A package declares its extensions in its `composer.json`, which Composer copies to the
 * project's `vendor/composer/installed.json`; a project can declare its own in its
 * `composer.json` too:
 *
 * ```json
 * "extra": { "panneau": { "upgrade": ["Acme\\Panneau\\Upgrade\\UpgradeExtension"] } }
 * ```
 *
 * They are found from the project's files, not from the container: the Rector rules run outside
 * the app. An extension is built with `new`, without arguments, and must load with the
 * project's autoloader. Every method has a default, so that methods added in later releases
 * don't break extensions.
 */
abstract class Extension
{
    /**
     * The package, as `--check` names it: the group of its fields (`acme/laravel-widgets`).
     */
    abstract public function name(): string;

    /**
     * The package's 1.x field classes: the component each sends to the JS, and what it becomes.
     * A target that starts with `manual: ` is left to do by hand. `--check` lists the project's
     * fields that extend them and the uses of each, and the Rector rules convert the fields of
     * the project that extend them.
     *
     * @return array<string, array{string, string}>
     */
    public function fields(): array
    {
        return [];
    }

    /**
     * How `FieldCallsRector` converts the chains that make the package's 1.x fields: by 1.x
     * class, the 5.x class, the calls it adds (`localized`, `multiple`, `accept:video/*`,
     * `hashed:false`), and what is left to do, as a TODO that follows the field's name
     * (`'a block: …'`). A class it doesn't list keeps its name.
     *
     * @return array<string, array{0: string, 1: list<string>, 2?: string}>
     */
    public function fieldCalls(): array
    {
        return [];
    }

    /**
     * Methods of the package's 5.x field classes that have the name of a 1.x builder method,
     * which `FieldCallsRector` would otherwise remove, by 5.x class.
     *
     * @return array<string, list<string>>
     */
    public function keptMethods(): array
    {
        return [];
    }

    /**
     * The namespaces of the package's classes (`Acme\\Panneau\\`): `FieldCallsRector` doesn't
     * treat them as the project's own classes, and `--check` reports their static setters.
     *
     * @return list<string>
     */
    public function namespaces(): array
    {
        return [];
    }

    /**
     * The package's 1.x base classes of block types: their subclasses are block types, which
     * become `BlockType`s of a `Repeater` rather than resource types.
     *
     * @return list<string>
     */
    public function blockTypeBases(): array
    {
        return [];
    }

    /**
     * What a 1.x block type becomes with the package, replacing "a BlockType of the Repeater of
     * the blocks". Null: no change.
     */
    public function blockTypeTarget(): ?string
    {
        return null;
    }

    /**
     * Static methods of the package that configure its 1.x classes at boot (`Class::method`),
     * and what replaces them.
     *
     * @return array<string, string>
     */
    public function resolvers(): array
    {
        return [];
    }

    /**
     * What replaces 1.x contracts of Panneau in the projects that use the package, by contract
     * (`Panneau\\Contracts\\ResourceItem`). It replaces what `--check` says without the package.
     *
     * @return array<string, string>
     */
    public function contracts(): array
    {
        return [];
    }

    /**
     * What to do with a 1.x contract of Panneau when the class that extends or implements it
     * also extends or implements a class of the package, by contract, then by that class.
     *
     * @return array<string, array<string, string>>
     */
    public function contractsWith(): array
    {
        return [];
    }

    /**
     * Packages that the project must require at a major version for 5.x: by package, the major
     * version and what `--check` says when `composer.json` requires another.
     *
     * @return array<string, array{int, string}>
     */
    public function packages(): array
    {
        return [];
    }
}
