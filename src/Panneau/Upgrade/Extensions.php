<?php

namespace Panneau\Upgrade;

use Panneau\Upgrade\Legacy\LaravelFolklore;
use RuntimeException;
use Throwable;

/**
 * The extensions of the upgrade of a project (#348), and what 1.x and they know together. They
 * are declared under `extra.panneau.upgrade` in the `composer.json` of the packages the project
 * installed (`vendor/composer/installed.json`) and in the project's own.
 *
 * Each extension is read once, here, and checked: one that can't be built, throws, or gives a
 * list of the wrong shape is left out, with the reason in `errors`. They are read in the order of
 * the packages in `installed.json`, then the project's: when two of them give the same field
 * class, the first one wins, and `duplicates()` lists the other.
 *
 * @internal
 */
final class Extensions
{
    /**
     * A method name that the Rector rules may write.
     */
    private const METHOD = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /**
     * A class name, without its leading backslash.
     */
    private const CLASS_NAME = '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/';

    /**
     * The field classes of the extensions: their component, what they become, and their group.
     *
     * @var array<string, array{string, string, string}>
     */
    private array $fields = [];

    /**
     * How `FieldCallsRector` converts the field classes of the extensions.
     *
     * @var array<string, array{target: string, calls: array<string, list<mixed>>, todo: string|null}>
     */
    private array $conversions = [];

    /**
     * @var array<string, list<string>>
     */
    private array $kept = [];

    /**
     * @var list<string>
     */
    private array $namespaces = [];

    /**
     * @var list<string>
     */
    private array $blockTypeBases = [];

    /**
     * What a block type becomes, by base of block types of an extension.
     *
     * @var array<string, string>
     */
    private array $blockTypeTargets = [];

    /**
     * What a block type that only its name tells apart becomes, when not the default.
     */
    private ?string $namedBlockTypeTarget = null;

    /**
     * The field classes that two extensions give: the class, the extension whose conversion is
     * used, and the one left out.
     *
     * @var list<array{string, string, string}>
     */
    private array $duplicates = [];

    /**
     * @var array<string, string>
     */
    private array $staticSetters = [];

    /**
     * @var array<string, array{int, string}>
     */
    private array $requires = [];

    /**
     * The names of the groups of fields of the extensions, in their order.
     *
     * @var list<string>
     */
    private array $names = [];

    /**
     * The contracts of 1.x, with what the fallback for laravel-folklore says of them.
     *
     * @var array<string, string>
     */
    private array $contracts = V1::CONTRACTS;

    /**
     * @var array<string, array<string, string>>
     */
    private array $contractsWith = [];

    /**
     * @param  list<Extension>  $extensions
     * @param  list<array{string, string, string}>  $errors  the declared classes left out: the class, who declares it, and why
     * @param  array<int, array{name: string, fields: list<FieldConversion>, namespaces: list<string>, blockTypeBases: list<string>, blockTypeTarget: string|null, staticSetters: array<string, string>, requires: array<string, array{int, string}>}>  $read  what each extension gave, by index, when it was already read
     */
    public function __construct(public readonly array $extensions = [], public readonly array $errors = [], array $read = [])
    {
        foreach ($this->extensions as $index => $extension) {
            $this->add($read[$index] ?? self::read($extension));
            if ($extension instanceof LaravelFolklore) {
                foreach ($extension->contracts() as $contract => $target) {
                    $this->contracts[$contract] = $target;
                }
                $this->contractsWith = $extension->contractsWith();
                $this->namedBlockTypeTarget = $extension->namedBlockTypeTarget();
            }
        }
    }

