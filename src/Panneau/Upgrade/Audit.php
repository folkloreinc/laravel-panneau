<?php

namespace Panneau\Upgrade;

use Illuminate\Support\Str;
use Panneau\Console\JsInstaller;
use Panneau\Mediatheque\MediathequeResource;
use Panneau\Resources\MediaResource;
use Panneau\Resources\Resource;
use Panneau\Upgrade\Legacy\LaravelFolklore;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Reads a 1.3 or 1.4 project, without loading or running its code, and says what each part
 * becomes in 5.x: `panneau:install --upgrade --check`. `panneau:install --upgrade` writes what
 * it can from the same facts.
 *
 * @internal
 */
final class Audit
{
    /**
     * The built-in item actions of 5.x, in the order the app shows them by default.
     */
    private const ITEM_ACTIONS = ['show', 'edit', 'duplicate', 'delete'];

    public const CONFIG = 'config/panneau.php';

    public const ROUTES = 'routes/panneau.php';

    public const VIEWS = 'resources/views/vendor/panneau';

    /**
     * Where projects keep their JS: 1.x projects generated with an older skeleton use
     * `resources/assets/js`.
     */
    public const JS_DIRECTORIES = ['resources/js', 'resources/assets/js'];

    /**
     * The packages of `@panneau/*` 5, and those of them with subpaths (`@panneau/fields/text`):
     * the others export only their root, so `@panneau/app/…` doesn't resolve with 5.
     */
    private const PANNEAU_5_PACKAGES = ['actions', 'app', 'codemods', 'core', 'data', 'editor', 'fields', 'forms', 'intl', 'lists', 'media', 'protocol', 'ui'];

    private const PANNEAU_5_PACKAGES_WITH_SUBPATHS = ['data', 'fields', 'forms', 'media', 'protocol', 'ui'];

    /**
     * The resource classes of 5.x that a project's resources extend.
     */
    private const RESOURCES_5 = [Resource::class, MediaResource::class, MediathequeResource::class];

    /**
     * Methods of 1.x resources that 5.x resources don't have: left on a 5.x resource, they are
     * never called.
     */
    /**
     * The names of the fields of a 1.x group that make a link: its URL, its label, and a toggle to
     * open it in a new tab.
     */
    private const LINK_URL = '/^(url|href|link|link_?url)$/i';

    private const LINK_LABEL = '/^(label|text|title|link_?label|link_?text|button_?label|button_?text)$/i';

    private const LINK_NEW_TAB = '/^(external|is_?external|new_?tab|open_?in_?new_?tab|target_?blank|blank)$/i';

    /**
     * The names of the fields of a 1.x group that make a postal address.
     */
    private const ADDRESS_STREET = '/^(street|street_?address|address|address_?1|address_?line_?1)$/i';

    private const ADDRESS_CITY = '/^(city|town|ville)$/i';

    private const ADDRESS_POSTAL_CODE = '/^(postal_?code|post_?code|zip|zip_?code|code_?postal)$/i';

    private const RESOURCE_1X_METHODS = ['index', 'name', 'translationsNamespace', 'authorize', 'attributes', 'components', 'forms', 'makeRepository', 'makeJsonResource', 'makeJsonCollection', 'onlyDeclaredFields', 'indexIsPaginated'];

    private const ROUTE_VERBS = ['get', 'post', 'put', 'patch', 'delete', 'options', 'any', 'match'];

    private const ROUTE_FACADES = ['Route', 'Illuminate\\Support\\Facades\\Route'];

    private const SERVICE_PROVIDERS = [
        'Illuminate\\Support\\ServiceProvider',
        'Illuminate\\Foundation\\Support\\Providers\\AuthServiceProvider',
        'Illuminate\\Foundation\\Support\\Providers\\EventServiceProvider',
        'Illuminate\\Foundation\\Support\\Providers\\RouteServiceProvider',
    ];

    private const PANNEAU_FACADES = ['Panneau', 'Panneau\\Support\\Facade'];

    /**
     * @var array<string, Section>
     */
    private array $sections = [];

    private ?string $configShape = null;

    private string $jsDirectory = 'resources/js';

    private ?Expr\Array_ $config = null;

    /**
     * @var list<string>
     */
    private array $resources = [];

    private ?string $routesShape = null;

    /**
     * Where the project sets the locales of localized fields with a resolver, which overrides
     * `intl.locales` (#197).
     */
    private ?string $localesResolver = null;

    private ?string $guard = null;

    private bool $usesPanneauLogin = false;

    /**
     * @var list<string>
     */
    private array $middleware = [];

    /**
     * @var list<PhpClass>
     */
    private array $providers = [];

    /**
     * @var list<string>
     */
    private array $generatedFiles = [];

    /**
     * @var list<string>|null
     */
    private ?array $sourceFiles = null;

    /**
     * Files of the classes that the types and controllers sections list: their uses of 1.x
     * contracts go with them.
     *
     * @var list<string>
     */
    private array $listedFiles = [];

    /**
     * The field classes of 1.x and of laravel-folklore 1.1.
     *
     * @var array<string, array{string, string, string}>
     */
    private readonly array $fields;

    public function __construct(private readonly Codebase $code)
    {
        $this->fields = LaravelFolklore::withV1Fields();
        foreach ([
            'packages' => 'Packages',
            'config' => 'Config ('.self::CONFIG.')',
            'resources' => 'Resources',
            'types' => 'Resource types',
            'fields' => 'Field classes of the project',
            'field-uses' => 'Fields of 1.x and laravel-folklore 1.1 used by the project',
            'controllers' => 'Resource controllers',
            'routes' => 'Routes ('.self::ROUTES.')',
            'route-names' => 'Uses of 1.x route names',
            'providers' => 'Service providers and static resolvers',
            'generated' => 'Files the package now provides (to delete)',
            'macros' => 'Uses of the 1.x request macros and helpers',
            'contracts' => 'Uses of 1.x contracts (fatal errors in the site too)',
            'deployment' => 'Build and deployment',
            'todos' => 'Left by the Rector rules (// TODO(panneau-5))',
        ] as $key => $title) {
            $this->sections[$key] = new Section($key, $title);
        }
        $this->jsDirectory = $this->readJsDirectory();
        $this->auditPackages();
        $this->auditConfig();
        $this->readRegisteredResources();
        $this->auditResources();
        $this->auditResourceTypes();
        $this->auditFields();
        $this->auditControllers();
        $this->auditRoutes();
        $this->auditRoutesLoaders();
        $this->auditRouteNames();
        $this->auditProviders();
        $this->auditGeneratedFiles();
        $this->auditRequestMacros();
        $this->auditContracts();
        $this->auditDeployment();
        $this->auditTodos();
        if ($this->configShape === '1.x') {
            $this->sections['config']->add('auth', 'mode external, on '.($this->guard === null ? 'the default guard' : "the guard {$this->guard}"), self::CONFIG);
        }
    }

    /**
     * @return list<Section>
     */
    public function sections(): array
    {
        return array_values(array_filter($this->sections, fn (Section $section): bool => $section->findings !== []));
    }

    public function section(string $key): Section
    {
        return $this->sections[$key];
    }

    /**
     * `1.x`, `5.x`, or null without a config.
     */
    public function configShape(): ?string
    {
        return $this->configShape;
    }

    public function config(): ?Expr\Array_
    {
        return $this->config;
    }

    /**
     * The resources of the 1.x config, in their order.
     *
     * @return list<string>
     */
    public function resources(): array
    {
        return $this->resources;
    }

    /**
     * `LocalizedField::setLocalesResolver()` and its file and line, with what it returns when
     * the resolver returns one expression, or null without a resolver.
     */
    public function localesResolver(): ?string
    {
        return $this->localesResolver;
    }

    /**
     * `1.x` (Panneau::router()), `5.x` (Panneau::routes()), `other`, or null without a file.
     */
    public function routesShape(): ?string
    {
        return $this->routesShape;
    }

    /**
     * The guard of the 1.x routes' auth middleware: null for the default guard.
     */
    public function guard(): ?string
    {
        return $this->guard;
    }

    /**
     * Whether the 1.x routes served Panneau's own login (`Panneau::router()->auth()`).
     */
    public function usesPanneauLogin(): bool
    {
        return $this->usesPanneauLogin;
    }

    /**
     * Middleware of the 1.x routes other than the session, auth and the gate: they may belong in
     * `panneau.middleware`.
     *
     * @return list<string>
     */
    public function middleware(): array
    {
        return $this->middleware;
    }

    /**
     * The 1.x service providers of Panneau in the project.
     *
     * @return list<PhpClass>
     */
    public function providers(): array
    {
        return $this->providers;
    }

    /**
     * Files of the project that the package now provides, relative to the base path.
     *
     * @return list<string>
     */
    public function generatedFiles(): array
    {
        return $this->generatedFiles;
    }

    /**
     * The JS entry of the admin, in the project's JS directory: where `--upgrade` writes it.
     */
    public function entry(): string
    {
        return $this->jsDirectory.'/'.basename(JsInstaller::ENTRY);
    }

    public function manualCount(): int
    {
        return array_sum(array_map(fn (Section $section): int => $section->manualCount(), $this->sections));
    }

    // Packages

    private function auditPackages(): void
    {
        $section = $this->sections['packages'];
        $composer = json_decode($this->code->read('composer.json') ?? '', true);
        $require = is_array($composer) ? (array) ($composer['require'] ?? []) : [];

        $panneau = $require['folklore/laravel-panneau'] ?? null;
        if (is_string($panneau) && ! $this->isMajor($panneau, 5)) {
            $section->add('folklore/laravel-panneau '.$panneau, 'folklore/laravel-panneau ^5.0@alpha', 'composer.json');
        }
        [$major, $constraint] = LaravelFolklore::REQUIRES;
        $folklore = $require[LaravelFolklore::PACKAGE] ?? null;
        if (is_string($folklore) && ! $this->isMajor($folklore, $major)) {
            $section->add(LaravelFolklore::PACKAGE.' '.$folklore, LaravelFolklore::PACKAGE.' '.$constraint, 'composer.json');
        }

        $package = json_decode($this->code->read('package.json') ?? '', true);
        $package = is_array($package) ? $package : null;
        // Once package.json has only @panneau/* 5, a file that imports 5.x modules is done
        $panneau4 = $package === null || $this->panneauPackages($package, fn (string $version): bool => ! $this->isMajor($version, 5)) !== [];
        foreach ($this->panneauImports($this->isEntry($this->entry()) ? $this->entry() : null) as $file => $modules) {
            $packages = array_values(array_unique(array_map(
                fn (string $module): string => implode('/', array_slice(explode('/', $module), 0, 2)),
                $panneau4 ? $modules : array_values(array_filter($modules, fn (string $module): bool => ! self::isPanneau5Module($module))),
            )));
            if ($packages === []) {
                continue;
            }
            $section->add(
                $file.' imports '.implode(', ', $packages),
                'manual: the JS codemods of @panneau/* 5; until then the build of the site breaks once @panneau/app is 5',
                $file,
            );
        }
        if ($this->jsDirectory !== 'resources/js') {
            $section->add("the project's JS is in {$this->jsDirectory}", "--upgrade writes the entry there: {$this->entry()}, in the Vite config and 'app.entry'");
        }

        if ($package === null) {
            return;
        }
        foreach ($this->panneauPackages($package, fn (string $version): bool => ! $this->isMajor($version, 5)) as $name => $version) {
            $section->add($name.' '.$version, $name === '@panneau/app'
                ? '@panneau/app '.JsInstaller::PACKAGES['dependencies']['@panneau/app'].' (--upgrade replaces it)'
                : 'removed: 5.x has about a dozen packages, which @panneau/app brings (the JS codemods move the imports)', 'package.json');
        }
    }

    /**
     * The `@panneau/*` dependencies of package.json whose version passes the filter.
     *
     * @param  array<array-key, mixed>  $package
     * @param  callable(string): bool  $filter
     * @return array<string, string>
     */
    private function panneauPackages(array $package, callable $filter): array
    {
        $packages = [];
        foreach (['dependencies', 'devDependencies'] as $dependencies) {
            foreach ((array) ($package[$dependencies] ?? []) as $name => $version) {
                if (is_string($name) && str_starts_with($name, '@panneau/') && is_string($version) && $filter($version)) {
                    $packages[$name] = $version;
                }
            }
        }

        return $packages;
    }

