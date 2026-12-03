<?php

namespace Panneau\Tests\Feature\Fields;

use Illuminate\Validation\ValidationException;
use Panneau\Fields\Address;
use Panneau\Fields\BlockType;
use Panneau\Fields\Credits;
use Panneau\Fields\Field;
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
use Panneau\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every field type behaves at every level as it does at the top of a form (decision 0034, #341):
 * in a group, in a block of a repeater, in a group in a block; localized, or under a localized
 * container.
 *
 * For each case: (1) its rules are at its path, and a missing required value fails there and
 * nowhere else; (2) an undeclared key next to it is dropped, and its value is kept as at the top;
 * (3) it is prepared with its path, and told with its path, where the index of a block is `*`, when the value above it is gone;
 * (4) it is serialized as at the top.
 */
class TraversalMatrixTest extends TestCase
{
    private const LOCALES = ['fr', 'en'];

    /**
     * The field types, with a value that saving accepts.
     *
     * @return array<string, array{callable(): Field, mixed}>
     */
    private static function types(): array
    {
        return [
            'text' => [fn (): Field => RecordingText::make('leaf'), 'Hello'],
            'select, multiple' => [fn (): Field => Select::make('leaf')->options(['a' => 'A', 'b' => 'B'])->multiple(), ['a', 'b']],
            'tags' => [fn (): Field => Tags::make('leaf'), ['news', 'culture']],
            'address' => [fn (): Field => Address::make('leaf'), ['street' => '123 Main St', 'city' => 'Montréal', 'region' => 'QC', 'postalCode' => 'H2X 1Y4', 'country' => 'CA']],
            'relation' => [fn (): Field => Relation::make('leaf'), '3'],
            'relation, multiple' => [fn (): Field => Relation::make('leaf')->multiple(), ['3', '4']],
            'media' => [fn (): Field => Media::make('leaf'), '7'],
            'media, multiple' => [fn (): Field => Media::make('leaf')->multiple(), ['7', '8']],
            'image' => [fn (): Field => Image::make('leaf'), '7'],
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
     * @return iterable<string, array{string, string, string}>
     */
    public static function cases(): iterable
    {
        foreach (array_keys(self::types()) as $type) {
            foreach (['top', 'group', 'block', 'group in a block'] as $level) {
                foreach (['not localized', 'localized', 'under a localized container'] as $localized) {
                    if ($localized === 'under a localized container' && $level === 'top') {
                        continue;
                    }
                    yield $type.', '.$level.', '.$localized => [$type, $level, $localized];
                }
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
        $value = self::types()[$type][1];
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
        $value = self::types()[$type][1];
        $case = self::build($type, $level, $localized);
        $top = self::build($type, 'top', $localized === 'localized' ? 'localized' : 'not localized');
        $context = new ValidationContext(locales: self::LOCALES);
        $validated = Form::validate($this->app['validator'], $case['fields'], ($case['values'])($value, []), $context);
        $expected = Form::prepare($top['fields'], Form::validate($this->app['validator'], $top['fields'], ($top['values'])($value, []), $context), new SaveContext);

        RecordingText::$prepared = [];
        RecordingText::$absent = [];
        $prepared = Form::prepare($case['fields'], $validated, new SaveContext);

        $this->assertSame($expected['leaf'], self::at($prepared, $case));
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