    /**
     * The extensions that a project declares, with those of the packages it installed. Until
     * laravel-folklore declares one that can be used, the classes of laravel-folklore 1.1 are
     * converted as before extensions.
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
        $read = [];
        $errors = [];
        $folklore = false;
        foreach ($declared as $package => $classes) {
            foreach ($classes as $class) {
                try {
                    if (! class_exists($class)) {
                        throw new RuntimeException('the project\'s autoloader can\'t load it');
                    }
                    if (! is_subclass_of($class, Extension::class)) {
                        throw new RuntimeException('it doesn\'t extend '.Extension::class);
                    }
                    $extension = new $class;
                    $given = self::read($extension);
                } catch (Throwable $exception) {
                    $errors[] = [$class, $package, $exception->getMessage()];

                    continue;
                }
                $read[count($extensions)] = $given;
                $extensions[] = $extension;
                $folklore = $folklore || $package === LaravelFolklore::PACKAGE;
            }
        }
        if (! $folklore) {
            $extensions[] = new LaravelFolklore(isset($declared[LaravelFolklore::PACKAGE]) || isset($root['require'][LaravelFolklore::PACKAGE]) || isset($root['require-dev'][LaravelFolklore::PACKAGE]));
        }

        return new self($extensions, $errors, $read);
    }

    /**
     * Stops the Rector rules when an extension can't be used: the classes of its package would
     * stay unconverted without a word.
     */
    public function assertUsable(): void
    {
        if ($this->errors === []) {
            return;
        }
        throw new RuntimeException(sprintf(
            "The Panneau upgrade can't use these extensions, so it stops:\n%s\nFix them, or remove them from extra.panneau.upgrade; php artisan panneau:install --upgrade --check lists them too.",
            implode("\n", array_map(fn (array $error): string => sprintf('- %s, declared by %s: %s', ...$error), $this->errors)),
        ));
    }

    /**
     * The field classes of 1.x and of the extensions: their component, what they become, and
     * their group.
     *
     * @return array<string, array{string, string, string}>
     */
    public function fields(): array
    {
        return [...$this->fields, ...V1::FIELDS];
    }

    /**
     * The groups of fields, in the order `--check` lists them: those of 1.x, then those of the
     * extensions.
     *
     * @return list<string>
     */
    public function fieldGroups(): array
    {
        return array_values(array_unique([...V1::FIELD_GROUPS, ...$this->names]));
    }

    /**
     * How `FieldCallsRector` converts a field class of an extension: the 5.x class, the calls it
     * adds, and what is left to do.
     *
     * @return array{target: string, calls: array<string, list<mixed>>, todo: string|null}|null
     */
    public function conversion(string $class): ?array
    {
        return $this->conversions[ltrim($class, '\\')] ?? null;
    }