    /**
     * Whether a module is one of `@panneau/*` 5: a 5.x package, or a subpath of the packages
     * that have some (`@panneau/fields/text`). `@panneau/core/contexts`, `@panneau/element-*`
     * and the other 4.x packages aren't.
     */
    private static function isPanneau5Module(string $module): bool
    {
        $parts = explode('/', $module);
        $package = $parts[1] ?? '';

        return in_array($package, self::PANNEAU_5_PACKAGES, true)
            && (count($parts) === 2 || in_array($package, self::PANNEAU_5_PACKAGES_WITH_SUBPATHS, true));
    }

    /**
     * The files of the project's JS that import `@panneau/*` modules, other than the 5.x entry,
     * with the modules they import (`@panneau/core`, `@panneau/fields/text`).
     *
     * @return array<string, list<string>>
     */
    private function panneauImports(?string $entry = null): array
    {
        $imports = [];
        foreach ($this->code->phpFiles(self::JS_DIRECTORIES, '*.{js,jsx,ts,tsx,mjs}') as $file) {
            if ($file === $entry) {
                continue;
            }
            preg_match_all('/(?:from\s+|import\s*\(\s*|require\s*\(\s*|import\s+)[\'"](@panneau\/[^\'"]+)/', $this->code->read($file) ?? '', $matches);
            if ($matches[1] !== []) {
                $imports[$file] = array_values(array_unique($matches[1]));
            }
        }

        return $imports;
    }

    /**
     * The project's JS directory:
     *
     * 1. the one with the 5.x entry of an earlier upgrade;
     * 2. the one with the most files that import `@panneau/*` (the 1.x container);
     * 3. the one that package.json or tsconfig.json names;
     * 4. the only one there is;
     * 5. `resources/js`.
     *
     * Ties go to the next step, then to the order of JS_DIRECTORIES.
     */
    private function readJsDirectory(): string
    {
        foreach (self::JS_DIRECTORIES as $directory) {
            if ($this->isEntry($directory.'/'.basename(JsInstaller::ENTRY))) {
                return $directory;
            }
        }
        $imports = array_fill_keys(self::JS_DIRECTORIES, 0);
        foreach (array_keys($this->panneauImports()) as $file) {
            foreach (self::JS_DIRECTORIES as $directory) {
                if (str_starts_with($file, $directory.'/')) {
                    $imports[$directory]++;
                }
            }
        }
        $config = ($this->code->read('package.json') ?? '').($this->code->read('tsconfig.json') ?? '');
        $named = array_filter(self::JS_DIRECTORIES, fn (string $directory): bool => preg_match('#(?<![\w-])'.preg_quote($directory, '#').'(?![\w-])#', $config) === 1);
        $existing = array_filter(self::JS_DIRECTORIES, fn (string $directory): bool => $this->code->exists($directory));
        $candidates = self::JS_DIRECTORIES;
        if (max($imports) > 0) {
            $candidates = array_keys($imports, max($imports), true);
        }
        foreach ([$named, count($existing) === 1 ? $existing : []] as $preferred) {
            $narrowed = array_intersect($candidates, $preferred);
            if ($narrowed !== []) {
                $candidates = $narrowed;
            }
        }

        return array_values($candidates)[0];
    }

    /**
     * Whether a file is the 5.x entry: named exactly so (file systems may ignore case, and a 1.x
     * container can be `Panneau.tsx`), and mounting the 5.x app.
     */
    private function isEntry(string $file): bool
    {
        $code = $this->code->read($file);

        return $code !== null && in_array(basename($file), scandir($this->code->path(dirname($file))) ?: [], true)
            && str_contains($code, '@panneau/app') && str_contains($code, 'createPanneauApp');
    }

    private function isMajor(string $constraint, int $major): bool
    {
        return preg_match('/^[\^~>=v\s]*'.$major.'(\.|$|\s|@)/', $constraint) === 1;
    }

    // Config

    private function auditConfig(): void
    {
        $section = $this->sections['config'];
        $return = $this->code->find(self::CONFIG, Stmt\Return_::class)[0] ?? null;
        if (! $return?->expr instanceof Expr\Array_) {
            if ($this->code->exists(self::CONFIG)) {
                $section->add(self::CONFIG, 'manual: it doesn\'t return an array the upgrade can read', self::CONFIG);
            }

            return;
        }
        $this->config = $return->expr;
        $items = Php::items($this->config);
        $is1x = array_intersect(array_keys($items), V1::CONFIG_KEYS) !== [];
        $this->configShape = $is1x ? '1.x' : '5.x';
        foreach (Php::items(Php::get($this->config, 'resources')) as $resource) {
            $class = Php::className($resource);
            if ($class !== null) {
                $this->resources[] = $class;
            }
        }
        if (! $is1x) {
            return;
        }

        $location = fn (?Expr $expr): string => self::CONFIG.':'.($expr?->getStartLine() ?? $this->config->getStartLine());
        foreach ($items as $key => $value) {
            match ($key) {
                'name' => $section->add("name: {$this->describe($value)}", 'name', $location($value)),
                'resources' => $section->add(count($this->resources).' resources', 'Panneau::resources([...]) in the service provider', $location($value)),
                'only_declared_fields' => $section->add('only_declared_fields', 'nothing: 5.x only saves declared fields', $location($value)),
                'intl' => $this->auditIntlConfig($section, $value, $location),
                'routes' => $this->auditRoutesConfig($section, $value, $location),
                default => $section->add("{$key}: {$this->describe($value)}", "kept: it isn't a 1.x key", $location($value)),
            };
        }
    }

    /**
     * @param  callable(?Expr): string  $location
     */
    private function auditIntlConfig(Section $section, Expr $intl, callable $location): void
    {
        foreach (Php::items($intl) as $key => $value) {
            $section->add("intl.{$key}: {$this->describe($value)}", match ($key) {
                'locales' => 'locales',
                'locale' => "nothing: the app's locale",
                'translations' => 'nothing: labels are set on fields and resources, with __()',
                default => 'manual: not a 1.x key',
            }, $location($value));
        }
    }

    /**
     * A resolver of the locales of localized fields overrides `intl.locales`: `--upgrade`
     * leaves `locales` null with a TODO naming it, since a closure is read, not run (#197).
     */
    private function auditLocalesResolver(Expr\StaticCall $call, string $location): string
    {
        $resolver = Php::args($call)[0]->value ?? null;
        $returns = match (true) {
            $resolver instanceof Expr\ArrowFunction => $resolver->expr,
            $resolver instanceof Expr\Closure && count($resolver->stmts) === 1 && $resolver->stmts[0] instanceof Stmt\Return_ => $resolver->stmts[0]->expr,
            default => null,
        };
        $this->localesResolver = 'LocalizedField::setLocalesResolver() in '.$location
            .($returns !== null ? ', which returns '.Php::describe($returns) : '');
        foreach ($this->sections['config']->findings as $finding) {
            if (str_starts_with($finding->subject, 'intl.locales:')) {
                $finding->add('overridden by LocalizedField::setLocalesResolver()', "manual: the 1.x admin didn't use these locales", $location);
            }
        }

        return "manual: 'locales' in config/panneau.php, which --upgrade leaves null with a TODO: it overrides intl.locales"
            .($returns !== null ? ' and returns '.Php::describe($returns) : '');
    }

    /**
     * @param  callable(?Expr): string  $location
     */
    private function auditRoutesConfig(Section $section, Expr $routes, callable $location): void
    {
        foreach (Php::items($routes) as $key => $value) {
            if ($key === 'middleware') {
                foreach ($this->middlewareNames($value) as $middleware) {
                    $this->auditMiddleware($section, $middleware, $location($value));
                }

                continue;
            }
            $described = $this->describe($value);
            $section->add("routes.{$key}: {$described}", match ($key) {
                'prefix' => 'path',
                'domain' => 'domain',
                'map' => str_contains($described, 'routes/panneau.php')
                    ? 'nothing: the service provider loads routes/panneau.php'
                    : 'manual: the service provider loads routes/panneau.php',
                'custom' => Php::value($value) === [] ? 'nothing' : 'manual: custom routes become actions or pages of a plugin',
                'name_prefix' => 'nothing: routes are named panneau.app and panneau.api.*',
                'without_patterns' => 'nothing',
                default => 'manual: not a 1.x key',
            }, $location($value));
        }
    }

    private function describe(?Expr $expr): string
    {
        return Php::describe($expr);
    }

    // Resources

    /**
     * The resources that the project's providers register with `Panneau::resources([...])`, as
     * the 5.x provider does once the config is converted.
     */
    private function readRegisteredResources(): void
    {
        foreach ($this->code->subclassesOf(self::SERVICE_PROVIDERS) as $provider) {
            foreach ($provider->find(Expr\StaticCall::class) as $call) {
                if (! $call->class instanceof Node\Name || ! in_array($call->class->toString(), self::PANNEAU_FACADES, true)
                    || $this->callName($call) !== 'resources') {
                    continue;
                }
                foreach (Php::items(Php::args($call)[0]->value ?? null) as $resource) {
                    $class = Php::className($resource);
                    if ($class !== null && ! in_array($class, $this->resources, true)) {
                        $this->resources[] = $class;
                    }
                }
            }
        }
    }

    private function auditResources(): void
    {
        $section = $this->sections['resources'];
        $classes = $this->resources;
        foreach ($this->code->subclassesOf([V1::RESOURCE]) as $class) {
            if (! $class->isAbstract() && ! in_array($class->name, $classes, true)) {
                $classes[] = $class->name;
            }
        }

        foreach ($classes as $name) {
            $class = $this->code->class($name);
            if ($class === null) {
                $section->add($name, 'manual: registered, but its class isn\'t in the project', self::CONFIG);

                continue;
            }
            $base5 = $this->resourceBase5($name);
            $id1 = $this->resourceId($class);
            $id5 = Str::kebab(Str::endsWith($class->shortName(), 'Resource') ? Str::beforeLast($class->shortName(), 'Resource') : $class->shortName());
            $finding = $section->add(
                $class->shortName().' ('.$id1.')',
                in_array($name, $this->resources, true) ? 'a 5.x Resource' : 'a 5.x Resource (not registered: unused?)',
                $class->location(),
            );
            if ($id1 !== $id5 && ($base5 === null || $class->method('id') === null)) {
                $finding->add("id {$id1}", "{$id5} in 5.x: return '{$id1}' from id() to keep its URLs and the fields that name it");
            }
            foreach ($class->staticProperties() as $property) {
                $this->auditResourceProperty($finding, $class, $property);
            }
            foreach ($class->methods() as $method) {
                // A resource moved to 5.x: only what is left of 1.x
                if ($base5 !== null && (method_exists($base5, $method) || ! in_array($method, self::RESOURCE_1X_METHODS, true))) {
                    continue;
                }
                $this->auditResourceMethod($finding, $class, $method, $base5 !== null);
            }
        }
    }

    /**
     * The 5.x resource class that a resource of the project extends, once it is moved: by
     * hand, or by the Rector rules.
     *
     * @return class-string|null
     */
    private function resourceBase5(string $name): ?string
    {
        foreach ($this->code->ancestors($name) as $ancestor) {
            if (in_array($ancestor, self::RESOURCES_5, true)) {
                return $ancestor;
            }
        }

        return null;
    }

    private function resourceId(PhpClass $class): string
    {
        $id = Php::value($class->returned('id'));

        return is_string($id) ? $id : Str::camel((string) preg_replace('/Resource$/', '', $class->shortName()));
    }

