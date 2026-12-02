<?php

namespace Panneau\Upgrade;

use Panneau\Upgrade\Legacy\LaravelFolklore;
use Throwable;

/**
 * The extensions of the upgrade of a project (#348), and what 1.x and they know together. They
 * are declared under `extra.panneau.upgrade` in the `composer.json` of the packages the project
 * installed (`vendor/composer/installed.json`) and in the project's own.
 *
 * @internal
 */
final class Extensions
{
    /**
     * @param  list<Extension>  $extensions
     * @param  list<array{string, string}>  $errors  the declared classes that can't be used, and who declares them
     */
    public function __construct(
        public readonly array $extensions = [],
        public readonly array $errors = [],
    ) {}

    /**
     * The extensions that a project declares, with those of the packages it installed. Until
     * laravel-folklore declares one, the classes of laravel-folklore 1.1 are converted as
     * before extensions.
     */
    public static function of(string $basePath): self
    {
        $declared = [];
        $installed = self::readJson(rtrim($basePath, '/').'/vendor/composer/installed.json');
        // Composer 2 wraps the packages, Composer 1 doesn't
        $packages = is_array($installed['packages'] ?? null) ? $installed['packages'] : (array_is_list($installed) ? $installed : []);
        foreach ($packages as $package) {
            if (is_array($package) && is_string($package['name'] ?? null)) {
                $declared[$package['name']] = self::declaredIn($package);
            }
        }
        $root = self::readJson(rtrim($basePath, '/').'/composer.json');
        $declared[is_string($root['name'] ?? null) ? $root['name'] : 'composer.json'] = self::declaredIn($root);

        $extensions = [];
        $errors = [];
        foreach ($declared as $package => $classes) {
            foreach ($classes as $class) {
                try {
                    $extension = class_exists($class) && is_subclass_of($class, Extension::class) ? new $class : null;
                } catch (Throwable) {
                    $extension = null;
                }
                if ($extension === null) {
                    $errors[] = [$class, $package];

                    continue;
                }
                $extensions[] = $extension;
            }
        }
        if (($declared[LaravelFolklore::PACKAGE] ?? []) === []) {
            $extensions[] = new LaravelFolklore;
        }

        return new self($extensions, $errors);
    }

    /**
     * The field classes of 1.x and of the extensions: their component, what they become, and
     * their group.
     *
     * @return array<string, array{string, string, string}>
     */
    public function fields(): array
    {
        $fields = V1::FIELDS;
        foreach ($this->extensions as $extension) {
            foreach ($extension->fields() as $class => [$component, $target]) {
                $fields[ltrim($class, '\\')] ??= [$component, $target, $extension->name()];
            }
        }

        return $fields;
    }

    /**
     * The groups of fields, in the order `--check` lists them: those of 1.x, then those of the
     * extensions.
     *
     * @return list<string>
     */
    public function fieldGroups(): array
    {
        return array_values(array_unique([...V1::FIELD_GROUPS, ...array_map(fn (Extension $extension): string => $extension->name(), $this->extensions)]));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>, 2?: string}>
     */
    public function fieldCalls(): array
    {
        return $this->merged(fn (Extension $extension): array => $extension->fieldCalls());
    }

    /**
     * @return array<string, list<string>>
     */
    public function keptMethods(): array
    {
        return $this->merged(fn (Extension $extension): array => $extension->keptMethods());
    }

    /**
     * Whether a class is in the namespace of an extension's package.
     */
    public function owns(string $class): bool
    {
        foreach ($this->extensions as $extension) {
            foreach ($extension->namespaces() as $namespace) {
                if (str_starts_with(ltrim($class, '\\'), rtrim($namespace, '\\').'\\')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function blockTypeBases(): array
    {
        return array_values(array_unique(array_merge([], ...array_map(fn (Extension $extension): array => $extension->blockTypeBases(), $this->extensions))));
    }

    /**
     * What a 1.x block type becomes.
     */
    public function blockTypeTarget(): string
    {
        foreach ($this->extensions as $extension) {
            $target = $extension->blockTypeTarget();
            if ($target !== null) {
                return $target;
            }
        }

        return 'a BlockType of the Repeater of the blocks';
    }

    /**
     * @return array<string, string>
     */
    public function resolvers(): array
    {
        return [...V1::RESOLVERS, ...$this->merged(fn (Extension $extension): array => $extension->resolvers())];
    }

    /**
     * @return array<string, string>
     */
    public function contracts(): array
    {
        $contracts = V1::CONTRACTS;
        foreach ($this->merged(fn (Extension $extension): array => $extension->contracts()) as $contract => $target) {
            // Panneau's 1.x contracts only
            if (isset($contracts[$contract])) {
                $contracts[$contract] = $target;
            }
        }

        return $contracts;
    }

    /**
     * What to do with a 1.x contract that a class extends or implements with other classes, when
     * an extension says so for one of them.
     *
     * @param  list<string>  $others
     */
    public function contractWith(string $contract, array $others): ?string
    {
        foreach ($this->extensions as $extension) {
            foreach ($extension->contractsWith()[$contract] ?? [] as $class => $target) {
                if (in_array($class, $others, true)) {
                    return $target;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, array{int, string}>
     */
    public function packages(): array
    {
        return $this->merged(fn (Extension $extension): array => $extension->packages());
    }

    /**
     * The lists of the extensions, merged by key: the first extension that has a key wins.
     *
     * @template T
     *
     * @param  callable(Extension): array<string, T>  $list
     * @return array<string, T>
     */
    private function merged(callable $list): array
    {
        $merged = [];
        foreach ($this->extensions as $extension) {
            foreach ($list($extension) as $key => $value) {
                $merged[ltrim($key, '\\')] ??= $value;
            }
        }

        return $merged;
    }

    /**
     * @param  array<array-key, mixed>  $composer
     * @return list<string>
     */
    private static function declaredIn(array $composer): array
    {
        $classes = $composer['extra']['panneau']['upgrade'] ?? [];

        return array_values(array_filter(is_array($classes) ? $classes : [$classes], is_string(...)));
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function readJson(string $path): array
    {
        $json = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($json) ? $json : [];
    }
}
