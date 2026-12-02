<?php

namespace Panneau\Upgrade;

/**
 * What another package adds to the upgrade from 1.x: its own 1.x classes, and what each becomes
 * with its 5.x-compatible release. `panneau:install --upgrade --check` and the Rector rules read
 * it, so that the package that owns the classes converts and reports them, rather than this one.
 *
 * A package declares its extensions in its `composer.json`, which Composer copies to the
 * project's `vendor/composer/installed.json`; a project can declare its own in its
 * `composer.json` too. They are read in that order: when two give the same field class, the
 * first one wins, and `--check` says so.
 *
 * ```json
 * "extra": { "panneau": { "upgrade": ["Acme\\Panneau\\Upgrade\\UpgradeExtension"] } }
 * ```
 *
 * They are found from the project's files, not from the container: the Rector rules run outside
 * the app. An extension is built with `new`, without arguments, and must load with the
 * project's autoloader. Its lists are read once and checked: an extension that throws or gives
 * a list of the wrong shape is left out, `--check` lists it, and the Rector rules stop. Every
 * method but `name()` has a default, so that methods added later don't break extensions.
 *
 * @experimental The upgrade's extensions may change in a 5.x minor release, until a package
 * has used them for a real upgrade (#348).
 */
abstract class Extension
{
    /**
     * The package, as `--check` names it: the group of its fields (`acme/laravel-widgets`).
     */
    abstract public function name(): string;

    /**
     * The package's 1.x field classes, and what each becomes: classes of the package, never of
     * `Panneau\`. `--check` lists the project's fields that extend them and the uses of each;
     * `FieldCallsRector` converts the chains that make them, and `ClassesToMoveByHandRector`
     * marks the project's classes that extend them.
     *
     * @return list<FieldConversion>
     */
    public function fields(): array
    {
        return [];
    }

    /**
     * The namespaces of the package's classes (`Acme\\Widgets`): `FieldCallsRector` doesn't treat
     * them as the project's own classes, and `--check` reports their static setters.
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
     * What a 1.x block type that extends one of `blockTypeBases()` becomes with the package,
     * replacing "a BlockType of the Repeater of the blocks". Null: no change.
     */
    public function blockTypeTarget(): ?string
    {
        return null;
    }

    /**
     * Static setters of the package that configure its 1.x classes at boot, by `Class::method`,
     * and what replaces each. `--check` reports the others of its namespaces as static
     * configuration that 5.x doesn't have.
     *
     * @return array<string, string>
     */
    public function staticSetters(): array
    {
        return [];
    }

    /**
     * Packages that the project must require for 5.x, with the constraint `--check` asks for
     * when `composer.json` requires another major version (`'acme/laravel-widgets' => '^2.0'`).
     *
     * @return array<string, string>
     */
    public function requires(): array
    {
        return [];
    }
}