    private function auditResourceProperty(Finding $finding, PhpClass $class, string $property): void
    {
        $value = $class->staticProperty($property);
        $target = V1::RESOURCE_PROPERTIES[$property] ?? 'manual: not a 1.x property';
        if ($property === 'settings') {
            foreach (Php::items($value) as $key => $setting) {
                $default = V1::RESOURCE_DEFAULT_SETTINGS[$key] ?? Unknown::Value;
                $finding->add("\$settings['{$key}'] = {$this->describe($setting)}", Php::value($setting) === $default
                    ? 'nothing: the default'
                    : V1::RESOURCE_SETTINGS[$key] ?? 'manual: settings()');
            }

            return;
        }
        if ($property === 'types') {
            $types = Php::items($value);
            $count = count($types);
            $classes = array_map(fn (Expr $type): ?string => Php::className($type), $types);
            $finding->add("\$types: {$count} ".Str::plural('type', $count), match (true) {
                in_array(null, $classes, true) => 'manual: types(), with a subclass of Panneau\\Resources\\ResourceType for each type',
                count(array_filter($classes, fn (?string $class): bool => $this->isBlockType((string) $class))) > 0 => 'manual: block types become BlockTypes of a Repeater',
                default => $target,
            });

            return;
        }
        if ($property === 'index') {
            $this->auditIndex($finding->add('$index', $target), $value);

            return;
        }
        $finding->add("\${$property} = {$this->describe($value)}", $target);
    }

    private function auditResourceMethod(Finding $finding, PhpClass $class, string $method, bool $on5 = false): void
    {
        if ($on5) {
            $finding->add($method.'()', 'manual: left of 1.x, 5.x never calls it'.($method === 'index' ? ': list() and actions()' : ''), $class->file.':'.$class->method($method)?->getStartLine());

            return;
        }
        $target = match ($method) {
            'fields' => 'fields() (the Rector rules convert the fields)',
            'index' => 'list()',
            'name' => 'pluralLabel() and singularLabel()',
            'id' => 'id()',
            'translationsNamespace' => 'pluralLabel() and singularLabel(), with __(): the Rector rules remove it, with a TODO that names its keys',
            'authorize' => 'manual: a policy for the item class',
            'types', 'settings', 'attributes', 'components', 'forms', 'makeRepository', 'makeJsonResource', 'makeJsonCollection', 'onlyDeclaredFields', 'indexIsPaginated' => 'manual: no 5.x equivalent',
            '__construct' => 'manual: resources are resolved from the container',
            default => 'manual: a method of the project',
        };
        $detail = $finding->add($method.'()', $target, $class->file.':'.$class->method($method)?->getStartLine());
        if ($method === 'index') {
            $this->auditIndex($detail, $class->returned('index'));
        }
    }

    /**
     * The columns, filters and actions of a 1.x `index()`.
     */
    private function auditIndex(Finding $finding, ?Expr $index): void
    {
        if (! $index instanceof Expr\Array_) {
            $finding->add('the index is built at runtime', 'manual: list()');

            return;
        }
        // The duplicate of the list is counted once: on its button, when the column has one
        $duplicateButton = false;
        foreach (Php::items(Php::items($index)['columns'] ?? null) as $column) {
            $buttons = Php::value(Php::items($column)['actions'] ?? null);
            $duplicateButton = $duplicateButton || (is_array($buttons) && in_array('duplicate', $buttons, true));
        }
        foreach (Php::items($index) as $key => $value) {
            match ($key) {
                'columns' => $this->auditColumns($finding, $value),
                'withoutActionsColumn' => $finding->add('withoutActionsColumn', 'itemActions(): [] when it is true'),
                'filters' => $this->auditFilters($finding, $value),
                'actions' => $finding->add('actions: '.count(Php::items($value)).' buttons', 'actions(): LinkAction, or actions of the resource'),
                'batchActions' => $finding->add('batchActions: '.count(Php::items($value)), 'actions() with ActionScope::Selection'),
                'actionsProps' => $finding->add('actionsProps: '.$this->describe($value), match (true) {
                    ! str_contains($this->describe($value), 'Duplicate') => 'manual: actions()',
                    $duplicateButton => 'nothing: the duplicate button of the actions column',
                    default => 'manual: duplication() on the resource, with what a copy includes',
                }),
                'withFadedId' => $finding->add('withFadedId', 'nothing'),
                default => $finding->add("{$key}: {$this->describe($value)}", 'manual: list() or a JS plugin'),
            };
        }
    }

    /**
     * What the buttons of a 1.x `actions` column become: `itemActions()` with its built-in
     * buttons, which the Rector rules write, or nothing for the four of the 5.x default.
     *
     * @param  list<string>  $buttons
     */
    private function buttonsTarget(array $buttons): string
    {
        $builtIn = [];
        $manual = [];
        foreach ($buttons as $button) {
            if (in_array($button, self::ITEM_ACTIONS, true)) {
                $builtIn[] = $button;
            } elseif ($button !== 'create') {
                // create has none: the list has its own button
                $manual[] = "{$button}, a LinkAction or an Action";
            }
        }
        $others = [];
        $builtIn = array_values(array_unique($builtIn));
        // The default has no duplicate until the resource opts in
        $target = array_values(array_diff($builtIn, ['duplicate'])) === array_values(array_diff(self::ITEM_ACTIONS, ['duplicate']))
            ? 'nothing: the built-in item actions of the default, by the abilities of the policy'
            : "itemActions(): ['".implode("', '", $builtIn)."'], by the abilities of the policy";
        if ($builtIn === []) {
            $target = 'itemActions(): []';
        }
        if (in_array('duplicate', $builtIn, true)) {
            // Shown only once the resource says what a copy includes
            $manual[] = 'duplicate, with duplication() on the resource and what a copy includes';
        }

        $manual = $manual !== [] ? ['manual: '.implode('; ', $manual)] : [];

        return implode('; ', [...$manual, $target, ...$others]);
    }

    private function auditColumns(Finding $finding, Expr $columns): void
    {
        $ids = [];
        $sortable = [];
        foreach (Php::items($columns) as $column) {
            $value = Php::value($column);
            if (is_string($value)) {
                $ids[] = $value;

                continue;
            }
            $items = Php::items($column);
            $id = Php::value($items['id'] ?? $items['name'] ?? $items['path'] ?? null);
            $id = is_string($id) ? $id : '?';
            if ($id === 'actions' || isset($items['actions'])) {
                $actions = Php::value($items['actions'] ?? null);
                $names = is_array($actions) ? array_values(array_filter($actions, 'is_string')) : null;
                $finding->add('column actions: '.($names !== null ? implode(', ', $names) : '?'), $names !== null
                    ? $this->buttonsTarget($names)
                    : 'manual: itemActions() with its buttons (show, edit, duplicate, delete), by the abilities of the policy');
                if ($id === 'actions') {
                    continue;
                }
            }
            $ids[] = $id;
            if (Php::value($items['sortable'] ?? null) === true) {
                $sortable[] = $id;
            }
            $component = Php::value($items['component'] ?? null);
            if (is_string($component) && ! in_array($component, ['text', 'text-localized', 'label', 'boolean', 'date', 'image', 'link', 'badges'], true)) {
                $finding->add("column {$id}: component {$component}", 'manual: the display of the field, or a JS plugin');
            }
        }
        $finding->add('columns: '.implode(', ', $ids), '$list->columns([...]) of the fields');
        if ($sortable !== []) {
            $finding->add('sortable: '.implode(', ', $sortable), '$list->sorts([...])');
        }
    }

    private function auditFilters(Finding $finding, Expr $filters): void
    {
        foreach (Php::items($filters) as $filter) {
            $items = Php::items($filter);
            $name = Php::value($items['name'] ?? $items['id'] ?? null);
            $component = Php::value($items['component'] ?? null);
            $name = is_string($name) ? $name : '?';
            $finding->add("filter {$name}: ".(is_string($component) ? $component : '?'), match (true) {
                $component === 'search' => '$list->search([...]): name the fields to search',
                isset($items['requestUrl']) => 'RelationFilter on a resource',
                $component === 'select', $component === 'radios' => 'SelectFilter, or ToggleFilter',
                default => 'manual: a filter of list()',
            });
        }
    }

    // Resource types

    private function auditResourceTypes(): void
    {
        $section = $this->sections['types'];
        $usedBy = [];
        // The 1.x $types, or types() once the Rector rules converted it
        foreach ($this->code->subclassesOf([V1::RESOURCE, 'Panneau\\Resources\\Resource']) as $resource) {
            foreach (Php::items($resource->staticProperty('types') ?? $resource->returned('types')) as $type) {
                $type = Php::className($type);
                if ($type !== null) {
                    $usedBy[$type][] = $resource->shortName();
                }
            }
        }
        $types = $this->code->subclassesOf([V1::RESOURCE_TYPE, V1::RESOURCE_TYPE_CONTRACT, ...LaravelFolklore::BLOCK_TYPE_BASES]);
        $bases = array_filter(array_map(fn (PhpClass $type): ?string => $type->parent, $types));
        foreach ($types as $class) {
            // A concrete base of other types (shared fields, a placements resolver): it extends
            // a 1.x class, so it moves by hand with the types that extend it
            if (! $class->isAbstract() && ! isset($usedBy[$class->name]) && in_array($class->name, $bases, true)
                && $this->code->isA($class->name, [V1::RESOURCE_TYPE])) {
                $this->listedFiles[] = $class->file;
                $count = count(array_keys($bases, $class->name, true));
                $section->add(
                    $class->shortName()." (base of {$count} ".Str::plural('type', $count).')',
                    'manual: a 1.x base class: its shared fields go to the types that extend it',
                    $class->location(),
                );

                continue;
            }
            // Other bases of types, and helpers that implement the contract, aren't types
            if ($class->isAbstract() || (! isset($usedBy[$class->name])
                && (in_array($class->name, $bases, true) || ! $this->code->isA($class->name, [V1::RESOURCE_TYPE])))) {
                continue;
            }
            $this->listedFiles[] = $class->file;
            $id = Php::value($class->returned('id'));
            $resources = $usedBy[$class->name] ?? [];
            $isBlock = $this->isBlockType($class->name);
            $finding = $section->add(
                $class->shortName().(is_string($id) ? " ({$id})" : '').($resources !== [] ? ' of '.implode(', ', $resources) : ''),
                $isBlock ? 'manual: '.LaravelFolklore::blockTypeTarget($this->code->isA($class->name, LaravelFolklore::BLOCK_TYPE_BASES), LaravelFolklore::isRequiredBy($this->code->basePath)) : 'a subclass of Panneau\\Resources\\ResourceType: the Rector rules convert it',
                $class->location(),
            );
            $fields = $class->returned('fields');
            if ($fields instanceof Expr\Array_) {
                $finding->add(count($fields->items).' '.Str::plural('field', count($fields->items)), 'fields of the type');
            }
            foreach (Php::items($class->staticProperty('settings')) as $key => $setting) {
                $finding->add("\$settings['{$key}'] = {$this->describe($setting)}", $key === 'canCreate' ? ($isBlock ? 'the create ability of the policy' : 'canCreate() of the type') : 'manual: settings()');
            }
            foreach (array_diff($class->staticProperties(), ['settings']) as $property) {
                $finding->add("\${$property}", match (true) {
                    $isBlock && in_array($property, ['jsonResource', 'jsonCollection'], true) => 'toItem() of the resource',
                    $property === 'jsonResource' => 'toItem() of the type',
                    $property === 'jsonCollection' => 'nothing: lists serialize each item like a single item',
                    $property === 'repository' => 'manual: the repository() of the resource serves every type',
                    default => 'manual: not a 1.x property',
                });
            }
        }
    }

    /**
     * Whether a 1.x type is a block type, which becomes a `BlockType` of a repeater rather than a
     * resource type, as `ResourceTypesRector` tells them apart.
     */
    private function isBlockType(string $class): bool
    {
        return preg_match(V1::BLOCK_TYPE_PATTERN, class_basename($class)) === 1
            || $this->code->isA($class, LaravelFolklore::BLOCK_TYPE_BASES);
    }

    // Fields

