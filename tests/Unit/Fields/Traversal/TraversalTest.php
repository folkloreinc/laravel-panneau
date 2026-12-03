<?php

namespace Panneau\Tests\Unit\Fields\Traversal;

use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\Address;
use Panneau\Fields\BlockType;
use Panneau\Fields\Concerns\WalksFieldSets;
use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Relation;
use Panneau\Fields\Repeater;
use Panneau\Fields\Text;
use Panneau\Fields\Traversal\FieldLevel;
use Panneau\Fields\Traversal\FieldNode;
use Panneau\Fields\Traversal\FieldSet;
use Panneau\Fields\Traversal\PathStep;
use Panneau\Fields\Traversal\Traversal;
use Panneau\Fields\Traversal\Visitor;
use Panneau\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The traversal of nested fields (decision 0034, #341), against `traversal.json`: the fixture
 * that the walk of `@panneau/protocol/runtime` runs too, so that both sides visit the same values
 * at the same paths.
 */
class TraversalTest extends TestCase
{
    /**
     * @return array{locales: list<string>, cases: list<array<string, mixed>>}
     */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/traversal.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function cases(): iterable
    {
        foreach (self::fixture()['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    /**
     * @param  list<array<string, mixed>>  $definitions
     * @return list<Field>
     */
    private static function fieldsOf(array $definitions): array
    {
        return array_map(function (array $definition): Field {
            $field = match ($definition['type']) {
                'text' => Text::make($definition['name']),
                'relation' => Relation::make($definition['name']),
                'address' => Address::make($definition['name']),
                'group' => Group::make($definition['name'])->fields(self::fieldsOf($definition['fields'])),
                'repeater' => isset($definition['types'])
                    ? Repeater::make($definition['name'])->types(array_map(
                        fn (array $type): BlockType => BlockType::make($type['id'], $type['label'], self::fieldsOf($type['fields'])),
                        $definition['types'],
                    ))
                    : Repeater::make($definition['name'])->fields(self::fieldsOf($definition['fields'])),
            };

            return $field->localized($definition['localized'] ?? false);
        }, $definitions);
    }

    /**
     * The visits of a walk, as the fixture writes them.
     *
     * @param  list<Field>  $fields
     * @param  array<string, mixed>  $values
     * @return list<array<string, mixed>>
     */
    private static function visits(Traversal $traversal, array $fields, array $values, bool $writes): array
    {
        $visitor = new class($writes) extends Visitor
        {
            /** @var list<array<string, mixed>> */
            public array $visits = [];

            public function __construct(private bool $writing) {}

            public function writes(): bool
            {
                return $this->writing;
            }

            public function enter(FieldNode $node): bool
            {
                $visit = ['path' => $node->path, 'field' => $node->field->name(), 'locale' => $node->locale];
                if (isset($node->level->keeps['type'])) {
                    $visit['type'] = $node->level->keeps['type'];
                }
                $this->visits[] = $visit;

                return true;
            }
        };
        $traversal->walk($fields, $values, $visitor);

        return $visitor->visits;
    }

    #[DataProvider('cases')]
    public function test_it_visits_the_values_of_the_fixture(array $case): void
    {
        $traversal = new Traversal(self::fixture()['locales']);
        $fields = self::fieldsOf($case['fields']);

        $this->assertSame($case['read'], self::visits($traversal, $fields, $case['values'], writes: false), 'read');
        $this->assertSame($case['write'], self::visits($traversal, $fields, $case['values'], writes: true), 'write');
    }

    #[DataProvider('cases')]
    public function test_it_visits_the_fields_of_the_fixture_without_values(array $case): void
    {
        $traversal = new Traversal(self::fixture()['locales']);
        $paths = [];
        $traversal->fields(self::fieldsOf($case['fields']), function (Field $field, string $path, array $steps) use (&$paths): void {
            $paths[] = $path;
            $this->assertSame($field, $steps[count($steps) - 1]->field);
        });

        $this->assertSame($case['fields_paths'], $paths);
    }

    #[DataProvider('cases')]
    public function test_it_finds_the_steps_of_the_paths_of_the_fixture(array $case): void
    {
        $traversal = new Traversal(self::fixture()['locales']);
        $fields = self::fieldsOf($case['fields']);
        foreach ($case['steps'] as $lookup) {
            $steps = $traversal->steps($fields, $lookup['path'], ($lookup['values'] ?? true) ? $case['values'] : null);
            $found = $steps === null ? null : array_map(function (PathStep $step): array {
                $this->assertSame($step->kind === PathStep::FIELD, $step->field !== null);

                return array_filter(['kind' => $step->kind, 'key' => $step->key, 'type' => $step->type], fn (mixed $value): bool => $value !== null);
            }, $steps);

            $this->assertSame($lookup['steps'], $found, $lookup['path']);
        }
        $this->addToAssertionCount(1);
    }

    public function test_a_value_is_rebuilt_from_its_levels(): void
    {
        $fields = [
            Repeater::make('blocks')->localized()->types([
                BlockType::make('quote', 'Quote', [Text::make('caption'), Group::make('source')->fields([Text::make('name')])]),
            ]),
        ];
        $values = ['blocks' => ['fr' => [
            ['type' => 'quote', 'caption' => 'a', 'undeclared' => 1, 'source' => ['name' => 'b', 'undeclared' => 2]],
            ['type' => 'gone', 'caption' => 'c'],
        ], 'en' => []]];
        $upper = new class extends Visitor
        {
            public function leave(FieldNode $node): mixed
            {
                return is_string($node->value) ? strtoupper($node->value) : $node->value;
            }
        };

        $this->assertSame(
            ['blocks' => ['fr' => [
                ['type' => 'quote', 'caption' => 'A', 'source' => ['name' => 'B']],
                ['type' => 'gone'],
            ], 'en' => []]],
            (new Traversal(['fr', 'en']))->map($fields, $values, $upper),
        );
    }

    public function test_a_visitor_chooses_the_fields_and_skips_absent_values(): void
    {
        $fields = [Text::make('title')->localized(), Group::make('seo')->fields([Text::make('slug'), Text::make('hidden')]), Text::make('missing')];
        $visitor = new class extends Visitor
        {
            /** @var list<string> */
            public array $absent = [];

            public function writes(): bool
            {
                return true;
            }

            public function fieldsOf(FieldLevel $level, ?FieldNode $parent): array
            {
                return array_values(array_filter($level->fields, fn (Field $field): bool => $field->name() !== 'hidden'));
            }

            public function absent(Field $field, string $path, ?FieldNode $parent, ?string $locale = null): bool
            {
                $this->absent[] = $path;

                return false;
            }
        };

        $this->assertSame(
            ['title' => ['fr' => 'a'], 'seo' => ['slug' => 's']],
            (new Traversal(['fr', 'en']))->map($fields, ['title' => ['fr' => 'a', 'de' => 'x'], 'seo' => ['slug' => 's', 'hidden' => 'h']], $visitor),
        );
        $this->assertSame(['title.en', 'missing'], $visitor->absent);
    }

    public function test_a_visitor_that_does_not_enter_a_value_leaves_it_whole(): void
    {
        $visitor = new class extends Visitor
        {
            public function enter(FieldNode $node): bool
            {
                return false;
            }
        };
        $values = ['seo' => ['slug' => 's', 'undeclared' => 1]];

        $this->assertSame($values, (new Traversal([]))->map([Group::make('seo')->fields([Text::make('slug')])], $values, $visitor));
    }

    public function test_values_read_from_objects_and_collections(): void
    {
        $fields = [Repeater::make('blocks')->fields([Text::make('caption')]), Group::make('seo')->localized()->fields([Text::make('slug')])];
        $item = (object) [
            'blocks' => collect([(object) ['caption' => 'a', 'other' => 1]]),
            'seo' => new \ArrayObject(['fr' => (object) ['slug' => 's'], 'en' => null]),
        ];

        $this->assertSame(
            ['blocks' => [['caption' => 'a']], 'seo' => ['fr' => ['slug' => 's'], 'en' => null]],
            (new Traversal(['fr', 'en']))->map($fields, $item, new class extends Visitor {}),
        );
    }

    public function test_the_values_of_a_localized_field_read_from_an_item(): void
    {
        $traversal = new Traversal(['fr', 'en', 'id']);
        $relation = Relation::make('author')->localized();

        $this->assertSame(['fr' => '3'], $traversal->localeValues($relation, ['fr' => '3']));
        $this->assertSame([], $traversal->localeValues($relation, []));
        $this->assertSame(['fr' => '3'], $traversal->localeValues($relation, (object) ['fr' => '3']));
        // Stored before the field was localized: one value
        $this->assertNull($traversal->localeValues($relation, '3'));
        $this->assertNull($traversal->localeValues($relation, ['3', '4']));
        $this->assertNull($traversal->localeValues($relation, ['label' => 'Ada']));
        $this->assertNull($traversal->localeValues(Relation::make('author'), ['fr' => '3']));
        // A key that is also a locale can't be told apart: read as keyed by locale
        $this->assertSame(['id' => '3'], $traversal->localeValues($relation, ['id' => '3']));
        // Strict: every array is keyed by locale
        $strict = Relation::make('author')->localized(strict: true);
        $this->assertSame(['label' => 'Ada'], $traversal->localeValues($strict, ['label' => 'Ada']));
        $this->assertNull($traversal->localeValues($strict, '3'));
        $this->assertFalse(Relation::make('author')->localized(false, strict: true)->hasStrictLocales());
    }

    public function test_a_container_of_a_plugin_only_says_what_it_holds(): void
    {
        $columns = new class('columns') extends Field implements NestsFields
        {
            use WalksFieldSets;

            public function type(): string
            {
                return 'columns';
            }

            public function fieldSets(): array
            {
                return [new FieldSet([Text::make('left'), Text::make('right')])];
            }
        };
        $paths = [];
        $traversal = new Traversal([]);
        $traversal->fields([$columns], function (Field $field, string $path) use (&$paths): void {
            $paths[] = $path;
        });

        $this->assertSame(['columns', 'columns.left', 'columns.right'], $paths);
        $this->assertSame(
            ['columns' => ['left' => 'a', 'right' => null]],
            $traversal->map([$columns], ['columns' => ['left' => 'a', 'other' => 1]], new class extends Visitor {}),
        );
    }

    public function test_the_value_of_one_field(): void
    {
        $group = Group::make('seo')->localized()->fields([Text::make('slug')]);
        $paths = [];
        $visitor = new class($paths) extends Visitor
        {
            /** @param list<string> $paths */
            public function __construct(public array &$paths) {}

            public function enter(FieldNode $node): bool
            {
                $this->paths[] = $node->path;

                return true;
            }
        };

        $this->assertSame(['fr' => ['slug' => 's']], (new Traversal(['fr']))->value($group, ['fr' => ['slug' => 's', 'x' => 1]], $visitor, 'page.seo'));
        $this->assertSame(['page.seo.fr', 'page.seo.fr.slug'], $paths);
    }
}
