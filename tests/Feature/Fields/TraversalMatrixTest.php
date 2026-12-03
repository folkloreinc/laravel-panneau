<?php

namespace Panneau\Tests\Feature\Fields;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Panneau\Agents\ToolCall;
use Panneau\Agents\Tools\Describe;
use Panneau\Contracts\EmbedResolver;
use Panneau\Fields\Address;
use Panneau\Fields\BlockType;
use Panneau\Fields\Credits;
use Panneau\Fields\Embed;
use Panneau\Fields\Field;
use Panneau\Fields\File;
use Panneau\Fields\Group;
use Panneau\Fields\Image;
use Panneau\Fields\Link;
use Panneau\Fields\Media;
use Panneau\Fields\Relation;
use Panneau\Fields\Repeater;
use Panneau\Fields\Select;
use Panneau\Fields\Tags;
use Panneau\Fields\Text;
use Panneau\Forms\Form;
use Panneau\Forms\SaveContext;
use Panneau\Forms\ValidationContext;
use Panneau\Media\MediaReferences;
use Panneau\Resources\ItemSerializer;
use Panneau\Resources\ResourceRegistry;
use Panneau\Support\Facade as Panneau;
use Panneau\Tests\Feature\Http\HttpTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use TestApp\Fields\Columns;
use TestApp\Fields\Reference;
use TestApp\Models\Article;
use TestApp\Models\Asset;
use TestApp\Models\Author;
use TestApp\Panneau\Resources\AuthorsResource;
use TestApp\Panneau\Resources\ImagesResource;
use TestApp\Panneau\Resources\MatrixResource;
use TestApp\Panneau\Resources\MatrixTopResource;

/**
 * Every field type behaves at every level as it does at the top of a form (decision 0034, #341):
 * in a group, in a block of a repeater, in a group in a block, in a container of a plugin
 * (`TestApp\Fields\Columns`); localized, or under a localized container.
 *
 * For each case: (1) its rules are at its path, and a missing required value fails there and
 * nowhere else; (2) an undeclared key next to it is dropped, and its value is kept as at the top;
 * (3) it is prepared with its path, and told with its path, where the index of a block is `*`, when the value above it is gone;
 * (4) it is serialized as at the top; (5) a value that references items is the same references as
 * at the top, and (6) those of five items are found with the queries of one; (7) `describe` gives
 * its example at its place, keyed by locale when it is localized.
 */
class TraversalMatrixTest extends HttpTestCase
{
    private const LOCALES = ['fr', 'en'];

    /**
     * What a type refuses: a file holds its own language.
     */
    private const REFUSED = ['file' => ['localized']];