    private function auditFields(): void
    {
        $section = $this->sections['fields'];
        $known = array_keys($this->fields);
        $groups = [];
        foreach ($this->code->subclassesOf($known) as $class) {
            $base = $this->fieldBase($class->name);
            if ($base === null) {
                continue;
            }
            [$component, $target, $group] = $this->fields[$base];
            $ownComponent = $this->fieldComponent($class->name);
            $builtIn = match ($base) {
                'Panneau\\Fields\\Fields', 'Panneau\\Fields\\Item' => $this->groupTarget($class),
                'Panneau\\Fields\\Url', 'Panneau\\Fields\\UrlLocalized' => $this->urlTarget($class, $base),
                default => null,
            };
            if ($builtIn !== null) {
                $target = $builtIn;
            } elseif ($base === V1::LOCALIZED_FIELD) {
                $target = $this->localizedTarget($class);
                if ($ownComponent !== null && $ownComponent !== 'localized' && ! str_starts_with($target, 'manual')) {
                    $target = "manual: {$target}; its component {$ownComponent} needs a JS plugin";
                }
            } elseif ($base === V1::FIELD) {
                $target = 'manual: a built-in type, or a field type with a JS plugin ('.($ownComponent ?? '?').')';
            } elseif ($ownComponent !== null && $ownComponent !== $component && ! in_array($ownComponent, ['fields', 'item', 'items'], true)) {
                $target = 'manual: '.preg_replace('/ \\(.*\\)$/', '', $target)."; its component {$ownComponent} needs a JS plugin";
            }
            $groups[$group][] = [$class, $base, $ownComponent ?? $component, $target];
        }

        foreach ([...V1::FIELD_GROUPS, LaravelFolklore::GROUP] as $group) {
            foreach ($groups[$group] ?? [] as [$class, $base, $component, $target]) {
                $parent = (string) $class->parent;
                $extends = class_basename($parent) === $class->shortName() ? $parent : class_basename($parent);
                if ($parent !== $base) {
                    $extends .= ' → '.(in_array(class_basename($base), [$class->shortName(), class_basename($parent)], true) ? $base : class_basename($base));
                }
                $section->add(
                    sprintf('%s extends %s (%s)', $class->shortName(), $extends, $component === '' ? '?' : $component),
                    $target,
                    $class->location(),
                );
            }
        }

        $uses = $this->sections['field-uses'];
        $counts = [];
        foreach ($this->sourceFiles() as $file) {
            foreach ([...$this->code->find($file, Expr\StaticCall::class), ...$this->code->find($file, Expr\New_::class)] as $node) {
                $class = $node->class instanceof Node\Name ? $node->class->toString() : null;
                // Classes that 5.x has under the same name (Text, Select…) are left out: once
                // converted, they would still be counted
                if ($class !== null && isset($this->fields[$class]) && ! in_array($class, [V1::FIELD, V1::LOCALIZED_FIELD], true)
                    && ! (str_starts_with($class, 'Panneau\\Fields\\') && class_exists($class))
                    && ($node instanceof Expr\New_ || ($node->name instanceof Node\Identifier && $node->name->toString() === 'make'))) {
                    $counts[$class] = ($counts[$class] ?? 0) + 1;
                }
            }
        }
        ksort($counts);
        foreach ($counts as $class => $count) {
            $uses->add(class_basename($class).' ×'.$count.' ('.$this->fields[$class][0].')', $this->fields[$class][1]);
        }
        $this->auditFieldMethods($uses);
        $this->auditPasswords($uses);
        $this->auditKeptFields($uses);
        $this->auditPhones($uses);
        $this->auditRangesAndAmounts($uses);
    }

    /**
     * The `Tel` fields whose column `panneau.phones.columns` doesn't name: 5.x keeps numbers in
     * E.164, and the forms refuse those that 1.x kept as typed until `panneau:convert-phones`
     * converts them. A `Telephone` that Rector converted is no longer counted with the 1.x
     * fields, so this is the reminder that stays until the deployment (#356). A column is named
     * by its name (`contacts.phone`) or the last key of its path in JSON (`orders.data:contact.phone`).
     */
    private function auditPhones(Section $uses): void
    {
        $columns = Php::get($this->config, 'phones.columns');
        if ($columns !== null && ! $columns instanceof Expr\Array_) {
            // Not a literal: its columns can't be read
            return;
        }
        $named = [];
        foreach (Php::items($columns) as $key => $value) {
            $column = is_string($key) ? $key : Php::value($value);
            if (is_string($column)) {
                $path = explode(':', $column, 2);
                $named[] = Str::afterLast($path[0], '.');
                if (isset($path[1])) {
                    $named[] = Str::afterLast($path[1], '.');
                }
            }
        }
        foreach ($this->sourceFiles() as $file) {
            foreach ([...$this->code->find($file, Expr\StaticCall::class), ...$this->code->find($file, Expr\New_::class)] as $call) {
                $make = $call instanceof Expr\StaticCall;
                if (! $call->class instanceof Node\Name || $call->class->toString() !== 'Panneau\\Fields\\Tel'
                    || ($make && ! ($call->name instanceof Node\Identifier && $call->name->toString() === 'make'))) {
                    continue;
                }
                $name = Php::value(Php::args($call)[0]->value ?? null);
                if (is_string($name) && in_array($name, $named, true)) {
                    continue;
                }
                $uses->add(
                    sprintf('%s(%s) without its column in panneau.phones.columns', $make ? 'Tel::make' : 'new Tel', Php::describe(Php::args($call)[0]->value ?? null, 30)),
                    'manual: Tel values are in E.164 (+15145550199): list its column in panneau.phones.columns, then run panneau:convert-phones (--dry-run -v first), or its forms refuse the numbers kept as typed',
                    $file.':'.$call->getStartLine(),
                );
            }
        }
    }

    /**
     * The fields that 5.x keeps as one value of a type it didn't have: two date fields of a file
     * named as the start and the end of a range (`starts_at` and `ends_at`) become a `DateRange`,
     * and a `Number` with a currency in its strings (a `$` suffix) a `Money`. Both keep their
     * values in other columns or units, so neither is automatic.
     */
    private function auditRangesAndAmounts(Section $uses): void
    {
        foreach ($this->sourceFiles() as $file) {
            $dates = [];
            foreach ($this->code->find($file, Expr\StaticCall::class) as $call) {
                $class = $call->class instanceof Node\Name ? class_basename($call->class->toString()) : null;
                $name = Php::value(Php::args($call)[0]->value ?? null);
                if (in_array($class, ['Date', 'DateTime'], true) && $call->name instanceof Node\Identifier
                    && $call->name->toString() === 'make' && is_string($name)) {
                    $dates[$name] = [$class, $call->getStartLine()];
                }
            }
            foreach ($dates as $start => [$class, $line]) {
                $end = self::rangeEnd($start, array_keys($dates));
                if ($end !== null) {
                    $uses->add(
                        sprintf("%s::make('%s') and %s::make('%s')", $class, $start, $dates[$end][0], $end),
                        V1::DATE_RANGE_TARGET,
                        $file.':'.$line,
                    );
                }
            }

            foreach ($this->code->find($file, Expr\MethodCall::class) as $call) {
                $root = $call;
                $strings = [];
                while ($root instanceof Expr\MethodCall) {
                    foreach (Php::args($root) as $arg) {
                        foreach ((new NodeFinder)->findInstanceOf($arg->value, String_::class) as $string) {
                            $strings[] = $string->value;
                        }
                    }
                    $root = $root->var;
                }
                // The outermost call of a chain: the others are part of it
                if (! $root instanceof Expr\StaticCall || ! $root->class instanceof Node\Name
                    || class_basename($root->class->toString()) !== 'Number' || $this->isInnerCall($file, $call)) {
                    continue;
                }
                if (preg_grep(V1::CURRENCY_MARKER, $strings) !== []) {
                    $uses->add(
                        sprintf('Number::make(%s) with a currency', Php::describe(Php::args($root)[0]->value ?? null, 30)),
                        V1::MONEY_TARGET,
                        $file.':'.$root->getStartLine(),
                    );
                }
            }
        }
    }

    /**
     * The name of the date field that ends the range a name starts (`ends_at` for `starts_at`),
     * among the names of a file.
     *
     * @param  list<string>  $names
     */
    private static function rangeEnd(string $start, array $names): ?string
    {
        $words = explode('_', Str::snake($start));
        $index = array_search(true, array_map(fn (string $word): bool => in_array($word, V1::RANGE_STARTS, true), $words), true);
        if ($index === false) {
            return null;
        }
        foreach ($names as $name) {
            $other = explode('_', Str::snake($name));
            if (count($other) === count($words) && in_array($other[$index], V1::RANGE_ENDS, true)
                && array_diff_key($other, [$index => true]) === array_diff_key($words, [$index => true])) {
                return $name;
            }
        }

        return null;
    }

    /**
     * Whether a method call is the receiver of another one of the file: a link inside a chain.
     */
    private function isInnerCall(string $file, Expr\MethodCall $call): bool
    {
        foreach ($this->code->find($file, Expr\MethodCall::class) as $other) {
            if ($other->var === $call) {
                return true;
            }
        }

        return false;
    }

    /**
     * The 1.x builder methods called on a field class that 5.x has under the same name
     * (`Text::make('x')->withTransLabel('…')`), which the count of 1.x fields leaves out: they
     * throw an undefined method once called (#365). Every PSR-4 file is read: before the Rector
     * rules, those of `app/Panneau` are listed too; after, those the rules didn't reach. One
     * finding by chain. The 5.x getter `isRequired()` is told apart from the 1.x method: given a
     * `FormMode`, or in a chain that already calls a method 1.x fields don't have
     * (`readOnly()->isRequired()`).
     */
    private function auditFieldMethods(Section $uses): void
    {
        foreach ($this->sourceFiles() as $file) {
            foreach ($this->code->find($file, Expr\MethodCall::class) as $call) {
                if ($this->isInnerCall($file, $call)) {
                    continue;
                }
                $methods = [];
                $isFiveX = false;
                $root = $call;
                while ($root instanceof Expr\MethodCall) {
                    $name = $this->callName($root);
                    if ($name === 'isRequired' && array_filter(Php::args($root), fn (Arg $arg): bool => $arg->value instanceof Expr\ClassConstFetch
                        && $arg->value->class instanceof Node\Name && class_basename($arg->value->class->toString()) === 'FormMode') !== []) {
                        $isFiveX = true;
                    } elseif ($name !== null && isset(V1::FIELD_METHODS[$name])) {
                        array_unshift($methods, $name);
                    }
                    $isFiveX = $isFiveX || ($name !== null && in_array($name, self::fiveXFieldMethods(), true));
                    $root = $root->var;
                }
                if ($isFiveX) {
                    // isRequired() is then the 5.x getter
                    $methods = array_values(array_diff($methods, ['isRequired']));
                }
                $class = ($root instanceof Expr\StaticCall || $root instanceof Expr\New_) && $root->class instanceof Node\Name ? $root->class->toString() : null;
                if ($methods === [] || $class === null || ! str_starts_with($class, 'Panneau\\Fields\\') || ! class_exists($class)
                    || ($root instanceof Expr\StaticCall && $this->callName($root) !== 'make')) {
                    continue;
                }
                $targets = array_map(fn (string $method): string => V1::FIELD_METHODS[$method][0] !== null ? V1::FIELD_METHODS[$method][0].'()' : 'removed', array_unique($methods));
                $uses->add(
                    sprintf('%s(%s) calls %s', $root instanceof Expr\New_ ? 'new '.class_basename($class) : class_basename($class).'::make', Php::describe(Php::args($root)[0]->value ?? null, 30), implode(', ', array_map(fn (string $method): string => $method.'()', array_unique($methods)))),
                    'manual: 1.x builder methods, which 5.x fields don\'t have or use otherwise ('.implode(', ', $targets).'): run the Rector rules on this file, or convert them by hand',
                    $file.':'.$root->getStartLine(),
                );
            }
        }
    }

    /**
     * The 5.x methods that replace 1.x builder methods and that 1.x fields don't have (`help`,
     * `readOnly`…): they make a chain 5.x code. 1.x fields have `label()`, `required()` and others
     * as getters, so those tell nothing.
     *
     * @return list<string>
     */
    private static function fiveXFieldMethods(): array
    {
        return array_values(array_diff(array_unique(array_filter(array_column(V1::FIELD_METHODS, 0))), V1::FIELD_GETTERS));
    }

    /**
     * Whether an expression is the URL generator of the framework, on which 1.x registered
     * `resourceRoute()`: `url()`, `URL::`, `app('url')`, a `$url` variable, or a parameter typed so.
     */
    private function isUrlGenerator(string $file, Node $expr): bool
    {
        return $this->isFacade($expr, 'URL')
            || ($expr instanceof Expr\FuncCall && $this->callName($expr) === 'url' && $this->hasNoArguments($expr))
            || $this->isAppBinding($expr, 'url')
            || ($expr instanceof Expr\Variable && $expr->name === 'url')
            || $this->isTyped($file, $expr, ['Illuminate\\Routing\\UrlGenerator', 'Illuminate\\Contracts\\Routing\\UrlGenerator']);
    }

