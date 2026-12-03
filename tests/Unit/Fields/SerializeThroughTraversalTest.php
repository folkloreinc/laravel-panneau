<?php

namespace Panneau\Tests\Unit\Fields;

use Panneau\Contracts\Fields\NestsFields;
use Panneau\Fields\BlockType;
use Panneau\Fields\Concerns\WalksFieldSets;
use Panneau\Fields\Field;
use Panneau\Fields\Group;
use Panneau\Fields\Media;
use Panneau\Fields\Repeater;
use Panneau\Fields\Select;
use Panneau\Fields\Text;
use Panneau\Fields\Traversal\FieldSet;
use Panneau\Tests\TestCase;
use ReflectionMethod;

/**
 * `Field::serialize()` runs the traversal of nested fields (decision 0034, #341): a field type
 * only changes the form of one value, in `serializeValue()`, and gets it at every level.
 */
class SerializeThroughTraversalTest extends TestCase
{
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('panneau.locales', ['fr', 'en']);
    }

    private static function shout(string $name): Field
    {
        return new class($name) extends Text
        {
            protected function serializeValue(mixed $value): mixed
            {
                return is_string($value) ? strtoupper($value) : $value;
            }
        };
    }

    public function test_serialize_is_final(): void
    {
        $this->assertTrue((new ReflectionMethod(Field::class, 'serialize'))->isFinal());
    }

    public function test_the_serialize_value_of_a_field_type_runs_at_every_level(): void
    {
        $blocks = Repeater::make('blocks')->localized()->types([
            BlockType::make('quote', 'Quote', [self::shout('caption'), Group::make('source')->fields([self::shout('name')->localized()])]),
        ]);

        $this->assertSame(
            ['fr' => [['type' => 'quote', 'caption' => 'A', 'source' => ['name' => ['fr' => 'B', 'en' => 'C']]]], 'en' => []],
            $blocks->serialize(['fr' => [['type' => 'quote', 'caption' => 'a', 'source' => ['name' => ['fr' => 'b', 'en' => 'c']]]], 'en' => []]),
        );
        $this->assertSame('A', self::shout('caption')->serialize('a'));
        $this->assertSame('A', self::shout('caption')->resolve((object) ['caption' => 'a']));
    }

    public function test_a_container_of_a_plugin_is_serialized_from_what_it_holds(): void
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
                return [new FieldSet([Media::make('image'), Text::make('text')])];
            }
        };

        $this->assertSame(
            ['image' => ['id' => '7'], 'text' => null],
            $columns->serialize((object) ['image' => '7', 'undeclared' => 1]),
        );
        $this->assertNull($columns->serialize(null));
    }

    public function test_a_subclass_of_a_container_gets_its_value_rebuilt_from_its_fields(): void
    {
        $group = new class('seo') extends Group
        {
            protected function serializeValue(mixed $value): mixed
            {
                return is_array($value) ? [...$value, 'filled' => $value['title'] !== null] : $value;
            }
        };
        $group->fields([self::shout('title')]);

        $this->assertSame(['title' => 'A', 'filled' => true], $group->serialize(['title' => 'a', 'undeclared' => 1]));
    }

    public function test_a_value_stored_without_locales_is_read_as_one_value(): void
    {
        // Stored before the field was localized
        $this->assertSame('Bonjour', Text::make('title')->localized()->serialize('Bonjour'));
        $this->assertSame(['a', 'b'], Select::make('tags')->options(['a' => 'A', 'b' => 'B'])->multiple()->localized()->serialize(['a', 'b']));
        // A list of media isn't a media per locale
        $this->assertSame([['id' => '7'], ['id' => '8']], Media::make('images')->multiple()->localized()->serialize(['7', '8']));
        $this->assertSame(['fr' => [['id' => '7']], 'en' => []], Media::make('images')->multiple()->localized()->serialize(['fr' => ['7'], 'en' => []]));
        // A group whose keys aren't locales is one group
        $group = Group::make('seo')->localized()->fields([Text::make('title')]);
        $this->assertSame(['title' => 'a'], $group->serialize(['title' => 'a']));
        $this->assertSame(['fr' => ['title' => 'a'], 'en' => null], $group->serialize(['fr' => ['title' => 'a'], 'en' => null]));
        // Every key of a value keyed by locale is kept, even a locale that isn't configured
        $this->assertSame(['fr' => 'a', 'de' => 'b'], Text::make('title')->localized()->serialize(['fr' => 'a', 'de' => 'b']));
        $this->assertSame([], Text::make('title')->localized()->serialize([]));
    }

    public function test_strict_locales_read_every_array_as_keyed_by_locale(): void
    {
        $group = Group::make('seo')->localized(strict: true)->fields([Text::make('title')]);

        $this->assertSame(['de' => ['title' => 'a']], $group->serialize(['de' => ['title' => 'a', 'undeclared' => 1]]));
    }
}