    /**
     * The field classes of the extensions that a 5.x class of another name replaces.
     *
     * @return list<string>
     */
    public function renamedFields(): array
    {
        return array_keys(array_filter($this->conversions, fn (array $conversion, string $class): bool => $conversion['target'] !== $class, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * The field classes of the extensions that keep their name and get calls in 1.x code: the
     * methods of those calls, by class (`Folklore\\Panneau\\Fields\\PageSlug` => `['localized']`).
     *
     * @return array<string, list<string>>
     */
    public function callsOfKeptFields(): array
    {
        $calls = [];
        foreach ($this->conversions as $class => $conversion) {
            if ($conversion['target'] === $class && $conversion['calls'] !== []) {
                $calls[$class] = array_keys($conversion['calls']);
            }
        }

        return $calls;
    }

    /**
     * Methods of a 5.x class that have the name of a 1.x builder method.
     *
     * @return list<string>
     */
    public function keptMethods(string $class): array
    {
        return $this->kept[ltrim($class, '\\')] ?? [];
    }

    /**
     * Whether a class is in the namespace of an extension's package.
     */
    public function owns(string $class): bool
    {
        foreach ($this->namespaces as $namespace) {
            if (str_starts_with(ltrim($class, '\\'), $namespace.'\\')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function blockTypeBases(): array
    {
        return $this->blockTypeBases;
    }

    /**
     * What a 1.x block type becomes: what the extension of the first base it extends says, or a
     * `BlockType` for one that its name tells apart (of laravel-folklore 2 in a project that
     * requires it, while the upgrade knows laravel-folklore 1.1 itself).
     *
     * @param  callable(string): bool  $extends  Whether the block type extends a base.
     */
    public function blockTypeTarget(callable $extends): string
    {
        foreach ($this->blockTypeTargets as $base => $target) {
            if ($extends($base)) {
                return $target;
            }
        }

        return $this->namedBlockTypeTarget ?? 'a BlockType of the Repeater of the blocks';
    }

    /**
     * The field classes that two extensions give: the class, the extension whose conversion is
     * used, and the one left out.
     *
     * @return list<array{string, string, string}>
     */
    public function duplicates(): array
    {
        return $this->duplicates;
    }

    /**
     * The static setters of 1.x and of the extensions, and what replaces them.
     *
     * @return array<string, string>
     */
    public function staticSetters(): array
    {
        return [...$this->staticSetters, ...V1::RESOLVERS];
    }

    /**
     * @return array<string, string>
     */
    public function contracts(): array
    {
        return $this->contracts;
    }

    /**
     * What to do with a 1.x contract that a class extends or implements with other classes.
     *
     * @param  list<string>  $others
     */
    public function contractWith(string $contract, array $others): ?string
    {
        foreach ($this->contractsWith[$contract] ?? [] as $class => $target) {
            if (in_array($class, $others, true)) {
                return $target;
            }
        }

        return null;
    }

    /**
     * Packages that the project must require: the major version, and the constraint.
     *
     * @return array<string, array{int, string}>
     */
    public function requires(): array
    {
        return $this->requires;
    }

    /**
     * Reads an extension and checks what it gives.
     *
     * @return array{name: string, fields: list<FieldConversion>, namespaces: list<string>, blockTypeBases: list<string>, blockTypeTarget: string|null, staticSetters: array<string, string>, requires: array<string, array{int, string}>}
     */
    private static function read(Extension $extension): array
    {
        // PHP checks the return types; what the arrays hold is the extension's word only
        $name = $extension->name();
        $fields = self::unchecked($extension->fields());
        $namespaces = self::unchecked($extension->namespaces());
        $bases = self::unchecked($extension->blockTypeBases());
        $target = $extension->blockTypeTarget();
        $setters = self::unchecked($extension->staticSetters());
        $requires = self::unchecked($extension->requires());

        self::check($name !== '', 'name() is empty');
        self::check(array_is_list($fields), 'fields() is not a list');
        $conversions = [];
        foreach ($fields as $index => $field) {
            self::check($field instanceof FieldConversion, "fields()[{$index}] is not a ".FieldConversion::class);
            /** @var FieldConversion $field */
            $label = "fields()[{$index}] ({$field->class})";
            self::check(self::isClassName($field->class), "{$label}: class is not a class name");
            // A class of Panneau would make the rules take 5.x code for 1.x
            $class = ltrim($field->class, '\\');
            self::check(str_contains($class, '\\'), "{$label}: class has no namespace");
            self::check(! str_starts_with($class, 'Panneau\\') && ! isset(V1::FIELDS[$class]), "{$label}: class is a class of Panneau, which 1.x converts itself");
            self::check($field->convertTo === null || self::isClassName($field->convertTo), "{$label}: convertTo is not a class name");
            foreach (self::unchecked($field->calls) as $method => $arguments) {
                self::check(is_string($method) && preg_match(self::METHOD, $method) === 1, "{$label}: calls has a key that is not a method name, ".json_encode($method));
                self::check(is_array($arguments) && array_is_list($arguments) && self::isLiteral($arguments), "{$label}: the arguments of {$method}() are not a list of literals");
            }
            $keeps = self::unchecked($field->keeps);
            self::check(array_is_list($keeps) && array_filter($keeps, fn (mixed $method): bool => ! is_string($method) || preg_match(self::METHOD, $method) !== 1) === [], "{$label}: keeps is not a list of method names");
            $conversions[] = $field;
        }
        $classes = [];
        foreach (['namespaces()' => $namespaces, 'blockTypeBases()' => $bases] as $method => $list) {
            self::check(array_is_list($list) && array_filter($list, fn (mixed $class): bool => ! is_string($class) || ! self::isClassName(trim($class, '\\'))) === [], "{$method} is not a list of class names");
            /** @var list<string> $list */
            $classes[$method] = array_map(fn (string $class): string => trim($class, '\\'), $list);
        }
        $staticSetters = [];
        foreach ($setters as $setter => $replacement) {
            self::check(is_string($setter) && preg_match('/^[^:]+::[A-Za-z_]\w*$/', $setter) === 1 && is_string($replacement), 'staticSetters() is not a list of Class::method => string');
            /** @var string $setter */
            /** @var string $replacement */
            $staticSetters[ltrim($setter, '\\')] = $replacement;
        }
        $majors = [];
        foreach ($requires as $package => $constraint) {
            self::check(is_string($package) && is_string($constraint) && preg_match('/(\d+)/', $constraint, $major) === 1, 'requires() is not a list of package => constraint with a version');
            /** @var string $package */
            /** @var string $constraint */
            $majors[$package] = [(int) ($major[1] ?? 0), $constraint];
        }

        return [
            'name' => $name,
            'fields' => $conversions,
            'namespaces' => $classes['namespaces()'],
            'blockTypeBases' => $classes['blockTypeBases()'],
            'blockTypeTarget' => $target,
            'staticSetters' => $staticSetters,
            'requires' => $majors,
        ];
    }

    /**
     * An array that an extension gives, whose items aren't checked yet.
     *
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function unchecked(array $value): array
    {
        return $value;
    }

    private static function isClassName(string $class): bool
    {
        return preg_match(self::CLASS_NAME, ltrim($class, '\\')) === 1;
    }

    /**
     * Adds what an extension gives. The first extension that names a class or a package wins;
     * a field class given again is listed in `duplicates`.
     *
     * @param  array{name: string, fields: list<FieldConversion>, namespaces: list<string>, blockTypeBases: list<string>, blockTypeTarget: string|null, staticSetters: array<string, string>, requires: array<string, array{int, string}>}  $read
     */
    private function add(array $read): void
    {
        $this->names[] = $read['name'];
        foreach ($read['fields'] as $field) {
            $class = ltrim($field->class, '\\');
            if (isset($this->fields[$class])) {
                $this->duplicates[] = [$class, $this->fields[$class][2], $read['name']];

                continue;
            }
            $this->fields[$class] = [$field->component, $field->target, $read['name']];
            $target = $field->convertTo !== null ? ltrim($field->convertTo, '\\') : $class;
            $this->conversions[$class] = ['target' => $target, 'calls' => $field->calls, 'todo' => $field->todo];
            if ($field->keeps !== []) {
                $this->kept[$target] = array_values(array_unique([...($this->kept[$target] ?? []), ...$field->keeps]));
            }
        }
        $this->namespaces = array_values(array_unique([...$this->namespaces, ...$read['namespaces']]));
        $this->blockTypeBases = array_values(array_unique([...$this->blockTypeBases, ...$read['blockTypeBases']]));
        foreach ($read['blockTypeTarget'] !== null ? $read['blockTypeBases'] : [] as $base) {
            $this->blockTypeTargets[$base] ??= $read['blockTypeTarget'];
        }
        $this->staticSetters += $read['staticSetters'];
        $this->requires += $read['requires'];
    }

    private static function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }

    /**
     * Whether arguments are literals that the Rector rules can write: null, booleans, numbers,
     * strings, and arrays of them.
     *
     * @param  array<array-key, mixed>  $values
     */
    private static function isLiteral(array $values): bool
    {
        foreach ($values as $value) {
            if (! ($value === null || is_scalar($value) || (is_array($value) && self::isLiteral($value)))) {
                return false;
            }
        }

        return true;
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