    /**
     * Whether an expression is the request of the framework, on which 1.x registered `resource()`:
     * `request()`, `Request::`, `app('request')`, a parameter typed with its `Request` (or a form
     * request), or a `$request` typed with no other class.
     */
    private function isRequest(string $file, Node $expr): bool
    {
        return $this->isFacade($expr, 'Request')
            || ($expr instanceof Expr\FuncCall && $this->callName($expr) === 'request' && $this->hasNoArguments($expr))
            || $this->isAppBinding($expr, 'request')
            || $this->isTyped($file, $expr, ['Illuminate\\Http\\Request', 'Illuminate\\Foundation\\Http\\FormRequest'], 'request');
    }

    /**
     * Whether an expression is a route of the framework, on which 1.x registered `resource()`:
     * the `route()` of its request, `Route::current()`, a parameter typed with its `Route`, or a
     * `$route` typed with no other class.
     */
    private function isRoute(string $file, Node $expr): bool
    {
        if (($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall) && $this->callName($expr) === 'route' && $this->hasNoArguments($expr)) {
            return $this->isRequest($file, $expr->var);
        }
        if ($expr instanceof Expr\StaticCall) {
            return $this->isFacade($expr->class, 'Route') && in_array($this->callName($expr), ['current', 'getCurrentRoute'], true);
        }

        return $this->isTyped($file, $expr, ['Illuminate\\Routing\\Route'], 'route');
    }

    /**
     * Whether a class name is a facade of the framework, imported or by its global alias.
     */
    private function isFacade(Node $class, string $facade): bool
    {
        return $class instanceof Node\Name && in_array($class->toString(), ['Illuminate\\Support\\Facades\\'.$facade, $facade], true);
    }

    /**
     * Whether an expression resolves a binding of the container: `app('request')`, `resolve('request')`.
     */
    private function isAppBinding(Node $expr, string $id): bool
    {
        return $expr instanceof Expr\FuncCall && in_array($this->callName($expr), ['app', 'resolve'], true)
            && Php::value(Php::args($expr)[0]->value ?? null) === $id;
    }