    /**
     * The types whose values reference items.
     */
    private const REFERENCES = ['relation', 'relation, multiple', 'media', 'media, multiple', 'image', 'reference'];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Panneau::resources([ImagesResource::class, MatrixResource::class, MatrixTopResource::class]);
        Panneau::allowWithoutPolicies();
        $this->app->instance(EmbedResolver::class, new class implements EmbedResolver
        {
            public function resolve(string $url): ?array
            {
                return ['url' => $url, 'type' => 'video', 'title' => 'A video', 'provider' => 'YouTube'];
            }
        });
    }

    protected function tearDown(): void
    {
        MatrixResource::$matrixFields = [];

        parent::tearDown();
    }

    /**
     * The field types, with a value as it is stored, which saving accepts too unless a third
     * entry gives the value to save.
     *
     * @return array<string, array{0: callable(): Field, 1: mixed, 2?: mixed}>
     */
    private static function types(): array
    {
        return [
            'text' => [fn (): Field => RecordingText::make('leaf'), 'Hello'],
            'select, multiple' => [fn (): Field => Select::make('leaf')->options(['a' => 'A', 'b' => 'B'])->multiple(), ['a', 'b']],
            'tags' => [fn (): Field => Tags::make('leaf'), ['news', 'culture']],
            'address' => [fn (): Field => Address::make('leaf'), ['street' => '123 Main St', 'city' => 'Montréal', 'region' => 'QC', 'postalCode' => 'H2X 1Y4', 'country' => 'CA']],
            'embed' => [fn (): Field => Embed::make('leaf'), ['url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ']],
            'file' => [fn (): Field => File::make('leaf')->disk('public'), ['disk' => 'public', 'path' => 'files/a.pdf', 'name' => 'a.pdf', 'mime' => 'application/pdf', 'size' => 1000], UploadedFile::fake()->create('a.pdf', 1, 'application/pdf')],
            'relation' => [fn (): Field => Relation::make('leaf')->resource(AuthorsResource::class), '3'],
            'relation, multiple' => [fn (): Field => Relation::make('leaf')->resource(AuthorsResource::class)->multiple(), ['3', '4']],
            'media' => [fn (): Field => Media::make('leaf')->resource(ImagesResource::class), '7'],
            'media, multiple' => [fn (): Field => Media::make('leaf')->resource(ImagesResource::class)->multiple(), ['7', '8']],
            'image' => [fn (): Field => Image::make('leaf')->resource(ImagesResource::class), '7'],
            'reference' => [fn (): Field => Reference::make('leaf')->resource(AuthorsResource::class), ['item' => '3', 'note' => 'See also']],
            'columns' => [fn (): Field => Columns::make('leaf')->fields([Text::make('name')]), ['name' => 'Ada']],
            'link' => [fn (): Field => Link::make('leaf'), ['type' => 'url', 'url' => 'https://example.com']],
            'group' => [fn (): Field => Group::make('leaf')->fields([Text::make('name')]), ['name' => 'Ada']],
            'repeater with fields' => [fn (): Field => Repeater::make('leaf')->fields([Text::make('name')]), [['name' => 'Ada']]],
            'repeater with types' => [
                fn (): Field => Repeater::make('leaf')->types([BlockType::make('person', 'Person', [Text::make('name')])]),
                [['type' => 'person', 'name' => 'Ada']],
            ],
            'credits' => [fn (): Field => Credits::make('leaf'), [['name' => 'Ada Lovelace', 'roles' => 'Director', 'featured' => true]]],
        ];
    }

    /**
     * A prepared value, without the directory that a stored file gets: each one has its own.
     */
    private static function withoutDirectory(mixed $value): mixed
    {
        if (is_array($value) && is_string($value['path'] ?? null)) {
            $value['path'] = basename($value['path']);
        }

        return $value;
    }

    /**
     * The value of a type to save.
     */
    private static function saved(string $type): mixed
    {
        $entry = self::types()[$type];

        return $entry[2] ?? $entry[1];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function cases(): iterable
    {
        foreach (array_keys(self::types()) as $type) {
            foreach (['top', 'group', 'block', 'group in a block', 'columns'] as $level) {
                foreach (['not localized', 'localized', 'under a localized container'] as $localized) {
                    if ($localized === 'under a localized container' && $level === 'top') {
                        continue;
                    }
                    if (in_array($localized, self::REFUSED[$type] ?? [], true)) {
                        continue;
                    }
                    yield $type.', '.$level.', '.$localized => [$type, $level, $localized];
                }
            }
        }
    }

    /**
     * The cases of the types whose values reference items.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function referenceCases(): iterable
    {
        foreach (self::cases() as $name => $case) {
            if (in_array($case[0], self::REFERENCES, true)) {
                yield $name => $case;
            }
        }
    }

    /**
     * The fields of a case, with the paths of the leaf, its paths when the value above it is gone, and a closure
     * that puts a value of the leaf (one per locale, when it is localized) in the values.
     *
     * @return array{fields: list<Field>, leaf: Field, paths: list<string>, absent: list<string>, values: callable(mixed, array<string, mixed>): array<string, mixed>, above: callable(): array<string, mixed>}
     */
    private static function build(string $type, string $level, string $localized, bool $required = false): array
    {
        [$make] = self::types()[$type];
        $leaf = $make();
        if ($localized === 'localized') {
            $leaf->localized();
        }
        if ($required) {
            $leaf->required();
        }
        $under = $localized === 'under a localized container';
        $leafValue = fn (mixed $value): mixed => $leaf->isLocalized() ? ['fr' => $value, 'en' => $value] : $value;
        $suffixes = $leaf->isLocalized() ? ['.fr', '.en'] : [''];
        // The level that holds the leaf, with what is next to it
        $holder = fn (mixed $value, array $extra): array => ['leaf' => $leafValue($value), ...$extra];
        $paths = fn (string $path): array => array_map(fn (string $suffix): string => $path.$suffix, $suffixes);

        return match ($level) {
            'top' => [
                'fields' => [$leaf],
                'leaf' => $leaf,
                'paths' => $paths('leaf'),
                'absent' => [],
                'values' => fn (mixed $value, array $extra): array => $holder($value, $extra),
                'above' => fn (): array => [],
            ],
            'group' => [
                'fields' => [Group::make('box')->localized($under)->fields([$leaf])],
                'leaf' => $leaf,
                'paths' => $paths($under ? 'box.fr.leaf' : 'box.leaf'),
                'absent' => $under ? ['box.fr.leaf', 'box.en.leaf'] : ['box.leaf'],
                'values' => fn (mixed $value, array $extra): array => ['box' => $under ? ['fr' => $holder($value, $extra), 'en' => null] : $holder($value, $extra)],
                'above' => fn (): array => ['box' => $under ? ['fr' => null, 'en' => null] : null],
            ],
            'columns' => [
                'fields' => [Columns::make('cols')->localized($under)->fields([$leaf])],
                'leaf' => $leaf,
                'paths' => $paths($under ? 'cols.fr.leaf' : 'cols.leaf'),
                'absent' => $under ? ['cols.fr.leaf', 'cols.en.leaf'] : ['cols.leaf'],
                'values' => fn (mixed $value, array $extra): array => ['cols' => $under ? ['fr' => $holder($value, $extra), 'en' => null] : $holder($value, $extra)],
                'above' => fn (): array => ['cols' => $under ? ['fr' => null, 'en' => null] : null],
            ],
            'block' => [
                'fields' => [Repeater::make('blocks')->localized($under)->types([
                    BlockType::make('a', 'A', [$leaf]),
                    BlockType::make('b', 'B', [Text::make('other')]),
                ])],
                'leaf' => $leaf,
                'paths' => $paths($under ? 'blocks.fr.0.leaf' : 'blocks.0.leaf'),
                'absent' => $under ? ['blocks.fr.*.leaf', 'blocks.en.*.leaf'] : ['blocks.*.leaf'],
                'values' => function (mixed $value, array $extra) use ($holder, $under): array {
                    $blocks = [['type' => 'a', ...$holder($value, $extra)], ['type' => 'b', 'other' => 'x']];

                    return ['blocks' => $under ? ['fr' => $blocks, 'en' => []] : $blocks];
                },
                'above' => fn (): array => ['blocks' => $under ? ['fr' => [], 'en' => []] : []],
            ],
            'group in a block' => [
                'fields' => [Repeater::make('blocks')->localized($under)->types([
                    BlockType::make('a', 'A', [Group::make('box')->fields([$leaf])]),
                ])],
                'leaf' => $leaf,
                'paths' => $paths($under ? 'blocks.fr.0.box.leaf' : 'blocks.0.box.leaf'),
                'absent' => $under ? ['blocks.fr.*.box.leaf', 'blocks.en.*.box.leaf'] : ['blocks.*.box.leaf'],
                'values' => function (mixed $value, array $extra) use ($holder, $under): array {
                    $blocks = [['type' => 'a', 'box' => $holder($value, $extra)]];

                    return ['blocks' => $under ? ['fr' => $blocks, 'en' => []] : $blocks];
                },
                'above' => fn (): array => ['blocks' => $under ? ['fr' => [], 'en' => []] : []],
            ],
        };
    }

    /**
     * The value at the place of the leaf: its path, without the locale of a localized leaf.
     *
     * @param  array<string, mixed>  $values
     * @param  array{leaf: Field, paths: list<string>}  $case
     */
    private static function at(array $values, array $case): mixed
    {
        $path = $case['leaf']->isLocalized() ? substr($case['paths'][0], 0, -3) : $case['paths'][0];

        return data_get($values, $path);
    }

    /**
     * The same, for the level that holds the leaf.
     *
     * @param  array<string, mixed>  $values
     * @param  array{leaf: Field, paths: list<string>}  $case
     */
    private static function holderAt(array $values, array $case): mixed
    {
        $path = $case['leaf']->isLocalized() ? substr($case['paths'][0], 0, -3) : $case['paths'][0];
        $above = substr($path, 0, max(0, strlen($path) - strlen('.leaf')));

        return $path === 'leaf' ? $values : data_get($values, $above);
    }

    #[DataProvider('cases')]
    public function test_rules_are_at_the_path_of_the_field(string $type, string $level, string $localized): void
    {
        $case = self::build($type, $level, $localized, required: true);
        $context = new ValidationContext(locales: self::LOCALES);

        $rules = Form::rules($case['fields'], ($case['values'])(self::types()[$type][1], []), $context)->rules();
        foreach ($case['paths'] as $path) {
            $this->assertArrayHasKey($path, $rules);
            $this->assertContains('required', $rules[$path]);
        }

        try {
            Form::validate($this->app['validator'], $case['fields'], ($case['values'])(null, []), $context);
            $this->fail('A missing required value is refused.');
        } catch (ValidationException $exception) {
            $failed = array_keys($exception->errors());
            $this->assertSame($case['paths'], $failed);
        }
    }

    #[DataProvider('cases')]
    public function test_only_declared_values_are_kept(string $type, string $level, string $localized): void
    {
        $value = self::saved($type);
        $case = self::build($type, $level, $localized);
        $top = self::build($type, 'top', $localized === 'localized' ? 'localized' : 'not localized');
        $context = new ValidationContext(locales: self::LOCALES);

        $validated = Form::validate($this->app['validator'], $case['fields'], ($case['values'])($value, ['undeclared' => 1]), $context);
        $expected = Form::validate($this->app['validator'], $top['fields'], ($top['values'])($value, []), $context);

        $this->assertArrayNotHasKey('undeclared', self::holderAt($validated, $case));
        $this->assertSame($expected['leaf'], self::at($validated, $case));
    }

    #[DataProvider('cases')]
    public function test_values_are_prepared_with_their_path(string $type, string $level, string $localized): void
    {
        $value = self::saved($type);
        $case = self::build($type, $level, $localized);
        $top = self::build($type, 'top', $localized === 'localized' ? 'localized' : 'not localized');
        $context = new ValidationContext(locales: self::LOCALES);
        $validated = Form::validate($this->app['validator'], $case['fields'], ($case['values'])($value, []), $context);
        $expected = Form::prepare($top['fields'], Form::validate($this->app['validator'], $top['fields'], ($top['values'])($value, []), $context), new SaveContext);

        RecordingText::$prepared = [];
        RecordingText::$absent = [];
        $prepared = Form::prepare($case['fields'], $validated, new SaveContext);

        $this->assertSame(self::withoutDirectory($expected['leaf']), self::withoutDirectory(self::at($prepared, $case)));
        if ($type !== 'text') {
            return;
        }
        $this->assertSame($case['paths'], RecordingText::$prepared);

        // The value above the field is saved without it: the field is told, with `*` for an index
        RecordingText::$absent = [];
        Form::prepare($case['fields'], ($case['above'])(), new SaveContext);
        $this->assertSame($case['absent'], array_values(array_unique(RecordingText::$absent)));
    }

    #[DataProvider('cases')]
    public function test_values_are_serialized_as_at_the_top(string $type, string $level, string $localized): void
    {
        $value = self::types()[$type][1];
        $case = self::build($type, $level, $localized);
        $stored = ($case['values'])($value, ['undeclared' => 1]);
        $expected = $case['leaf']->serialize($case['leaf']->isLocalized() ? ['fr' => $value, 'en' => $value] : $value);

        $serialized = [];
        foreach ($case['fields'] as $field) {
            $serialized[$field->name()] = $field->serialize($stored[$field->name()]);
        }

        $this->assertSame($expected, self::at($serialized, $case));
        if ($level !== 'top') {
            $this->assertArrayNotHasKey('undeclared', self::holderAt($serialized, $case));
        }
    }

    /**
     * The items of a case, serialized as a list of its resource does: preloaded, then each one.
     *
     * @param  array{fields: list<Field>, values: callable(mixed, array<string, mixed>): array<string, mixed>}  $case
     * @param  class-string<MatrixResource>  $class
     * @return array{list<array<string, mixed>>, int} The items, and the number of queries that found what they reference.
     */
    private function serializedItems(array $case, mixed $value, int $count, string $class = MatrixResource::class): array
    {
        MatrixResource::$matrixFields[$class] = $case['fields'];
        $registry = $this->app->make(ResourceRegistry::class);
        $resource = $registry->resolve($class);
        $this->assertNotNull($resource);
        $items = [];
        foreach (range(1, $count) as $id) {
            $items[] = (new Article)->forceFill(['id' => $id, ...($case['values'])($value, [])]);
        }
        $serializer = $this->app->make(ItemSerializer::class);
        $references = new MediaReferences($registry, Request::create('/'));

        DB::flushQueryLog();
        DB::enableQueryLog();
        $serializer->preload($resource, $items, null, $references);
        $serialized = array_map(fn (Article $item): array => $serializer->serialize($resource, $item, references: $references), $items);
        $queries = count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_starts_with($query['query'], 'select *')));
        DB::disableQueryLog();

        return [$serialized, $queries];
    }

    #[DataProvider('referenceCases')]
    public function test_references_are_the_same_at_every_level_and_found_at_once(string $type, string $level, string $localized): void
    {
        foreach (range(1, 4) as $index) {
            Author::query()->create(['name' => 'Author '.$index]);
        }
        foreach (range(1, 8) as $index) {
            Storage::disk('public')->put('assets/'.$index, 'contents');
            Asset::query()->create(['team_id' => 1, 'type' => 'image', 'name' => 'Image '.$index, 'file' => ['disk' => 'public', 'path' => 'assets/'.$index, 'name' => (string) $index, 'mime' => 'image/png', 'size' => 1000]]);
        }
        $value = self::types()[$type][1];
        $case = self::build($type, $level, $localized);
        $top = self::build($type, 'top', $localized === 'localized' ? 'localized' : 'not localized');

        [[$expected]] = $this->serializedItems($top, $value, 1, MatrixTopResource::class);
        [[$one], $queriesOfOne] = $this->serializedItems($case, $value, 1);
        [$five, $queriesOfFive] = $this->serializedItems($case, $value, 5);

        // References, and not the ids that are stored
        $this->assertNotSame($top['leaf']->isLocalized() ? ['fr' => $value, 'en' => $value] : $value, $expected['leaf']);
        $this->assertSame($expected['leaf'], self::at($one, $case));
        $this->assertSame($expected['leaf'], self::at($five[4], $case));
        $this->assertSame(1, $queriesOfOne);
        $this->assertSame($queriesOfOne, $queriesOfFive);
    }

    /**
     * The definition of the leaf that `describe` gives, found through the fields above it.
     *
     * @param  array{fields: list<Field>, paths: list<string>}  $case
     * @return array<string, mixed>
     */
    private function describedLeaf(array $case, string $resource = 'matrix'): array
    {
        $user = new GenericUser(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com']);
        $request = Request::create('/');
        $request->setUserResolver(fn (): GenericUser => $user);
        $result = $this->app->make(Describe::class)->handle(new ToolCall($user, ['resource' => $resource, 'parts' => ['fields']], $request));
        $this->assertFalse($result->isError(), (string) json_encode($result->problem));

        $fields = $result->data['fields'] ?? [];
        $definition = [];
        // The names of fields in the path: locales and indexes aren't in a definition
        $names = array_values(array_filter(explode('.', $case['paths'][0]), fn (string $part): bool => ! in_array($part, self::LOCALES, true) && ! ctype_digit($part)));
        foreach ($names as $name) {
            $definition = array_column($fields, null, 'name')[$name] ?? null;
            $this->assertIsArray($definition, "describe gives no field \"{$name}\".");
            $fields = $definition['fields'] ?? ($definition['types'][0]['fields'] ?? []);
        }

        return $definition;
    }

    #[DataProvider('cases')]
    public function test_describe_gives_the_example_of_the_field_at_its_place(string $type, string $level, string $localized): void
    {
        $case = self::build($type, $level, $localized);
        $top = self::build($type, 'top', $localized === 'localized' ? 'localized' : 'not localized');

        // Both before the first definition is built: it holds every resource
        MatrixResource::$matrixFields = [MatrixResource::class => $case['fields'], MatrixTopResource::class => $top['fields']];

        $expected = $this->describedLeaf($top, 'matrix-top');
        $described = $this->describedLeaf($case);

        $this->assertSame($expected['example'] ?? null, $described['example'] ?? null);
        if ($case['leaf']->isLocalized() && isset($described['example'])) {
            $this->assertSame(['fr'], array_keys($described['example']));
        }
    }
}

/**
 * A text that records the paths it is prepared with.
 */
class RecordingText extends Text
{
    /** @var list<string> */
    public static array $prepared = [];

    /** @var list<string> */
    public static array $absent = [];

    protected function prepareValue(mixed $value, string $path, SaveContext $context): mixed
    {
        self::$prepared[] = $path;

        return parent::prepareValue($value, $path, $context);
    }

    public function prepareAbsent(string $path, SaveContext $context): void
    {
        self::$absent[] = $path;
    }
}