    /**
     * Whether a variable holds one of these classes: a parameter of the innermost function around
     * it typed with one of them, or a class of the project that extends one. A variable of the
     * conventional name (`$request`, `$route`) counts too, unless it is typed with another class:
     * the API resources of Laravel 9 and earlier take an untyped `toArray($request)`.
     *
     * @param  list<string>  $classes
     */
    private function isTyped(string $file, Node $expr, array $classes, ?string $conventional = null): bool
    {
        if (! $expr instanceof Expr\Variable || ! is_string($expr->name)) {
            return false;
        }
        // No parameter of that name: a local variable, which only its name tells
        $types = [];
        $span = PHP_INT_MAX;
        foreach ($this->code->find($file, Node\FunctionLike::class) as $function) {
            if ($function->getStartLine() > $expr->getStartLine() || $function->getEndLine() < $expr->getEndLine()
                || $function->getEndLine() - $function->getStartLine() >= $span) {
                continue;
            }
            foreach ($function->getParams() as $param) {
                if ($param->var instanceof Expr\Variable && $param->var->name === $expr->name) {
                    $types = $this->typeNames($param->type);
                    $span = $function->getEndLine() - $function->getStartLine();
                }
            }
        }
        // A type without a class (string): not the framework's
        if ($types === null) {
            return false;
        }
        // No type at all: only its name tells
        if ($types === []) {
            return $expr->name === $conventional;
        }

        foreach ($types as $type) {
            if (in_array($type, $classes, true) || $this->code->isA($type, $classes)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The class names of a parameter's type, unwrapping `?Request` and `Request|Foo`: an empty
     * list for a parameter without a type, null for a type without a class (`string`).
     *
     * @return list<string>|null
     */
    private function typeNames(?Node $type): ?array
    {
        if ($type === null) {
            return [];
        }
        if ($type instanceof Node\NullableType) {
            return $this->typeNames($type->type);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $names = array_merge(...array_map(fn (Node $part): array => $this->typeNames($part) ?? [], $type->types));

            return $names === [] ? null : $names;
        }

        return $type instanceof Node\Name ? [$type->toString()] : null;
    }

    /**
     * Whether a call is made without arguments: not a first-class callable (`url(...)`), whose
     * getArgs() fails (#184).
     */
    private function hasNoArguments(Expr\CallLike $call): bool
    {
        return ! $call->isFirstClassCallable() && Php::args($call) === [];
    }

    /**
     * The uses of a field class of laravel-folklore that keeps its name and gets calls in 1.x
     * code (`PageSlug`, `->localized(false)`), without those calls: the Rector
     * rules add them in a file of 1.x code only, and leave a TODO in a file that is neither 1.x
     * nor 5.x; a file of 5.x code is left out. Calling the methods, with any arguments, settles it (#364).
     */
    private function auditKeptFields(Section $uses): void
    {
        $kept = LaravelFolklore::callsOfKeptFields();
        if ($kept === []) {
            return;
        }
        foreach ($this->sourceFiles() as $file) {
            // 5.x code says what it wants: the Rector rules leave it alone too
            if (V1::isFiveXCode((string) $this->code->read($file))) {
                continue;
            }
            foreach ([...$this->code->find($file, Expr\StaticCall::class), ...$this->code->find($file, Expr\New_::class)] as $call) {
                $class = $call->class instanceof Node\Name ? $call->class->toString() : null;
                $make = $call instanceof Expr\StaticCall;
                if ($class === null || ! isset($kept[$class]) || ($make && $this->callName($call) !== 'make')) {
                    continue;
                }
                // The methods called on it: each call of its chain
                $methods = [];
                foreach ($this->code->find($file, Expr\MethodCall::class) as $method) {
                    $root = $method->var;
                    while ($root instanceof Expr\MethodCall) {
                        $root = $root->var;
                    }
                    if ($root === $call) {
                        $methods[] = $this->callName($method);
                    }
                }
                $missing = array_values(array_diff($kept[$class], $methods));
                if ($missing === []) {
                    continue;
                }
                $name = Php::describe(Php::args($call)[0]->value ?? null, 30);
                $uses->add(
                    sprintf('%s without %s', $make ? class_basename($class)."::make({$name})" : 'new '.class_basename($class)."({$name})", implode(', ', array_map(fn (string $method): string => $method.'()', $missing))),
                    'manual: '.(LaravelFolklore::conversion($class)->target ?? $class),
                    $file.':'.$call->getStartLine(),
                );
            }
        }
    }

    /**
     * The `Password` fields (`Password::make()`, `new Password()`) without `hashed()`: 5.x hashes
     * the password in the field, and 1.x left it to the repository, which would hash it twice.
     * Saying `hashed()` or `hashed(false)` settles it, so a converted project isn't listed.
     * Rector only converts `app/Panneau`.
     */
    private function auditPasswords(Section $uses): void
    {
        foreach ($this->sourceFiles() as $file) {
            $hashed = [];
            foreach ($this->code->find($file, Expr\MethodCall::class) as $call) {
                if ($call->name instanceof Node\Identifier && $call->name->toString() === 'hashed') {
                    $root = $call->var;
                    while ($root instanceof Expr\MethodCall) {
                        $root = $root->var;
                    }
                    $hashed[spl_object_id($root)] = true;
                }
            }
            foreach ([...$this->code->find($file, Expr\StaticCall::class), ...$this->code->find($file, Expr\New_::class)] as $call) {
                $make = $call instanceof Expr\StaticCall;
                if (! $call->class instanceof Node\Name || $call->class->toString() !== 'Panneau\\Fields\\Password'
                    || ($make && ! ($call->name instanceof Node\Identifier && $call->name->toString() === 'make'))
                    || isset($hashed[spl_object_id($call)])) {
                    continue;
                }
                $name = Php::describe(Php::args($call)[0]->value ?? null, 30);
                $uses->add(
                    ($make ? "Password::make({$name})" : "new Password({$name})").' without hashed()',
                    '->hashed(false) when the repository hashes the password, as in 1.x; ->hashed() when the field does',
                    $file.':'.$call->getStartLine(),
                );
            }
        }
    }

    /**
     * The 5.x type of a 1.x group (`Fields`, or an `Item` with fields) whose fields make a link
     * (a URL and a label, and maybe a new tab toggle) or a postal address (a street, a city and a
     * postal code). Null for the others, which become a `Group`.
     */
    private function groupTarget(PhpClass $class): ?string
    {
        $fields = $this->declaredFields($class);
        $find = fn (string $pattern): ?string => array_values(array_filter(array_keys($fields), fn (string $name): bool => preg_match($pattern, $name) === 1))[0] ?? null;

        $url = $find(self::LINK_URL);
        $label = $find(self::LINK_LABEL);
        if ($url !== null && $label !== null) {
            $newTab = $find(self::LINK_NEW_TAB);
            $localized = str_contains($fields[$url], 'Localized');

            return sprintf(
                'manual: Link%s, a built-in type: convert the values to { type: "url", url, label%s }%s',
                $localized ? '->localized()' : '',
                $newTab !== null ? ', newTab' : '',
                $localized ? '; a URL per locale makes a localized link, whose label is a string' : ', the label a string per locale',
            ).sprintf(' (from %s)', implode(', ', array_filter([$label, $url, $newTab])));
        }

        $street = $find(self::ADDRESS_STREET);
        $city = $find(self::ADDRESS_CITY);
        $postalCode = $find(self::ADDRESS_POSTAL_CODE);
        if ($street !== null && $city !== null && $postalCode !== null) {
            return sprintf(
                'manual: Address, a built-in type: its value is { street, unit, city, region, postalCode, country } (from %s); convert the values with panneau:convert-addresses, a source column:path.in.json for each part',
                implode(', ', [$street, $city, $postalCode]),
            );
        }

        return null;
    }

    /**
     * The 5.x type of a subclass of the 1.x `Url` that accepts `mailto:` links, or turns off
     * the `url` rule: a `Link` with the `email` type. Null for the others.
     */
    private function urlTarget(PhpClass $class, string $base): ?string
    {
        $mailto = false;
        foreach ($class->find(String_::class) as $string) {
            $mailto = $mailto || str_contains(strtolower($string->value), 'mailto');
        }
        $rules = $class->method('rules');
        $checksUrls = $rules === null || (new NodeFinder)->findFirst(
            $rules->stmts ?? [],
            fn (Node $node): bool => $node instanceof String_ && preg_match('/(^|\|)url(:|\||$)/', $node->value) === 1,
        ) !== null;
        if (! $mailto && $checksUrls) {
            return null;
        }

        return "manual: Link->types(['url', 'email']), a built-in type: mailto: links are email links, checked as such. Convert the values to { type: \"url\" or \"email\", url }"
            .($base === 'Panneau\\Fields\\UrlLocalized' ? '; a URL per locale makes a localized link' : '');
    }

    /**
     * The fields that the `fields()` of a class of the project, or of its nearest ancestor that
     * declares one, makes: their class, by name.
     *
     * @return array<string, string>
     */
    private function declaredFields(PhpClass $class): array
    {
        foreach ([$class->name, ...$this->code->ancestors($class->name)] as $name) {
            $method = $this->code->class($name)?->method('fields');
            if ($method === null) {
                continue;
            }
            $fields = [];
            $calls = (new NodeFinder)->find($method->stmts ?? [], fn (Node $node): bool => ($node instanceof Expr\New_ && $node->class instanceof Node\Name)
                || ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier && $node->name->toString() === 'make'));
            foreach ($calls as $call) {
                if (! $call instanceof Expr\New_ && ! $call instanceof Expr\StaticCall) {
                    continue;
                }
                $field = Php::args($call)[0]->value ?? null;
                if ($field instanceof String_ && $call->class instanceof Node\Name) {
                    $fields[$field->value] = $call->class->toString();
                }
            }

            return $fields;
        }

        return [];
    }

    /**
     * The nearest field class of 1.x or of laravel-folklore 1.1 that a class extends.
     */
    private function fieldBase(string $class): ?string
    {
        foreach ($this->code->ancestors($class) as $ancestor) {
            if (isset($this->fields[$ancestor])) {
                return $ancestor;
            }
        }

        return null;
    }

    /**
     * The component a field class sends to the JS, when it or a parent in the project returns a
     * literal from component().
     */
    private function fieldComponent(string $name): ?string
    {
        foreach ([$name, ...$this->code->ancestors($name)] as $class) {
            $component = $this->code->class($class)?->returnedString('component');
            if ($component !== null) {
                return $component;
            }
        }

        return null;
    }

    private function localizedTarget(PhpClass $class): string
    {
        foreach ([$class->name, ...$this->code->ancestors($class->name)] as $name) {
            $method = $this->code->class($name)?->method('field');
            if ($method === null) {
                continue;
            }
            $finder = new NodeFinder;
            $node = $finder->findFirst($method->stmts ?? [], fn (Node $node): bool => ($node instanceof Expr\New_ && $node->class instanceof Node\Name)
                || ($node instanceof Expr\StaticCall && $node->class instanceof Node\Name && $node->name instanceof Node\Identifier && $node->name->toString() === 'make'));
            $inner = $node instanceof Expr\New_ || $node instanceof Expr\StaticCall ? $node->class->toString() : null;
            if ($inner === null) {
                break;
            }
            $base = isset($this->fields[$inner]) ? $inner : $this->fieldBase($inner);
            if ($base === null || $base === V1::FIELD) {
                return 'manual: the field of field() ('.class_basename($inner).'), ->localized()';
            }
            $target = (string) preg_replace('/ \\(.*\\)$/', '', $this->fields[$base][1]).'->localized()';
            $component = $this->fieldComponent($inner);
            if ($component !== null && $component !== $this->fields[$base][0]) {
                return "manual: {$target}; the component {$component} of ".class_basename($inner).' needs a JS plugin';
            }

            return $target;
        }

        return 'manual: the field of field(), ->localized()';
    }

    // Controllers

    private function auditControllers(): void
    {
        $section = $this->sections['controllers'];
        $usedBy = [];
        foreach ($this->code->subclassesOf([V1::RESOURCE]) as $resource) {
            $controller = Php::className($resource->staticProperty('controller'));
            if ($controller !== null) {
                $usedBy[$controller][] = $resource->shortName();
            }
        }
        foreach ($this->code->subclassesOf([V1::RESOURCE_CONTROLLER]) as $class) {
            $this->listedFiles[] = $class->file;
            $resources = $usedBy[$class->name] ?? [];
            $finding = $section->add(
                $class->shortName().($resources !== [] ? ' of '.implode(', ', $resources) : ''),
                'hooks of the resource and actions, then delete it',
                $class->location(),
            );
            foreach ($class->methods() as $method) {
                $node = $class->method($method);
                $finding->add($method.'()', V1::CONTROLLER_METHODS[$method] ?? ($node?->isPublic()
                    ? 'manual: an action of the resource, or a page of a plugin'
                    : 'manual: a hook of the resource'), $class->file.':'.$node?->getStartLine());
            }
        }
    }

    // Routes

    private function auditRoutes(): void
    {
        $section = $this->sections['routes'];
        $stmts = $this->code->parse(self::ROUTES);
        if ($stmts === null) {
            return;
        }
        $calls = $this->code->find(self::ROUTES, Expr\CallLike::class);
        $names = array_map(fn (Expr\CallLike $call): ?string => $this->callName($call), $calls);
        $this->routesShape = match (true) {
            in_array('router', $names, true) => '1.x',
            in_array('routes', $names, true) => '5.x',
            default => 'other',
        };
        if ($this->routesShape !== '1.x') {
            return;
        }

        foreach ($calls as $call) {
            $name = $this->callName($call);
            if ($name === 'auth' && $call instanceof Expr\MethodCall && $this->callName($call->var) === 'router') {
                $this->usesPanneauLogin = true;
                $section->add('Panneau::router()->auth(): the login page of Panneau', "manual: 'auth.mode' => 'panneau' for Panneau's login page (email and password only, for now), or 'auth.login_url' to a login page of the site", self::ROUTES.':'.$call->getStartLine());
            }
            if ($name === 'resources' && $call instanceof Expr\MethodCall && $this->callName($call->var) === 'router') {
                $section->add('Panneau::router()->resources()', 'Panneau::routes()', self::ROUTES.':'.$call->getStartLine());
            }
            if ($name === 'middleware') {
                foreach (Php::args($call) as $arg) {
                    foreach ($this->middlewareNames($arg->value) as $middleware) {
                        $this->auditMiddleware($section, $middleware, self::ROUTES.':'.$call->getStartLine());
                    }
                }
            }
            if (in_array($name, self::ROUTE_VERBS, true) && $this->isRouteCall($call)) {
                $this->auditRoute($section, $call);
            }
        }
        if (str_contains($this->code->read(self::ROUTES) ?? '', 'name_prefix')) {
            $section->add('route names with panneau.routes.name_prefix', 'nothing: the 5.x routes are named panneau.app and panneau.api.*', self::ROUTES);
        }
    }

    /**
     * Where the project loads routes/panneau.php itself, outside its Panneau provider:
     * `bootstrap/app.php` (`withRouting(using: ...)`), a route provider, another routes file.
     * The provider that `--upgrade` writes loads it too, and `panneau.domain` replaces the
     * domain such a line mounts the routes on (#196).
     */
    private function auditRoutesLoaders(): void
    {
        $section = $this->sections['routes'];
        $finder = new NodeFinder;
        foreach (['bootstrap/app.php', ...$this->code->phpFiles(['app/Providers', 'routes'])] as $file) {
            if ($file === self::ROUTES || str_contains(basename($file), 'Panneau')
                || ! str_contains($this->code->read($file) ?? '', self::ROUTES)) {
                continue;
            }
            $lines = [];
            foreach ($this->code->find($file, Expr\CallLike::class) as $call) {
                if ($call instanceof Expr\New_ || ! in_array($this->callName($call), ['group', 'loadRoutesFrom'], true)) {
                    continue;
                }
                $loads = $finder->findFirst(
                    array_map(fn (Arg $arg): Expr => $arg->value, Php::args($call)),
                    fn (Node $node): bool => $node instanceof String_ && str_contains($node->value, self::ROUTES),
                );
                if ($loads === null || isset($lines[$call->getStartLine()])) {
                    continue;
                }
                $lines[$call->getStartLine()] = true;
                $domain = $this->routesDomain($call);
                $section->add(
                    $file.' loads '.self::ROUTES.($domain !== null ? ' on the domain '.$domain : ''),
                    'manual: remove the line, the service provider loads '.self::ROUTES
                        .($domain !== null ? ", and set 'domain' => {$domain} in ".self::CONFIG : '')
                        .'; as long as the routes call Panneau::router(), the app boots only for panneau:install --upgrade',
                    $file.':'.$call->getStartLine(),
                );
            }
        }
    }

    /**
     * The domain a call that loads routes mounts them on: `Route::domain(…)->group(…)`, or
     * `Route::group(['domain' => …], …)`.
     */
    private function routesDomain(Expr\CallLike $call): ?string
    {
        foreach (Php::args($call) as $arg) {
            if ($arg->value instanceof Expr\Array_ && ($domain = Php::get($arg->value, 'domain')) !== null) {
                return Php::describe($domain);
            }
        }
        $var = $call instanceof Expr\MethodCall ? $call->var : null;
        while ($var instanceof Expr\MethodCall || $var instanceof Expr\StaticCall) {
            $domain = Php::args($var)[0]->value ?? null;
            if ($this->callName($var) === 'domain' && $domain !== null) {
                return Php::describe($domain);
            }
            $var = $var instanceof Expr\MethodCall ? $var->var : null;
        }

        return null;
    }

    private function auditMiddleware(Section $section, string $middleware, string $location): void
    {
        if ($section->find("middleware {$middleware}") !== null) {
            return;
        }
        if ($middleware === 'web') {
            $section->add("middleware {$middleware}", "'middleware' in config/panneau.php", $location);

            return;
        }
        if ($middleware === 'auth' || str_starts_with($middleware, 'auth:') || str_ends_with($middleware, '\\Authenticate')) {
            if (str_starts_with($middleware, 'auth:')) {
                $this->guard = explode(',', substr($middleware, 5))[0];
            }
            $section->add("middleware {$middleware}", 'panneau.auth, on '.(str_starts_with($middleware, 'auth:') ? 'the guard '.$this->guard : 'the default guard'), $location);

            return;
        }
        if (str_starts_with($middleware, 'can:') || str_starts_with($middleware, 'guest')) {
            $section->add("middleware {$middleware}", str_starts_with($middleware, 'can:') ? 'the viewPanneau gate' : 'nothing', $location);

            return;
        }
        if (str_ends_with($middleware, 'DispatchHandlingRequestEvent')) {
            $section->add("middleware {$middleware}", 'nothing: 5.x has no serving event', $location);

            return;
        }
        if (! in_array($middleware, $this->middleware, true)) {
            $this->middleware[] = $middleware;
        }
        $section->add("middleware {$middleware}", "'middleware' in config/panneau.php, if the admin still needs it", $location);
    }

    /**
     * @return list<string>
     */
    private function middlewareNames(Expr $expr): array
    {
        if ($expr instanceof Expr\Array_) {
            return array_merge(...array_map(fn (Expr $item): array => $this->middlewareNames($item), array_values(Php::items($expr))));
        }
        if ($expr instanceof Expr\BinaryOp\Concat) {
            $left = Php::value($expr->left);

            return is_string($left) ? [$left.Php::describe($expr->right)] : [];
        }
        $value = Php::className($expr) ?? Php::value($expr);

        return is_string($value) ? [$value] : [];
    }

    private function auditRoute(Section $section, Expr\CallLike $call): void
    {
        $name = (string) $this->callName($call);
        $args = array_map(fn (Arg $arg): Expr => $arg->value, Php::args($call));
        if ($name === 'match') {
            array_shift($args);
        }
        $uri = Php::value($args[0] ?? null);
        $action = $args[1] ?? null;
        $handler = match (true) {
            $action instanceof Expr\Closure, $action instanceof Expr\ArrowFunction => 'a closure',
            $action instanceof Expr\Array_ => implode('@', array_map(fn (Expr $part): string => class_basename((string) (Php::className($part) ?? Php::value($part))), Php::items($action))),
            default => class_basename((string) (Php::className($action) ?? Php::value($action))),
        };
        $class = explode('@', $handler)[0];
        $target = isset(V1::GENERATED_CLASSES[$class])
            ? 'nothing: '.V1::GENERATED_CLASSES[$class]
            : 'manual: an action of a resource, or a page of a plugin';
        $section->add(strtoupper($name).' '.(is_string($uri) ? $uri : '?').' → '.$handler, $target, self::ROUTES.':'.$call->getStartLine());
    }

    private function isRouteCall(Expr $call): bool
    {
        while ($call instanceof Expr\MethodCall) {
            $call = $call->var;
        }

        return $call instanceof Expr\StaticCall && $call->class instanceof Node\Name
            && in_array($call->class->toString(), self::ROUTE_FACADES, true);
    }

    private function callName(Expr $call): ?string
    {
        $name = match (true) {
            $call instanceof Expr\MethodCall, $call instanceof Expr\StaticCall, $call instanceof Expr\NullsafeMethodCall => $call->name,
            $call instanceof Expr\FuncCall => $call->name,
            default => null,
        };

        return $name instanceof Node\Identifier || $name instanceof Node\Name ? $name->toString() : null;
    }

    private function auditRouteNames(): void
    {
        $section = $this->sections['route-names'];
        $prefix = Php::value(Php::get($this->config, 'routes.prefix'));
        $prefix = is_string($prefix) ? str_replace('/', '.', trim($prefix, '/')) : 'panneau';
        $target = 'manual: the 5.x routes are panneau.app and panneau.api.*';
        $own = $this->declaredRouteNames($prefix);
        $isOwn = function (string $name) use ($own): bool {
            foreach ($own as $declared) {
                if ($name === $declared || (str_ends_with($declared, '.') && str_starts_with($name, $declared))) {
                    return true;
                }
            }

            return false;
        };
        foreach ([...$this->sourceFiles(), ...$this->code->phpFiles(['routes', 'config'])] as $file) {
            // route(), to_route(), redirect()->route(), URL::route(), Redirect::route()
            foreach ($this->code->find($file, Expr\CallLike::class) as $call) {
                $function = $this->callName($call);
                if (! in_array($function, ['route', 'to_route'], true) || $call instanceof Expr\New_
                    || ($function === 'to_route' && ! $call instanceof Expr\FuncCall)) {
                    continue;
                }
                $name = Php::args($call)[0]->value ?? null;
                $value = $name instanceof String_ ? $name->value : ($name instanceof Expr\BinaryOp\Concat ? Php::value($name->left) : null);
                if (is_string($value) && str_starts_with($value, $prefix.'.') && ! $isOwn($value)) {
                    $section->add("{$function}('{$value}')", $target, $file.':'.$call->getStartLine());
                }
            }
        }
        foreach ($this->code->phpFiles(['resources/views'], '*.blade.php') as $file) {
            $this->grep($section, $file, '/(route|to_route)\(\s*[\'"]('.preg_quote($prefix, '/').'\.[^\'"]*)/', fn (array $match): string => "{$match[1]}('{$match[2]}')", $target, fn (array $match): bool => ! $isOwn($match[2]));
        }
    }

    /**
     * The route names, and name prefixes (ending with a dot), that the project's routes files
     * declare under the 1.x prefix: `->name()`, `Route::name()`, `->as()` and `'as' =>`. They
     * stay once 5.x is installed, unlike those of a 1.x routes/panneau.php, which `--upgrade`
     * replaces (#197). The prefix itself (`panneau.`) is left out.
     *
     * @return list<string>
     */
    private function declaredRouteNames(string $prefix): array
    {
        $names = [];
        foreach ($this->code->phpFiles(['routes']) as $file) {
            if ($file === self::ROUTES && $this->routesShape === '1.x') {
                continue;
            }
            foreach ($this->code->find($file, Expr\CallLike::class) as $call) {
                $first = in_array($this->callName($call), ['name', 'as'], true) ? (Php::args($call)[0]->value ?? null) : null;
                if ($first instanceof String_) {
                    $names[] = $first->value;
                }
            }
            foreach ($this->code->find($file, Node\ArrayItem::class) as $item) {
                if ($item->key instanceof String_ && $item->key->value === 'as' && $item->value instanceof String_) {
                    $names[] = $item->value->value;
                }
            }
        }

        return array_values(array_unique(array_filter(
            $names,
            fn (string $name): bool => str_starts_with($name, $prefix.'.') && $name !== $prefix.'.',
        )));
    }

    // Providers and resolvers

    private function auditProviders(): void
    {
        $section = $this->sections['providers'];
        $resolvers = [...LaravelFolklore::STATIC_SETTERS, ...V1::RESOLVERS];
        foreach ($this->code->subclassesOf(self::SERVICE_PROVIDERS) as $class) {
            $findings = [];
            foreach ($class->find(Expr\StaticCall::class) as $call) {
                $name = $call->class instanceof Node\Name ? $call->class->toString() : null;
                $method = $this->callName($call);
                if ($name === null || $method === null) {
                    continue;
                }
                $key = $name.'::'.$method;
                $location = $class->file.':'.$call->getStartLine();
                if ($key === V1::LOCALIZED_FIELD.'::setLocalesResolver') {
                    $findings[] = [class_basename($name).'::'.$method.'()', $this->auditLocalesResolver($call, $location), $location];
                } elseif (isset($resolvers[$key])) {
                    $findings[] = [class_basename($name).'::'.$method.'()', $resolvers[$key], $location];
                } elseif (in_array($name, self::PANNEAU_FACADES, true) && in_array($method, ['serving', 'router', 'resource'], true)) {
                    // resources() and routes() are 5.x's too: a 5.x provider calls them
                    $findings[] = ["Panneau::{$method}()", $method === 'serving' ? "nothing: 5.x has no serving event; Panneau's routes are named panneau.*" : 'manual: Panneau::resources() and Panneau::routes()', $location];
                } elseif ($method === 'policy' && in_array($name, ['Gate', 'Illuminate\\Support\\Facades\\Gate'], true)
                    && Php::className(Php::args($call)[0]->value ?? null) === 'Panneau\\Panneau') {
                    $findings[] = ['Gate::policy(Panneau::class, …)', "the viewPanneau gate (Gate::define('viewPanneau', …))", $location];
                } elseif ((str_starts_with($name, 'Panneau\\Support\\') || str_starts_with($name, 'Panneau\\Fields\\') || LaravelFolklore::owns($name))
                    && str_starts_with($method, 'set')) {
                    $findings[] = [class_basename($name).'::'.$method.'()', 'manual: 5.x has no static configuration', $location];
                }
            }
            foreach ($class->find(Expr\MethodCall::class) as $call) {
                $first = Php::args($call)[0]->value ?? null;
                if ($this->callName($call) === 'composer' && $first instanceof String_ && str_starts_with($first->value, 'panneau::')) {
                    $findings[] = ["view composer of {$first->value}", 'nothing: the package builds the boot config of the page', $class->file.':'.$call->getStartLine()];
                }
            }
            $policies = $class->staticProperty('policies') ?? $this->instanceProperty($class, 'policies');
            foreach (Php::items($policies) as $key => $policy) {
                if ($key === 'Panneau\\Panneau') {
                    $findings[] = ['$policies[Panneau::class]', "the viewPanneau gate (Gate::define('viewPanneau', …))", $class->location()];
                }
            }
            if ($findings === []) {
                continue;
            }
            $is1x = str_contains($class->shortName(), 'Panneau') && ! $this->callsPanneauResources($class);
            if ($is1x) {
                $this->providers[] = $class;
            }
            $finding = $section->add($class->shortName(), match (true) {
                ! $is1x => 'manual: remove its 1.x calls',
                $class->name === $this->code->appNamespace().'Providers\\PanneauServiceProvider' => 'replaced by the 5.x provider (--upgrade, with a backup)',
                default => 'App\\Providers\\PanneauServiceProvider (--upgrade writes it), then delete it',
            }, $class->location());
            foreach ($findings as [$subject, $target, $location]) {
                $finding->add($subject, $target, $location);
            }
        }
        foreach ($this->providers as $provider) {
            if ($provider->name === $this->code->appNamespace().'Providers\\PanneauServiceProvider') {
                continue;
            }
            foreach (['config/app.php', 'bootstrap/providers.php'] as $file) {
                $line = $this->lineOf($file, $provider->name.'::class')
                    ?? (preg_match('/^use\s+\\\\?'.preg_quote($provider->name, '/').'\s*;/m', $this->code->read($file) ?? '') === 1
                        ? $this->lineOf($file, ' '.$provider->shortName().'::class') : null);
                if ($line !== null) {
                    $section->add("{$provider->shortName()} registered in {$file}", 'replaced by App\\Providers\\PanneauServiceProvider (--upgrade)', $file.':'.$line);
                }
            }
        }
    }

    private function instanceProperty(PhpClass $class, string $name): ?Expr
    {
        foreach ($class->node->getProperties() as $property) {
            foreach ($property->props as $prop) {
                if ($prop->name->toString() === $name) {
                    return $prop->default;
                }
            }
        }

        return null;
    }

    private function callsPanneauResources(PhpClass $class): bool
    {
        foreach ($class->find(Expr\StaticCall::class) as $call) {
            if ($call->class instanceof Node\Name && in_array($call->class->toString(), self::PANNEAU_FACADES, true)
                && in_array($this->callName($call), ['resources', 'routes'], true)) {
                return true;
            }
        }

        return false;
    }

    private function lineOf(string $file, string $needle): ?int
    {
        $code = $this->code->read($file);
        if ($code === null) {
            return null;
        }
        foreach (explode("\n", $code) as $index => $line) {
            if (str_contains(' '.ltrim($line, '\\ '), ltrim($needle, '\\'))) {
                return $index + 1;
            }
        }

        return null;
    }

    // Generated files

    private function auditGeneratedFiles(): void
    {
        $section = $this->sections['generated'];
        $bases = [];
        foreach ($this->code->classes() as $class) {
            $inPanneau = preg_match('#(^|/)panneau/#i', $class->file) === 1;
            $short = $class->shortName();
            if ($short === 'Controller' && $inPanneau) {
                $bases[] = $class;

                continue;
            }
            $target = match (true) {
                isset(V1::GENERATED_CLASSES[$short]) && ($inPanneau || str_contains($short, 'Panneau')) => V1::GENERATED_CLASSES[$short],
                $this->code->isA($class->name, [V1::DEFINITION, V1::DEFINITION_CONTRACT]) => V1::GENERATED_CLASSES['PanneauDefinition'],
                $this->code->isA($class->name, V1::COMPOSERS) => V1::GENERATED_CLASSES['AppComposer'],
                default => null,
            };
            if ($target !== null) {
                $this->generatedFiles[] = $class->file;
                $section->add($class->file, $target, $class->location());
            }
        }
        // The base of the generated controllers, unless controllers of the project that stay
        // extend it: deleting it would break them (#359)
        foreach ($bases as $base) {
            $subclasses = array_values(array_filter(
                $this->code->classes(),
                fn (PhpClass $class): bool => $class->name !== $base->name && ! in_array($class->file, $this->generatedFiles, true)
                    && $this->code->isA($class->name, [$base->name]),
            ));
            if ($subclasses === []) {
                $this->generatedFiles[] = $base->file;
                $section->add($base->file, 'nothing: the base of the generated controllers', $base->location());
            } else {
                $section->add($base->file, sprintf(
                    'manual: extended by %s: keep it, or make them extend App\\Http\\Controllers\\Controller',
                    implode(', ', array_map(fn (PhpClass $class): string => $class->shortName(), $subclasses)),
                ), $base->location());
            }
        }
        foreach ($this->providers as $provider) {
            if ($provider->name !== $this->code->appNamespace().'Providers\\PanneauServiceProvider') {
                $this->generatedFiles[] = $provider->file;
                $section->add($provider->file, 'app/Providers/PanneauServiceProvider.php', $provider->location());
            }
        }
        foreach ($this->code->phpFiles([self::VIEWS], '*.blade.php') as $file) {
            $section->add($file, basename($file) === 'app.blade.php'
                ? 'the page of the package: --upgrade moves it aside (it shadows panneau::app); move what it adds by hand'
                : 'nothing: the 5.x page has no layout', $file);
            if (basename($file) !== 'app.blade.php') {
                $this->generatedFiles[] = $file;
            }
        }
        foreach (['lang/vendor/panneau', 'resources/lang/vendor/panneau'] as $directory) {
            if ($this->code->exists($directory)) {
                $this->generatedFiles[] = $directory;
                $section->add($directory, 'nothing: the translations of the 1.x package', $directory);
            }
        }
        if ($this->routesShape === '1.x') {
            $section->add(self::ROUTES, 'Panneau::routes() (--upgrade replaces it, with a backup)', self::ROUTES);
        }
    }

    // Request macros and helpers

    private function auditRequestMacros(): void
    {
        $section = $this->sections['macros'];
        // bootstrap/app.php renders and routes requests too, outside the PSR-4 directories (#197)
        $files = array_values(array_unique([...$this->sourceFiles(), 'bootstrap/app.php', ...$this->code->phpFiles(['routes'])]));
        foreach ($files as $file) {
            foreach ([...$this->code->find($file, Expr\MethodCall::class), ...$this->code->find($file, Expr\NullsafeMethodCall::class)] as $call) {
                $name = $this->callName($call);
                if ($name !== null && isset(V1::REQUEST_MACROS[$name])) {
                    $section->add("{$name}()", 'manual: '.V1::REQUEST_MACROS[$name].' (5.x has no such macro)', $file.':'.$call->getStartLine());
                }
            }
            // url()->resourceRoute(), and resource() without arguments on the framework's request or
            // route: other objects can have methods of these names, such as another package's
            // request class (#365)
            foreach ([...$this->code->find($file, Expr\MethodCall::class), ...$this->code->find($file, Expr\NullsafeMethodCall::class), ...$this->code->find($file, Expr\StaticCall::class)] as $call) {
                $name = $this->callName($call);
                if ($name === null || ! isset(V1::ROUTE_MACROS[$name]) || $call->isFirstClassCallable()) {
                    continue;
                }
                $receiver = $call instanceof Expr\StaticCall ? $call->class : $call->var;
                $isMacro = $name === 'resourceRoute'
                    ? Php::args($call) !== [] && $this->isUrlGenerator($file, $receiver)
                    : Php::args($call) === [] && ($this->isRequest($file, $receiver) || $this->isRoute($file, $receiver));
                if ($isMacro) {
                    $section->add("{$name}()", 'manual: '.V1::ROUTE_MACROS[$name].' (5.x has no such macro)', $file.':'.$call->getStartLine());
                }
            }
            foreach ($this->code->find($file, Expr\FuncCall::class) as $call) {
                $name = $this->callName($call);
                if ($name !== null && isset(V1::HELPERS[$name])) {
                    $section->add("{$name}()", 'manual: '.V1::HELPERS[$name], $file.':'.$call->getStartLine());
                }
            }
        }
        foreach ($this->code->phpFiles(['resources/views'], '*.blade.php') as $file) {
            $this->grep($section, $file, '/\$isPanneau\b|isPanneau\(\)/', fn (): string => '$isPanneau', "manual: request()->routeIs('panneau.*'): 5.x shares no \$isPanneau");
        }
    }

    // Contracts

    /**
     * References to the 1.x contracts that 5.x doesn't have, anywhere in the project: entity
     * contracts that extend `ResourceItem`, types, `instanceof`. A class that extends or
     * implements one can't be loaded once 5.x is installed. Files that another section lists
     * (resource types, controllers, files to delete) are left out, and the other uses are
     * counted by file.
     */
    private function auditContracts(): void
    {
        $section = $this->sections['contracts'];
        $contracts = [...V1::CONTRACTS, ...LaravelFolklore::CONTRACTS];
        foreach (array_diff($this->sourceFiles(), $this->listedFiles, $this->generatedFiles) as $file) {
            $declared = [];
            // The other uses of a file whose class extends or implements one go under it (#126)
            $main = null;
            foreach ($this->code->find($file, Stmt\ClassLike::class) as $class) {
                [$extends, $implements] = match (true) {
                    $class instanceof Stmt\Class_ => [$class->extends !== null ? [$class->extends] : [], $class->implements],
                    $class instanceof Stmt\Interface_ => [$class->extends, []],
                    $class instanceof Stmt\Enum_ => [[], $class->implements],
                    default => [[], []],
                };
                $names = array_map(fn (Node\Name $name): string => $name->toString(), [...$extends, ...$implements]);
                foreach ([...$extends, ...$implements] as $name) {
                    $contract = $name->toString();
                    $declared[spl_object_id($name)] = true;
                    if (! isset($contracts[$contract])) {
                        continue;
                    }
                    $finding = ($main === null ? $section : $main)->add(
                        sprintf('%s %s %s', $class->name?->toString() ?? 'class', in_array($name, $extends, true) ? 'extends' : 'implements', class_basename($contract)),
                        'manual: '.(LaravelFolklore::contractWith($contract, $names) ?? $contracts[$contract]),
                        $file.':'.$name->getStartLine(),
                    );
                    $main ??= $finding;
                }
            }
            // Types, instanceof, ::class, once by contract: names in use statements aren't resolved
            $uses = [];
            foreach ($this->code->find($file, Node\Name\FullyQualified::class) as $name) {
                $contract = $name->toString();
                if (isset($contracts[$contract]) && ! isset($declared[spl_object_id($name)])) {
                    $uses[$contract][] = $name->getStartLine();
                }
            }
            foreach ($uses as $contract => $lines) {
                ($main === null ? $section : $main)->add($contract.(count($lines) > 1 ? ' ×'.count($lines) : ''), 'manual: '.$contracts[$contract], $file.':'.min($lines));
            }
        }
    }

    // Deployment and build

    private function auditDeployment(): void
    {
        $section = $this->sections['deployment'];
        $package = json_decode($this->code->read('package.json') ?? '', true);
        $hasVite = collect(['vite.config.js', 'vite.config.ts', 'vite.config.mjs', 'vite.config.mts'])
            ->contains(fn (string $file): bool => $this->code->exists($file));
        if (is_array($package)) {
            $scripts = (array) ($package['scripts'] ?? []);
            $build = $scripts['build'] ?? null;
            if (! $hasVite) {
                $bundler = match (true) {
                    str_contains((string) json_encode($scripts), 'flklr') => '@folklore/cli (webpack)',
                    str_contains((string) json_encode($scripts), 'mix') => 'Laravel Mix',
                    str_contains((string) json_encode($scripts), 'webpack') => 'webpack',
                    default => 'its bundler',
                };
                $section->add("package.json: the site builds with {$bundler}", 'Vite builds the admin next to it: --upgrade writes vite.config.mjs, and the build:panneau and dev:panneau scripts', 'package.json');
            }
            if (is_string($build) && ! str_contains($build, 'vite') && ! str_contains($build, 'build:panneau')) {
                $section->add("scripts.build: {$build}", '--upgrade adds && npm run build:panneau', 'package.json');
            }
            $engines = $package['engines']['node'] ?? null;
            if (is_string($engines) && $this->isOldNode($engines)) {
                $section->add("engines.node {$engines}", 'manual: Vite 8 needs Node 20.19+ or 22.12+', 'package.json');
            }
        }
        foreach (['.nvmrc', '.node-version'] as $file) {
            $version = trim($this->code->read($file) ?? '');
            if ($version !== '' && $this->isOldNode($version)) {
                $section->add("{$file}: {$version}", 'manual: Vite 8 needs Node 20.19+ or 22.12+', $file);
            }
        }

        $envoy = $this->code->read('Envoy.blade.php');
        if ($envoy !== null) {
            $deploysPublic = preg_match('#public/[A-Za-z0-9_-]+/?[\'"]#', $envoy) === 1;
            if ($deploysPublic && ! str_contains($envoy, 'public/build')) {
                $line = null;
                foreach (explode("\n", $envoy) as $index => $text) {
                    if (preg_match('#public/[A-Za-z0-9_-]+/?[\'"]#', $text) === 1) {
                        $line = $index + 1;
                        break;
                    }
                }
                $section->add('Envoy.blade.php copies built files from public/', "manual: add public/build/, Vite's build of the admin", 'Envoy.blade.php:'.$line);
            }
            $this->grep($section, 'Envoy.blade.php', '/^.*(panneau|assets:view).*$/mi', fn (array $match): string => trim($match[0]), 'manual: check it for 5.x');
        }
        foreach ($this->code->phpFiles(['.github/workflows'], '*.yml') as $file) {
            $this->grep($section, $file, '/node-version:\s*[\'"]?(\d+)(?:\.(\d+))?/', fn (array $match): string => 'node-version '.$match[1].(isset($match[2]) ? '.'.$match[2] : ''), 'manual: Vite 8 needs Node 20.19+ or 22.12+', fn (array $match): bool => $this->isOldNode($match[1].'.'.($match[2] ?? '0')));
            $workflow = $this->code->read($file) ?? '';
            $names = $this->workflowBranchLines($workflow);
            $this->grep($section, $file, '/^.*panneau.*$/mi', fn (array $match): string => trim($match[0]), 'manual: check it for 5.x', fn (array $match, int $line): bool => ! in_array($line, $names, true));
            if (preg_match('#public/static#', $workflow) === 1 && ! str_contains($workflow, 'public/build')) {
                $this->grep($section, $file, '#^.*public/static.*$#m', fn (array $match): string => trim($match[0]), "manual: add public/build/, Vite's build of the admin");
            }
        }
        $composer = json_decode($this->code->read('composer.json') ?? '', true);
        foreach ((array) (is_array($composer) ? ($composer['scripts'] ?? []) : []) as $name => $commands) {
            foreach ((array) $commands as $command) {
                if (is_string($command) && str_contains($command, 'panneau')) {
                    $section->add("composer {$name}: {$command}", 'manual: check it for 5.x', 'composer.json');
                }
            }
        }
        $gitignore = $this->code->read('.gitignore');
        if ($gitignore !== null && ! $hasVite && ! str_contains($gitignore, 'public/build')) {
            $section->add('.gitignore', 'manual: ignore /public/build and /public/hot', '.gitignore');
        }
    }

    /**
     * The lines of a workflow that name the branches or tags of its triggers (`branches:`,
     * `tags:` and their lists, under `on:`): a branch named after Panneau depends on nothing.
     *
     * @return list<int>
     */
    private function workflowBranchLines(string $workflow): array
    {
        $lines = [];
        $on = null;
        $indent = null;
        $flow = false;
        foreach (explode("\n", $workflow) as $index => $text) {
            $depth = strlen($text) - strlen(ltrim($text));
            $blank = trim($text) === '' || str_starts_with(ltrim($text), '#');
            if (! $blank && $on !== null && $depth <= $on) {
                $on = null;
            }
            // The triggers are a top-level key: an `on:` of a step's `with:` isn't
            if (preg_match('/^()[\'"]?on[\'"]?:(.*)$/', $text, $matches) === 1) {
                $on = strlen($matches[1]);
                // on: { push: { branches: [...] } }
                if (preg_match('/\b(branches|branches-ignore|tags|tags-ignore)\s*:/', $matches[2]) === 1) {
                    $lines[] = $index + 1;
                }

                continue;
            }
            if ($on === null) {
                continue;
            }
            if ($flow) {
                // The rest of a flow list over several lines: branches: [\n  a,\n  b ]
                $lines[] = $index + 1;
                $flow = ! str_contains($text, ']');

                continue;
            }
            if (preg_match('/^(\s*)(branches|branches-ignore|tags|tags-ignore):(.*)$/', $text, $matches) === 1) {
                $lines[] = $index + 1;
                $value = trim(preg_replace('/\s#.*$/', '', $matches[3]) ?? '');
                $indent = $value === '' ? strlen($matches[1]) : null;
                $flow = str_starts_with($value, '[') && ! str_contains($value, ']');

                continue;
            }
            // The items of the list: deeper, or at the same depth with a dash
            if ($indent !== null && ($blank || $depth > $indent || ($depth === $indent && str_starts_with(ltrim($text), '-')))) {
                $lines[] = $index + 1;

                continue;
            }
            $indent = null;
        }

        return $lines;
    }

    /**
     * The `// TODO(panneau-5)` comments of the Rector rules, where they couldn't convert.
     */
    private function auditTodos(): void
    {
        foreach ($this->sourceFiles() as $file) {
            $this->grep($this->sections['todos'], $file, '/\/\/\s*TODO\(panneau-5\):?\s*(.*)$/m', fn (array $match): string => trim($match[1]), 'manual: left by the Rector rules');
        }
    }

    /**
     * Whether a Node version is older than what Vite 8 needs: 20.19+ or 22.12+. A major alone
     * (`20`) means its latest release.
     */
    private function isOldNode(string $version): bool
    {
        if (preg_match('/(\d+)(?:\.(\d+))?/', $version, $matches) !== 1) {
            return false;
        }
        $major = (int) $matches[1];
        $minor = isset($matches[2]) ? (int) $matches[2] : PHP_INT_MAX;

        return $major < 20 || $major === 21 || ($major === 20 && $minor < 19) || ($major === 22 && $minor < 12);
    }

    /**
     * Adds a finding for each match of a pattern in a file.
     *
     * @param  callable(array<int, string>): string  $subject
     * @param  (callable(array<int, string>, int): bool)|null  $filter  Receives the match and its line.
     */
    private function grep(Section $section, string $file, string $pattern, callable $subject, string $target, ?callable $filter = null): void
    {
        $code = $this->code->read($file) ?? '';
        if (preg_match_all($pattern, $code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
            return;
        }
        foreach ($matches as $match) {
            $values = array_map(fn (array $group): string => $group[0], $match);
            $line = substr_count(substr($code, 0, $match[0][1]), "\n") + 1;
            if ($filter !== null && ! $filter($values, $line)) {
                continue;
            }
            $section->add($subject($values), $target, $file.':'.$line);
        }
    }

    /**
     * The PHP files of the project's PSR-4 directories.
     *
     * @return list<string>
     */
    private function sourceFiles(): array
    {
        return $this->sourceFiles ??= $this->code->phpFiles($this->code->sourceDirectories());
    }
}
